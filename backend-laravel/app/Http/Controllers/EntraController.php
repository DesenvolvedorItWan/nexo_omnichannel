<?php

namespace App\Http\Controllers;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class EntraController
{
    public static function enabled(): bool
    {
        $url = config('app.url');

        return config('nexo.entra_enabled') && Str::isUuid((string) config('services.entra.tenant'))
            && Str::isUuid((string) config('services.entra.client'))
            && filled(config('services.entra.secret'))
            && filter_var($url, FILTER_VALIDATE_URL)
            && (parse_url($url, PHP_URL_SCHEME) === 'https'
                || in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1'], true));
    }

    private function params(): array
    {
        return ['client_id' => config('services.entra.client'),
            'redirect_uri' => rtrim(config('app.url'), '/').'/api/auth/microsoft/callback'];
    }

    private function issuer(): string
    {
        return 'https://login.microsoftonline.com/'.config('services.entra.tenant');
    }

    public function begin(Request $request)
    {
        if (! self::enabled()) {
            return redirect('/?acesso=indisponivel');
        }
        $state = Str::random(64);
        $nonce = Str::random(64);
        $verifier = Str::random(80);
        $request->session()->put('nexo_oidc', $state);
        Cache::put('nexo:oidc:'.$state, compact('nonce', 'verifier'), 300);

        return redirect()->away($this->issuer().'/oauth2/v2.0/authorize?'.http_build_query($this->params() + [
            'state' => $state, 'nonce' => $nonce, 'response_type' => 'code', 'scope' => 'openid',
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ]));
    }

    public function callback(Request $request)
    {
        $denied = redirect('/?acesso=negado');
        $state = $request->session()->pull('nexo_oidc');
        if (! self::enabled() || ! $state || ! is_string($request->query('state'))
            || ! hash_equals($state, $request->query('state')) || ! is_string($request->query('code'))) {
            return $denied;
        }
        try {
            $key = 'nexo:oidc:'.$state;
            $login = Cache::lock($key.':lock', 15)->get(fn () => Cache::pull($key));
            if (! $login) {
                return $denied;
            }
            $base = $this->issuer();
            $token = Http::asForm()->withoutRedirecting()->timeout(10)->post($base.'/oauth2/v2.0/token', $this->params() + [
                'grant_type' => 'authorization_code', 'code' => $request->query('code'),
                'client_secret' => config('services.entra.secret'), 'code_verifier' => $login['verifier'],
            ])->throw()->json('id_token');
            $keys = Http::withoutRedirecting()->timeout(8)->get($base.'/discovery/v2.0/keys')->throw()->json('keys');
            $keys = array_filter($keys, fn ($k) => ($k['kty'] ?? null) === 'RSA' && ($k['use'] ?? null) === 'sig'
                && ($k['alg'] ?? 'RS256') === 'RS256');
            $id = JWT::decode($token, JWK::parseKeySet(['keys' => $keys], 'RS256'));
            if (($id->aud ?? null) !== config('services.entra.client') || ($id->iss ?? null) !== $base.'/v2.0'
                || ($id->tid ?? null) !== config('services.entra.tenant') || ($id->nonce ?? null) !== $login['nonce']
                || ! is_int($id->exp ?? null) || $id->exp <= time() || ! Str::isUuid($id->oid ?? '')) {
                return $denied;
            }
            $user = DB::table('itwan_identities')->where(['tenant' => $id->tid, 'object_id' => $id->oid, 'enabled' => true])->value('user_key');
            if (! $user || ! DB::table('nexo_auth_users')->where(['id' => $user, 'ativo' => 1])->exists()) {
                return $denied;
            }
            $request->session()->invalidate();
            $request->session()->put('nexo_user', $user);

            return redirect('/');
        } catch (\Throwable) {
            return $denied;
        }
    }
}
