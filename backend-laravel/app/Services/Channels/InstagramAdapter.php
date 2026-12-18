<?php

namespace App\Services\Channels;

use App\Services\Media;
use App\Services\Nexo;
use Illuminate\Support\Facades\Http;

final class InstagramAdapter extends MetaAdapter
{
    public function capabilities(): array
    {
        return ['text', 'image', 'audio', 'video'];
    }

    public function ready(Channel $channel): bool
    {
        return parent::ready($channel) && ctype_digit((string) ($channel->settings['ref'] ?? ''));
    }

    public function normalize(Channel $channel, array $payload): iterable
    {
        $ref = $channel->settings['ref'];
        foreach ($payload['entry'] ?? [] as $entry) {
            if ((string) ($entry['id'] ?? '') !== $ref) {
                continue;
            }
            foreach ($entry['messaging'] ?? [] as $e) {
                $m = $e['message'] ?? null;
                $remote = (string) ($e['sender']['id'] ?? '');
                if (($e['recipient']['id'] ?? null) !== $ref || ! ctype_digit($remote) || empty($m['mid'])
                    || ! empty($m['is_echo']) || $remote === $ref) {
                    continue;
                }
                yield [$remote, $m['mid'], $m['text'] ?? '[Anexo]'];
            }
        }
    }

    public function send(Nexo $n, Channel $channel, object $contact, object $message, array $meta): string
    {
        $token = $channel->config()['token'] ?? null;
        $source = $channel->settings['ref'];
        abort_unless($n->unit === $channel->scope && $channel->active() && config('nexo.dispatch') && $token && ctype_digit($source), 409);
        $remote = $n->table('nx_social')->where(['contact' => $contact->id, 'connector' => $channel->id, 'source' => $source])->value('remote');
        abort_unless($remote, 409);
        $body = isset($meta['media']) ? ['attachment' => ['type' => $meta['kind'], 'payload' => ['url' => config('nexo.origin').Media::link($n, $meta['media'])]]] : ['text' => $message->body];
        $res = Http::withToken($token)->withoutRedirecting()->timeout(12)->post('https://graph.instagram.com/v25.0/'.$source.'/messages',
            ['recipient' => ['id' => $remote], 'message' => $body]);

        return $res->successful() ? ($res->json('message_id') ?? '') : '';
    }
}
