<?php

namespace App\Services\Channels;

use App\Services\CampaignDispatch;
use App\Services\Nexo;
use App\Services\Realtime;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class Delivery
{
    public function __construct(private Nexo $n, private string $kind, private string $id, private ?string $type, private ?string $line) {}

    private function key(): array
    {
        return ['kind' => $this->kind, 'local_id' => $this->id];
    }

    public static function interrupted(Nexo $n, string $kind, string $id, Throwable $error, ?string $token = null): void
    {
        if ($kind === 'template' && str_starts_with($id, 'hsm_')) {
            CampaignDispatch::repair($n, $id, true, $token);

            return;
        }
        DB::transaction(function () use ($n, $kind, $id, $error) {
            $row = $n->table('send_attempts')->where(['kind' => $kind, 'local_id' => $id, 'status' => 'queued'])->lockForUpdate()->first();
            if (! $row) {
                return;
            }
            (new self($n, $kind, $id, $row->channel_type, $row->channel_id))->failure($error);
            if ($kind === 'template') {
                $n->table('painel_envios')->where(['id' => $id, 'status' => 'processando'])->update(['status' => 'revisar']);
            }
        });
    }

    public static function receiptKey(Nexo $n, string $line, string $external): string
    {
        return hash('sha256', json_encode([$n->unit, $line, $external], JSON_THROW_ON_ERROR));
    }

    // Claim before any provider call. Never retry an ambiguous transmission.
    public function claim(): ClaimResult
    {
        return DB::transaction(function () {
            $query = $this->n->table('send_attempts')->where($this->key());
            // Serialize on the existing recipient instead of a range of missing attempts.
            if ($this->kind === 'template') {
                $this->n->table('painel_envios')->where('id', $this->id)->lockForUpdate()->firstOrFail();
            }
            $existing = ($this->kind === 'template' ? $query : $query->lockForUpdate())->first();
            if ($existing) {
                return match ($existing->status) {
                    'queued' => ClaimResult::InFlight,
                    'blocked' => ClaimResult::Blocked,
                    'sent','delivered','read' => $existing->external_message_id ? ClaimResult::Confirmed : ClaimResult::Review,
                    default => ClaimResult::Review,
                };
            }
            $this->n->add('send_attempts', $this->key() + ['channel_id' => $this->line, 'channel_type' => $this->type, 'status' => 'queued', 'created_at' => DB::raw('GETUTCDATE()'), 'updated_at' => DB::raw('GETUTCDATE()')]);

            return ClaimResult::Acquired;
        });
    }

    public static function scheduled(Nexo $n, object $item, ?object $line, bool $valid): ?array
    {
        return DB::transaction(function () use ($n, $item, $line, $valid) {
            $locked = $n->table('painel_envios')->where('id', $item->id)->lockForUpdate()->first();
            if (! $locked || ! in_array($locked->status, ['agendado', 'enfileirado'], true) || $locked->queue_token !== $item->queue_token) {
                return null;
            }
            $campaign = str_starts_with($item->id, 'hsm_');
            $existing = fn () => $n->table('send_attempts')->where(['kind' => 'template', 'local_id' => $item->id])->first();
            if ($campaign && ($n->table('meta_tentativa')->where('envio', $item->id)->exists() || $n->table('campaign_sends')->where('send_id', $item->id)->exists())) {
                CampaignDispatch::settle($n, $locked, $existing());

                return null;
            }
            $channel = (new ChannelCatalog($n))->find('whatsapp', (string) $item->numero);
            $attempt = new self($n, 'template', $item->id, 'whatsapp', $item->numero);
            if ($attempt->claim() !== ClaimResult::Acquired) {
                if ($campaign) {
                    CampaignDispatch::settle($n, $locked, $existing());
                }

                return null;
            }
            $allowed = $valid && $line && $channel && $channel->active() && config('nexo.dispatch')
                && ! empty($channel->config()['phoneNumberId']) && $channel->config()['phoneNumberId'] === ($n->config($line)['phoneNumberId'] ?? null);
            $n->table('painel_envios')->where('id', $item->id)->update(['status' => $allowed ? 'processando' : 'bloqueado', 'lease_until' => $campaign && $allowed ? now()->timestamp + CampaignDispatch::PROCESS : null]);
            if (! $allowed) {
                $attempt->failure(new DispatchBlocked('Canal, autorização ou destinatário do modelo inválido.'));

                return null;
            }
            $n->add('meta_tentativa', ['envio' => $item->id, 'inicio' => now()->getTimestampMs(), 'despachado' => 1]);

            return [$attempt, $channel];
        });
    }

    public function transmit(OutboundMessage $outbound): ?string
    {
        $channel = $outbound->channel;
        try {
            if ($channel->scope !== $this->n->unit || $channel->type !== $this->type || $channel->id !== $this->line || ! $channel->active()) {
                throw new DispatchBlocked('Canal incompatível ou desativado.');
            }
            if ($channel->type !== 'webchat' && ! config('nexo.dispatch')) {
                throw new DispatchBlocked('Envio externo desabilitado.');
            }
            $live = (new ChannelCatalog($this->n))->find($channel->type, $channel->id);
            if (! $live || ! $live->active() || ! $live->usable() || $live->config() !== $channel->config() || ($live->settings['ref'] ?? null) !== ($channel->settings['ref'] ?? null)) {
                throw new DispatchBlocked('Canal inativo, alterado ou com credencial inválida.');
            }
            $external = $channel->adapter->send($this->n, $outbound);
            if ($external === '' || mb_strlen($external) > 320) {
                throw new \UnexpectedValueException('Invalid provider ID');
            }
        } catch (Throwable $e) {
            if (! $e instanceof DispatchBlocked && $channel->scope === $this->n->unit) {
                (new ChannelCatalog($this->n))->fault($channel, str_contains($e->getMessage(), 'Código 190') ? 'revoked' : 'send');
            }
            $this->failure($e);
            if ($channel->type === 'webchat' || $e instanceof \Error || $e instanceof QueryException) {
                throw $e;
            }

            return null;
        }
        if ($this->kind === 'template' && str_starts_with($this->id, 'hsm_') && $this->type === 'whatsapp') {
            // Durable evidence before ancillary receipt work. Never retry the provider call.
            try {
                $this->n->table('send_attempts')->where($this->key())->whereNull('external_message_id')
                    ->update(['external_message_id' => $external, 'status' => 'sent', 'reason' => null, 'updated_at' => DB::raw('GETUTCDATE()')]);
                CampaignDispatch::repair($this->n, $this->id);
            } catch (Throwable $e) {
                Log::error('nexo.campaign.acceptance_uncertain', ['exception' => $e::class, 'trace' => hash('sha256', $this->n->unit.':'.$this->id)]);
                throw new \RuntimeException('Confirmar aceite da campanha na reconciliação.');
            }

            return $external;
        }
        if ($this->kind === 'reply' && $this->type !== 'webchat') {
            // Persist acceptance before any receipt lock. Only local state can be retried.
            $this->finish(MessageStatus::Sent, $external);
            try {
                $this->syncReply($external);
            } catch (Throwable $e) {
                Log::warning('nexo.reply.receipt_pending', ['type' => $e::class, 'trace' => hash('sha256', $this->n->unit.':'.$this->id)]);
            }

            return $external;
        }
        if ($this->type === 'whatsapp') {
            Cache::lock('meta:receipt:'.self::receiptKey($this->n, $this->line, $external), 15)->block(4, function () use ($external) {
                $level = $this->n->table('meta_entrega')->where(['linha' => $this->line, 'mensagem' => $external])->value('nivel');
                $status = $level === null && $external !== '' ? MessageStatus::Sent : MessageStatus::receipt((int) $level);
                $this->finish($status, $external, $status === MessageStatus::Failed ? 'Falha de entrega informada pela Meta.' : null);
            });
        } elseif ($this->type === 'instagram') {
            InstagramAdapter::withReadLock($this->n, ChannelOrigin::fields($channel, $outbound->recipient), $external, function ($fingerprint, $seen) use ($external) {
                $this->finish($seen ? MessageStatus::Read : MessageStatus::Sent, $external);
            });
        } else {
            $this->finish(MessageStatus::Sent, $external);
        }

        return $external;
    }

    public function syncReply(string $external): void
    {
        $n = $this->n;
        if ($this->type === 'whatsapp') {
            $lock = Cache::lock('meta:receipt:'.self::receiptKey($n, $this->line, $external), 15);
            if (! $lock->get()) {
                throw new \RuntimeException('Recibo ocupado.');
            }
            try {
                $level = $n->table('meta_entrega')->where(['linha' => $this->line, 'mensagem' => $external])->value('nivel');
                if ($level > 1) {
                    $status = MessageStatus::receipt((int) $level);
                    $this->finish($status, $external, $status === MessageStatus::Failed ? 'Falha de entrega informada pela Meta.' : null);
                }
            } finally {
                $lock->release();
            }
        } elseif ($this->type === 'instagram') {
            $origin = (array) $n->table('messages')->where('id', $this->id)->firstOrFail(['channel_binding']);
            InstagramAdapter::withReadLock($n, $origin, $external, function ($fingerprint, $seen) use ($external) {
                if ($seen) {
                    $this->finish(MessageStatus::Read, $external);
                }
            });
        }
        ReplyOutbox::complete($n, $this->id);
    }

    public function failure(Throwable $e): void
    {
        $blocked = $e instanceof DispatchBlocked;
        $status = $blocked ? MessageStatus::Blocked : MessageStatus::Failed;
        $reason = $blocked ? $e->getMessage() : 'Entrega não confirmada. Confira o canal antes de reenviar.';
        if ($e instanceof HttpExceptionInterface) {
            $reason .= ' HTTP '.$e->getStatusCode().'.';
            if (preg_match('/Código ([0-9]+)/u', $e->getMessage(), $match)) {
                $reason .= ' Meta '.$match[1].'.';
            }
        }
        $this->finish($status, null, $reason, $e::class);
    }

    private function finish(MessageStatus $status, ?string $external, ?string $reason = null, ?string $exception = null): void
    {
        $n = $this->n;
        DB::transaction(function () use ($n, $status, $external, $reason) {
            $campaign = $this->kind === 'template' && str_starts_with($this->id, 'hsm_');
            $item = $campaign ? $n->table('painel_envios')->where('id', $this->id)->lockForUpdate()->first() : null;
            if ($campaign && $external === null && $n->table('send_attempts')->where($this->key())->whereNotNull('external_message_id')->exists()) {
                return;
            }
            $n->table('send_attempts')->where($this->key())->update(['external_message_id' => $external, 'status' => $status->value, 'reason' => $reason, 'updated_at' => DB::raw('GETUTCDATE()')]);
            if ($item && ! in_array($item->status, ['cancelado', 'bloqueado'], true)) {
                CampaignDispatch::settle($n, $item, $n->table('send_attempts')->where($this->key())->firstOrFail());
            }
            if ($this->kind === 'reply') {
                if ($external === null) {
                    ReplyOutbox::complete($n, $this->id);
                }
                $query = $n->table('messages')->where('id', $this->id);
                $meta = json_decode((clone $query)->value('meta_json') ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $meta['state'] = $status->value;
                $meta['sent'] = in_array($status, [MessageStatus::Sent, MessageStatus::Delivered, MessageStatus::Read], true);
                if ($external) {
                    $meta['waId'] = $external;
                }
                if ($reason) {
                    $meta['reason'] = $reason;
                } else {
                    unset($meta['reason']);
                }
                $query->update(['external_message_id' => $external, 'delivery_status' => $status->value, 'meta_json' => json_encode($meta, JSON_THROW_ON_ERROR)]);
            }
            if ($status === MessageStatus::Failed) {
                $n->table('channels')->where(['id' => $this->line, 'type' => $this->type])->update(['last_error_at' => DB::raw('GETUTCDATE()')]);
            }
        });
        if ($reason) {
            Log::warning('nexo.message.delivery', ['kind' => $this->kind, 'type' => $this->type, 'status' => $status->value, 'exception' => $exception, 'trace' => hash('sha256', $n->unit.':'.$this->id)]);
        }
        Realtime::changed($n->unit);
    }

    public static function receipt(Nexo $n, string $line, string $external, MessageStatus $status, array $event): void
    {
        $reason = $status === MessageStatus::Failed ? 'Falha de entrega na Meta. Código '.(int) ($event['errors'][0]['code'] ?? 0) : null;
        $attempts = $n->table('send_attempts')->where(['channel_type' => 'whatsapp', 'channel_id' => $line, 'external_message_id' => $external])->get();
        foreach ($attempts as $row) {
            (new self($n, $row->kind, $row->local_id, 'whatsapp', $line))->finish($status, $external, $reason);
        }
    }
}
