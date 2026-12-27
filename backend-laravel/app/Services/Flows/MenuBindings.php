<?php

namespace App\Services\Flows;

use App\Services\Channels\ChannelCatalog;
use App\Services\Nexo;

final class MenuBindings
{
    public function __construct(private Nexo $n) {}

    private function clean(array $data, ?string $flow, ?string $service): array
    {
        unset($data['destination']);
        if ($flow && empty($data['flow_id'])) {
            $data['flow_id'] = $flow;
        }
        if ($service && empty($data['service'])) {
            $data['service'] = $service;
        }
        $data['routing_migrated'] = true;

        return $data;
    }

    public function plan(?string $fallback): array
    {
        $channels = $settings = $report = [];
        $items = $this->n->settings('itwan_connectors');
        $indices = [];
        foreach ($items as $i => $item) {
            if (! in_array($item['type'] ?? '', ['instagram', 'webchat'], true)) {
                continue;
            }
            $key = $item['type'].':'.$item['id'];
            abort_if(isset($indices[$key]), 422, 'Conector repetido na unidade.');
            $indices[$key] = $i;
        }
        $rows = $this->n->table('channels')->get()->keyBy(fn ($r) => $r->type.':'.$r->id);
        foreach ((new ChannelCatalog($this->n))->all() as $ch) {
            $key = $ch->type.':'.$ch->id;
            $wa = $ch->type === 'whatsapp';
            $line = 'nx_channel_'.$ch->id;
            $mirror = $wa ? $this->n->settings($line) : ($items[$indices[$key] ?? -1] ?? []);
            $cfg = $ch->settings;
            $service = $ch->service ?: ($cfg['service_id'] ?? $cfg['service'] ?? null);
            $flow = $cfg['flow_id'] ?? null;
            $otherService = ($mirror['service'] ?? null) ?: ($mirror['service_id'] ?? null);
            $otherFlow = $mirror['flow_id'] ?? null;
            abort_if(($service && $otherService && $service !== $otherService) || ($flow && $otherFlow && $flow !== $otherFlow), 422, 'Vínculos divergentes entre catálogo e configurações.');
            abort_if(($service && ! $flow && $otherFlow && ! $otherService) || ($flow && ! $service && $otherService && ! $otherFlow), 422, 'Destinos de serviço e fluxo conflitantes. Revise antes de migrar.');
            $service = $service ?: $otherService;
            $flow = $flow ?: $otherFlow;
            if ($service) {
                abort_unless($this->n->table('wa_setores')->where('id', $service)->exists(), 422, 'Serviço do canal ausente na unidade.');
            }
            if ($flow) {
                abort_unless($this->n->table('flows')->where('id', $flow)->exists(), 422, 'Fluxo do canal ausente na unidade.');
            }
            if (! $flow && ! $service && empty($cfg['framework']) && empty($mirror['framework']) && empty($ch->timestamps['archived_at'])) {
                $flow = $fallback;
            }
            $next = $this->clean($cfg, $flow, null);
            $copy = $this->clean($mirror, $flow, $service);
            $changed = ! $rows->has($key) || $next !== $cfg || $service !== $ch->service;
            if ($changed) {
                $channels[$key] = ['type' => $ch->type, 'id' => $ch->id, 'settings' => $next, 'service_id' => $service];
            }
            if ($copy !== $mirror && ($wa || isset($indices[$key]))) {
                if ($wa) {
                    $settings[$line] = $copy;
                } else {
                    $items[$indices[$key]] = $copy;
                }
                $changed = true;
            }
            if ($changed) {
                $report[$key] = $flow ?: ($service ?: 'preservado/fila');
            }
        }
        if ($items !== $this->n->settings('itwan_connectors')) {
            $settings['itwan_connectors'] = $items;
        }

        return compact('channels', 'settings', 'report');
    }

    public function apply(array $plan): void
    {
        (new ChannelCatalog($this->n))->backfill();
        foreach ($plan['channels'] as $row) {
            $count = $this->n->table('channels')->where(['type' => $row['type'], 'id' => $row['id']])->update(['service_id' => $row['service_id'], 'settings' => json_encode($row['settings'], JSON_THROW_ON_ERROR)]);
            abort_unless($count === 1, 409, 'Canal mudou durante a migração.');
        }
        foreach ($plan['settings'] as $key => $value) {
            $this->n->save($key, $value);
        }
    }
}
