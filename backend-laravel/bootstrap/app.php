<?php

use App\Http\Controllers\ChannelController;
use App\Http\Middleware\ChatOrigin;
use App\Http\Middleware\ProductionBoundary;
use App\Http\Middleware\TrustedEdge;
use App\Services\Channels\Channel;
use App\Services\Channels\ChannelCatalog;
use App\Services\Nexo;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::group(['prefix' => 'nexo'], function () {
                $channel = ChannelController::class;
                Route::get('chat.js', fn () => response()->file(resource_path('js/webchat.js'), ['Content-Type' => 'application/javascript; charset=utf-8', 'Cross-Origin-Resource-Policy' => 'cross-origin']))->middleware('throttle:180,1');
                Route::match(['options', 'post'], 'chat/{connector}', [$channel, 'chat'])->middleware([ChatOrigin::class, 'throttle:chat']);
                Route::match(['get', 'post'], 'instagram/{connector}', [$channel, 'instagram'])->middleware('throttle:wa-hook');
                Route::match(['get', 'post'], 'leadgen', [$channel, 'lead'])->middleware('throttle:180,1');
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(ProductionBoundary::class);
        $middleware->replace(TrustProxies::class, TrustedEdge::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (Throwable $e) {
            if (app()->isProduction()) {
                Log::error('nexo.exception', ['type' => $e::class, 'component' => basename($e->getFile()), 'line' => $e->getLine()]);

                return false;
            }
        });
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->is('nexo/*') || $request->expectsJson());
        $exceptions->respond(function ($response) {
            if ($response->getStatusCode() === 429) {
                if (! $response->headers->has('Retry-After')) {
                    $response->headers->set('Retry-After', '60');
                }
                Log::warning('nexo.rate_limited', ['route' => request()->route()?->uri(), 'client' => hash_hmac('sha256', (string) request()->ip(), (string) config('app.key'))]);
            }
            if (request()->is('api/whatsapp/webhook', 'nexo/instagram/*', 'nexo/leadgen', 'nexo/chat/*') && $response->getStatusCode() >= 400) {
                Log::warning('nexo.webhook.rejected', ['status' => $response->getStatusCode(), 'route' => request()->route()?->uri()]);
            }
            $channel = request()->attributes->get('verified_channel');
            if ($channel instanceof Channel && $response->getStatusCode() >= 500) {
                try {
                    (new ChannelCatalog(new Nexo($channel->scope)))->fault($channel, 'webhook');
                } catch (Throwable) {
                    Log::warning('nexo.webhook.diagnostic_unavailable');
                }
            }
            if ($response->getStatusCode() >= 500 && request()->is('api/whatsapp/webhook', 'nexo/instagram/*')) {
                $response = response()->json(['error' => 'Recepção temporariamente indisponível.'], 503, ['Retry-After' => '30']);
            } elseif ((app()->isProduction() || request()->is('nexo/chat/*')) && $response->getStatusCode() >= 500) {
                $response = response()->json(['error' => 'Erro interno.'], $response->getStatusCode(), ['Cache-Control' => 'no-store']);
            }
            if (request()->is('api/*') && $response->getStatusCode() >= 400 && method_exists($response, 'getData')) {
                $data = $response->getData(true);
                $data['error'] = $response->getStatusCode() === 500 ? 'Erro interno.' : ($data['message'] ?? 'Operação recusada.');
                $response->setData($data);
            }

            if (request()->is('nexo/chat/*') && $response->getStatusCode() >= 400) {
                $response->headers->add(request()->attributes->get('webchat_cors', []));
            }

            return $response;
        });
    })->create();
