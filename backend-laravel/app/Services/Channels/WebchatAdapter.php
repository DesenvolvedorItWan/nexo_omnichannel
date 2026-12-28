<?php

namespace App\Services\Channels;

use App\Services\Inbox;
use App\Services\Media;
use App\Services\Nexo;
use App\Services\Realtime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class WebchatAdapter implements ChannelAdapter
{
    public function capabilities(): array
    {
        return ['text', 'image', 'attachments', 'realtime', 'polling'];
    }

    public function ready(Channel $channel): bool
    {
        return str_starts_with($channel->settings['ref'] ?? '', 'https://');
    }

    public function cors(Channel $channel, Request $request): array
    {
        if (! $channel->active() || ! $this->ready($channel) || ! in_array($request->header('Origin'), [rtrim($channel->settings['ref'], '/'), ...($channel->settings['widget']['origins'] ?? [])], true)) {
            return [];
        }

        return ['Access-Control-Allow-Origin' => $request->header('Origin'), 'Access-Control-Allow-Headers' => 'Content-Type', 'Access-Control-Allow-Methods' => 'POST, OPTIONS', 'Vary' => 'Origin', 'Cache-Control' => 'no-store'];
    }

    public function verifyWebhook(Channel $channel, Request $request): void
    {
        $headers = $this->cors($channel, $request);
        $request->attributes->set('webchat_cors', $headers);
        abort_unless($headers, 403);
    }

    public function normalize(Channel $channel, array $payload): iterable
    {
        if (($payload['text'] ?? '') === '' && empty($payload['file'])) {
            return;
        }
        abort_unless(isset($payload['event']), 422);
        $meta = isset($payload['context']) ? ['visitorEncrypted' => $payload['context']] : [];
        if (! empty($payload['file'])) {
            abort_unless(strlen($payload['file']) <= 4194400 && preg_match('~^data:[^,]{1,90};base64,~', $payload['file'], $prefix) && strlen(substr($payload['file'], strlen($prefix[0]))) <= 4194304, 422);
            $meta['imageUrl'] = $payload['file'];
            $meta['uploadName'] = $payload['filename'] ?? 'webchat';
        }
        yield new InboundMessage($channel, hash('sha256', $payload['session']), $payload['event'], ($payload['text'] ?? '') ?: '[Anexo]', $payload['name'] ?? '', $meta);
    }

    public function send(Nexo $n, OutboundMessage $message): string
    {
        $channel = $message->channel;
        $row = $message->row;
        abort_unless($row && $channel->type === 'webchat' && $n->unit === $channel->scope && $channel->active() &&
            $n->table('nx_social')->where(['contact' => $row->contact_id, 'connector' => $channel->id, 'remote' => $message->recipient, 'source' => $channel->settings['ref']])->exists(), 409);
        abort_unless(($row->channel_binding ?? null) === ChannelOrigin::fields($channel, $message->recipient)['channel_binding'], 409);
        $n->add('messages', (array) $row);
        Realtime::visitorChanged($row->channel_binding);

        return $row->id;
    }

    public function receive(Nexo $n, Request $r, ?string $connector = null)
    {
        $catalog = new ChannelCatalog($n);
        $channel = $catalog->find('webchat', $connector);
        abort_unless($channel, 403);
        $catalog->verify($channel, $r);
        $headers = $r->attributes->get('webchat_cors');
        if ($r->isMethod('OPTIONS')) {
            return response('', 204, $headers);
        }
        if ($r->boolean('widget')) {
            return response()->json(['config' => WebchatSettings::published($n, $channel)], 200, $headers);
        }
        $v = $r->validate(['session' => 'required|string|regex:/^[a-f0-9]{64}$/D', 'socket_id' => 'nullable|string|max:64|regex:/^\d+\.\d+$/D', 'anchor' => 'nullable|string|max:148', 'event' => 'nullable|uuid', 'name' => 'nullable|string|max:80', 'cursor' => 'nullable|integer|min:0', 'text' => 'nullable|string|max:3000', 'filename' => 'nullable|string|max:255', 'file' => 'nullable|string|max:4250000']);
        if ($r->header('Origin') !== rtrim($channel->settings['ref'], '/')) {
            $v['session'] = hash('sha256', $r->header('Origin').'|'.$v['session']);
        }
        $remote = hash('sha256', $v['session']);
        $binding = ChannelOrigin::fields($channel, $remote)['channel_binding'];
        if (isset($v['socket_id'])) {
            return response()->json(Realtime::visitorTicket($binding, $v['socket_id']), 200, $headers);
        }
        if (($r->filled('text') || $r->filled('file')) && ! empty($channel->settings['widget'])) {
            $first = ! $n->table('nx_social')->where(['remote' => $remote, 'connector' => $connector, 'source' => $channel->settings['ref']])->exists();
            $capture = WebchatSettings::capture($r, $channel->settings['widget'], $first);
            $v['context'] = $capture['context'];
            $v['name'] = $capture['name'] ?? $v['name'] ?? '';
        }
        foreach ($channel->adapter->normalize($channel, $v) as $incoming) {
            (new Inbox($n))->accept($incoming);
            $catalog->record($channel, 'last_webhook_at');
        }
        $contact = $n->table('nx_social')->where(['remote' => $remote, 'connector' => $connector, 'source' => $channel->settings['ref']])->value('contact');
        $cursor = (int) ($v['cursor'] ?? 0);
        $messages = collect();
        $reset = false;
        if ($contact) {
            $json = DB::connection()->getQueryGrammar()->wrap('m.meta_json');
            $valid = "CASE WHEN ISJSON($json) = 1 THEN $json ELSE N'{}' END";
            $history = MessageScope::history($n, $contact)
                ->where(fn ($q) => $q->where(fn ($bound) => $bound->where('p.channel_binding', $binding)->where('p.channel_id', $channel->id)->where('p.channel_type', 'webchat'))
                    ->orWhere(fn ($legacy) => $legacy->whereNull('p.channel_binding')->whereNull('p.channel_id')->whereNull('p.channel_type')->whereNull('m.channel_id')
                        ->whereRaw("LOWER(JSON_VALUE($valid, '$.canal')) = 'webchat'")
                        ->whereRaw("COALESCE(JSON_VALUE($valid, '$.numeroId'), ?) COLLATE Latin1_General_100_BIN2 = ?", [$channel->id, $channel->id])))
                ->whereIn('m.sender', ['human', 'client', 'ai', 'bot'])
                ->orderBy('m.created_at')->orderByRaw("CASE WHEN sender='client' THEN 0 ELSE 1 END")->orderBy('m.id');
            if ($cursor > 0 && isset($v['anchor']) && (clone $history)->offset($cursor - 1)->first()?->id !== $v['anchor']) {
                $reset = true;
                $cursor = 0;
            }
            $rows = $history->offset($cursor)->limit(21)->get();
            $messages = $rows->take(20)->map(function ($row, $i) use ($cursor, $n) {
                $meta = Media::present($n, $row, json_decode($row->meta_json, true) ?? []);

                return ['id' => $row->id, 'at' => $row->created_at, 'status' => $row->delivery_status, 'channel_id' => $row->channel_id, 'file' => $meta['fileUrl'] ?? null, 'mediaStatus' => $meta['files'][0]['status'] ?? null, 'kind' => $meta['kind'] ?? null, 'seq' => $cursor + $i + 1, 'sender' => $row->sender, 'body' => $row->body, 'image' => $meta['imageUrl'] ?? null];
            });
        }
        $more = isset($rows) && $rows->count() > 20;
        $realtime = Realtime::visitorTicket($binding);

        return response()->json(compact('messages', 'reset', 'more', 'realtime'), 200, $headers);
    }
}
