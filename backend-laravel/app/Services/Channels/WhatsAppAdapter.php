<?php

namespace App\Services\Channels;

use App\Services\Media;
use App\Services\MetaGraph;
use App\Services\Nexo;

final class WhatsAppAdapter extends MetaAdapter
{
    public function capabilities(): array
    {
        return ['text', 'media', 'buttons', 'lists', 'templates', 'delivery_receipts', 'read_receipts'];
    }

    public function ready(Channel $channel): bool
    {
        $cfg = $channel->config();

        return parent::ready($channel) && ctype_digit((string) ($cfg['phoneNumberId'] ?? '')) && ctype_digit((string) ($cfg['wabaId'] ?? ''));
    }

    public function normalize(Channel $channel, array $payload): iterable
    {
        foreach ($payload['messages'] ?? [] as $msg) {
            if (empty($msg['id']) || ! ctype_digit($msg['from'] ?? '')) {
                continue;
            }
            $name = collect($payload['contacts'] ?? [])->firstWhere('wa_id', $msg['from'])['profile']['name'] ?? '';
            $content = $msg[$msg['type'] ?? ''] ?? [];
            $text = $msg['text']['body'] ?? $msg['button']['text'] ?? $msg['interactive']['button_reply']['title']
                ?? $msg['interactive']['list_reply']['title'] ?? $content['caption'] ?? '[Anexo]';
            yield [$msg['from'], $msg['id'], $text, $name, ['replyTo' => $msg['context']['id'] ?? null,
                'ad' => $msg['referral'] ?? null, 'mediaId' => $content['id'] ?? null]];
        }
    }

    public function send(Nexo $n, Channel $channel, object $contact, object $message, array $meta): string
    {
        abort_unless($channel->scope === $n->unit && $channel->active() && $contact->wa_numero_id === $channel->id
            && config('nexo.dispatch') && ctype_digit($contact->phone), 409);
        $cfg = $channel->config();
        $text = ($channel->settings['sign'] && $message->agent_name ? "*{$message->agent_name}:*\n" : '').$message->body;
        $content = isset($meta['media']) ? Media::whatsapp($n, $cfg, $meta) : ['type' => 'text', 'text' => ['body' => $text]];
        $res = (new MetaGraph($cfg['token']))->call($cfg['phoneNumberId'].'/messages',
            ['messaging_product' => 'whatsapp', 'to' => $contact->phone] + $content);

        return $res['messages'][0]['id'] ?? '';
    }
}
