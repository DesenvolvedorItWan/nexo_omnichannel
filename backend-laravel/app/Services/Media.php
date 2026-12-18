<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final class Media
{
    private const TYPES = [
        'image/jpeg' => ['image', 'jpg'], 'image/png' => ['image', 'png'],
        'application/pdf' => ['document', 'pdf'], 'video/mp4' => ['video', 'mp4'],
        'audio/mpeg' => ['audio', 'mp3'], 'audio/ogg' => ['audio', 'ogg'], 'audio/mp4' => ['audio', 'm4a'],
    ];

    public static function save(Nexo $n, string $contact, string $protocol, string $input, string $filename): array
    {
        abort_unless(strlen($input) < 8500000 && preg_match('~^data:[^,]{1,90};base64,~', $input, $prefix), 422, 'Anexo inválido ou acima de 6 MB.');
        $bytes = base64_decode(substr($input, strlen($prefix[0])), true);
        abort_unless($bytes && strlen($bytes) <= 6291456, 422, 'Arquivo inválido.');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if ($mime === 'application/ogg' && str_contains(substr($bytes, 0, 100), 'OpusHead')) {
            $mime = 'audio/ogg';
        }
        abort_unless(isset(self::TYPES[$mime]), 422, 'Formato não aceito. Use JPG, PNG, PDF, MP3, OGG, M4A ou MP4.');
        [$kind,$ext] = self::TYPES[$mime];
        if ($kind === 'image') {
            $size = @getimagesizefromstring($bytes);
            abort_unless($size && $size[0] * $size[1] <= 24000000 && strlen($bytes) <= 5242880, 422, 'Imagem inválida ou acima de 5 MB.');
        }
        $id = Nexo::id('media');
        $name = substr(Str::slug(pathinfo($filename, PATHINFO_FILENAME)) ?: 'anexo', 0, 100).'.'.$ext;
        $n->add('media', ['id' => $id, 'contact_id' => $contact, 'protocol' => $protocol, 'mime' => $mime, 'filename' => $name,
            'payload' => Crypt::encryptString($bytes)]);

        return ['media' => $id, 'kind' => $kind, 'fileName' => $name];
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
