<?php

namespace App\Jobs;

use App\Services\CampaignDispatch;
use App\Services\CampaignOrigin;
use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\Delivery;
use App\Services\Channels\OutboundMessage;
use App\Services\Marketing;
use App\Services\Nexo;
use App\Services\TemplateMedia;
use App\Services\TemplateRules;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class SendCampaign implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    // Only pre-provider SQL retries are safe. Horizon must not replay HTTP.
    public int $tries = 1;

    public int $uniqueFor = CampaignDispatch::LEASE;

    public ?string $token = null;

    public function __construct(public string $unit, public string $send, ?string $token = null)
    {
        $this->token = $token;
    }

    public function uniqueId(): string
    {
        return hash('sha256', json_encode([$this->unit, $this->send, $this->token], JSON_THROW_ON_ERROR));
    }

    public function handle(): void
    {
        if (! str_starts_with($this->send, 'hsm_')) {
            return;
        }
        $n = new Nexo($this->unit);
        if (! config('nexo.campaigns') || ! config('nexo.dispatch')) {
            if ($this->token) {
                CampaignDispatch::beforeSend(fn () => $n->table('painel_envios')->where(['id' => $this->send, 'status' => 'enfileirado', 'queue_token' => $this->token])->update(['status' => 'agendado', 'queue_token' => null, 'lease_until' => null]));
            }

            return;
        }
        $m = new Marketing($n);
        $job = CampaignDispatch::beforeSend(function () use ($n, $m) {
            $n->company();
            $query = $n->table('painel_envios')->where('id', $this->send);
            $batchId = (clone $query)->value('lote');
            if (! $batchId) {
                return;
            }
            // Shared batch lock, then one recipient, then its attempt.
            $batch = $n->table('marketing_batches')->where('id', $batchId)->sharedLock()->first();
            $item = $query->where('data', '<=', Nexo::now())->lockForUpdate()->first();
            if (! $item || $item->lote !== $batchId || $item->queue_token !== $this->token ||
              $item->status !== ($this->token ? 'enfileirado' : 'agendado')) {
                return;
            }
            if ($batch?->state === 'pausada') {
                CampaignDispatch::state($n, $this->send, 'agendado');

                return;
            }
            if (! $batch || $batch->state !== 'agendada' || ! $batch->approved_by || $batch->service !== $item->setor) {
                CampaignDispatch::state($n, $this->send, $batch?->state === 'cancelada' ? 'cancelado' : 'revisar');

                return;
            }
            $d = json_decode($batch->draft, true, flags: JSON_THROW_ON_ERROR);
            if (($d['native'] ?? false) !== true) {
                CampaignDispatch::state($n, $this->send, 'revisar');

                return;
            }
            if (! empty($d['shift'])) {
                $shift = collect($n->settings('itwan_work_hours'))->firstWhere('id', $d['shift']);
                $now = now('America/Belem');
                if (! $shift || ! ($shift['active'] ?? true) || empty($shift['slots'])) {
                    CampaignDispatch::state($n, $this->send, 'revisar');

                    return;
                }
                if (in_array($now->toDateString(), $shift['exceptions'] ?? [])) {
                    CampaignDispatch::state($n, $this->send, 'agendado', time() + 60);

                    return;
                }
                if (! collect($shift['slots'])->contains(fn ($s) => in_array($now->dayOfWeek, $s['days']) && $s['start'] <= $now->format('H:i') && $now->format('H:i') < $s['end'])) {
                    CampaignDispatch::state($n, $this->send, 'agendado', time() + 60);

                    return;
                }
            }
            $target = $n->table('marketing_targets')->where(['batch' => $item->lote, 'contact' => $item->contato])->first();
            $p = $m->audience($item->setor, $item->contato)->get($item->contato);
            $line = (new ChannelCatalog($n))->lines()->where('ativo', 1)->firstWhere('id', $item->numero);
            $valid = $line && $target && $m->eligible($p, $d) && $target->phone === $p['phone'] && $item->numero === $d['number']
                && (! $d['skipOpen'] || ! $m->open($item->contato)) && ($n->settings('nx_service_'.$item->setor)['active'] ?? true)
                && $n->table('wa_setores')->where('id', $item->setor)->exists();
            if ($valid) {
                try {
                    $model = $m->template($d, false);
                    $name = (! empty($d['updateName']) ? ($d['names'][$p['id']] ?? null) : null) ?: $p['name'];
                    $project = empty($d['project']) ? '' : $n->table('estate_projects')->where('id', $d['project'])->value('name');
                    if (array_filter($d['mapping'] ?? [])) {
                        $payload = $n->table('recipient_data')->where(['batch' => $batchId, 'contact' => $item->contato])->value('payload');
                        abort_unless($payload, 409, 'Mapeamento não disponível.');
                        $d = TemplateRules::recipient($d, json_decode(Crypt::decryptString($payload), true, flags: JSON_THROW_ON_ERROR));
                    }
                    $params = TemplateRules::personalized($d, (string) $name, (string) $project);
                    $header = $model['asset'] ? TemplateMedia::parameter($n, $model['asset'], $n->config($line)) : null;
                } catch (HttpException $error) {
                    $modelBlocked = true;
                    logger()->warning('hsm.template_blocked', ['batch' => $batchId, 'status' => $error->getStatusCode()]);
                    $valid = false;
                }
            }
            if (isset($modelBlocked)) {
                $n->table('painel_envios')->where('lote', $batchId)->whereIn('status', ['agendado', 'enfileirado'])->update(['status' => 'bloqueado', 'lease_until' => null]);

                return;
            }
            $delivery = Delivery::scheduled($n, $item, $line, $valid);
            if (! $delivery) {
                return;
            }

            CampaignOrigin::capture($n, $item, $batch, $d, $delivery[1], $p['phone'], $model['name']);

            return [$item, $p, $delivery, TemplateRules::payload($model, $params, $header)];
        });
        if (! $job) {
            return;
        }
        [$item,$p,[$attempt,$channel],$template] = $job;
        $message = $attempt->transmit(new OutboundMessage($channel, $p['phone'], '', template: $template));
        if (! $message) {
            $this->fail(new \RuntimeException('Falha de envio de modelo registrada no NEXO.'));
        }
    }

    public function failed(\Throwable $error): void
    {
        Delivery::interrupted(new Nexo($this->unit), 'template', $this->send, $error, $this->token);
    }
}
