<?php

namespace App\Services\Channels;

use Illuminate\Support\Arr;

final readonly class Channel implements \JsonSerializable
{
    public ChannelAdapter $adapter;

    public function __construct(
        public string $scope, public string $id, public string $type, public string $name,
        public string $status, public ?string $service, public array $settings,
        private array $config
    ) {
        $this->adapter = match ($type) {
            'whatsapp' => new WhatsAppAdapter,
            'instagram' => new InstagramAdapter,
            'webchat' => new WebchatAdapter,
        };
    }

    public function provider(): string
    {
        return match ($this->type) {
            'whatsapp' => 'meta_cloud', 'instagram' => 'meta_instagram', 'webchat' => 'nexo',
        };
    }

    public function active(): bool
    {
        return $this->status === 'active';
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
        $out = [
            'id' => $this->id, 'type' => $this->type, 'name' => $this->name, 'status' => $this->status,
            'provider' => $this->provider(), 'active' => $this->active(), 'service' => $this->service ?? '',
            'capabilities' => $this->adapter->capabilities(), 'ready' => $ready,
            'api' => ['ready' => $ready, 'keys' => array_values($this->keys()), 'label' => $ready ? 'Configurado' : 'Configuração incompleta'],
        ] + Arr::only($this->settings, ['ref', 'auto', 'sign', 'survey', 'phone']);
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
