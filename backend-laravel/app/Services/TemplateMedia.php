<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

final class TemplateMedia
{
    const LIMIT = ['IMAGE' => 5000000, 'VIDEO' => 16000000, 'DOCUMENT' => 100000000];

    public static function inspect(string $path, string $name, string $kind): array
    {
        $size = filesize($path);
        abort_unless($size > 0 && $size <= (self::LIMIT[$kind] ?? 0), 422, 'Arquivo vazio ou acima do limite do cabeçalho.');
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $spec = match ($mime) {
            'image/jpeg' => ['IMAGE', ['jpg', 'jpeg'], "\xff\xd8\xff"],
            'image/png' => ['IMAGE', ['png'], "\x89PNG\r\n\x1a\n"],
            'application/pdf' => ['DOCUMENT', ['pdf'], '%PDF-'],
            'video/mp4' => ['VIDEO', ['mp4'], 'ftyp'],
            default => null
        };
        abort_unless($spec && $kind === $spec[0] && in_array($ext, $spec[1], true) && file_get_contents($path, false, null, $kind === 'VIDEO' ? 4 : 0, strlen($spec[2])) === $spec[2], 422, 'Formato, extensão ou assinatura incompatível.');
        $f = fopen($path, 'rb');
        $tail = '';
        while (! feof($f)) {
            $part = $tail.fread($f, 524288);
            abort_if(preg_match('/<\?php|<script\b|<svg\b|<html\b/i', $part) || ($kind === 'DOCUMENT' && preg_match('~/JavaScript\b|/JS\b|/Launch\b|/OpenAction\b|/EmbeddedFile|/RichMedia|/Encrypt\b|/AA\b~i', $part)), 422, 'Conteúdo ativo ou protegido não permitido.');
            $tail = substr($part, -256);
        }
        fclose($f);
        if ($kind === 'IMAGE') {
            $image = @getimagesize($path);
            abort_unless($image && $image['mime'] === $mime && $image[0] > 0 && $image[1] > 0 && $image[0] * $image[1] <= 24000000 && str_ends_with($tail, $mime === 'image/png' ? "IEND\xaeB\x60\x82" : "\xff\xd9"), 422, 'Imagem inválida ou acima de 24 megapixels.');
        } elseif ($kind === 'DOCUMENT') {
            abort_unless(str_ends_with(rtrim($tail), '%%EOF') && str_contains($tail, 'startxref'), 422, 'PDF incompleto.');
        } else {
            $binary = (new ExecutableFinder)->find('ffprobe');
            abort_unless($binary, 422, 'ffprobe indisponível. Instale FFmpeg no servidor e nos workers.');
            $probe = new Process([$binary, '-v', 'error', '-protocol_whitelist', 'file', '-f', 'mov', '-show_entries', 'stream=codec_type,codec_name', '-of', 'json', $path]);
            $probe->setTimeout(6);
            try {
                $probe->run();
            } catch (\Throwable) {
                abort(422, 'Não foi possível verificar o MP4. Confira o ffprobe no servidor.');
            }
            $streams = json_decode($probe->getOutput(), true)['streams'] ?? [];
            $codecs = array_column($streams, 'codec_name');
            sort($codecs);
            abort_unless($probe->isSuccessful() && count($streams) === count($codecs) && in_array($codecs, [['h264'], ['aac', 'h264']], true), 422, 'Use MP4 H.264 sem áudio ou com uma faixa AAC. Verifique o ffprobe.');
        }

        return ['mime' => $mime, 'bytes' => $size, 'sha256' => hash_file('sha256', $path)];
    }

    public static function store(Nexo $n, UploadedFile $file, string $kind, string $owner): array
    {
        $name = $file->getClientOriginalName();
        abort_unless($file->isValid() && preg_match('/^[\pL\pN _()-]{1,120}\.[a-zA-Z0-9]+$/uD', $name), 422, 'Use um nome simples com uma única extensão.');
        abort_unless($file->getSize() > 0 && $file->getSize() <= (self::LIMIT[$kind] ?? 0), 422, 'Arquivo vazio ou acima do limite do cabeçalho.');
        app(UploadScanner::class)->file($file->getPathname());
        $meta = self::inspect($file->getPathname(), $name, $kind);
        $id = Nexo::id('tm');
        DB::transaction(function () use ($n, $file, $kind, $owner, $meta, $id, $name) {
            $n->add('template_media', $meta + compact('id', 'owner', 'kind') + ['filename' => $name, 'created_at' => Nexo::now(), 'status' => 'ready', 'audit' => json_encode(['event' => 'upload', 'actor' => $owner, 'at' => Nexo::now()])]);
            $h = fopen($file->getPathname(), 'rb');
            abort_unless($h, 503);
            $part = 0;
            $hash = hash_init('sha256');
            try {
                while (($chunk = fread($h, 524288)) !== '' && $chunk !== false) {
                    hash_update($hash, $chunk);
                    $n->add('template_parts', ['token' => $id, 'part' => $part++, 'payload' => Crypt::encryptString($chunk)]);
                }
                abort_unless(feof($h) && hash_equals($meta['sha256'], hash_final($hash)), 503, 'Gravação incompleta.');
            } finally {
                fclose($h);
            }
        });

        return ['token' => $id, 'filename' => $name, 'kind' => $kind, 'bytes' => $meta['bytes']];
    }

    public static function get(Nexo $n, string $token, string $kind): object
    {
        $row = $n->table('template_media')->where(['id' => $token, 'kind' => $kind, 'status' => 'ready'])->first();
        abort_unless($row && $row->bytes > 0 && $row->bytes <= (self::LIMIT[$kind] ?? 0) && $n->table('template_parts')->where('token', $token)->count() === (int) ceil($row->bytes / 524288), 422, 'Mídia ausente, inativa ou incompatível. Reenvie o arquivo.');

        return $row;
    }

    public static function stream(Nexo $n, object $row)
    {
        $f = tmpfile();
        abort_unless($f, 503);
        try {
            foreach ($n->table('template_parts')->where('token', $row->id)->orderBy('part')->cursor() as $part) {
                $chunk = Crypt::decryptString($part->payload);
                abort_unless(fwrite($f, $chunk) === strlen($chunk), 503);
            }
            rewind($f);
            $verified = self::inspect(stream_get_meta_data($f)['uri'], $row->filename, $row->kind);
            abort_unless($verified['sha256'] === $row->sha256 && $verified['mime'] === $row->mime && $verified['bytes'] == (int) $row->bytes, 422, 'Mídia alterada.');

            return $f;
        } catch (\Throwable $e) {
            fclose($f);
            if ($e instanceof HttpExceptionInterface && str_contains($e->getMessage(), 'ffprobe')) {
                throw $e;
            }
            abort(422, 'Arquivo inválido ou ilegível. Reenvie a mídia e confira o verificador do servidor.');
        }
    }

    public static function sample(Nexo $n, object $row, string $token): string
    {
        $app = (string) config('nexo.app');
        abort_unless(config('nexo.template_admin') && filled($token) && ctype_digit($app), 409, 'Configure o aplicativo Meta.');
        $stream = self::stream($n, $row);
        $base = 'https://graph.facebook.com/v25.0/';
        try {
            $session = Http::withToken($token)->withoutRedirecting()->timeout(10)->post($base.$app.'/uploads?'.http_build_query(['file_name' => $row->filename, 'file_length' => $row->bytes, 'file_type' => $row->mime], '', '&', PHP_QUERY_RFC3986));
            $id = $session->json('id');
            abort_unless($session->successful() && is_string($id) && str_starts_with($id, 'upload:') && ! preg_match('/[\r\n#]/', $id), 502, 'A Meta recusou a sessão de upload.');
            $res = Http::withToken($token, 'OAuth')->withoutRedirecting()->timeout(90)->withHeaders(['file_offset' => '0'])->withBody($stream, 'application/octet-stream')->post($base.$id);
            abort_unless($res->successful() && is_string($res->json('h')) && $res->json('h') !== '', 502, 'A Meta recusou a amostra.');

            return $res->json('h');
        } catch (ConnectionException) {
            abort(502, 'Tempo esgotado no envio da amostra.');
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    public static function parameter(Nexo $n, object $row, array $cfg): array
    {
        $phone = (string) ($cfg['phoneNumberId'] ?? '');
        abort_unless(config('nexo.dispatch') && ctype_digit($phone) && ! empty($cfg['token']), 409, 'Envio desabilitado ou linha indisponível.');
        $key = 'hsm-media:'.hash('sha256', $n->unit.'|'.$phone.'|'.$row->sha256);
        $value = Cache::get($key);
        if (! $value) {
            $value = Cache::lock($key.':lock', 35)->block(5, function () use ($key, $row, $n, $phone, $cfg) {
                if ($hit = Cache::get($key)) {
                    return $hit;
                }
                $stream = self::stream($n, $row);
                try {
                    $res = Http::withToken($cfg['token'])->withoutRedirecting()->timeout(20)->attach('file', $stream, $row->filename, ['Content-Type' => $row->mime])->post('https://graph.facebook.com/v25.0/'.$phone.'/media', ['messaging_product' => 'whatsapp', 'type' => $row->mime]);
                    if ($res->successful() && ctype_digit((string) $res->json('id'))) {
                        $id = ['id' => (string) $res->json('id')];
                        Cache::put($key, $id, now()->addDay());

                        return $id;
                    }
                    abort_unless($res->serverError(), 502, 'A Meta recusou a mídia do disparo.');
                } catch (ConnectionException) {
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $origin = config('nexo.origin');
                abort_unless(config('nexo.template_links') && str_starts_with($origin, 'https://') && filter_var($origin, FILTER_VALIDATE_URL), 502, 'Upload indisponível. Link alternativo desabilitado.');

                return ['link' => $origin.URL::temporarySignedRoute('hsm.download', now()->addMinutes(15), ['unit' => $n->unit, 'token' => $row->id, 'kind' => $row->kind], false)];
            });
        }
        if ($row->kind === 'DOCUMENT') {
            $value['filename'] = $row->filename;
        }
        $type = strtolower($row->kind);

        return ['type' => 'header', 'parameters' => [['type' => $type, $type => $value]]];
    }
}
