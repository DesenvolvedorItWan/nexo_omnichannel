<?php

namespace Tests\Feature;

use App\Http\Controllers\CampaignController;
use App\Http\Controllers\EstateController;
use App\Http\Controllers\InsightsController;
use App\Jobs\SendCampaign;
use App\Services\CampaignDispatch;
use App\Services\CampaignOrigin;
use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\Delivery;
use App\Services\Channels\WhatsAppReceipts;
use App\Services\Flows\FlowStore;
use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class MarketingTest extends TestCase
{
    #[TestWith([2])]
    #[TestWith([72])]
    #[TestWith([72, 'routeCX'])]
    #[TestWith([72, 'routeBDR'])]
    #[TestWith([72, 'routeSDR'])]
    #[TestWith([72, 'routeDisabled'])]
    #[TestWith([72, 'routeMissing'])]
    #[TestWith([72, 'routeExpired'])]
    #[TestWith([72, 'routeChannel'])]
    #[TestWith([72, 'routeQueue'])]
    #[TestWith([72, 'routeLost'])]
    #[TestWith([72, 'routeWaiting'])]
    #[TestWith([72, 'routeHuman'])]
    #[TestWith([72, 'routeService'])]
    #[TestWith([2, 'early'])]
    #[TestWith([2, 'clock'])]
    #[TestWith([2, 'persistence'])]
    #[TestWith([2, 'timeout'])]
    #[TestWith([2, 'revoked'])]
    public function test_estate_audience_schedule_and_opt_out(int $hours, string $scenario = 'normal'): void
    {

        DB::table('nexo_rede_empresas')->insert(['id' => 'corp', 'nome' => 'Demo', 'status' => 'ativa']);
        DB::table('nexo_rede_unidades')->insert(['id' => 'uni', 'nome' => 'Sede', 'empresa_id' => 'corp', 'status' => 'ativa', 'principal' => 1]);
        $n = new Nexo('uni');
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Comercial']);
        $n->add('contacts', ['id' => 'c', 'phone' => '5591999999999', 'setor_id' => 's', 'name' => 'Exemplo']);
        $req = function ($args = [], $method = 'POST') use ($n) {
            $r = Request::create('/api/admin/company/campaigns', $method, $args + ['unit' => 'uni']);
            $r->attributes->add(['nexo' => $n, 'actor' => (object) ['id' => 'admin', 'dono' => 1]]);

            return $r;
        };
        $estate = new EstateController;
        $p = $estate->save($req(['name' => 'Predio', 'phase' => 'Entregue']), 'projects')['id'];
        $estate->save($req(['project' => $p, 'number' => '102', 'status' => 'Vendida', 'price' => '400.56', 'owner' => 'c']), 'properties');
        $estate->save($req(['id' => 'c', 'interests' => [$p]]), 'clients');
        if (count($estate->index($req(), 'c')['properties']) !== 1) {
            throw new Exception('properties');
        }

        $insight = new InsightsController;
        $insight($req(['enabled' => true]));
        $insight($req(['from' => '2026-12-01', 'to' => '2026-12-21'], 'GET'));

        $camp = new CampaignController;
        $routing = str_starts_with($scenario, 'route');
        $binding = [];
        if ($routing) {
            $publish = function ($service, $name) use ($n) {
                $n->add('wa_setores', ['id' => $service, 'nome' => $name]);

                return (new FlowStore($n))->save('admin', ['name' => 'Fluxo '.$name, 'definition' => ['nodes' => [
                    ['id' => 'start_1', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'config' => []],
                    ['id' => 'svc_1', 'type' => 'handoff', 'position' => ['x' => 240, 'y' => 0], 'config' => ['service' => $service]],
                ], 'edges' => [['id' => 'e1', 'source' => 'start_1', 'source_port' => 'next', 'target' => 'svc_1']]]], null, 'publish')['id'];
            };
            $target = 'dest_'.substr($scenario, 5);
            $flow = $publish($target, substr($scenario, 5));
            $n->save('nx_channel_line', ['flow_id' => $publish('channel', 'Canal')]);
            if ($scenario === 'routeWaiting') {
                $waiting = (new FlowStore($n))->save('admin', ['name' => 'Canal em espera', 'definition' => ['nodes' => [
                    ['id' => 'start_1', 'type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'config' => []],
                    ['id' => 'wait_1', 'type' => 'wait', 'position' => ['x' => 150, 'y' => 0], 'config' => ['seconds' => 60]],
                    ['id' => 'end_1', 'type' => 'end', 'position' => ['x' => 300, 'y' => 0], 'config' => []],
                ], 'edges' => [
                    ['id' => 'e1', 'source' => 'start_1', 'source_port' => 'next', 'target' => 'wait_1'],
                    ['id' => 'e2', 'source' => 'wait_1', 'source_port' => 'next', 'target' => 'end_1'],
                ]]], null, 'publish')['id'];
                $n->save('nx_channel_line', ['flow_id' => $waiting]);
            }
            $binding = ['response_flow_id' => in_array($scenario, ['routeChannel', 'routeQueue']) ? null : $flow, 'fallback_service_id' => 's'];
            if ($scenario === 'routeQueue') {
                $n->save('nx_channel_line', []);
            }
        }
        $id = $camp($req(['name' => 'Convite', 'action' => 'createCampaign']))['id'];
        if ($scenario === 'routeCX') {
            $catalog = $camp($req(['catalog' => 1], 'GET'));
            $this->assertArrayNotHasKey('responseFlows', $catalog);
            $this->assertArrayNotHasKey('response_flow_id', (array) $catalog['campaigns']->sole());
            $options = $camp($req(['form' => 1], 'GET'));
            $this->assertSame([$target], collect($options['responseFlows'])->firstWhere('id', $flow)['services']);
            $this->assertTrue($options['fallbackServices']->contains('id', 's'));
            foreach ([['response_flow_id' => 'foreign'], ['fallback_service_id' => null], ['fallback_service_id' => 'foreign']] as $invalid) {
                try {
                    $camp($req(['action' => 'save', 'service' => 's', 'campaign' => $id, 'ids' => []] + $invalid + $binding));
                    $this->fail('Invalid route accepted');
                } catch (HttpExceptionInterface $error) {
                    $this->assertSame(422, $error->getStatusCode());
                }
            }
        }
        $camp($req(['action' => 'consent', 'service' => 's', 'contact' => 'c', 'phone' => '5591999999999', 'allowed' => true, 'source' => 'teste']));
        $this->assertSame('c', $camp($req(['service' => 's', 'code' => '1'], 'GET'))['people']->sole()['id']);
        $this->assertCount(0, $camp($req(['service' => 's', 'code' => '2'], 'GET'))['people']);
        $draft = ['action' => 'save', 'service' => 's', 'title' => 'Agenda', 'campaign' => $id, 'body' => 'Convite', 'skipOpen' => false, 'byCode' => true, 'codes' => ['1'], 'duplicate' => 'skip'];
        $batch = $camp($req($draft + $binding))['id'];
        $list = $camp($req(['service' => 's'], 'GET'));
        if ($list['batches'][0]['planned'] !== 1) {
            throw new Exception('batch');
        }

        if ($scenario === 'routeCX') {
            $other = $publish('dest_other', 'Outro');
            $second = $camp($req(['title' => 'Segundo', 'response_flow_id' => $other, 'fallback_service_id' => 's'] + $draft))['id'];
            $camp($req(['action' => 'editCampaign', 'name' => 'Convite editado', 'id' => $id, 'previous' => ['name' => 'Convite']]));
            $routes = collect($camp($req(['service' => 's'], 'GET'))['batches'])->pluck('response_flow_id', 'id');
            $this->assertSame($flow, $routes[$batch]);
            $this->assertSame($other, $routes[$second]);
        }
        config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://graph.facebook.com/*' => $scenario === 'timeout' ? Http::failedConnection() : Http::response(['messages' => [['id' => 'fake1']]])]);
        $n->add('wa_numeros', ['id' => 'line', 'ativo' => 1, 'nome' => 'Teste', 'provedor' => 'meta', 'atualizado_em' => 'x', 'config_json' => Crypt::encryptString(json_encode(['phoneNumberId' => '10', 'wabaId' => '111', 'appSecret' => 'test-secret', 'verifyToken' => 'ok', 'token' => 'fake']))]);
        $n->add('itwan_meta_catalog', ['number' => 'line', 'config_version' => 'x', 'models' => json_encode([['name' => 'convite', 'simple' => true, 'status' => 'APPROVED', 'language' => 'pt_BR', 'category' => 'MARKETING', 'body' => 'Convite']])]);
        $camp($req(['action' => 'save', 'id' => $batch, 'revision' => 1, 'service' => 's', 'title' => 'Agenda', 'campaign' => $id, 'body' => 'Convite', 'skipOpen' => false, 'ids' => ['c'], 'exportLog' => true, 'duplicate' => 'keep', 'copies' => ['c' => 2], 'number' => 'line', 'model' => 'convite', 'date' => now()->addDay()->toISOString()]));
        $camp($req(['action' => 'approve', 'id' => $batch, 'revision' => 2, 'service' => 's', 'confirm' => true, 'confirmCopies' => 2]));
        if ($scenario === 'routeCX') {
            foreach ([1, 3] as $revision) {
                try {
                    $camp($req(['id' => $batch, 'revision' => $revision, 'response_flow_id' => $other, 'fallback_service_id' => 's'] + $draft));
                    $this->fail('Stale or approved batch modified');
                } catch (HttpExceptionInterface $e) {
                    $this->assertSame(409, $e->getStatusCode());
                }
            }
            $this->assertSame($flow, $n->table('marketing_batches')->where('id', $batch)->value('response_flow_id'));
        }
        $items = $n->table('painel_envios')->pluck('id');
        $n->table('painel_envios')->where('lote', $batch)->update(['data' => '2024-01-01']);
        $catalog = new ChannelCatalog($n);
        $catalog->backfill();
        $n->table('wa_numeros')->where('id', 'line')->delete();
        $this->assertSame('line', $catalog->lines()->first()->id);
        $job = new SendCampaign('uni', $items[0]);
        config(['nexo.attribution_hours' => $hours, 'nexo.campaigns' => false]);
        $job->handle();
        config(['nexo.campaigns' => true, 'nexo.dispatch' => false]);
        $job->handle();
        Http::assertNothingSent();
        config(['nexo.dispatch' => true]);
        $row = $n->table('painel_envios')->where('id', $items[0]);
        if ($scenario === 'early') {
            (new WhatsAppReceipts)->delivery($n, 'line', ['id' => 'fake1', 'status' => 'read']);
            $job->handle();
            $job->handle();
            $this->assertSame('Lida', (clone $row)->value('status'));
            $this->assertSame('read', $n->table('send_attempts')->value('status'));
            Http::assertSentCount(1);

            return;
        }
        if ($scenario === 'revoked') {
            $n->table('itwan_meta_catalog')->update(['models' => '[]']);
            $job->handle();
            $this->assertSame(2, $n->table('painel_envios')->where('status', 'bloqueado')->count());
            Http::assertNothingSent();

            return;
        }
        if ($scenario === 'clock') {
            $batchRow = $n->table('marketing_batches')->where('id', $batch);
            $draft = json_decode((clone $batchRow)->value('draft'), true);
            $draft['shift'] = 'night';
            $batchRow->update(['draft' => json_encode($draft)]);
            $n->save('itwan_work_hours', [['id' => 'night', 'slots' => [['days' => [1], 'start' => '22:00', 'end' => '02:00']]]]);
            $this->travelTo(now()->parse('2026-12-22T02:30:00Z'));
            $n->save('nx_timezone', 'UTC');
            $job->handle();
            $this->assertSame('agendado', (clone $row)->value('status'));
            Http::assertNothingSent();
            $n->save('nx_timezone', 'America/Belem');
            $this->travelTo(now()->parse('2026-12-22T03:30:00Z'));
            $job->handle();
            $this->assertSame('Enviada', (clone $row)->value('status'));
            Http::assertSentCount(1);

            return;
        }
        if ($scenario === 'timeout') {
            $job->handle();
            $job->handle();
            $this->assertSame('revisar', (clone $row)->value('status'));
            $this->assertSame(1, $n->table('send_attempts')->count());

            return;
        }
        if ($scenario === 'persistence') {
            $armed = true;
            DB::connection()->beforeExecuting(function ($sql) use (&$armed) {
                if ($armed && str_contains($sql, 'marketing_receipts') && str_contains(strtolower($sql), 'insert')) {
                    $armed = false;
                    throw new \RuntimeException('write failure');
                }
            });
            try {
                $job->handle();
                $this->fail('Expected failure');
            } catch (\RuntimeException $e) {
                $this->assertFalse($armed);
            }
            $this->assertSame('fake1', $n->table('send_attempts')->value('external_message_id'));
            $this->assertSame(1, CampaignDispatch::reconcile());
            $this->assertSame(0, CampaignDispatch::reconcile());
            $job->handle();
            Http::assertSentCount(1);

            return;
        }
        $lock = Cache::lock('meta:receipt:'.Delivery::receiptKey($n, 'line', 'fake1'), 30);
        $this->assertTrue($lock->get());
        try {
            $job->handle();
            $this->assertSame('Enviada', $n->table('painel_envios')->where('id', $items[0])->value('status'));
        } finally {
            $lock->release();
        }
        $job->handle();
        $camp($req(['action' => 'consent', 'service' => 's', 'contact' => 'c', 'phone' => '5591999999999', 'allowed' => false, 'source' => 'teste']));
        (new SendCampaign('uni', $items[1]))->handle();
        Http::assertSentCount(1);
        if ($n->table('painel_envios')->where('id', $items[1])->value('status') !== 'bloqueado') {
            throw new Exception('Opt-out');
        }

        $this->assertSame('Enviada', $n->table('painel_envios')->where('id', $items[0])->value('status'));

        config(['nexo.campaigns' => false, 'nexo.dispatch' => false]);
        $send = $n->table('campaign_sends')->firstOrFail();
        $this->assertSame($hours * 3600, $send->expires_at - $send->started_at);
        $this->assertSame($id, $send->campaign_id);
        $attempt = $n->table('send_attempts')->where('local_id', $items[0])->firstOrFail();
        $receive = function ($event, $context, $at, $phone = '5591999999999') use ($n) {
            $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/Channels/whatsapp.json'), true);
            $value = &$data['entry'][0]['changes'][0]['value'];
            $value['metadata']['phone_number_id'] = '10';
            $msg = &$value['messages'][0];
            $msg['id'] = $event;
            $msg['from'] = $phone;
            $msg['timestamp'] = (string) $at;
            if ($context) {
                $msg['context'] = ['id' => $context];
            }
            $this->postJson('/api/whatsapp/webhook?u=uni', $data, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($data), 'test-secret')])->assertOk();

            return $n->table('messages')->where('external_message_id', $event)->firstOrFail();
        };
        $t = (int) $send->started_at;
        if ($routing) {
            if ($scenario === 'routeLost') {
                $n->table('marketing_batches')->where('id', $batch)->delete();
            }
            if ($scenario === 'routeDisabled') {
                $n->table('flows')->where('id', $flow)->update(['active' => 0]);
            }
            if ($scenario === 'routeService') {
                $n->save('nx_service_'.$target, ['active' => false]);
            }
            if ($scenario === 'routeHuman') {
                $prior = $receive('first', null, $t);
                $n->table('contacts')->where('id', $prior->contact_id)->update(['atendente_id' => 'assigned', 'setor_id' => 's']);
            }
            if ($scenario === 'routeWaiting') {
                $prior = $receive('first', null, $t);
                $this->assertSame('waiting', $n->table('flow_sessions')->sole()->status);
            }
            $ref = $scenario === 'routeMissing' ? null : 'fake1';
            if ($scenario === 'routeExpired') {
                $this->travel($hours)->hours();
                $t += $hours * 3600;
            }
            $reply = $receive('route-event', $ref, $t);
            $this->assertSame($reply->id, $receive('route-event', $ref, $t)->id);
            $expected = match ($scenario) {
                'routeDisabled', 'routeService', 'routeHuman', 'routeQueue' => 's',
                'routeMissing', 'routeExpired', 'routeChannel' => 'channel',
                default => $target,
            };
            $contact = $n->table('contacts')->where('id', $reply->contact_id)->firstOrFail();
            if ($scenario === 'routeLost') {
                $this->assertNotNull($contact->setor_id);
                $this->assertSame(1, $n->table('flow_traces')->where('event', 'campaign_missing_batch')->count());
            } else {
                $this->assertSame($expected, $contact->setor_id);
            }
            $this->assertSame(1, $n->table('atendimento_protocolos')->count());
            $this->assertSame(1, $n->table('messages')->where('external_message_id', 'route-event')->count());
            if (in_array($scenario, ['routeMissing', 'routeExpired'])) {
                $this->assertNull($reply->origin_send_id);
            } else {
                $this->assertSame($items[0], $reply->origin_send_id);
                $this->assertSame($id, $send->campaign_id);
                $this->assertSame($batch, $send->batch_id);
            }
            if ($scenario === 'routeHuman') {
                $this->assertSame($prior->protocolo_id, $reply->protocolo_id);
                $this->assertSame('assigned', $contact->atendente_id);
            }
            if ($scenario === 'routeWaiting') {
                $this->assertSame($prior->protocolo_id, $reply->protocolo_id);
                $this->assertSame(1, $n->table('flow_sessions')->where(['status' => 'interrupted', 'is_open' => 0])->whereNull('wait_until')->count());
            }
            if ($scenario !== 'routeLost' && $expected === $target) {
                $this->assertSame('handoff', $n->table('flow_sessions')->where('flow_id', $flow)->sole()->status);
            } elseif (in_array($scenario, ['routeDisabled', 'routeService'])) {
                $this->assertSame(1, $n->table('flow_traces')->where('event', 'campaign_invalid_flow')->count());
            }

            return;
        }
        $r = $receive('reply1', 'fake1', $t);
        $this->assertSame($items[0], $r->origin_send_id);
        $this->assertSame($r->id, $receive('reply1', 'fake1', $t)->id);
        $protocol = $n->table('atendimento_protocolos')->where('id', $r->protocolo_id);
        $this->assertSame($items[0], $protocol->value('origin_send_id'));
        $this->assertSame('missing_context', $receive('plain', null, $t)->attribution);
        $this->assertSame('unknown_context', $receive('wrong', 'fake1', $t, '5591888888888')->attribution);
        $copy = function ($unit, $external, $key) use ($send, $attempt) {
            $other = new Nexo($unit);
            $other->add('campaign_sends', ['scope_id' => $unit, 'send_id' => $key, 'batch_id' => 'other', 'campaign_id' => 'other'] + (array) $send);
            $other->add('send_attempts', ['scope_id' => $unit, 'created_at' => DB::raw('GETUTCDATE()'), 'updated_at' => DB::raw('GETUTCDATE()'), 'local_id' => $key, 'external_message_id' => $external] + (array) $attempt);
        };
        $copy('foreign', 'foreign-id', 'x');
        $this->assertSame('unknown_context', $receive('other', 'foreign-id', $t)->attribution);
        $copy('uni', 'fake2', 'y');
        $this->assertSame('ambiguous', $receive('multi', null, $t)->attribution);
        $this->assertSame('y', $receive('new', 'fake2', $t)->origin_send_id);
        $this->assertSame($items[0], $protocol->value('origin_send_id'));
        $this->assertSame('direct', $receive('second', 'fake1', $t)->attribution);
        $this->travel($hours)->hours();
        $this->assertSame('outside_window', $receive('late', 'fake1', $t + $hours * 3600)->attribution);
        (new WhatsAppReceipts)->delivery($n, 'line', ['id' => 'fake1', 'status' => 'read']);
        $report = fn () => $camp($req(['service' => 's'], 'GET'));
        $this->assertSame(1, $report()['batches'][0]['funnel']['active']);
        $protocol->update(['encerrado_em' => Nexo::now(), 'resultado' => 'Visita']);
        $data = $report();
        $f = $data['batches'][0]['funnel'];
        foreach (['sent', 'read', 'delivered', 'opened', 'closed', 'answeredSends'] as $metric) {
            $this->assertSame(1, $f[$metric], $metric);
        }
        $this->assertSame(2, $f['responses']);
        $this->assertEquals(100, $f['conversionRate']);
        $this->assertSame('Visita', $f['outcomes']->first()['name']);
        $this->assertSame(5, $data['attribution']['unattributed']);
        $this->assertSame(3, $data['attribution']['attributed']);
        $trace = $camp($req(['service' => 's', 'export' => $batch], 'GET'))['rows'];
        $this->assertCount(2, $trace);
        $this->assertSame('1', $trace->first()->protocolCode);
        $this->assertMatchesRegularExpression('/^[1-9][0-9]*$/', $trace->first()->contactCode);
        $this->assertSame('fake1', $trace->first()->hsm_id);
        $this->assertSame('Visita', $trace->first()->resultado);
        $this->assertSame($id, $trace->first()->campaign_id);
        $this->assertSame('Convite', CampaignOrigin::labels($n, collect([$r]))[$items[0]]['campaign']);
        $copy('uni', 'fake1', 'duplicate');
        $this->assertSame('ambiguous', $receive('conflict', 'fake1', $t)->attribution);
        $this->assertSame(2, $report()['batches'][0]['funnel']['responses']);
        Http::assertSentCount(1);
    }
}
