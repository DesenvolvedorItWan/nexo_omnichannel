<?php

namespace App\Jobs;

use App\Services\Channels\ChannelOrigin;
use App\Services\Channels\DispatchBlocked;
use App\Services\Media;
use App\Services\Nexo;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ReceiveMedia implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 38;

    public function __construct(private string $unit, private string $message, private string $binding, private int $index, #[\SensitiveParameter] private array $source) {}

    private function row(Nexo $n, bool $lock = false): ?object
    {
        $q = $n->table('messages')->where(['id' => $this->message, 'channel_binding' => $this->binding, 'sender' => 'client']);
        $row = ($lock ? $q->lockForUpdate() : $q)->first();
        if (! $row || (json_decode($row->meta_json, true)['parts'][$this->index]['mediaStatus'] ?? null) !== 'pending') {
            return null;
        }

        return $row;
    }

    private function channel(Nexo $n, object $row)
    {
        $p = $n->table('atendimento_protocolos')->where(['id' => $row->protocolo_id, 'contact_id' => $row->contact_id, 'channel_binding' => $this->binding, 'channel_id' => $row->channel_id, 'channel_type' => $row->channel_type])->first();
        abort_unless($p && in_array($row->channel_type, ['instagram', 'whatsapp'], true), 422);

        return ChannelOrigin::resolve($n, $p)[0];
    }

    private function fetch(#[\SensitiveParameter] string $url, #[\SensitiveParameter] ?string $token, int $limit, array $params = [])
    {
        $http = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)->withOptions(['stream' => true, 'decode_content' => false]);
        if ($token !== null) {
            $http = $http->withToken($token);
        }
        $res = $params ? $http->get($url, $params) : $http->get($url);
        $stream = $res->toPsrResponse()->getBody();
        try {
            abort_unless($res->successful(), 502);
            abort_if((int) $res->header('Content-Length') > $limit, 422);
            $data = '';
            while (! $stream->eof()) {
                $chunk = $stream->read(65536);
                abort_if($chunk === '' && ! $stream->eof(), 502);
                $data .= $chunk;
                abort_if(strlen($data) > $limit, 422);
            }

            return [$data, strtolower(trim(explode(';', $res->header('Content-Type'))[0]))];
        } finally {
            $stream->close();
        }
    }

    private function download($channel, bool $refresh = true): array
    {
        $src = $this->source;
        abort_unless(in_array($src['kind'], ['image', 'audio', 'video', 'document'], true), 422);
        $wa = $channel->type === 'whatsapp';
        $token = null;
        $url = $src['url'] ?? '';
        if ($wa) {
            $cfg = $channel->config();
            $token = $cfg['token'] ?? '';
            abort_unless($token !== '' && preg_match('/^\d{1,40}$/D', $src['id']), 422);
            [$response] = $this->fetch('https://graph.facebook.com/v25.0/'.$src['id'], $token, 32768, ['phone_number_id' => $cfg['phoneNumberId']]);
            $info = json_decode($response, true, flags: JSON_THROW_ON_ERROR);
            abort_unless((string) ($info['id'] ?? '') === $src['id'] && ($info['file_size'] ?? 0) <= 6291456, 422);
            $url = $info['url'] ?? '';
        }
        $host = $wa ? 'lookaside\.fbsbx\.com' : '(?:[a-z0-9-]+\.)*(?:cdninstagram\.com|fbcdn\.net)|lookaside\.(?:fbsbx|instagram)\.com';
        abort_unless(is_string($url) && strlen($url) <= 8192 && preg_match('~^https://(?:'.$host.')/[^\x00-\x20\\\\]*$~iD', $url), 422);
        try {
            [$bytes,$mime] = $this->fetch($url, $token, 6291456);
        } catch (HttpExceptionInterface $e) {
            if ($wa && $refresh && $e->getStatusCode() === 502) {
                return $this->download($channel, false);
            }
            throw $e;
        }
        $hash = $src['hash'] ?? $info['sha256'] ?? null;
        if ($hash) {
            abort_unless(in_array($hash, [hash('sha256', $bytes), base64_encode(hash('sha256', $bytes, true))], true), 422);
        }

        return [$bytes, $mime];
    }

    public function handle(): void
    {
        $n = new Nexo($this->unit);
        if (! ($row = $this->row($n))) {
            return;
        }
        try {
            $n->company();
            $channel = $this->channel($n, $row);
            [$bytes,$mime] = $this->download($channel);
            DB::transaction(function () use ($n, $bytes, $mime) {
                if (! ($row = $this->row($n, true))) {
                    return;
                }
                $channel = $this->channel($n, $row);
                $part = Media::store($n, $row->contact_id, $row->protocolo_id, $bytes, $this->source['name'] ?? $channel->type, $mime, $this->source['kind']);
                Media::bind($n, $part, $row, $channel->type);
                $this->update($n, $row, $part);
            });
        } catch (\Throwable $e) {
            $blocked = $e instanceof DispatchBlocked || ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 422);
            $this->mark($blocked ? 'blocked' : 'unavailable');
        }
    }

    private function update(Nexo $n, object $row, array $part): void
    {
        $meta = json_decode($row->meta_json, true, flags: JSON_THROW_ON_ERROR);
        $meta['parts'][$this->index] = $part;
        $n->table('messages')->where('id', $row->id)->update(['meta_json' => json_encode($meta, JSON_THROW_ON_ERROR)]);
    }

    private function mark(string $status): void
    {
        Log::warning('nexo.media', ['status' => $status, 'trace' => hash_hmac('sha256', $this->unit.':'.$this->message, (string) config('app.key')), 'part' => $this->index]);
        $n = new Nexo($this->unit);
        DB::transaction(function () use ($n, $status) {
            if ($row = $this->row($n, true)) {
                $this->update($n, $row, ['mediaStatus' => $status]);
            }
        });
    }

    public function failed(?\Throwable $e): void
    {
        $this->mark('unavailable');
    }
}
