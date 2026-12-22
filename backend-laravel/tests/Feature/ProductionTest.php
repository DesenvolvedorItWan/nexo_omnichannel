<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use App\Services\QueueWatch;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class ProductionTest extends TestCase
{
    public function test_production_requires_https_and_same_origin_for_writes(): void
    {
        $this->app['env'] = 'production';
        config(['app.url' => 'https://lab.invalid', 'app.debug' => false]);
        (new AppServiceProvider($this->app))->boot();
        $this->getJson('http://lab.invalid/api/auth/status')->assertForbidden();
        $this->getJson('https://other.invalid/api/auth/status')->assertForbidden();
        $response = $this->getJson('https://lab.invalid/api/auth/status')->assertOk()->assertHeader('Strict-Transport-Security');
        $cookie = collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === config('session.cookie'));
        $this->assertTrue(config('session.encrypt'));
        $this->assertTrue($cookie->isSecure() && $cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $url = 'https://lab.invalid/api/auth/login';
        $this->postJson($url, [])->assertForbidden();
        $this->postJson($url, [], ['Origin' => 'https://other.invalid'])->assertForbidden();
        $this->postJson($url, [], ['Origin' => 'https://lab.invalid'])->assertStatus(422);
        $this->postJson($url, [], ['Origin' => 'https://lab.invalid', 'Sec-Fetch-Site' => 'cross-site'])->assertForbidden();
    }

    public function test_disabled_staff_and_ungranted_unit_cannot_access_the_desk(): void
    {
        DB::table('nexo_auth_users')->insert(['id' => 'a', 'name' => 'Lab', 'email' => 'a@example.org', 'dono' => 0, 'ativo' => 1, 'role' => 'agent', 'password_hash' => 'unused']);
        $this->withSession(['nexo_user' => 'a']);
        $this->getJson('/api/admin/operations')->assertForbidden();
        $this->getJson('/api/conversas/painel', ['x-nexo-unidade' => 'foreign'])->assertForbidden();
        DB::table('nexo_auth_users')->where('id', 'a')->update(['ativo' => 0]);
        $this->getJson('/api/conversas/painel')->assertUnauthorized();
    }

    public function test_production_exception_never_reports_raw_message(): void
    {
        $this->app['env'] = 'production';
        Log::spy();
        report(new \RuntimeException('synthetic-private-data'));
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($event, $context) => $event === 'nexo.exception' && ! str_contains(json_encode($context), 'synthetic-private-data'));
    }

    public function test_canonical_health_and_ip_behind_explicit_proxy(): void
    {
        $this->app['env'] = 'production';
        config(['app.debug' => false, 'app.url' => 'https://lab.invalid', 'nexo.proxies' => '10.12.1.0/24']);
        Route::get('probe-ip', fn () => ['ip' => request()->ip()]);
        $h = ['X-Forwarded-For' => '192.0.2.50', 'X-Forwarded-Proto' => 'https'];
        $this->withServerVariables(['REMOTE_ADDR' => '10.12.1.3']);
        $this->getJson('http://lab.invalid/probe-ip', $h)->assertOk()->assertJsonPath('ip', '192.0.2.50');
        $this->getJson('http://else.invalid/probe-ip', $h)->assertForbidden();
        $this->getJson('http://lab.invalid/up', $h)->assertNotFound();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.4']);
        $this->getJson('http://lab.invalid/probe-ip', $h)->assertForbidden();
        $this->getJson('https://lab.invalid/probe-ip', $h)->assertOk()->assertJsonPath('ip', '192.0.2.4');
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->get('http://127.0.0.1/up')->assertOk();
        $this->get('http://127.0.0.1/up', $h)->assertNotFound();
        config(['nexo.proxies' => '*']);
        $this->getJson('http://lab.invalid/probe-ip', $h)->assertServerError();
    }

    public function test_login_buckets_and_alerts(): void
    {
        config(['nexo.limits.login' => 1, 'nexo.queue_stall' => 180, 'nexo.queue_peak' => 1800]);
        $url = '/api/auth/login';
        $this->postJson($url, ['email' => 'a@example.org'])->assertStatus(422);
        $this->postJson($url, ['email' => 'A@example.org'])->assertStatus(429)->assertHeader('Retry-After');
        $this->postJson($url, ['email' => 'b@example.org'])->assertStatus(422);
        $job = \Mockery::mock(Job::class);
        $job->shouldReceive('getQueue')->andReturn('campaigns');
        Log::spy();
        QueueWatch::check(1400, 1400);
        $this->travel(170)->seconds();
        event(new JobProcessed('redis', $job));
        $this->travel(15)->seconds();
        QueueWatch::check(1399, 1399);
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
        $this->travel(181)->seconds();
        QueueWatch::check(2, 2);
        Log::shouldHaveReceived('error')->once()->withArgs(fn ($e, $c) => $e === 'nexo.queue.stalled' && $c['size'] === 2);
        QueueWatch::check(0, 0);
        QueueWatch::check(1900, 1900);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($e, $c) => $e === 'nexo.queue.peak');
    }
}
