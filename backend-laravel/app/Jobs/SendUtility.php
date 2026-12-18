<?php

namespace App\Jobs;

use App\Services\Distribution;
use App\Services\MetaGraph;
use App\Services\Nexo;
use App\Services\Realtime;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

final class SendUtility implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 180;

    public function __construct(public string $unit, public string $send) {}

    public function uniqueId(): string
    {
        return $this->unit.':'.$this->send;
    }

    public static function models(Nexo $n, object $line)
    {
        $row = $n->table('itwan_meta_catalog')->where(['number' => $line->id, 'config_version' => $line->atualizado_em])->first();

        return collect(json_decode($row->models ?? '[]', true))->where('language', 'pt_BR')->where('category', 'UTILITY')
            ->where('status', 'APPROVED')->filter(fn ($m) => ! empty($m['simple']) && empty($m['header']) && ! empty($m['body']) && ! preg_match('/[{}]/', $m['body']))->pluck('name')->values();
    }

    public function handle(): void
    {
        if (! config('nexo.dispatch')) {
            return;
        }
        $n = new Nexo($this->unit);
        $n->company();
        $job = DB::transaction(function () use ($n) {
            $item = $n->table('painel_envios')->where(['id' => $this->send, 'status' => 'agendado'])->where('data', '<=', Nexo::now())->lockForUpdate()->first();
            if (! $item || ! str_starts_with($item->id, 'utility_')) {
                return;
            }
            $line = $n->lines()->where('ativo', 1)->firstWhere('id', $item->numero);
            $c = $n->table('contacts')->where(['id' => $item->contato, 'wa_numero_id' => $item->numero, 'setor_id' => $item->setor])->first();
            $a = (new Distribution($n))->policy($item->autor);
            $valid = $line && $c && $c->phone === $n->settings('utility_phone_'.$item->id, '') && ($a['enabled'] ?? true) && ($a['hsm'] ?? false)
                && (empty($a['account']) || $a['account'] === $line->id) && ($n->settings('nx_service_'.$item->setor)['active'] ?? true)
                && DB::table('nexo_auth_users')->where(['id' => $item->autor, 'ativo' => 1])->exists()
                && $n->table('wa_setor_membros')->where(['user_id' => $item->autor, 'setor_id' => $item->setor])->exists()
                && self::models($n, $line)->containsStrict($item->modelo);
            $n->table('painel_envios')->where('id', $item->id)->update(['status' => $valid ? 'processando' : 'bloqueado']);
            if (! $valid) {
                return;
            }
            $n->add('meta_tentativa', ['envio' => $item->id, 'inicio' => now()->getTimestampMs(), 'despachado' => 1]);

            return [$n->config($line), $c, $item];
        });
        if (! $job) {
            return;
        }
        [$cfg,$c,$item] = $job;
        try {
            $response = (new MetaGraph($cfg['token']))->call($cfg['phoneNumberId'].'/messages', [
                'messaging_product' => 'whatsapp', 'to' => $c->phone, 'type' => 'template',
                'template' => ['name' => $item->modelo, 'language' => ['code' => 'pt_BR']]]);
            $remote = $response['messages'][0]['id'] ?? null;
        } catch (Throwable) {
            $remote = null;
        }
        DB::transaction(function () use ($remote, $n, $item) {
            if ($remote) {
                $n->table('meta_tentativa')->where('envio', $item->id)->update(['mensagem' => $remote]);
            }
            $state = $remote ? ($n->table('meta_entrega')->where(['linha' => $item->numero, 'mensagem' => $remote])->value('estado') ?: 'Enviada') : 'revisar';
            $n->table('painel_envios')->where(['id' => $item->id, 'status' => 'processando'])->update(['status' => $state]);
            $n->table('settings')->where('key', 'utility_phone_'.$item->id)->delete();
        });
        Realtime::changed($n->unit);
    }
}
