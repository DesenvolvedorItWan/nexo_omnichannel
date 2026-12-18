<?php

use App\Jobs\SendCampaign;
use App\Jobs\SendUtility;
use App\Services\Channels\ChannelCatalog;
use App\Services\Distribution;
use App\Services\Nexo;
use App\Services\ServiceClock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('itwan:entra {tenant} {object} {user} {--disable}', function () {
    $tenant = strtolower($this->argument('tenant'));
    $object = strtolower($this->argument('object'));
    $user = trim($this->argument('user'));
    if (! Str::isUuid($tenant) || ! Str::isUuid($object) || ! $user || strlen($user) > 96) {
        $this->error('Confira os UUIDs do locatário, do objeto e o identificador local.');

        return 1;
    }
    $binding = ['tenant' => $tenant, 'object_id' => $object, 'user_key' => $user];
    $enabled = ! $this->option('disable');
    $identity = DB::table('itwan_identities')->where($binding);
    if ($identity->exists()) {
        $identity->update(['enabled' => $enabled]);
    } elseif (! $enabled || DB::table('itwan_identities')->where('tenant', $tenant)
        ->where(fn ($q) => $q->where('object_id', $object)->orWhere('user_key', $user))->exists()) {
        $this->error('Identidade não encontrada ou conta já vinculada a outro identificador.');

        return 1;
    } else {
        DB::table('itwan_identities')->insert($binding);
    }
    $this->info($enabled ? 'Acesso Microsoft habilitado.' : 'Acesso Microsoft desabilitado.');

    return 0;
})->purpose('Vincula ou desativa uma identidade Microsoft Entra sem alterar o perfil local');

Schedule::call(function () {
    if (! config('nexo.dispatch') || ! config('nexo.campaigns')) {
        return;
    }
    DB::table('nexo_painel_envios as e')
        ->join('nexo_marketing_batches as b', fn ($j) => $j->on('b.scope_id', '=', 'e.scope_id')->on('b.id', '=', 'e.lote'))
        ->where('e.status', 'agendado')->where('b.state', 'agendada')->where('e.id', 'like', 'hsm[_]%')
        ->where('e.data', '<=', Nexo::now())->select('e.id', 'e.scope_id')->orderBy('e.data')->orderBy('e.id')
        ->chunk(250, function ($rows) {
            foreach ($rows as $row) {
                SendCampaign::dispatch($row->scope_id, $row->id)->onQueue('campaigns');
            }
        });
})->name('nexo:campanhas')->everyMinute()->withoutOverlapping(5);

if (config('queue.default') === 'redis') {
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
