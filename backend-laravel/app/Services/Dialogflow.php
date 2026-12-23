<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class Dialogflow
{
    private function credentials(Nexo $n, string $service = ''): array
    {
        if (! config('nexo.dialogflow_enabled')) {
            return [];
        }
        $file = config('nexo.dialogflow')[$n->unit] ?? '';
        if (is_array($file)) {
            $file = $file[$service ?: 'default'] ?? '';
        }
        if (! is_string($file) || ! $file || ! is_file($file) || ! is_readable($file)) {
            return [];
        }
        $credentials = json_decode(file_get_contents($file), true);

        return ($credentials['type'] ?? '') === 'service_account' && isset($credentials['project_id'],$credentials['client_email'],$credentials['private_key']) ? $credentials : [];
    }

    public function settings(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $service = $r->validate(['service' => 'nullable|string|max:220'])['service'] ?? '';
        abort_if($service !== '' && ! $n->table('wa_setores')->where('id', $service)->exists(), 422);
        $setting = 'nexo_dialogflow'.($service !== '' ? '_'.$service : '');
        $key = $this->credentials($n, $service);
        $bot = $n->settings($setting, ['enabled' => false, 'project' => $key['project_id'] ?? '', 'contexts' => '']);
        if ($r->isMethod('POST')) {
            $bot = $r->validate(['project' => 'required|string|regex:/^[a-z][a-z0-9-]{4,62}$/D', 'contexts' => 'nullable|string|max:300|regex:/^[a-zA-Z0-9_, -]+$/D', 'enabled' => 'required|boolean']);
            abort_if($r->boolean('enabled') && ($key['project_id'] ?? '') !== $bot['project'], 422, 'Confira o projeto da conta de serviço.');
            $bot['contexts'] ??= '';
            $n->save($setting, $bot);
        }

        return ['services' => $n->table('wa_setores')->get(['id', 'nome']), 'bot' => $bot, 'service' => $service, 'ready' => (bool) $key && $key['project_id'] === $bot['project'], 'variable' => 'NEXO_DIALOGFLOW_FILES (empresa '.$n->unit.')'];
    }

    private function token(array $key, string $scope): string
    {
        $cache = 'df:'.hash('sha256', $scope.'|'.$key['client_email'].$key['private_key']);

        $encrypted = Cache::remember($cache, 3000, function () use ($key) {
            $encode = fn ($s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $endpoint = 'https://oauth2.googleapis.com/token';
            $jwt = $encode('{"alg":"RS256","typ":"JWT"}').'.'.$encode(json_encode(['iss' => $key['client_email'], 'aud' => $endpoint,
                'iat' => time(), 'exp' => time() + 3600, 'scope' => 'https://www.googleapis.com/auth/dialogflow']));
            if (! openssl_sign($jwt, $signature, $key['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException;
            }
            $token = Http::asForm()->withoutRedirecting()->timeout(4)->post($endpoint, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt.'.'.$encode($signature)])->throw()->json('access_token');
            if (! $token) {
                throw new \RuntimeException;
            }

            return Crypt::encryptString($token);
        });

        return Crypt::decryptString($encrypted);
    }

    public function intent(Nexo $n, string $id, string $body, string $service = ''): ?string
    {
        try {
            $bot = $service !== '' ? $n->settings('nexo_dialogflow_'.$service) : [];
            if (! $bot) {
                $service = '';
                $bot = $n->settings('nexo_dialogflow');
            }
            if (! ($bot['enabled'] ?? false)) {
                return null;
            }
            $key = $this->credentials($n, $service);
            if (! $key || $key['project_id'] !== $bot['project']) {
                return null;
            }
            $session = 'projects/'.rawurlencode($bot['project']).'/agent/sessions/'.substr(hash('sha256', json_encode([$n->unit, $service, $id], JSON_THROW_ON_ERROR)), 0, 32);
            $payload = ['queryInput' => ['text' => ['text' => mb_substr($body, 0, 256), 'languageCode' => 'pt-BR']]];
            foreach (array_filter(array_map('trim', explode(',', $bot['contexts'] ?? ''))) as $context) {
                $payload['queryParams']['contexts'][] = ['name' => $session.'/contexts/'.strtolower($context), 'lifespanCount' => 1];
            }
            $result = Http::withToken($this->token($key, $n->unit.'|'.$service))->withoutRedirecting()->timeout(4)
                ->post('https://dialogflow.googleapis.com/v2/'.$session.':detectIntent', $payload)->throw()->json('queryResult');
            if (($result['intent']['isFallback'] ?? false) || ($result['intentDetectionConfidence'] ?? 0) < 0.6) {
                return null;
            }
            $name = strtolower(Str::ascii(trim($result['intent']['displayName'] ?? '')));

            return in_array($name, ['cx', 'comercial', 'relacionamento', 'atendimento', 'atendente'], true) ? $name : null;
        } catch (Throwable) {
            logger()->warning('Dialogflow indisponível. Triagem local aplicada.');

            return null;
        }
    }
}
