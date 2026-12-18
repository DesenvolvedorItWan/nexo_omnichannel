<?php

namespace App\Jobs;

use App\Services\Marketing;
use App\Services\MetaGraph;
use App\Services\Nexo;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

final class SendCampaign implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 300;

    public function __construct(public string $unit, public string $send) {}

    public function uniqueId(): string
    {
        return $this->unit.':'.$this->send;
    }

    public function handle(): void
    {
        if (! config('nexo.dispatch') || ! config('nexo.campaigns')) {
            return;
        }
        $n = new Nexo($this->unit);
        $n->company();
        $m = new Marketing($n);
        $job = DB::transaction(function () use ($n, $m) {
            DB::table('nexo_rede_unidades')->where('id', $this->unit)->lockForUpdate()->firstOrFail();
            $item = $n->table('painel_envios')->where(['id' => $this->send, 'status' => 'agendado'])->where('data', '<=', Nexo::now())->lockForUpdate()->first();
            if (! $item) {
                return;
            }
            $batch = $n->table('marketing_batches')->where(['id' => $item->lote, 'state' => 'agendada', 'service' => $item->setor])->first();
            if (! $batch || ! $batch->approved_by) {
                return;
            }
            $d = json_decode($batch->draft, true, flags: JSON_THROW_ON_ERROR);
            if (($d['native'] ?? false) !== true) {
                return;
            }
            if (! empty($d['shift'])) {
                $shift = collect($n->settings('itwan_work_hours'))->firstWhere('id', $d['shift']);
                $now = now('America/Belem');
                if (! $shift || ! ($shift['active'] ?? true) || in_array($now->toDateString(), $shift['exceptions'] ?? [])) {
                    return;
                }
                if (! collect($shift['slots'])->contains(fn ($s) => in_array($now->dayOfWeek, $s['days']) && $s['start'] <= $now->format('H:i') && $now->format('H:i') < $s['end'])) {
                    return;
                }
            }
            $target = $n->table('marketing_targets')->where(['batch' => $item->lote, 'contact' => $item->contato])->first();
            $p = $m->audience($item->setor)->get($item->contato);
            $line = $n->lines()->where('ativo', 1)->firstWhere('id', $item->numero);
            $valid = $line && $target && $m->eligible($p, $d) && $target->phone === $p['phone'] && $item->numero === $d['number']
                && (! $d['skipOpen'] || ! $m->open($item->contato)) && ($n->settings('nx_service_'.$item->setor)['active'] ?? true)
                && $n->table('wa_setores')->where('id', $item->setor)->exists();
            if ($valid) {
                try {
                    $model = $m->template($d);
                } catch (HttpException) {
                    $valid = false;
                }
            }
            $components = [];
            if ($valid) {
                $name = (! empty($d['updateName']) ? ($d['names'][$p['id']] ?? null) : null) ?: $p['name'];
                $project = empty($d['project']) ? '' : $n->table('estate_projects')->where('id', $d['project'])->value('name');
                $vars = ['{nome}' => $name, '{primeiro_nome}' => explode(' ', trim($name))[0], '{empreendimento}' => $project];
                if (! empty($model['header'])) {
                    $type = strtolower($model['header']);
                    $components[] = ['type' => 'header', 'parameters' => [['type' => $type, $type => ['link' => $d['media']]]]];
                }
                $params = [];
                foreach ($d['values'] as $value) {
                    $text = ($d['personalized'] ?? true) && array_key_exists($value, $vars) ? $vars[$value] : $value;
                    if (! trim($text ?? '')) {
                        $valid = false;
                    }
                    $params[] = ['type' => 'text', 'text' => $text];
                }
                if ($params) {
                    $components[] = ['type' => 'body', 'parameters' => $params];
                }
            }
            $n->table('painel_envios')->where('id', $this->send)->update(['status' => $valid ? 'processando' : 'bloqueado']);
            if (! $valid) {
                return;
            }
            $n->add('meta_tentativa', ['envio' => $this->send, 'inicio' => now()->getTimestampMs(), 'despachado' => 1]);

            return [$item, $p, $n->config($line), ['name' => $model['name'], 'language' => ['code' => 'pt_BR'], 'components' => $components]];
        });
        if (! $job) {
            return;
        }
        [$item,$p,$cfg,$template] = $job;
        try {
            $res = (new MetaGraph($cfg['token']))->call($cfg['phoneNumberId'].'/messages',
                ['messaging_product' => 'whatsapp', 'to' => $p['phone'], 'type' => 'template', 'template' => $template]);
            $message = $res['messages'][0]['id'] ?? null;
        } catch (Throwable) {
            $message = null;
        }
        DB::transaction(function () use ($n, $item, $message, $p) {
            if ($message) {
                $n->table('meta_tentativa')->where('envio', $this->send)->update(['mensagem' => $message]);
                $n->add('marketing_receipts', ['message' => $message, 'batch' => $item->lote, 'contact' => $p['id'], 'number' => $item->numero, 'phone' => $p['phone']]);
            }
            $state = $message ? ($n->table('meta_entrega')->where(['linha' => $item->numero, 'mensagem' => $message])->value('estado') ?: 'Enviada') : 'revisar';
            $n->table('painel_envios')->where(['id' => $this->send, 'status' => 'processando'])->update(['status' => $state]);
        });
    }
}
