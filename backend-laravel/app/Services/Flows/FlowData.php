<?php

namespace App\Services\Flows;

use App\Services\Nexo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

final class FlowData
{
    public static function validate(string $kind, string $raw, string $pattern = ''): ?string
    {
        $v = trim($raw);
        if ($v === '' || mb_strlen($v) > 500) {
            return null;
        }
        $digits = preg_replace('/\D/', '', $v);
        $valid = match ($kind) {
            'cpf','cnpj' => ! preg_match('/[^0-9.\/ -]/', $v) && self::document($digits, $kind === 'cpf'),
            'email' => filter_var($v, FILTER_VALIDATE_EMAIL) !== false,
            'phone' => preg_match('/^\+?[0-9() .-]+$/D', $v) && preg_match('/^[1-9]\d{9,14}$/D', $digits),
            'date' => self::date($v) !== null,
            'regex' => preg_match(Advanced::pattern($pattern), $v) === 1,
            default => false,
        };
        if (! $valid) {
            return null;
        }

        return match ($kind) {
            'cpf','cnpj','phone' => $digits,'date' => self::date($v)->format('Y-m-d'),default => $v
        };
    }

    private static function document(string $v, bool $cpf): bool
    {
        if (strlen($v) !== ($cpf ? 11 : 14) || preg_match('/^(\d)\1+$/D', $v)) {
            return false;
        }
        for ($length = strlen($v) - 2; $length < strlen($v); $length++) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $v[$i] * ($cpf ? $length + 1 - $i : (($length - 1 - $i) % 8) + 2);
            }
            if ((int) $v[$length] !== max(0, (11 - ($sum % 11)) % 11) % 10) {
                return false;
            }
        }

        return true;
    }

    private static function date(string $s): ?\DateTimeImmutable
    {
        foreach (['Y-m-d', 'd/m/Y'] as $f) {
            $d = \DateTimeImmutable::createFromFormat('!'.$f, $s);
            if ($d && $d->format($f) === $s) {
                return $d;
            }
        }

        return null;
    }

    public static function pure(string $action, string $arg, string $other, array $vars): ?string
    {
        return match ($action) {
            'days' => ($a = self::date($arg)) && ($b = self::date($other)) ? $a->diff($b)->format('%r%a') : null,
            'tags' => $vars['tags'] ?? '','service' => $vars['servico'] ?? '',
            'upper' => mb_strtoupper($arg),'lower' => mb_strtolower($arg),
            'email' => self::validate('email', mb_strtolower($arg)),
            'number' => preg_match('/^-?\d{1,15}(?:[,.]\d{1,8})?$/D', $arg) ? str_replace(',', '.', $arg) : null,
            'boolean' => match (mb_strtolower($arg)) {
                'true','1','sim' => 'true','false','0','não','nao' => 'false',default => null
            },
            'text' => $arg,default => null,
        };
    }

    public static function asset(Nexo $n, string $bytes, bool $image = false): array
    {
        $size = strlen($bytes);
        abort_unless($size > 0 && $size <= 6291456, 422, 'Tamanho de arquivo inválido.');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $kind = match ($mime) {
            'image/png','image/jpeg' => 'image','audio/mpeg','audio/ogg' => 'audio','video/mp4' => 'video','application/pdf' => 'document',default => null
        };
        abort_unless($kind && (! $image || $kind === 'image'), 422, 'Tipo não permitido.');
        if ($kind === 'image') {
            $dimensions = @getimagesizefromstring($bytes);
            abort_unless($dimensions && $dimensions['mime'] === $mime && $size <= 5242880 && $dimensions[0] * $dimensions[1] <= 24000000, 422, 'Imagem inválida.');
        }

        return compact('mime', 'kind', 'size');
    }

    public static function bytes(Nexo $n, string $key, ?object $protocol): string
    {
        if (str_starts_with($key, 'media_')) {
            abort_unless($protocol, 422);
            $media = $n->table('media')->where(['id' => $key, 'protocol' => $protocol->id, 'contact_id' => $protocol->contact_id, 'channel_binding' => $protocol->channel_binding])->first();
            abort_unless($media && $media->message_id, 422);

            return Crypt::decryptString($media->payload);
        }
        $file = Storage::disk('local')->get(Advanced::path($n, $key));
        abort_unless($file, 422);

        return Crypt::decryptString($file);
    }

    public static function datedKey(string $pid, string $field): string
    {
        return 'flow_private_'.now()->utc()->format('Ymd').'_'.hash('sha256', $pid.'|'.$field);
    }

    public static function persist(Nexo $n, object $p, array $e): void
    {
        if ($e['kind'] === 'capture') {
            $key = $e['field'] ?? $e['variable'];
            $n->save(self::datedKey($p->id, $key), ['contact' => $p->contact_id, 'protocol' => $p->id, 'field' => $e['field'], 'variable' => $e['variable'], 'value' => $e['value']]);

            return;
        }
        $n->put('painel_estado', ['protocolo' => $p->id], ['categoria' => $e['category']]);
        $n->save('flow_tags_'.$p->id, $e['tags']);
        $n->add('atendimento_eventos', ['id' => random_int(100000000000, 9000000000000000), 'protocolo_id' => $p->id, 'tipo' => 'Categorização', 'autor_nome' => 'NEXO', 'criado_em' => Nexo::now(), 'detalhes_json' => json_encode(['node' => $e['node'], 'added' => $e['added'], 'removed' => $e['removed'], 'categoryHash' => hash('sha256', $e['category'])], JSON_THROW_ON_ERROR)]);
    }
}
