<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class PasswordPolicy
{
    public static function check(#[\SensitiveParameter] string $password): void
    {
        $normalized = mb_strtolower(trim($password));
        if (mb_strlen($normalized) < 15 || strlen($password) > 72 || str_contains($password, "\0")) {
            throw ValidationException::withMessages(['password' => 'Use pelo menos 15 caracteres úteis e no máximo 72 bytes.']);
        }
        $compact = preg_replace('/[^\pL\pN]/u', '', $normalized);
        if (mb_strlen($compact) < 2 || preg_match('/^(.{1,12})\1+$/uD', $compact)
            || preg_match('/^(?:senha|password|passwort|administrador|administrator|admin|qwerty|nexo|itwan|lealmoreira|senhadeacesso|minhasenha|1234567890)[0-9]*$/D', $compact)) {
            throw ValidationException::withMessages(['password' => 'Essa senha é muito previsível. Use uma frase única com palavras diferentes.']);
        }

        // SHA-1 is only the range lookup format. Credentials are stored via Laravel Hash.
        $digest = strtoupper(sha1($password));
        $unavailable = 'Não foi possível consultar a base de vazamentos. Nenhuma alteração foi salva. Tente novamente mais tarde.';
        try {
            $response = Http::withHeaders(['Add-Padding' => 'true', 'User-Agent' => 'NEXO-Password-Check'])
                ->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->get('https://api.pwnedpasswords.com/range/'.substr($digest, 0, 5));
        } catch (ConnectionException) {
            abort(503, $unavailable);
        }
        abort_unless($response->ok() && strlen($response->body()) <= 262144, 503, $unavailable);
        $populated = false;
        foreach (explode("\n", trim($response->body())) as $row) {
            abort_unless(preg_match('/^([0-9A-F]{35}):([0-9]+)$/iD', trim($row), $match), 503, $unavailable);
            if ((int) $match[2] > 0) {
                $populated = true;
                if (hash_equals(substr($digest, 5), strtoupper($match[1]))) {
                    throw ValidationException::withMessages(['password' => 'Essa senha consta em vazamentos conhecidos. Escolha outra frase, exclusiva para o NEXO.']);
                }
            }
        }
        abort_unless($populated, 503, $unavailable);
    }
}
