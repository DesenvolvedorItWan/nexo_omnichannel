<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class ProductionBoundary
{
    public function handle(Request $request, Closure $next)
    {
        if (! app()->isProduction()) {
            return $next($request);
        }
        if ($request->is('up')) {
            if ($request->isMethod('GET') && $request->server('REMOTE_ADDR') === '127.0.0.1' && $request->header('Host') === '127.0.0.1' && ! $request->headers->has('X-Forwarded-For') && ! $request->headers->has('X-Forwarded-Proto') && ! config('app.debug')) {
                return $next($request);
            }

            return response('', 404);
        }
        if (! $request->isSecure() || rtrim(config('app.url'), '/') !== $request->getSchemeAndHttpHost() || config('app.debug')) {
            return response()->json(['error' => 'Acesso indisponível.'], 403, ['Cache-Control' => 'no-store']);
        }
        $response = $next($request);
        $response->headers->set('Strict-Transport-Security', 'max-age=31536000');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
