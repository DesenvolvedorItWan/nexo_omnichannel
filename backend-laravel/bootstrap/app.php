<?php

use App\Http\Controllers\ChannelController;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::group(['prefix' => 'nexo', 'middleware' => ['throttle:180,1']], function () {
                $channel = ChannelController::class;
                Route::get('chat.js', fn () => response()->file(resource_path('js/webchat.js'), ['Content-Type' => 'application/javascript', 'Cross-Origin-Resource-Policy' => 'cross-origin']));
                Route::match(['options', 'post'], 'chat/{connector}', [$channel, 'chat']);
                Route::match(['get', 'post'], 'instagram/{connector}', [$channel, 'instagram']);
                Route::match(['get', 'post'], 'leadgen', [$channel, 'lead']);
            });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        if ($trusted = env('NEXO_TRUSTED_PROXIES')) {
            $middleware->trustProxies(at: array_map('trim', explode(',', $trusted)), headers: Request::HEADER_X_FORWARDED_PROTO);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*') || $request->is('nexo/*') || $request->expectsJson());
        $exceptions->respond(function ($response) {
            if (request()->is('api/*') && $response->getStatusCode() >= 400 && method_exists($response, 'getData')) {
                $data = $response->getData(true);
                $data['error'] = $response->getStatusCode() === 500 ? 'Erro interno.' : ($data['message'] ?? 'Operação recusada.');
                $response->setData($data);
            }

            return $response;
        });
    })->create();
