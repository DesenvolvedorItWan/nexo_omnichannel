<?php

namespace Tests\Feature;

use App\Http\Controllers\CampaignController;
use App\Http\Controllers\EstateController;
use App\Http\Controllers\InsightsController;
use App\Jobs\SendCampaign;
use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class MarketingTest extends TestCase
{
    public function test_estate_audience_schedule_and_opt_out(): void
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
        $batch = $camp($req(['action' => 'save', 'service' => 's', 'title' => 'Agenda', 'campaign' => $id, 'body' => 'Convite', 'skipOpen' => false, 'ids' => ['c'], 'duplicate' => 'skip']))['id'];
        $list = $camp($req(['service' => 's'], 'GET'));
        if ($list['batches'][0]['planned'] !== 1) {
            throw new Exception('batch');
        }

        config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
        Http::preventStrayRequests();
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'fake1']]])]);
        $n->add('wa_numeros', ['id' => 'line', 'ativo' => 1, 'nome' => 'Teste', 'provedor' => 'meta', 'atualizado_em' => 'x', 'config_json' => Crypt::encryptString(json_encode(['phoneNumberId' => '10', 'token' => 'fake']))]);
        $n->add('itwan_meta_catalog', ['number' => 'line', 'config_version' => 'x', 'models' => json_encode([['name' => 'convite', 'simple' => true, 'status' => 'APPROVED', 'language' => 'pt_BR', 'category' => 'MARKETING', 'body' => 'Convite']])]);
        $camp($req(['action' => 'save', 'id' => $batch, 'revision' => 1, 'service' => 's', 'title' => 'Agenda', 'campaign' => $id, 'body' => 'Convite', 'skipOpen' => false, 'ids' => ['c'], 'duplicate' => 'keep', 'copies' => ['c' => 2], 'number' => 'line', 'model' => 'convite', 'date' => now()->addDay()->toISOString()]));
        $camp($req(['action' => 'approve', 'id' => $batch, 'revision' => 2, 'service' => 's', 'confirm' => true, 'confirmCopies' => 2]));
        $items = $n->table('painel_envios')->pluck('id');
        $n->table('painel_envios')->where('lote', $batch)->update(['data' => '2024-01-01']);
        $job = new SendCampaign('uni', $items[0]);
        $job->handle();
        $job->handle();
        $camp($req(['action' => 'consent', 'service' => 's', 'contact' => 'c', 'phone' => '5591999999999', 'allowed' => false, 'source' => 'teste']));
        (new SendCampaign('uni', $items[1]))->handle();
        Http::assertSentCount(1);
        if ($n->table('painel_envios')->where('id', $items[1])->value('status') !== 'bloqueado') {
            throw new Exception('Opt-out');
        }

        $this->assertSame('Enviada', $n->table('painel_envios')->where('id', $items[0])->value('status'));
    }
}
