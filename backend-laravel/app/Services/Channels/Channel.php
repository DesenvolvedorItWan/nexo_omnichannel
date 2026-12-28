<?php

namespace App\Services\Channels;

use Illuminate\Support\Arr;

final readonly class Channel implements \JsonSerializable
{
    public ChannelAdapter $adapter;

    public function __construct(
        public string $scope, public string $id, public string $type, public string $name,
        public string $status, public ?string $service, public array $settings,
        private array $config, public array $timestamps = []
    ) {
        $this->adapter = match ($type) {
            'whatsapp' => new WhatsAppAdapter,
            'instagram' => new InstagramAdapter,
            'webchat' => app(WebchatAdapter::class),
        };
    }

    public function label(): string
    {
        return match ($this->type) {
            'whatsapp' => 'WhatsApp','instagram' => 'Instagram','webchat' => 'Webchat'
        };
    }

    public function provider(): string
    {
        return match ($this->type) {
            'whatsapp' => 'meta_cloud', 'instagram' => 'meta_instagram', 'webchat' => 'nexo',
        };
    }

    public function expired(): bool
    {
        $time = $this->timestamps['token_expires_at'] ?? null;

        return $time && strtotime($time.' UTC') <= now()->timestamp;
    }

    public function usable(): bool
    {
        return ! $this->expired() && ! in_array($this->timestamps['health_result'] ?? null, ['revoked', 'mismatch', 'expired'], true);
    }

    public function active(): bool
    {
        return $this->status === 'active' && empty($this->timestamps['archived_at']);
    }

    public function stored(): array
    {
        return $this->config;
    }

    public function keys(): array
    {
        if ($this->type !== 'instagram') {
            return [];
        }
        $prefix = 'NEXO_IG_'.strtoupper($this->id).'_';

        return ['token' => $prefix.'TOKEN', 'appSecret' => $prefix.'SECRET', 'verifyToken' => $prefix.'VERIFY'];
    }

    public function config(): array
    {
        $cfg = $this->config;
        foreach ($this->keys() as $field => $key) {
            $cfg[$field] ??= config('nexo.credentials')[$key] ?? null;
        }

        return $cfg;
    }

    public function jsonSerialize(): array
    {
        $cfg = $this->config();
        $ready = $this->adapter->ready($this);
        $missing = [];
        if ($this->type === 'webchat') {
            if (! $ready) {
                $missing[] = 'Origem HTTPS';
            }
        } else {
            foreach (['token' => 'Token', 'appSecret' => 'Segredo do aplicativo', 'verifyToken' => 'Token de verificação'] as $field => $label) {
                if (empty($cfg[$field])) {
                    $missing[] = $label;
                }
            }
            if ($this->type === 'whatsapp') {
                foreach (['wabaId' => 'ID da WABA', 'phoneNumberId' => 'ID da linha'] as $field => $label) {
                    if (! ctype_digit((string) ($cfg[$field] ?? ''))) {
                        $missing[] = $label;
                    }
                }
            } elseif (! ctype_digit((string) ($this->settings['ref'] ?? ''))) {
                $missing[] = 'ID do Instagram';
            }
        }
        $result = $this->timestamps['health_result'] ?? null;
        $connected = $this->active() && $ready && $this->usable() && ($this->type === 'webchat' ? ! empty($this->timestamps['last_webhook_at']) : $result === 'valid');
        $lastOk = max($this->timestamps['checked_at'] ?? '', $this->timestamps['last_webhook_at'] ?? '');
        $healthy = $connected && in_array($result, ['valid', 'local'], true) && (empty($this->timestamps['last_error_at']) || $lastOk >= $this->timestamps['last_error_at']);
        $out = [
            'enabled' => $this->active(), 'configured' => $ready, 'connected' => $connected, 'healthy' => $healthy, 'missing' => $missing,
            'id' => $this->id, 'type' => $this->type, 'name' => $this->name, 'status' => $this->status,
            'provider' => $this->provider(), 'active' => $this->active(), 'service' => $this->service ?? '',
            'timestamps' => Arr::except($this->timestamps, ['health_result', 'error_code']),
            'health' => $this->expired() ? 'expired' : ($this->timestamps['health_result'] ?? 'unknown'),
            'lastError' => $this->timestamps['error_code'] ?? null,
            'archived' => ! empty($this->timestamps['archived_at']),
            'inbound' => match ($this->type) {
                'webchat','whatsapp','instagram' => ['text', 'image', 'audio', 'video', 'document']
            },
            'capabilities' => $this->adapter->capabilities(), 'ready' => $ready,
            'api' => ['ready' => $ready, 'keys' => array_values($this->keys()), 'label' => $ready ? 'Configurado' : 'Configuração incompleta'],
        ] + Arr::only($this->settings, ['flow_id', 'ref', 'auto', 'sign', 'survey', 'phone', 'widget']);
        if ($this->type === 'whatsapp') {
            $out['wa'] = $cfg['wabaId'] ?? '';
            $out['idPhone'] = $cfg['phoneNumberId'] ?? '';
        }
        if ($this->type !== 'webchat') {
            foreach (['token' => 'token', 'secret' => 'appSecret', 'verify' => 'verifyToken'] as $key => $field) {
                $out['masked'][$key] = filled($cfg[$field] ?? null) ? '••••••••' : null;
            }
        }

        return $out;
    }
}
