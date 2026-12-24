<?php

namespace Tests\Feature;

use App\Jobs\SendCampaign;
use App\Services\CampaignAudience;
use App\Services\CampaignDispatch;
use App\Services\Channels\ClaimResult;
use App\Services\Channels\Delivery;
use App\Services\Nexo;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

final class CampaignDispatchTest extends TestCase
{
    private Nexo $n;

    private Delivery $attempt;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        Queue::fake();
        config(['nexo.dispatch' => true, 'nexo.campaigns' => true, 'nexo.campaign_queue_limit' => 200]);
        $this->n = $n = new Nexo('uni');
        DB::table('nexo_rede_empresas')->insert(['id' => 'corp', 'nome' => 'Demo', 'status' => 'ativa']);
        DB::table('nexo_rede_unidades')->insert(['id' => 'uni', 'nome' => 'Lab', 'empresa_id' => 'corp', 'status' => 'ativa', 'principal' => 1]);
        $n->add('marketing_batches', ['id' => 'batch', 'service' => 's', 'state' => 'agendada', 'approved_by' => 'admin', 'draft' => '{}']);
        $n->add('painel_envios', ['id' => 'hsm_1', 'lote' => 'batch', 'contato' => 'c', 'numero' => 'line', 'setor' => 's', 'data' => '2020-01-01', 'status' => 'agendado']);
        $this->attempt = new Delivery($n, 'template', 'hsm_1', 'whatsapp', 'line');
    }

    private function row()
    {
        return $this->n->table('painel_envios')->where('id', 'hsm_1');
    }

    public function test_atomic_rollback_and_orphan_claim(): void
    {
        $armed = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$armed) {
            if ($armed && str_starts_with(strtolower($sql), 'update ') && str_contains($sql, 'nexo_painel_envios')) {
                $armed = false;
                $this->assertSame(1, $this->n->table('send_attempts')->count());
                throw new RuntimeException('crash');
            }
        });
        try {
            Delivery::scheduled($this->n, $this->row()->first(), null, false);
            $this->fail('Expected simulated crash');
        } catch (RuntimeException $e) {
            $this->assertSame('crash', $e->getMessage());
        }
        $this->assertSame(0, $this->n->table('send_attempts')->count());
        $this->assertSame(ClaimResult::Acquired, $this->attempt->claim());
        $this->assertSame(ClaimResult::InFlight, $this->attempt->claim());
        $this->assertSame(0, CampaignDispatch::pump());
        $this->artisan('nexo:campanhas-reconciliar')->expectsOutput('Corrigidos: 1')->assertSuccessful();
        $this->assertSame(0, CampaignDispatch::reconcile());
        $this->assertSame('revisar', $this->row()->value('status'));
        $this->assertSame(ClaimResult::Review, $this->attempt->claim());
        Http::assertNothingSent();
    }

    public function test_failure_callback_repairs_already_failed_attempt(): void
    {
        $this->attempt->claim();
        $this->attempt->failure(new RuntimeException('private'));
        $this->row()->update(['status' => 'processando', 'lease_until' => time() + 60]);
        $job = new SendCampaign('uni', 'hsm_1');
        $job->failed(new RuntimeException('private'));
        $job->failed(new RuntimeException('private'));
        $this->assertSame('revisar', $this->row()->value('status'));
        $this->assertStringNotContainsString('private', $this->n->table('send_attempts')->value('reason'));
        $this->assertSame(0, CampaignDispatch::pump());
    }

    public function test_backpressure_and_expired_unique_lock_do_not_republish(): void
    {
        for ($i = 0; $i < 1400; $i++) {
            Queue::pushOn('campaigns', new SendCampaign('other', 'hsm_'.$i));
        }
        $this->assertSame(1400, Queue::size('campaigns'));
        $this->assertSame(0, CampaignDispatch::pump());
        $this->assertSame('agendado', $this->row()->value('status'));
        config(['nexo.campaign_queue_limit' => 1401]);
        $this->assertSame(1, CampaignDispatch::pump());
        $old = Queue::pushed(SendCampaign::class)->last();
        Cache::lock(UniqueLock::getKey($old))->forceRelease();
        Queue::fake();
        $this->assertSame(0, CampaignDispatch::pump());
        $this->assertSame(0, CampaignDispatch::reconcile());
        $this->row()->update(['lease_until' => time() - 1]);
        $this->assertSame(1, CampaignDispatch::reconcile());
        $this->assertSame(0, CampaignDispatch::reconcile());
        $this->assertSame(1, CampaignDispatch::pump());
        $this->assertNotSame($old->token, $this->row()->value('queue_token'));
        $old->handle();
        $old->failed(new RuntimeException);
        $this->assertSame('enfileirado', $this->row()->value('status'));
        Http::assertNothingSent();
    }

    public function test_recover_confirmed_attempt_without_replay(): void
    {
        $this->attempt->claim();
        $this->n->table('send_attempts')->update(['status' => 'read', 'external_message_id' => 'abc']);
        $this->n->add('marketing_targets', ['batch' => 'batch', 'contact' => 'c', 'phone' => '5591999999999']);
        $this->assertSame(ClaimResult::Confirmed, $this->attempt->claim());
        $this->assertSame(1, CampaignDispatch::reconcile());
        $this->assertSame(0, CampaignDispatch::reconcile());
        $this->assertSame('Lida', $this->row()->value('status'));
        $this->assertSame(1, $this->n->table('marketing_receipts')->count());
        Http::assertNothingSent();
    }

    public function test_preserve_live_processing_then_quarantine_and_never_requeue(): void
    {
        $this->attempt->claim();
        $this->row()->update(['status' => 'processando', 'lease_until' => time() + 180]);
        $this->assertSame(0, CampaignDispatch::reconcile());
        $this->row()->update(['lease_until' => null]);
        $this->assertSame(1, CampaignDispatch::reconcile());
        $this->assertSame('revisar', $this->row()->value('status'));
        $this->assertSame(0, CampaignDispatch::pump());
        Http::assertNothingSent();
    }

    public function test_switch_off_releases_only_current_reservation(): void
    {
        $this->assertSame(1, CampaignDispatch::pump());
        config(['nexo.campaigns' => false]);
        Queue::pushed(SendCampaign::class)->first()->handle();
        $this->assertSame('agendado', $this->row()->value('status'));
        $this->assertNull($this->row()->value('queue_token'));
        $this->assertSame(0, CampaignDispatch::pump());
        Http::assertNothingSent();
    }

    public function test_orphan_without_batch_and_expired_reservation_with_marker_are_not_requeued(): void
    {
        $this->row()->update(['lote' => 'missing']);
        $this->assertSame(1, CampaignDispatch::reconcile());
        $this->assertSame('revisar', $this->row()->value('status'));
        $this->row()->update(['lote' => 'batch', 'status' => 'enfileirado', 'lease_until' => time() - 1]);
        $this->n->add('meta_tentativa', ['envio' => 'hsm_1', 'despachado' => 1, 'inicio' => now()->getTimestampMs()]);
        $this->assertSame(1, CampaignDispatch::reconcile());
        $this->assertSame('revisar', $this->row()->value('status'));
        $this->assertSame(0, CampaignDispatch::pump());
    }

    public function test_rollback_quarantines_published_jobs(): void
    {
        $this->assertSame(1, CampaignDispatch::pump());
        $migration = require database_path('migrations/2026_12_20_000011_campaign_reservations.php');
        $migration->down();
        $this->assertSame('revisar', $this->row()->value('status'));
        $migration->up();
        $this->assertNull($this->row()->value('queue_token'));
        $this->assertSame(0, CampaignDispatch::pump());
        Http::assertNothingSent();
    }

    public function test_repair_pages_and_bad_lease(): void
    {
        $rows = [];
        for ($i = 2; $i <= 211; $i++) {
            $rows[] = ['id' => 'hsm_'.$i, 'lote' => 'batch', 'contato' => 'c', 'numero' => 'line', 'setor' => 's', 'data' => '2020-01-01', 'status' => 'enfileirado', 'lease_until' => now()->timestamp - 1];
        }
        CampaignAudience::bulk($this->n, 'painel_envios', $rows);
        $this->row()->update(['lease_until' => now()->timestamp + 999999]);
        $this->assertSame(211, CampaignDispatch::reconcile());
        $this->assertSame(0, CampaignDispatch::reconcile());
        $this->assertSame(211, $this->n->table('painel_envios')->where('status', 'agendado')->whereNull('lease_until')->count());
        Http::assertNothingSent();
    }

    public function test_dispatch_exception_releases_token(): void
    {

        $mock = \Mockery::mock(Dispatcher::class);
        $mock->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('broker'));
        app()->instance(Dispatcher::class, $mock);
        $this->assertSame(0, CampaignDispatch::pump());
        $this->assertSame('agendado', $this->row()->value('status'));
        $this->assertNull($this->row()->value('queue_token'));
        $this->assertNull($this->row()->value('lease_until'));
        Http::assertNothingSent();
    }

    public function test_pause_cancel_and_missing_model(): void
    {
        $batch = $this->n->table('marketing_batches');
        $job = new SendCampaign('uni', 'hsm_1');
        $this->assertSame(1, $job->tries);
        foreach (['pausada' => 'agendado', 'agendada' => 'bloqueado', 'cancelada' => 'cancelado'] as $state => $expected) {
            $batch->update(['state' => $state, 'draft' => '{"native":true,"number":"line"}']);
            $this->row()->update(['status' => 'agendado']);
            $job->handle();
            $this->assertSame($expected, $this->row()->value('status'));
        }
        Http::assertNothingSent();
    }
}
