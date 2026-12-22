<?php

namespace App\Services\Flows;

class FlowTransport
{
    public static function host(string $url): string
    {
        abort_unless(preg_match('~^https://([a-z0-9.-]+)(?:/[^\s\\\\#]*)?$~D', $url, $m) && filter_var($m[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) && preg_match('/\.[a-z]{2,63}$/D', $m[1]) && in_array($m[1], config('services.flow.hosts', []), true), 422, 'Use HTTPS e um domínio permitido pelo servidor, sem porta, credenciais ou fragmento.');

        return $m[1];
    }

    public static function publicIp(string $ip): string
    {
        abort_unless(filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE), 422, 'Destino privado ou reservado.');

        return $ip;
    }

    protected function resolve(string $host): string
    {
        $ips = gethostbynamel($host);
        if (! $ips) {
            throw new \RuntimeException('network');
        }
        foreach ($ips as $ip) {
            self::publicIp($ip);
        }

        return $ips[0];
    }

    public function request(#[\SensitiveParameter] string $url, string $method, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] array $body, int $timeout): array
    {
        $started = microtime(true);
        $host = self::host($url);
        $ip = $this->resolve($host);
        $lines = ['Accept: application/json', 'Content-Type: application/json'];
        foreach ($headers as $name => $v) {
            if (! is_string($v) || preg_match('/[\x00-\x1F\x7F]/', $v)) {
                throw new \RuntimeException('invalid');
            }
            $lines[] = $name.': '.$v;
        }
        $deadline = $started + $timeout;
        // Pin DNS and cap bytes before decoding. Never follow a provider redirect.
        for ($i = 0; $i < ($method === 'GET' ? 2 : 1); $i++) {
            $left = (int) (($deadline - microtime(true)) * 1000);
            if ($left <= 0) {
                throw new \RuntimeException('timeout');
            }
            [$errno,$code,$buffer] = $this->transfer($url, $host, $ip, $lines, $method, $body, $left);
            if (strlen($buffer) > 262144) {
                throw new \RuntimeException('invalid');
            }
            if (! $errno && $code >= 200 && $code < 300) {
                $data = json_decode($buffer, true, 32, JSON_THROW_ON_ERROR);
                if (! is_array($data)) {
                    throw new \RuntimeException('invalid');
                }

                return $data;
            }
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new \RuntimeException('timeout');
            }
            if ($method !== 'GET' || $i || (! in_array($code, [502, 503, 504], true) && $errno !== CURLE_COULDNT_CONNECT)) {
                throw new \RuntimeException('network');
            }
            usleep(100000);
        }
        throw new \RuntimeException('network');
    }

    protected function transfer(#[\SensitiveParameter] string $url, string $host, string $ip, #[\SensitiveParameter] array $lines, string $method, #[\SensitiveParameter] array $body, int $left): array
    {
        if (app()->runningUnitTests()) {
            throw new \LogicException('Transporte real bloqueado nos testes.');
        }
        $buffer = '';
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '', CURLOPT_RESOLVE => ["$host:443:$ip"], CURLOPT_HTTPHEADER => $lines, CURLOPT_TIMEOUT_MS => $left, CURLOPT_CONNECTTIMEOUT_MS => min(2500, $left), CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buffer) {
            if (strlen($buffer) + strlen($chunk) > 262144) {
                return 0;
            }
            $buffer .= $chunk;

            return strlen($chunk);
        }]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        }
        curl_exec($ch);
        $errno = curl_errno($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return [$errno, $code, $buffer];
    }
}
