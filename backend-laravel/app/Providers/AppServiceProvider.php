<?php

namespace App\Providers;

use App\Services\SqlServerConnector;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Horizon;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind('db.connector.sqlsrv', SqlServerConnector::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->isProduction()) {
            config(['session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'lax', 'session.domain' => null, 'session.encrypt' => true]);
        }
        $limit = static fn (string $name, string $key) => Limit::perMinute(max(1, (int) config('nexo.limits.'.$name)))->by($name.':'.hash('sha256', $key));
        RateLimiter::for('panel', static function ($r) use ($limit) {
            $user = $r->session()->get('nexo_user');
            $key = $user ? 'actor:'.$user : 'ip:'.$r->ip();
            $limits = [$limit($r->isMethodSafe() ? 'panel_read' : 'panel_write', $key)];
            if (! $r->isMethodSafe() && ($r->is('api/admin/flows/asset', 'api/admin/flows/header', 'api/admin/company/meta/media') || $r->hasFile('sheet') || $r->has('dataUrl'))) {
                $limits[] = $limit('panel_upload', $key);
            }

            return $limits;
        });
        RateLimiter::for('wa-hook', fn ($r) => [
            $limit('hook_ip', $r->ip()),
            $limit('hook_invalid', $r->ip())->after(fn ($response) => in_array($response->getStatusCode(), [400, 403, 404, 422], true)),
        ]);
        RateLimiter::for('chat', fn ($r) => $limit('chat', $r->ip()));
        RateLimiter::for('password-change', fn ($r) => Limit::perMinute(5)->by('password-change:'.($r->session()->get('nexo_user') ?: 'ip:'.$r->ip())));
        RateLimiter::for('login-pair', fn ($r) => [
            $limit('login_ip', $r->ip()),
            $limit('login', $r->ip().'|'.strtolower(trim(is_string($r->input('email')) ? $r->input('email') : ''))),
        ]);
        RateLimiter::for('tenant-media', fn ($r) => [
            $limit('media_ip', $r->ip()),
            $limit('media', $r->route('unit')),
        ]);
        Event::listen(JobProcessed::class, function ($event) {
            if ($event->job->getQueue() === 'campaigns') {
                Cache::put('nexo:campaign-progress', now()->timestamp, 3600);
            }
        });
        Event::listen(QueueBusy::class, function ($event) {
            Log::warning('nexo.queue.busy', ['queue' => $event->queue, 'size' => $event->size]);
        });
        Event::listen(JobFailed::class, function ($event) {
            Log::error('nexo.queue.failed', ['queue' => $event->job->getQueue(), 'type' => $event->exception::class]);
        });
        if (class_exists(Horizon::class)) {
            // Horizon contains jobs across companies. Keep its browser dashboard private.
            Horizon::auth(fn () => false);
        }
    }
}
