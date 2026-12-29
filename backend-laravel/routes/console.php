<?php

use App\Jobs\SendUtility;
use App\Services\CampaignDispatch;
use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\ReplyOutbox;
use App\Services\DeskPages;
use App\Services\Distribution;
use App\Services\Flows\Engine;
use App\Services\Flows\MenuMigration;
use App\Services\Media;
use App\Services\MediaOutbox;
use App\Services\Nexo;
use App\Services\PasswordPolicy;
use App\Services\QueueWatch;
use App\Services\ServiceClock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

Artisan::command('nexo:desk-warm {unit}', function () {
    $unit = (string) $this->argument('unit');
    if (! DB::table('nexo_rede_unidades')->where(['id' => $unit, 'status' => 'ativa'])->exists()) {
        $this->error('Unidade ausente ou inativa.');

        return 1;
    }
    $start = hrtime(true);
    $rows = DeskPages::warm(new Nexo($unit));
    $this->info(sprintf('Mesa preparada em %.1f ms. Registros amostrados: %d.', (hrtime(true) - $start) / 1e6, $rows));

    return 0;
})->purpose('Prepara consultas da mesa sem gravar presença nem retornar dados de clientes');

Artisan::command('nexo:campanhas-reconciliar', function () {
    $this->info('Corrigidos: '.CampaignDispatch::reconcile());
})->purpose('Concilia envios HSM sem transmitir mensagens');

Schedule::call(fn () => touch(storage_path('framework/scheduler.beat')))->name('nexo:heartbeat')->everyMinute();
Schedule::call(fn () => ReplyOutbox::recover())->name('nexo:reply-outbox')->everyMinute()->withoutOverlapping(10);
Schedule::call(fn () => MediaOutbox::recover())->name('nexo:media-outbox')->everyMinute()->withoutOverlapping(5);
Schedule::command('nexo:campanhas-reconciliar')->everyMinute()->withoutOverlapping(10);
Schedule::call(fn () => CampaignDispatch::pump())->name('nexo:campanhas')->everyMinute()->withoutOverlapping(10);

Artisan::command('nexo:monitor-campaigns', function () {
    $queue = Queue::connection('redis');
    $size = $queue->size('campaigns');
    QueueWatch::check($size, $queue->pendingSize('campaigns') + $queue->reservedSize('campaigns'));
});
if (config('queue.default') === 'redis') {
    Schedule::command('nexo:monitor-campaigns')->everyMinute()->withoutOverlapping(5);
    Schedule::command('queue:monitor redis:replies,redis:media,redis:default --max=100')->everyMinute();
    Schedule::command('horizon:snapshot')->everyFiveMinutes();
}

Schedule::call(function () {
    foreach (DB::table('nexo_rede_unidades')->where('status', 'ativa')->pluck('id') as $unit) {
        try {
            $n = new Nexo($unit);
            $n->company();
            (new ServiceClock($n))->expire();
            (new Distribution($n))->run();
        } catch (Throwable $e) {
            report($e);
        }
    }
})->name('nexo:distribuir')->everyMinute()->withoutOverlapping(5);

Schedule::call(function () {
    if (! config('nexo.dispatch')) {
        return;
    }
    DB::table('nexo_painel_envios')->where('id', 'like', 'utility[_]%')->where('status', 'agendado')
        ->where('data', '<=', Nexo::now())->orderBy('data')->limit(500)->get(['id', 'scope_id'])
        ->each(fn ($row) => SendUtility::dispatch($row->scope_id, $row->id)->onQueue('replies'));
})->name('nexo:utilidade')->everyMinute()->withoutOverlapping(3);

Artisan::command('nexo:channels-backfill {--unit=}', function () {
    $unit = $this->option('unit');
    $units = DB::table('nexo_rede_unidades')->when($unit, fn ($q) => $q->where('id', $unit))->pluck('id');
    if ($unit && $units->isEmpty()) {
        $this->error('Unidade desconhecida.');

        return 1;
    }
    $count = 0;
    foreach ($units as $id) {
        $count += (new ChannelCatalog(new Nexo($id)))->backfill();
    }
    $this->info('Canais inseridos: '.$count);

    return 0;
})->purpose('Insere apenas canais ainda ausentes no catálogo do NEXO');

Artisan::command('nexo:media-webchat {unit} {--apply}', function () {
    $n = new Nexo($this->argument('unit'));
    $n->company();
    $q = $n->table('messages')->where('sender', 'client')->whereNotNull('protocolo_id')
        ->where(fn ($query) => $query->where('channel_type', 'webchat')->orWhereNull('channel_type'))
        ->where('meta_json', 'like', '%data:image%');
    $this->info('Candidatas: '.$q->count());
    if (! $this->option('apply')) {
        return;
    }
    $done = 0;
    $skipped = 0;
    foreach ($q->select('id')->lazyById(50) as $item) {
        try {
            $ok = DB::transaction(function () use ($n, $item) {
                $m = $n->table('messages')->where('id', $item->id)->lockForUpdate()->first();
                $meta = json_decode($m->meta_json ?? '{}', true);
                if (! $m || isset($meta['media']) || ! preg_match('~^data:image/(jpeg|webp|png);base64,~', $meta['imageUrl'] ?? '') ||
                    (! $m->channel_type && strtolower($meta['canal'] ?? '') !== 'webchat')) {
                    return false;
                }
                $p = $n->table('atendimento_protocolos')->where(['id' => $m->protocolo_id, 'contact_id' => $m->contact_id])->first();
                if (! $p || ($p->channel_type && $p->channel_type !== 'webchat') || ($m->channel_binding && $m->channel_binding !== $p->channel_binding)) {
                    return false;
                }
                $media = Media::save($n, $m->contact_id, $m->protocolo_id, $meta['imageUrl'], 'webchat');
                Media::bind($n, $media, $m, 'webchat');
                unset($meta['imageUrl']);
                $n->table('messages')->where('id', $m->id)->update(['meta_json' => json_encode($media + $meta, JSON_THROW_ON_ERROR)]);

                return true;
            });
            if ($ok) {
                $done++;
            } else {
                $skipped++;
            }
        } catch (HttpExceptionInterface $e) {
            if (! in_array($e->getStatusCode(), [409, 422], true)) {
                throw $e;
            }
            $skipped++;
        }
    }
    $this->info("Migradas: $done. Ignoradas: $skipped.");
});

Artisan::command('nexo:flows-resume', function () {
    $count = 0;
    DB::table('nexo_flow_sessions')->where('is_open', 1)->where('wait_until', '<=', now()->format('Ymd H:i:s'))->chunkById(100, function ($items) use (&$count) {
        foreach ($items as $s) {
            try {
                $n = new Nexo($s->scope_id);
                $n->company();
                if ((new Engine($n))->resume($s->protocol_id)) {
                    $count++;
                }
            } catch (Throwable) {
                Log::warning('nexo.flow.resume_failed', ['session' => $s->id]);
            }
        }
    });
    DB::table('nexo_flow_traces')->where('created_at', '<', now()->subDays(30)->format('Ymd H:i:s'))->delete();
    $this->info("Sessões retomadas $count");
});
Schedule::command('nexo:flows-resume')->everyMinute()->withoutOverlapping(10);
foreach (['flow-migrate-leal', 'flow-bindings'] as $command) {
    Artisan::command('nexo:'.$command.' {unit} {--dry-run} {--apply=} {--confirm=} {--company=} {--cx=} {--comercial=} {--relacionamento=} {--homologacao}', function () use ($command) {
        $unit = $this->argument('unit');
        $apply = $this->option('apply');
        if ($this->option('dry-run') === ($apply !== null) || ($apply !== null && (! $apply || $this->option('confirm') !== $unit)) || (app()->environment('homologacao', 'staging') && ! $this->option('homologacao'))) {
            $this->error('Simule com --dry-run. Para aplicar use --apply=PLANO --confirm=UNIDADE. Homologação requer --homologacao.');

            return 1;
        }
        try {
            $n = new Nexo($unit);
            $map = array_filter(['CX' => $this->option('cx'), 'Comercial' => $this->option('comercial'), 'Relacionamento' => $this->option('relacionamento')], fn ($v) => $v !== null);
            $result = (new MenuMigration($n))->run($map, $this->option('company'), $apply, $command === 'flow-bindings');
            $this->line(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return 0;
        } catch (HttpExceptionInterface $e) {
            $this->error($e->getMessage() ?: 'Unidade inválida.');
        } catch (Throwable $e) {
            $this->error('Migração interrompida. Confira o grafo, o calendário, o banco e a pasta privada. '.$e::class);
        }

        return 1;
    });
}

Artisan::command('nexo:flow-purge', function () {
    $until = 'flow_private_'.now()->utc()->subDays(29)->format('Ymd');
    $removed = DB::table('nexo_settings')->where('key', 'like', 'flow[_]private[_]%')->where('key', '<', $until)->delete();
    $this->info("Coletas removidas $removed");
});
Schedule::command('nexo:flow-purge')->dailyAt('00:05')->timezone('UTC')->withoutOverlapping();

Artisan::command('nexo:flow-catalog {unit} {waba} {catalog} {--inventory-confirmed}', function () {
    $n = new Nexo($this->argument('unit'));
    $waba = $this->argument('waba');
    $id = $this->argument('catalog');
    $verified = collect((new ChannelCatalog($n))->all('whatsapp'))->contains(fn ($line) => $line->active() && (string) ($line->config()['wabaId'] ?? '') === $waba);
    if (! $verified || ! $this->option('inventory-confirmed') || ! ctype_digit($waba) || ! preg_match('/^\d{1,40}$/D', $id)) {
        $this->error('Confira a linha ativa, IDs e a confirmação manual de estoque e vínculo.');

        return 1;
    }
    $entries = $n->settings('flow_verified_catalogs');
    $entries[$waba] = ['id' => $id, 'inventory' => true, 'until' => time() + 86400];
    $n->save('flow_verified_catalogs', $entries);
    $this->info('Confirmação local por 24 horas. A flag de envio continua inalterada.');
});

Artisan::command('nexo:platform-user {email} {name}', function () {
    $email = strtolower(trim($this->argument('email')));
    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || DB::table('nexo_auth_users')->where('email', $email)->exists()) {
        $this->error('Informe um e-mail válido e exclusivo da plataforma.');

        return 1;
    }
    $password = $this->secret('Senha exclusiva para a plataforma');
    PasswordPolicy::check($password);
    DB::table('nexo_auth_users')->insert(['id' => Nexo::id('usr'), 'name' => $this->argument('name'), 'email' => $email, 'password_hash' => Hash::make($password), 'role' => 'user', 'dono' => 0, 'platform_operator' => 1, 'ativo' => 1, 'created_at' => Nexo::now(), 'updated_at' => Nexo::now()]);
    $this->info('Operador ITWAN criado.');
});
