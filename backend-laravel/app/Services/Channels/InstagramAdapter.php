<?php

namespace App\Services\Channels;

use App\Services\Inbox;
use App\Services\Media;
use App\Services\Nexo;
use App\Services\Realtime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
                $attachments = $downloads = [];
                foreach (array_slice($m['attachments'] ?? [], 0, 10) as $a) {
                    $kind = $a['type'] ?? 'unknown';
                    $downloads[] = ['kind' => $kind === 'file' ? 'document' : $kind, 'url' => $a['payload']['url'] ?? ''];
                    $attachments[] = ['type' => in_array($kind, ['image', 'audio', 'video', 'file', 'share', 'story_mention'], true) ? $kind : 'unknown'];
                }
                yield new InboundMessage($channel, $remote, $m['mid'], $m['text'] ?? '[Anexo]', '', ['attachments' => $attachments], $downloads);
            }
        }
    }

    public function send(Nexo $n, OutboundMessage $message): string
    {
        $channel = $message->channel;
        $meta = $message->meta;
        $token = $channel->config()['token'] ?? null;
        $source = $channel->settings['ref'];
        abort_unless($n->unit === $channel->scope && $channel->active() && config('nexo.dispatch') && $token && ctype_digit($source), 409);
        $remote = $message->recipient;
        abort_unless($channel->type === 'instagram' && ctype_digit($remote) && ! $message->template, 409);
        $body = isset($meta['media']) ? ['attachment' => ['type' => $meta['kind'], 'payload' => ['url' => config('nexo.origin').Media::link($n, $meta['media'])]]] : ['text' => $message->body];
        $res = SafePost::run(fn ($stats) => Http::withToken($token)->withOptions(['on_stats' => $stats])->withoutRedirecting()->timeout(12)->post('https://graph.instagram.com/v25.0/'.$source.'/messages',
            ['recipient' => ['id' => $remote], 'message' => $body]));
        if ($res->status() === 401 || in_array((int) $res->json('error.code'), [190, 102], true)) {
            abort(502, 'Meta. Código 190');
        }

        abort_unless($res->successful(), 502, 'Instagram HTTP '.$res->status());

        return $res->json('message_id') ?? '';
    }

    // A read notification may arrive before the outbound HTTP response.
    public static function withReadLock(Nexo $n, array $origin, string $mid, callable $work): void
    {
        $fingerprint = hash('sha256', json_encode(['ig-read', $n->unit, $origin['channel_binding'], $mid], JSON_THROW_ON_ERROR));
        DB::transaction(function () use ($fingerprint, $n, $work) {
            DB::statement("DECLARE @result int;
                EXEC @result = sys.sp_getapplock @Resource = ?, @LockMode = 'Exclusive', @LockOwner = 'Transaction', @LockTimeout = 4000;
                IF @result < 0 THROW 51001, 'Receipt lock unavailable', 1;", ['nexo:ig:'.$fingerprint]);
            $work($fingerprint, DB::table('nexo_incoming')->where(['scope_id' => $n->unit, 'fingerprint' => $fingerprint])->exists());
        });
    }

    private function seen(Nexo $n, Channel $channel, array $payload): void
    {
        $ref = $channel->settings['ref'];
        foreach ($payload['entry'] ?? [] as $entry) {
            if ((string) ($entry['id'] ?? '') !== $ref) {
                continue;
            }
            $events = $entry['messaging'] ?? [];
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? null) === 'messaging_seen') {
                    $events[] = $change['value'] ?? [];
                }
            }
            foreach ($events as $event) {
                $mid = $event['read']['mid'] ?? null;
                $remote = (string) ($event['sender']['id'] ?? '');
                if (! is_string($mid) || $mid === '' || ! ctype_digit($remote) || ($event['recipient']['id'] ?? null) !== $ref) {
                    continue;
                }
                $origin = ChannelOrigin::fields($channel, $remote);
                self::withReadLock($n, $origin, $mid, function ($fingerprint, $seen) use ($n, $origin, $mid) {
                    if ($seen) {
                        return;
                    }
                    DB::table('nexo_incoming')->insert(['scope_id' => $n->unit, 'fingerprint' => $fingerprint, 'received_at' => now()->format('Ymd H:i:s')]);
                    $msg = $n->table('messages')->where($origin)->where('external_message_id', $mid)->whereIn('delivery_status', ['sent', 'delivered'])->whereIn('sender', ['human', 'ai', 'bot'])->lockForUpdate()->first();
                    if (! $msg) {
                        return;
                    }
                    $meta = json_decode($msg->meta_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    $meta['state'] = 'read';
                    $n->table('messages')->where($origin)->where('id', $msg->id)->update(['delivery_status' => 'read', 'meta_json' => json_encode($meta, JSON_THROW_ON_ERROR)]);
                    $n->table('send_attempts')->where(['kind' => 'reply', 'local_id' => $msg->id, 'external_message_id' => $mid, 'channel_type' => 'instagram', 'channel_id' => $origin['channel_id']])->update(['status' => 'read', 'updated_at' => DB::raw('GETUTCDATE()')]);
                    Realtime::changed($n->unit);
                });
            }
        }
    }

    public function receive(Nexo $n, Request $r, ?string $connector = null)
    {
        $catalog = new ChannelCatalog($n);
        $channel = $catalog->find('instagram', $connector);
        abort_unless($channel && $channel->active(), 404);
        $catalog->verify($channel, $r);
        if ($r->isMethod('GET')) {
            $catalog->record($channel, 'verified_at');

            return response((string) $r->query('hub_challenge'))->header('Content-Type', 'text/plain');
        }
        $catalog->limitVerified($channel);
        $this->seen($n, $channel, $r->all());
        foreach ($channel->adapter->normalize($channel, $r->all()) as $incoming) {
            (new Inbox($n))->accept($incoming);
        }
        $catalog->record($channel, 'last_webhook_at');

        return ['ok' => true];
    }
}
