<?php

namespace App\Services\Channels;

use App\Services\Nexo;

final class ChannelOrigin
{
    public static function fields(Channel $channel, string $remote): array
    {
        $source = $channel->type === 'whatsapp' ? [$channel->config()['wabaId'] ?? null, $channel->config()['phoneNumberId'] ?? null] : $channel->settings['ref'];

        return ['channel_id' => $channel->id, 'channel_type' => $channel->type, 'channel_binding' => hash('sha256', json_encode([$channel->scope, $channel->type, $channel->id, $source, $remote], JSON_THROW_ON_ERROR))];
    }

    public static function resolve(Nexo $n, object $protocol): array
    {
        if (! $protocol->channel_id || ! $protocol->channel_type || ! $protocol->channel_binding) {
            throw new DispatchBlocked('Aguarde uma nova mensagem para confirmar o canal de origem.');
        }
        $channel = (new ChannelCatalog($n))->find($protocol->channel_type ?? '', $protocol->channel_id ?? '');
        if (! $channel || ! $channel->active()) {
            throw new DispatchBlocked('Canal ausente ou desativado.');
        }
        $c = $n->table('contacts')->where('id', $protocol->contact_id)->first();
        $social = $n->table('nx_social')->where('contact', $protocol->contact_id)->first();
        if ($channel->type === 'whatsapp') {
            $remote = (! $social && $c?->wa_numero_id === $channel->id) ? $c->phone : null;
        } else {
            $remote = ($c && ! $c->wa_numero_id && $social?->connector === $channel->id && $social->source === $channel->settings['ref']) ? $social->remote : null;
        }
        if (! $remote || self::fields($channel, $remote)['channel_binding'] !== $protocol->channel_binding) {
            throw new DispatchBlocked('Canal ou destinatário divergente do atendimento.');
        }

        return [$channel, $remote];
    }
}
