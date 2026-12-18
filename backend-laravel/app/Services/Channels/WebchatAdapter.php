<?php

namespace App\Services\Channels;

use App\Services\Nexo;
use Illuminate\Http\Request;

final class WebchatAdapter implements ChannelAdapter
{
    public function capabilities(): array
    {
        return ['text', 'image', 'attachments', 'polling'];
    }

    public function ready(Channel $channel): bool
    {
        return str_starts_with($channel->settings['ref'] ?? '', 'https://');
    }

    public function verifyWebhook(Channel $channel, Request $request): void
    {
        abort_unless($channel->active() && $this->ready($channel)
            && rtrim($channel->settings['ref'], '/') === $request->header('Origin'), 403);
    }

    public function normalize(Channel $channel, array $payload): iterable
    {
        if (empty($payload['text']) && empty($payload['file'])) {
            return;
        }
        abort_unless(isset($payload['event']), 422);
        $meta = [];
        if (! empty($payload['file'])) {
            abort_unless(preg_match('/^data:image\/(png|jpeg|webp);base64,/', $payload['file'], $match), 422);
            $bytes = base64_decode(substr($payload['file'], strlen($match[0])), true);
            abort_unless($bytes && strlen($bytes) <= 3145728 && (@getimagesizefromstring($bytes)['mime'] ?? null) === 'image/'.$match[1], 422);
            $meta['imageUrl'] = $payload['file'];
        }
        yield [hash('sha256', $payload['session']), $payload['event'], $payload['text'] ?? 'Imagem', $payload['name'] ?? '', $meta];
    }

    public function send(Nexo $n, Channel $channel, object $contact, object $message, array $meta): string
    {
        abort_unless($n->unit === $channel->scope && $channel->active() && $n->table('nx_social')
            ->where(['contact' => $contact->id, 'connector' => $channel->id, 'source' => $channel->settings['ref']])->exists(), 409);
        $n->add('messages', ['id' => $message->id, 'protocolo_id' => $message->protocolo_id, 'contact_id' => $contact->id,
            'sender' => $message->sender, 'body' => $message->body, 'agent_name' => $message->agent_name,
            'meta_json' => json_encode($meta, JSON_THROW_ON_ERROR), 'created_at' => $message->created_at]);

        return $message->id;
    }
}
