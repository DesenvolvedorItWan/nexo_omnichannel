<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class TrustedEdge
{
    public function handle(Request $request, Closure $next)
    {
        $list = trim((string) config('nexo.proxies'));
        $ips = $list === '' ? [] : array_map('trim', explode(',', $list));
        foreach ($ips as $cidr) {
            $parts = explode('/', $cidr, 2);
            $ip = $parts[0];
            $max = str_contains($ip, ':') ? 128 : 32;
            $bits = $parts[1] ?? (string) $max;
            if (! filter_var($ip, FILTER_VALIDATE_IP) || ! ctype_digit($bits) || (int) $bits < 1 || (int) $bits > $max) {
                throw new \LogicException('NEXO_TRUSTED_PROXIES exige IP ou CIDR restrito.');
            }
        }
        $mask = 0;
        foreach (explode(',', config('nexo.forwarded')) as $field) {
            $mask |= match (trim($field)) {
                'for' => Request::HEADER_X_FORWARDED_FOR,
                'proto' => Request::HEADER_X_FORWARDED_PROTO,
                'port' => Request::HEADER_X_FORWARDED_PORT,
                default => throw new \LogicException('NEXO_TRUSTED_HEADERS inválido.'),
            };
        }
        Request::setTrustedProxies($ips, $mask);

        return $next($request);
    }
}
