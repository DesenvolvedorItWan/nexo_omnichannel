<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final class Media
{
    private const TYPES = [
        'image/jpeg' => ['image', 'jpg'], 'image/png' => ['image', 'png'], 'image/webp' => ['image', 'webp'],
        'application/pdf' => ['document', 'pdf'], 'video/mp4' => ['video', 'mp4'],
        'audio/mpeg' => ['audio', 'mp3'], 'audio/ogg' => ['audio', 'ogg'], 'audio/mp4' => ['audio', 'm4a'],
    ];

    public static function signature(string $mime, #[\SensitiveParameter] string $bytes): void
    {
        $valid = match ($mime) {
            'image/jpeg' => str_starts_with($bytes, "\xff\xd8\xff"),
            'image/png' => str_starts_with($bytes, "\x89PNG\r\n\x1a\n"),
            'image/webp' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP',
            'application/pdf' => str_starts_with($bytes, '%PDF-'),
            'video/mp4','audio/mp4' => substr($bytes, 4, 4) === 'ftyp',
            'audio/ogg' => str_starts_with($bytes, 'OggS'),
            'audio/mpeg' => str_starts_with($bytes, 'ID3') || (strlen($bytes) > 1 && ord($bytes[0]) === 255 && (ord($bytes[1]) & 224) === 224),
            default => false,
        };
        abort_unless($valid, 422, 'Assinatura de arquivo incompatível.');
    }

    public static function save(Nexo $n, string $contact, string $protocol, #[\SensitiveParameter] string $input, string $filename): array
    {
        abort_unless(strlen($input) < 8500000 && preg_match('~^data:[^,]{1,90};base64,~', $input, $prefix), 422, 'Anexo inválido ou acima de 6 MB.');
        $bytes = base64_decode(substr($input, strlen($prefix[0])), true);
        abort_unless($bytes && strlen($bytes) <= 6291456, 422, 'Arquivo inválido.');

        return self::store($n, $contact, $protocol, $bytes, $filename, explode(';', substr($prefix[0], 5))[0]);
    }

    public static function store(Nexo $n, string $contact, string $protocol, #[\SensitiveParameter] string $bytes, string $filename, ?string $declared = null, ?string $expected = null): array
    {
        abort_unless(strlen($bytes) > 0 && strlen($bytes) <= 6291456, 422);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($mime === 'audio/x-m4a') {
            $mime = 'audio/mp4';
        }
        if ($declared === 'audio/x-m4a') {
            $declared = 'audio/mp4';
        }
        if ($mime === 'application/ogg' && str_contains(substr($bytes, 0, 100), 'OpusHead')) {
            $mime = 'audio/ogg';
        }
        abort_unless(isset(self::TYPES[$mime]), 422, 'Formato não aceito. Use JPG, PNG, PDF, MP3, OGG, M4A ou MP4.');
        [$kind,$ext] = self::TYPES[$mime];
        $suffix = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        abort_unless($suffix === $ext || ($ext === 'jpg' && $suffix === 'jpeg') || ($ext === 'ogg' && $suffix === 'opus') || ($suffix === '' && ! str_contains($filename, '.')), 422, 'Extensão incompatível com o conteúdo.');
        self::signature($mime, $bytes);
        abort_unless(! $expected || $kind === $expected, 422);
        abort_unless(in_array($declared, [null, '', 'application/octet-stream', $mime], true) || ($mime === 'audio/ogg' && $declared === 'application/ogg'), 422);
        if ($kind === 'image') {
            $size = @getimagesizefromstring($bytes);
            abort_unless($size && $size['mime'] === $mime && $size[0] * $size[1] <= 24000000 && strlen($bytes) <= 5242880, 422, 'Imagem inválida ou acima de 5 MB.');
        }
        app(UploadScanner::class)->bytes($bytes);
        $id = Nexo::id('media');
        $name = substr(Str::slug(pathinfo($filename, PATHINFO_FILENAME)) ?: 'anexo', 0, 100).'.'.$ext;
        $n->add('media', ['id' => $id, 'contact_id' => $contact, 'protocol' => $protocol, 'mime' => $mime, 'filename' => $name,
            'byte_size' => strlen($bytes), 'payload' => Crypt::encryptString($bytes)]);

        return ['media' => $id, 'kind' => $kind, 'fileName' => $name, 'mime' => $mime, 'size' => strlen($bytes), 'mediaStatus' => 'ready'];
    }

    public static function bind(Nexo $n, array $meta, object $m, string $origin): void
    {
        $count = $n->table('media')->where(['id' => $meta['media'], 'protocol' => $m->protocolo_id, 'contact_id' => $m->contact_id, 'mime' => $meta['mime']])->whereNull('message_id')->update(['message_id' => $m->id, 'channel_binding' => $m->channel_binding, 'origin' => $origin]);
        abort_unless($count === 1, 409);
    }

    public static function matches(Nexo $n, object $m, string $id): bool
    {
        return $n->table('media')->where(['id' => $id, 'contact_id' => $m->contact_id, 'protocol' => $m->protocolo_id])
            ->where(fn ($q) => $q->where(['message_id' => $m->id, 'channel_binding' => $m->channel_binding])->orWhere(fn ($old) => $old->whereNull('message_id')->whereNull('byte_size')))->exists();
    }

    public static function present(Nexo $n, object $m, array $meta, bool $staff = false): array
    {
        $legacy = $meta['imageUrl'] ?? '';
        unset($meta['imageUrl'],$meta['audioUrl'],$meta['videoUrl'],$meta['fileUrl'],$meta['files']);
        if (preg_match('~^data:image/(png|jpeg|webp);base64,~', $legacy, $prefix) && strlen($legacy) <= 4250000) {
            $bytes = base64_decode(substr($legacy, strlen($prefix[0])), true);
            $size = $bytes ? @getimagesizefromstring($bytes) : false;
            if ($size && $size[0] * $size[1] <= 24000000 && $size['mime'] === 'image/'.$prefix[1]) {
                $meta['imageUrl'] = $legacy;
            } else {
                $meta['mediaStatus'] = 'blocked';
            }
        } elseif ($legacy !== '') {
            $meta['mediaStatus'] = 'blocked';
        }
        $items = $meta['parts'] ?? (isset($meta['media']) ? [$meta] : []);
        foreach ($items as $item) {
            $file = ['status' => $item['mediaStatus'] ?? 'unavailable'];
            if (isset($item['media']) && self::matches($n, $m, $item['media'])) {
                $file = ['status' => 'ready', 'kind' => $item['kind'], 'name' => $item['fileName'], 'url' => $staff ? URL::temporarySignedRoute('desk.attachment', now()->addMinutes(15), ['unit' => $n->unit, 'id' => $item['media']], absolute: false) : self::link($n, $item['media'])];
                if (! isset($meta['fileUrl'])) {
                    $meta['fileUrl'] = $file['url'];
                    $meta['fileName'] = $file['name'];
                    $meta['kind'] = $file['kind'];
                    if (in_array($file['kind'], ['image', 'audio', 'video'], true)) {
                        $meta[$file['kind'].'Url'] = $file['url'];
                    }
                }
            } elseif (isset($item['media'])) {
                $file['status'] = 'blocked';
            }
            $meta['files'][] = $file;
        }
        if (empty($meta['files']) && (! empty($meta['mediaId']) || ! empty($meta['attachments']) || isset($meta['mediaStatus']))) {
            $meta['files'][] = ['status' => $meta['mediaStatus'] ?? 'unavailable'];
        }

        return $meta;
    }

    public static function link(Nexo $n, string $id): string
    {
        return URL::temporarySignedRoute('attachment', now()->addMinutes(15), ['unit' => $n->unit, 'id' => $id], absolute: false);
    }

    public static function download(string $unit, string $id)
    {
        $n = new Nexo($unit);
        $n->company();
        $row = $n->table('media')->where('id', $id)->firstOrFail();

        abort_unless(isset(self::TYPES[$row->mime]), 404);
        if ($row->message_id !== null) {
            $m = $n->table('messages')->where('id', $row->message_id)->first();
            abort_unless($m && self::matches($n, $m, $id), 404);
            $bucket = 'media-line:'.hash('sha256', json_encode([$unit, $m->channel_type, $m->channel_id], JSON_THROW_ON_ERROR));
            if (RateLimiter::hit($bucket, 60) > max(1, (int) config('nexo.limits.media_line'))) {
                abort(429, 'Limite de mídia atingido.', ['Retry-After' => (string) max(1, RateLimiter::availableIn($bucket))]);
            }
        } else {
            abort_if($row->byte_size !== null, 404);
        }

        return response(Crypt::decryptString($row->payload), 200, [
            'Content-Type' => $row->mime, 'Content-Disposition' => ($row->mime === 'application/pdf' ? 'attachment' : 'inline').'; filename="'.$row->filename.'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public static function whatsapp(Nexo $n, array $cfg, array $meta): array
    {
        $row = $n->table('media')->where('id', $meta['media'])->firstOrFail();
        $result = Http::withToken($cfg['token'])->withoutRedirecting()->timeout(18)
            ->attach('file', Crypt::decryptString($row->payload), $row->filename, ['Content-Type' => $row->mime])
            ->post('https://graph.facebook.com/v25.0/'.$cfg['phoneNumberId'].'/media', ['messaging_product' => 'whatsapp', 'type' => $row->mime]);
        abort_unless($result->successful() && $result->json('id'), 502);
        $item = ['id' => $result->json('id')];
        if ($meta['kind'] === 'document') {
            $item['filename'] = $row->filename;
        }

        return ['type' => $meta['kind'], $meta['kind'] => $item];
    }
}
