<?php

namespace App\Services;

use App\Services\Flows\Engine;
use App\Services\Flows\FlowStore;
use Illuminate\Database\RecordNotFoundException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class CampaignRouting
{
    private FlowStore $store;

    // Per operation only. A new reply always checks current service settings.
    private array $services = [];

    public function __construct(private Nexo $n, private ?array $allowedServices = null)
    {
        $this->store = new FlowStore($n);
    }

    private function active(?string $service): bool
    {
        if (! $service || ($this->allowedServices !== null && ! in_array($service, $this->allowedServices, true))) {
            return false;
        }

        return $this->services[$service] ??= $this->n->table('wa_setores')->where('id', $service)->exists() && ($this->n->settings('nx_service_'.$service)['active'] ?? true);
    }

    private function destinations(object $flow): ?array
    {
        try {
            $graph = $this->store->version($flow->current_version_id, $flow->id);
        } catch (RecordNotFoundException|HttpExceptionInterface|\JsonException $e) {
            return null;
        }
        if (! is_array($graph['nodes'] ?? null)) {
            return null;
        }
        $dest = [];
        foreach ($graph['nodes'] as $node) {
            if (($node['type'] ?? null) !== 'handoff') {
                continue;
            }
            $service = $node['config']['service'] ?? null;
            if (! is_string($service) || ! $this->active($service)) {
                return null;
            }
            $dest[] = $service;
        }

        return array_values(array_unique($dest));
    }

    public function options(): array
    {
        $options = [];
        foreach ($this->n->table('flows')->where(['status' => 'published', 'active' => 1])->whereNull('archived_at')->whereNotNull('current_version_id')->orderBy('name')->get() as $flow) {
            $targets = $this->destinations($flow);
            if ($targets !== null) {
                $options[] = ['id' => $flow->id, 'name' => $flow->name, 'services' => $targets];
            }
        }

        return $options;
    }

    public function validate(?string $flow, ?string $service): void
    {
        if ($flow === null && $service === null) {
            return;
        }
        abort_unless($this->active($service), 422, 'Escolha uma fila de contingência ativa nesta unidade.');
        if ($flow !== null) {
            $f = $this->store->active($flow);
            abort_unless($f && $this->destinations($f) !== null, 422, 'Fluxo indisponível ou serviço de destino inativo. Revise a publicação.');
        }
    }

    public function start(Engine $engine, string $send, string $contact, string $protocol, string $message, string $body, ?string $channelFlow, ?string $channelService): void
    {
        $batch = $this->n->table('campaign_sends')->where('send_id', $send)->value('batch_id');
        $row = $batch ? $this->n->table('marketing_batches')->where('id', $batch)->first() : null;
        $fallback = $row?->fallback_service_id;
        $flow = $row?->response_flow_id ?: $channelFlow;
        $target = (object) ['id' => $contact];
        $invalid = ! $row || (($fallback || $row->response_flow_id) && ! $this->active($fallback));
        $f = ($invalid || ! $flow) ? null : $this->store->active($flow);
        $valid = $f && $this->destinations($f) !== null;
        $engine->prioritizeReply($protocol, $valid ? $flow : null, $fallback);
        if ($invalid) {
            $engine->fallback($target, null, $channelService, $row ? 'campaign_invalid_binding' : 'campaign_missing_batch');

            return;
        }
        $fallback ??= $channelService;
        if (! $flow) {
            $engine->queue($target, $fallback);

            return;
        }
        if (! $valid) {
            $engine->fallback($target, null, $fallback, 'campaign_invalid_flow');

            return;
        }
        if (! $engine->start($protocol, $flow, $message, $body, $fallback)) {
            $engine->fallback($target, null, $fallback, 'campaign_start_failed');
        }
    }
}
