<?php

namespace App\Services\Channels;

use App\Services\Nexo;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class ChannelCatalog
{
    public function __construct(private readonly Nexo $n) {}

    public function whatsapp(object $line): Channel
    {
        $rule = $this->n->settings('nx_channel_'.$line->id);

        return new Channel($this->n->unit, $line->id, 'whatsapp', $line->nome,
            $line->ativo ? 'active' : 'disabled', ($rule['service'] ?? '') ?: null,
            ['survey' => $rule['survey'] ?? true, 'auto' => (bool) $line->resposta_automatica,
                'sign' => (bool) $line->assinar, 'phone' => $line->telefone], $this->n->config($line));
    }

    public function social(array $item, array $config = []): Channel
    {
        return new Channel($this->n->unit, $item['id'], $item['type'], $item['name'] ?? $item['id'],
            ($item['active'] ?? true) ? 'active' : 'disabled', ($item['service'] ?? '') ?: null,
            Arr::only($item, ['ref', 'survey']), $config);
    }

    private function legacy(?string $type, array $known = []): iterable
    {
        if (! $type || $type === 'whatsapp') {
            foreach ($this->n->lines() as $line) {
                if (! isset($known['whatsapp:'.$line->id])) {
                    yield $this->whatsapp($line);
                }
            }
        }
        if ($type !== 'whatsapp') {
            foreach ($this->n->settings('itwan_connectors') as $item) {
                if (! isset($known[$item['type'].':'.$item['id']]) && in_array($item['type'], ['instagram', 'webchat'], true) && (! $type || $type === $item['type'])) {
                    yield $this->social($item);
                }
            }
        }
    }

    private function hydrate(object $row): Channel
    {
        return new Channel($this->n->unit, $row->id, $row->type, $row->name, $row->status, $row->service_id,
            json_decode($row->settings, true, flags: JSON_THROW_ON_ERROR),
            json_decode(Crypt::decryptString($row->config), true, flags: JSON_THROW_ON_ERROR));
    }

    public function all(?string $type = null): Collection
    {
        $rows = [];
        foreach ($this->n->table('channels')->when($type, fn ($q) => $q->where('type', $type))->get() as $row) {
            $rows[$row->type.':'.$row->id] = $this->hydrate($row);
        }
        foreach ($this->legacy($type, $rows) as $channel) {
            $rows[$channel->type.':'.$channel->id] ??= $channel;
        }

        return collect(array_values($rows));
    }

    public function find(string $type, string $id): ?Channel
    {
        $row = $this->n->table('channels')->where(compact('type', 'id'))->first();
        if ($row) {
            return $this->hydrate($row);
        }
        foreach ($this->legacy($type) as $channel) {
            if ($channel->id === $id) {
                return $channel;
            }
        }

        return null;
    }

    public function save(Channel $channel, bool $onlyMissing = false): bool
    {
        abort_unless($channel->scope === $this->n->unit, 403);

        return DB::transaction(function () use ($channel, $onlyMissing) {
            $key = ['type' => $channel->type, 'id' => $channel->id];
            $query = $this->n->table('channels')->where($key);
            $exists = (clone $query)->lockForUpdate()->first(['id']);
            if ($exists && $onlyMissing) {
                return false;
            }
            $values = [
                'name' => $channel->name, 'provider' => $channel->provider(), 'status' => $channel->status,
                'service_id' => $channel->service,
                'config' => Crypt::encryptString(json_encode($channel->stored(), JSON_THROW_ON_ERROR)),
                'settings' => json_encode($channel->settings, JSON_THROW_ON_ERROR),
                'capabilities' => json_encode($channel->adapter->capabilities(), JSON_THROW_ON_ERROR),
                'updated_at' => DB::raw('GETUTCDATE()'),
            ];
            if ($exists) {
                $query->update($values);
            } else {
                $this->n->add('channels', $key + $values + ['created_at' => DB::raw('GETUTCDATE()')]);
            }

            return true;
        });
    }

    public function backfill(): int
    {
        $count = 0;
        $known = [];
        foreach ($this->n->table('channels')->get(['type', 'id']) as $row) {
            $known[$row->type.':'.$row->id] = true;
        }
        foreach ($this->legacy(null, $known) as $channel) {
            if ($this->save($channel, true)) {
                $count++;
            }
        }

        return $count;
    }

    public function record(Channel $channel, string $field): void
    {
        abort_unless($channel->scope === $this->n->unit && in_array($field, ['verified_at', 'last_webhook_at', 'last_error_at'], true), 403);
        $this->n->table('channels')->where(['type' => $channel->type, 'id' => $channel->id])->update([$field => DB::raw('GETUTCDATE()')]);
    }
}
