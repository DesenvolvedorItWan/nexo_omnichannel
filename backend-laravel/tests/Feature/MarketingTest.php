<?php

namespace Tests\Feature;

use App\Http\Controllers\CampaignController;
use App\Http\Controllers\EstateController;
use App\Http\Controllers\InsightsController;
use App\Jobs\SendCampaign;
use App\Services\CampaignOrigin;
use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\WhatsAppReceipts;
use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class MarketingTest extends TestCase
{
    #[TestWith([2])]
    #[TestWith([72])]
    public function test_estate_audience_schedule_and_opt_out(int $hours): void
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
        $id = $camp($req(['name' => 'Convite', 'action' => 'createCampaign']))['id'];
        $camp($req(['action' => 'consent', 'service' => 's', 'contact' => 'c', 'phone' => '5591999999999', 'allowed' => true, 'source' => 'teste']));
        $this->assertSame('c', $camp($req(['service' => 's', 'code' => '1'], 'GET'))['people']->sole()['id']);
        $this->assertCount(0, $camp($req(['service' => 's', 'code' => '2'], 'GET'))['people']);
        $batch = $camp($req(['action' => 'save', 'service' => 's', 'title' => 'Agenda', 'campaign' => $id, 'body' => 'Convite', 'skipOpen' => false, 'byCode' => true, 'codes' => ['1'], 'duplicate' => 'skip']))['id'];
        $list = $camp($req(['service' => 's'], 'GET'));
        if ($list['batches'][0]['planned'] !== 1) {
            throw new Exception('batch');
        }

        config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'fake1']]])]);
        $n->add('wa_numeros', ['id' => 'line', 'ativo' => 1, 'nome' => 'Teste', 'provedor' => 'meta', 'atualizado_em' => 'x', 'config_json' => Crypt::encryptString(json_encode(['phoneNumberId' => '10', 'wabaId' => '111', 'appSecret' => 'test-secret', 'verifyToken' => 'ok', 'token' => 'fake']))]);
        $n->add('itwan_meta_catalog', ['number' => 'line', 'config_version' => 'x', 'models' => json_encode([['name' => 'convite', 'simple' => true, 'status' => 'APPROVED', 'language' => 'pt_BR', 'category' => 'MARKETING', 'body' => 'Convite']])]);
        $camp($req(['action' => 'save', 'id' => $batch, 'revision' => 1, 'service' => 's', 'title' => 'Agenda', 'campaign' => $id, 'body' => 'Convite', 'skipOpen' => false, 'ids' => ['c'], 'exportLog' => true, 'duplicate' => 'keep', 'copies' => ['c' => 2], 'number' => 'line', 'model' => 'convite', 'date' => now()->addDay()->toISOString()]));
        $camp($req(['action' => 'approve', 'id' => $batch, 'revision' => 2, 'service' => 's', 'confirm' => true, 'confirmCopies' => 2]));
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
        $job->handle();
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
