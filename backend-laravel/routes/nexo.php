<?php

use App\Http\Controllers\CampaignController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\DeskController;
use App\Http\Controllers\DeskOptionsController;
use App\Http\Controllers\EstateController;
use App\Http\Controllers\FlowController;
use App\Http\Controllers\InsightsController;
use App\Http\Controllers\MetaBusinessController;
use App\Http\Controllers\MetaCatalogController;
use App\Http\Controllers\NexoAuth;
use App\Http\Controllers\OperationsController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\SourcesController;
use App\Http\Controllers\TeamController;
use App\Http\Middleware\NexoSession;
use App\Services\Dialogflow;
use App\Services\Media;
use App\Services\Realtime;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

Route::middleware([EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class])->group(function () {
    Route::middleware(NexoSession::class)->prefix('auth')->group(function () {
        Route::get('status', [NexoAuth::class, 'status']);
        Route::post('login', [NexoAuth::class, 'login'])->middleware('throttle:login-pair');
        Route::post('logout', [NexoAuth::class, 'logout']);
    });
    Route::middleware([NexoSession::class.':platform', 'throttle:30,1'])->group(function () {
        Route::get('platform/meta/sdk', fn () => response()->file(resource_path('js/embedded-signup.js'), ['Content-Type' => 'application/javascript']));
        Route::get('platform/meta/signup', [MetaBusinessController::class, 'signup']);
        Route::match(['get', 'post'], 'platform/meta/{unitId}', [MetaBusinessController::class, 'platform']);
        Route::get('platform', [PlatformController::class, 'index']);
        Route::post('rede/empresas', [NexoAuth::class, 'company']);
        Route::post('platform/users', [PlatformController::class, 'create']);
        Route::patch('platform/users/{id}', [PlatformController::class, 'access']);
    });
    Route::middleware([NexoSession::class.':staff', 'throttle:panel'])->group(function () {
        Route::post('auth/password', [NexoAuth::class, 'changePassword'])->middleware('throttle:password-change');
        Route::match(['get', 'post'], 'conversas/views', [DeskController::class, 'views']);
        Route::get('conversas/indicadores', InsightsController::class);
        Route::match(['get', 'post'], 'conversas/campanhas', CampaignController::class);
        Route::post('conversas/bilhete', [Realtime::class, 'ticket']);
        Route::post('conversas/campanha', [DeskController::class, 'utility']);
        Route::post('conversas/agendamentos/{id}/cancelar', [DeskController::class, 'cancelUtility']);
        Route::post('conversas/contato', [DeskController::class, 'createContact']);
        Route::get('contacts/{id}/messages/protocolos', [DeskController::class, 'protocols']);
        Route::get('conversas/{id}/sienge', [SourcesController::class, 'sales'])->middleware('throttle:20,1');
        Route::get('conversas/{id}/ficha', [DeskController::class, 'file']);
        Route::get('conversas/gestao', [TeamController::class, 'supervision']);
        Route::get('desk-media/{unit}/{id}', [DeskController::class, 'attachment'])->middleware(['signed:relative', 'throttle:tenant-media'])->name('desk.attachment');
        Route::get('conversas/painel', [DeskController::class, 'panel']);
        Route::post('conversas/presenca', [DeskController::class, 'presence']);
        Route::match(['get', 'post'], 'conversas/equipe', [DeskController::class, 'team']);
        Route::get('contacts/{id}/messages', [DeskController::class, 'messages']);
        Route::post('contacts/{id}/{action}', [DeskController::class, 'change'])->whereIn('action', ['send', 'notas', 'automation', 'attachment']);
        Route::post('conversas/{id}/{action}', [DeskController::class, 'change'])->whereIn('action', ['atendimento', 'leitura', 'estado', 'digitacao']);
        Route::get('rede', [NexoAuth::class, 'network']);
        Route::post('rede/unidade-atual', function (Request $request) {
            $id = $request->input('unidadeId');
            abort_unless($request->attributes->get('units')->first(fn ($unit) => $unit->id === $id), 403);
            $request->session()->put('nexo_unit', $id);

            return ['ok' => true];
        });
    });
    Route::middleware([NexoSession::class.':admin', 'throttle:panel'])->group(function () {
        Route::get('admin/dialogflow', [Dialogflow::class, 'settings']);
        Route::post('admin/dialogflow', [Dialogflow::class, 'settings']);
        Route::get('admin/operations', OperationsController::class);
        Route::post('customers', [DeskController::class, 'customer']);
        Route::patch('admin/contact-labels/{id}', [DeskController::class, 'customer']);
        Route::patch('rede/empresas/{id}', [NexoAuth::class, 'company']);
        Route::prefix('admin/flows')->controller(FlowController::class)->group(function () {
            Route::get('/', 'index');
            Route::post('/', 'change');
            Route::post('connections', 'connection')->middleware('throttle:30,1');
            Route::put('globals', 'global');
            Route::post('asset', 'asset')->middleware('throttle:20,1');
            Route::put('source', 'source')->middleware('throttle:20,1');
            Route::post('header', 'header')->middleware('throttle:20,1');
            Route::post('validate', 'preview');
            Route::post('simulate', 'preview')->middleware('throttle:30,1');
            Route::get('{id}/versions', 'versions');
            Route::put('{id}', 'change');
            Route::post('{id}/{action}', 'change')->whereIn('action', ['publish', 'activate', 'deactivate', 'archive', 'duplicate']);
        });
        Route::match(['get', 'post'], 'admin/desk-options', DeskOptionsController::class);
        Route::post('admin/agents/revoke-sessions', [NexoAuth::class, 'revokeSessions'])->middleware('throttle:20,1');
        Route::get('admin/privacy', [PrivacyController::class, 'index']);
        Route::post('admin/privacy/preview', [PrivacyController::class, 'preview'])->middleware('throttle:20,1');
        Route::post('admin/privacy/policy', [PrivacyController::class, 'policy'])->middleware('throttle:5,1');
        Route::post('admin/privacy/apply', [PrivacyController::class, 'apply'])->middleware('throttle:5,1');
        Route::get('admin/agents', [TeamController::class, 'index']);
        Route::delete('admin/agents/services/{id}', [TeamController::class, 'removeService']);
        Route::get('admin/agents/services', [TeamController::class, 'index']);
        Route::post('admin/agents/{section}', [TeamController::class, 'update'])->whereIn('section', ['services', 'edit', 'shifts', 'profile']);
        Route::patch('conversas/{section}', [TeamController::class, 'update'])->whereIn('section', ['distribuicao', 'encerramento']);
        Route::post('admin/company/services', [TeamController::class, 'update'])->defaults('section', 'defaults');
    });
    Route::get('admin/agents/archive/{id?}', [DeskController::class, 'archive'])->middleware([NexoSession::class.':admin', 'throttle:panel']);
    Route::middleware([NexoSession::class.':admin', 'throttle:panel'])->prefix('admin/company')->group(function () {
        Route::get('/', [MetaBusinessController::class, 'company']);
        Route::post('preview', [SourcesController::class, 'preview'])->middleware('throttle:30,1');
        Route::post('import', [SourcesController::class, 'import']);
        Route::post('connectors', [MetaBusinessController::class, 'connector']);
        Route::get('estate', [EstateController::class, 'index']);
        Route::get('estate/clients/{id}', [EstateController::class, 'index']);
        Route::post('estate/{kind}', [EstateController::class, 'save'])->whereIn('kind', ['projects', 'properties', 'clients']);
        Route::match(['get', 'post'], 'insights', InsightsController::class);
        Route::match(['get', 'post'], 'campaigns', CampaignController::class);
        Route::get('business', [MetaBusinessController::class, 'snapshot']);
        Route::post('business', [MetaBusinessController::class, 'act'])->middleware('throttle:40,1');
        Route::post('meta/media/preview', [MetaCatalogController::class, 'preview'])->middleware('throttle:60,1');
        Route::post('meta/media', [MetaCatalogController::class, 'upload'])->middleware('throttle:10,1');
        Route::match(['get', 'post'], 'meta', MetaCatalogController::class);
    });
});

Route::get('hsm-media/{unit}/{token}/{kind}', [MetaCatalogController::class, 'download'])->name('hsm.download')->middleware(['signed:relative', 'throttle:60,1']);
Route::get('media/{unit}/{id}', [Media::class, 'download'])->name('attachment')->middleware(['signed:relative', 'throttle:tenant-media']);
Route::match(['get', 'post'], 'whatsapp/webhook', [ChannelController::class, 'whatsapp'])->middleware('throttle:wa-hook');
