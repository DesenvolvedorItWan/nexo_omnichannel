<?php

namespace App\Services\Channels;

use App\Services\Nexo;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ChannelCatalog
{
    public function __construct(private readonly Nexo $n) {}

    public function whatsapp(object $line): Channel
    {
        $rule = $this->n->settings('nx_channel_'.$line->id);

        return new Channel($this->n->unit, $line->id, 'whatsapp', $line->nome,
            $line->ativo ? 'active' : 'disabled', ($rule['service'] ?? '') ?: null,
            ['flow_id' => $rule['flow_id'] ?? null, 'survey' => $rule['survey'] ?? true, 'auto' => (bool) $line->resposta_automatica,
                'sign' => (bool) $line->assinar, 'phone' => $line->telefone, 'version' => $line->atualizado_em], $this->n->config($line));
    }

    public function social(array $item, array $config = []): Channel
    {
        return new Channel($this->n->unit, $item['id'], $item['type'], $item['name'] ?? $item['id'],
            ($item['active'] ?? true) ? 'active' : 'disabled', ($item['service'] ?? '') ?: null,
            Arr::only($item, ['ref', 'flow_id', 'survey', 'widget']), $config);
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
            json_decode(Crypt::decryptString($row->config), true, flags: JSON_THROW_ON_ERROR),
            Arr::only((array) $row, ['last_webhook_at', 'verified_at', 'last_error_at', 'token_expires_at', 'updated_at', 'checked_at', 'health_result', 'error_code', 'archived_at']));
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
            $exists = (clone $query)->lockForUpdate()->first();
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
                abort_if($exists->archived_at, 409, 'Restaure o canal antes de editar.');
                $before = $this->hydrate($exists);
                if ($before->stored() !== $channel->stored() || ($before->settings['ref'] ?? null) !== ($channel->settings['ref'] ?? null)) {
                    $values += ['health_result' => null, 'checked_at' => null, 'verified_at' => null, 'last_webhook_at' => null];
                    if (($before->stored()['token'] ?? null) !== ($channel->stored()['token'] ?? null)) {
                        $values['token_expires_at'] = null;
                    }
                }
                $query->update($values);
            } else {
                $this->n->add('channels', $key + $values + ['created_at' => DB::raw('GETUTCDATE()')]);
            }

            return true;
        });
    }

    /** Projection for existing template, marketing and agent APIs. */
    public function lines(): Collection
    {
        $versions = $this->n->table('wa_numeros')->where('provedor', 'meta')->pluck('atualizado_em', 'id');

        return $this->all('whatsapp')->map(fn (Channel $ch) => (object) [
            'id' => $ch->id, 'nome' => $ch->name, 'ativo' => (int) $ch->active(), 'provedor' => 'meta',
            'telefone' => $ch->settings['phone'] ?? null,
            'atualizado_em' => $ch->settings['version'] ?? $versions[$ch->id] ?? $ch->timestamps['updated_at'] ?? null,
            'channel' => $ch,
        ]);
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

    public function audit(Channel $ch, string $actor, string $action): void
    {
        abort_unless($ch->scope === $this->n->unit, 403);
        $this->n->add('channel_audit', ['channel_id' => $ch->id, 'type' => $ch->type, 'actor_id' => $actor, 'action' => $action, 'occurred_at' => DB::raw('GETUTCDATE()')]);
    }

    public function verify(Channel $channel, Request $request): void
    {
        abort_unless($channel->scope === $this->n->unit && $channel->active(), 403);
        try {
            $channel->adapter->verifyWebhook($channel, $request);
            if ($request->isMethod('POST') && $channel->type === 'instagram') {
                abort_unless($request->input('object') === 'instagram' && collect($request->input('entry', []))->contains(fn ($entry) => (string) ($entry['id'] ?? '') === ($channel->settings['ref'] ?? '')), 403);
            }
            $request->attributes->set('verified_channel', $channel);
        } catch (HttpExceptionInterface $e) {
            $this->fault($channel, 'webhook');
            throw $e;
        }
    }

    public function limitVerified(Channel $channel): void
    {
        $cfg = $channel->config();
        $key = 'nexo:verified:'.hash('sha256', json_encode([$channel->scope, $channel->type, $cfg['wabaId'] ?? null, $cfg['phoneNumberId'] ?? $channel->id], JSON_THROW_ON_ERROR));
        if (RateLimiter::hit($key, 60) > max(1, (int) config('nexo.limits.hook_line'))) {
            abort(429, 'Limite de eventos atingido.', ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
        }
    }

    public function fault(Channel $ch, string $code): void
    {
        $this->save($ch, true);
        logger()->warning('nexo.channel.fault', ['channel' => $ch->type, 'code' => $code]);
        $fields = ['last_error_at' => DB::raw('GETUTCDATE()'), 'error_code' => $code];
        if ($code === 'revoked') {
            $fields['health_result'] = $code;
        }
        $this->n->table('channels')->where(['type' => $ch->type, 'id' => $ch->id])->update($fields);
    }

    public function health(Channel $channel): array
    {
        abort_unless($channel->scope === $this->n->unit, 403);
        $this->save($channel, true);
        $result = $channel->adapter->ready($channel) ? 'local' : 'incomplete';
        if ($channel->type !== 'webchat') {
            $cfg = $channel->config();
            $ig = $channel->type === 'instagram';
            $expected = (string) ($ig ? ($channel->settings['ref'] ?? '') : ($cfg['phoneNumberId'] ?? ''));
            if ($channel->expired()) {
                $result = 'expired';
            } elseif (empty($cfg['token']) || ! ctype_digit($expected)) {
                $result = 'incomplete';
            } else {
                $url = $ig ? 'https://graph.instagram.com/v25.0/me' : 'https://graph.facebook.com/v25.0/'.$expected;
                try {
                    $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)->withToken($cfg['token'])->get($url, ['fields' => $ig ? 'user_id' : 'id']);
                    $result = match (true) {
                        $response->status() === 401 || in_array((int) $response->json('error.code'), [190, 102], true) => 'revoked',
                        $response->status() === 403 => 'denied',
                        $response->status() === 429 => 'rate_limit',
                        ! $response->successful() || $response->json('error') !== null => 'provider',
                        (string) $response->json($ig ? 'user_id' : 'id') !== $expected => 'mismatch',
                        default => 'valid'
                    };
                } catch (ConnectionException) {
                    $result = 'connection';
                }
            }
        }
        if (! $channel->usable() && ! $channel->expired() && ! in_array($result, ['valid', 'revoked', 'mismatch'], true)) {
            $result = $channel->timestamps['health_result'];
        }
        $ok = in_array($result, ['local', 'valid'], true);
        $now = DB::raw('GETUTCDATE()');
        $fields = ['checked_at' => $now, 'health_result' => $result];
        if (! $ok) {
            $fields += ['last_error_at' => $now, 'error_code' => $result];
        }
        if ($result === 'valid') {
            $fields['verified_at'] = $now;
        }
        $this->n->table('channels')->where(['type' => $channel->type, 'id' => $channel->id])->update($fields);

        return ['ok' => $ok, 'result' => $result, 'message' => match ($result) {
            'valid' => 'Identidade da conta confirmada.',
            'local' => 'Origem HTTPS configurada. Confirme no site publicado.',
            'revoked','expired' => 'Atualize o token e teste novamente.',
            'connection' => 'Tempo esgotado ou conexão indisponível.',
            default => 'Verificação falhou. Consulte o diagnóstico do canal.'
        }];
    }

    public function record(Channel $channel, string $field): void
    {
        abort_unless($channel->scope === $this->n->unit && in_array($field, ['verified_at', 'last_webhook_at', 'last_error_at'], true), 403);
        $q = $this->n->table('channels')->where(['type' => $channel->type, 'id' => $channel->id]);
        if (! $q->update([$field => DB::raw('GETUTCDATE()')]) && $this->save($channel, true)) {
            $q->update([$field => DB::raw('GETUTCDATE()')]);
        }
    }
}
