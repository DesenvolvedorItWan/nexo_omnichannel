<?php

namespace Tests\Feature;

use App\Services\CampaignRouting;
use App\Services\Channels\Channel;
use App\Services\Channels\ChannelAdapter;
use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\InboundMessage;
use App\Services\Channels\WebchatAdapter;
use App\Services\Flows\Engine;
use App\Services\Flows\FlowStore;
use App\Services\Flows\Graph;
use App\Services\Flows\MenuMigration;
use App\Services\Flows\MenuUpgrade;
use App\Services\Flows\Runner;
use App\Services\Flows\Variables;
use App\Services\Inbox;
use App\Services\Nexo;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class FlowEngineTest extends TestCase
{
    private const BASE = '/api/admin/company';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
        foreach (['alpha', 'beta'] as $unit) {
            DB::table('nexo_rede_empresas')->insert(['id' => $unit, 'nome' => $unit, 'status' => 'ativa']);
            DB::table('nexo_rede_unidades')->insert(['id' => $unit, 'nome' => $unit, 'empresa_id' => $unit, 'status' => 'ativa', 'principal' => 1]);
        }
        DB::table('nexo_auth_users')->insert(['id' => 'owner', 'email' => 'owner@example.org', 'name' => 'Owner', 'admin_company_id' => 'alpha', 'dono' => 1, 'role' => 'admin', 'ativo' => 1, 'password_hash' => 'unused']);
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
    }

    private function payload(string $kind): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/Channels/'.$kind.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function signed(string $url, array $payload, string $secret = 'test-secret')
    {
        return $this->postJson($url, $payload, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($payload), $secret)]);
    }

    private function graph(array $types, array $paths = []): array
    {
        $nodes = $edges = [];
        $ids = array_keys($types);
        foreach ($types as $id => $args) {
            $i = count($nodes);
            $nodes[] = ['id' => $id, 'type' => $args[0], 'config' => $args[1] ?? [], 'position' => ['x' => $i, 'y' => 0]];
            foreach ($paths[$id] ?? (isset($ids[$i + 1]) ? ['next' => $ids[$i + 1]] : []) as $port => $target) {
                $edges[] = ['id' => 'e'.count($edges), 'source' => $id, 'source_port' => $port, 'target' => $target];
            }
        }

        return compact('nodes', 'edges');
    }

    public function test_internal_redirect_without_edge_resolves_alias_and_preserves_session(): void
    {
        $g = Graph::normalize($this->graph(['start_1' => ['start'], 'jump_1' => ['redirect', ['node_id' => '@target']], '@target' => ['message', ['text' => 'Destino']], 'end_1' => ['end']], ['jump_1' => []]));
        $this->assertCount(2, $g['edges']);
        $this->assertSame('msg_1', $g['nodes'][1]['config']['node_id']);
        $s = (object) ['steps' => 0, 'status' => 'running', 'flow_version_id' => 'v1'];
        $runner = new Runner(new Nexo('alpha'), $s, [], $g);
        $events = $runner->run();
        $this->assertSame(['Destino'], array_column($events, 'text'));
        $this->assertSame('v1', $s->flow_version_id);
        $this->assertSame('ended', $s->status);
        Http::assertNothingSent();
    }

    public function test_invalid_redirects_and_indirect_cycles_are_rejected(): void
    {
        foreach ([[], ['node_id' => 'start_1'], ['node_id' => 'jump_1'], ['node_id' => 'unknown'], ['node_id' => 'end_1', 'flow_id' => 'other']] as $config) {
            $g = $this->graph(['start_1' => ['start'], 'jump_1' => ['redirect', $config], 'end_1' => ['end']], ['jump_1' => []]);
            $this->postJson('/api/admin/flows/validate', ['definition' => $g])->assertUnprocessable();
        }
        $loop = $this->graph(['start_1' => ['start'], 'jump_1' => ['redirect', ['node_id' => 'jump_2']], 'jump_2' => ['redirect', ['node_id' => 'jump_1']]], ['jump_1' => [], 'jump_2' => []]);
        $this->postJson('/api/admin/flows/validate', ['definition' => $loop])->assertUnprocessable();
    }

    private function menu(): array
    {
        return $this->graph(['start_1' => ['start'], 'ura_1' => ['ura', ['text' => 'Oi {#nome}', 'options' => ['1', '2'], 'timeout' => 20, 'retries' => 1]], 'svc_1' => ['handoff', ['service' => 's', 'away' => 'Fora do horário']], 'finish_1' => ['finish'], 'end_1' => ['end']], ['ura_1' => ['option_1' => 'svc_1', 'option_2' => 'finish_1', 'timeout' => 'end_1', 'invalid' => 'svc_1'], 'svc_1' => [], 'finish_1' => []]);
    }

    private function bindFlow(array $g): array
    {
        $n = new Nexo('alpha');
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Relacionamento']);
        $v = $this->postJson('/api/admin/flows', ['name' => 'Boas-vindas', 'definition' => $g])->assertOk()->json();
        $v = $this->postJson('/api/admin/flows/'.$v['id'].'/publish')->assertOk()->json();
        $line = $this->postJson(self::BASE.'/business', ['action' => 'line', 'active' => true, 'unit' => 'alpha', 'phone' => '222', 'waba' => '111', 'name' => 'Linha', 'token' => 'fake', 'secret' => 'test-secret', 'auto' => false, 'flow_id' => $v['id']])->assertOk()->json('id');

        return [$n, $v, $line];
    }

    private function inbound(string $id, string $body, string $phone = '5591999999999'): void
    {
        $payload = $this->payload('whatsapp');
        $msg = &$payload['entry'][0]['changes'][0]['value']['messages'][0];
        $msg['id'] = $id;
        $msg['text']['body'] = $body;
        $msg['from'] = $phone;
        $this->signed('/api/whatsapp/webhook?u=alpha', $payload)->assertOk();
    }

    public function test_same_campaign_routes_each_send_by_batch_and_keeps_its_queue_after_wait(): void
    {
        [$n,$channel] = $this->bindFlow($this->menu());
        $this->deleteJson('/api/admin/agents/services/s?unit=alpha')->assertConflict();
        $store = new FlowStore($n);
        $engine = new Engine($n);
        $router = new CampaignRouting($n);
        foreach (['one', 'two'] as $i => $dest) {
            $n->add('wa_setores', ['id' => $dest, 'nome' => 'Fila '.$dest]);
            $graph = $this->graph(['start_1' => ['start'], 'wait_1' => ['wait', ['seconds' => 10]], 'end_1' => ['end']]);
            $flow = $store->save('owner', ['name' => 'Resposta '.$dest, 'definition' => $graph], null, 'publish')['id'];
            $n->add('marketing_batches', ['id' => $dest, 'service' => 's', 'state' => 'agendada', 'revision' => 2, 'draft' => json_encode(['campaign' => 'shared']), 'response_flow_id' => $flow, 'fallback_service_id' => $dest]);
            $n->add('campaign_sends', ['send_id' => 'send'.$i, 'batch_id' => $dest, 'campaign_id' => 'shared', 'campaign_name' => 'Convite', 'batch_name' => $dest, 'template_name' => 'invite', 'channel_binding' => 'test', 'started_at' => 1, 'expires_at' => 2]);
            $phone = '559199999999'.$i;
            $this->inbound('hello'.$i, 'Oi', $phone);
            $cid = $n->table('contacts')->where('phone', $phone)->value('id');
            $pid = $n->table('atendimento_protocolos')->where('contact_id', $cid)->value('id');
            $router->start($engine, 'send'.$i, $cid, $pid, 'reply'.$i, 'Sim', $channel['id'], 's');
            $session = $n->table('flow_sessions')->where(['protocol_id' => $pid, 'is_open' => 1])->sole();
            $this->assertSame($flow, $session->flow_id);
            $this->assertSame($dest, $session->fallback_service_id);
            $this->travel(15)->seconds();
            $this->assertTrue($engine->resume($pid));
            $this->assertSame($dest, $n->table('contacts')->where('id', $cid)->value('setor_id'));
        }
        Http::assertNothingSent();
    }

    public function test_pinned_handoff_duplicate_isolation_and_inactive_fallback(): void
    {
        [$n,$v] = $this->bindFlow($this->menu());
        $n->save('nx_default_shift', '');
        $this->inbound('m1', 'Oi');
        $this->inbound('m1', 'Oi');
        $this->assertSame(1, $n->table('flow_inputs')->count());
        $url = '/api/admin/flows/'.$v['id'];
        DB::table('nexo_auth_users')->insert(['id' => 'other-admin', 'email' => 'beta@example.org', 'admin_company_id' => 'beta', 'ativo' => 1, 'dono' => 1, 'password_hash' => 'unused', 'role' => 'admin', 'name' => 'Beta']);
        $this->withSession(['nexo_user' => 'other-admin', 'nexo_unit' => 'beta']);
        $this->getJson($url.'/versions', ['x-nexo-unidade' => 'beta'])->assertNotFound();
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
        $this->assertNull((new FlowStore(new Nexo('beta')))->active($v['id']));
        $this->putJson($url, ['definition' => $this->graph(['start_1' => ['start'], 'finish_1' => ['finish']])])->assertOk();
        $this->postJson($url.'/publish')->assertOk();
        $this->postJson($url.'/deactivate')->assertOk();
        $this->inbound('m2', '1');
        $s = $n->table('flow_sessions')->sole();
        $this->assertSame('handoff', $s->status);
        $this->assertSame($v['version_id'], $s->flow_version_id);
        $record = json_decode(Crypt::decryptString($s->handoff_json), true);
        $this->assertSame('svc_1', $record['node']);
        $this->assertSame('1', $record['variables']['opcao']);
        $this->assertFalse($record['open']);
        $this->assertSame('s', $record['queue']);
        $this->assertTrue($n->table('messages')->where('body', 'Fora do horário')->exists());
        $this->inbound('m3', '1', '5591999999998');
        $this->assertSame(2, $n->table('contacts')->where('setor_id', 's')->count());
        $this->assertSame(1, $n->table('flow_sessions')->count());
        $this->postJson($url.'/activate')->assertOk();
        $this->postJson($url.'/duplicate')->assertOk();
        $this->postJson($url.'/archive')->assertOk();
        Http::assertNothingSent();
    }

    public function test_invalid_option_timeout_wait_resume_finish_and_loop(): void
    {
        [$n,$v] = $this->bindFlow($this->menu());
        $this->inbound('first', 'hello');
        $this->inbound('second', 'invalid');
        $this->assertEquals(1, $n->table('flow_sessions')->value('attempts'));
        $this->inbound('third', 'invalid');
        $this->assertSame('handoff', $n->table('flow_sessions')->value('status'));
        $this->inbound('fourth', 'hello', '5591999999998');
        $this->travel(25)->seconds();
        $this->artisan('nexo:flows-resume')->assertSuccessful();
        $this->assertSame(1, $n->table('flow_sessions')->where('status', 'ended')->count());
        $this->assertSame('s', $n->table('contacts')->where('phone', '5591999999998')->value('setor_id'));
        $store = new FlowStore($n);
        $store->save('owner', ['definition' => $this->graph(['start_1' => ['start'], 'wait_1' => ['wait', ['seconds' => 10]], 'finish_1' => ['finish']])], $v['id'], 'publish');
        $this->inbound('fifth', 'hello', '5591999999997');
        $engine = new Engine($n);
        $pid = $n->table('flow_sessions')->where('status', 'waiting')->value('protocol_id');
        $this->assertFalse($engine->resume($pid));
        $this->travel(15)->seconds();
        $this->assertTrue($engine->resume($pid));
        $this->assertFalse($engine->resume($pid));
        $this->assertNotNull($n->table('atendimento_protocolos')->where('id', $pid)->value('encerrado_em'));
        $store->save('owner', ['definition' => $this->graph(['start_1' => ['start'], 'dec_1' => ['decision', ['variable' => 'entrada', 'operator' => 'eq', 'value' => 'hello']], 'end_2' => ['end']], ['dec_1' => ['yes' => 'dec_1', 'else' => 'end_2']])], $v['id'], 'publish');
        $this->inbound('sixth', 'hello', '5591999999996');
        $this->assertSame(1, $n->table('flow_sessions')->where('status', 'failed')->count());
        $this->assertSame(3, $n->table('contacts')->where('setor_id', 's')->count());
    }

    public function test_schema_ids_expressions_and_simulation(): void
    {
        $this->assertSame('R$ 1.234,50 ANA Ana Silva 01/02/2026 123.456.789-01 12.345.678/0001-90', Variables::render('{#n|MONEY} {#a|UPPER} {#b|LOWER|UCWORDS} {#d|DATE} {#cpf|CPF} {#cnpj|CNPJ} {#ausente}', ['n' => '1234.50', 'a' => ' ana ', 'b' => 'ANA SILVA', 'd' => '2026-02-01', 'cpf' => '12345678901', 'cnpj' => '12345678000190']));
        $this->assertSame('6 2.34 2026 Teste', Variables::render('{$CALC({#a} * 3)} {$TRUNC(2.349,2)} {$DATE(2026-01-01,Y)} {#x|UCFIRST}', ['a' => '2', 'x' => 'teste']));
        $g = $this->menu();
        $url = '/api/admin/flows/';
        $this->postJson($url.'validate', ['definition' => $g])->assertStatus(422);
        $n = new Nexo('alpha');
        $n->add('wa_setores', ['id' => 's', 'nome' => 'CX']);
        $this->postJson($url.'validate', ['definition' => $g])->assertOk();
        foreach ([['nodes', 0, 'type', 'python'], ['nodes', 1, 'id', 'start_1'], ['edges', 0, 'target', 'absent'], ['edges', 0, 'source_port', 'invalid']] as [$part,$i,$key,$bad]) {
            $copy = $g;
            $copy[$part][$i][$key] = $bad;
            $this->postJson($url.'validate', ['definition' => $copy])->assertStatus(422);
        }
        $this->postJson($url.'simulate', ['definition' => $g, 'inputs' => ['2']])->assertOk()->assertJsonPath('state.status', 'finished');
        $this->assertSame(0, $n->table('flow_sessions')->count());
        $before = Graph::normalize($this->graph(['@start' => ['start'], '@a' => ['end']]));
        $deleted = Graph::normalize($this->graph(['start_1' => ['start']]), false, $before);
        $after = Graph::normalize($this->graph(['start_1' => ['start'], '@b' => ['end']]), true, $deleted);
        $this->assertSame('end_2', $after['nodes'][1]['id']);
        $this->expectException(HttpExceptionInterface::class);
        Variables::render('{$CALC(system(1))}', []);
    }

    public function test_branches_delay_redirect_globals_groups_and_redirect(): void
    {
        $n = new Nexo('alpha');
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Relacionamento']);
        (new FlowStore($n))->save('owner', ['name' => 'Destino', 'definition' => $this->menu()], null, 'publish');
        $destination = $n->table('flows')->sole();
        $url = '/api/admin/flows/';
        $this->putJson($url.'globals', ['name' => 'destino', 'type' => 'flow', 'value' => $destination->id])->assertOk();
        $this->putJson($url.'globals', ['name' => 'empresa', 'type' => 'text', 'value' => ' Nexo '])->assertOk();
        $this->assertStringNotContainsString('Nexo', $n->table('flow_global_variables')->where('name', 'empresa')->value('value'));
        $g = $this->graph(['start_1' => ['start'], 'set_1' => ['set', ['variable' => 'a', 'value' => '{#empresa|UPPER}']], 'dec_1' => ['decision', ['variable' => 'a', 'operator' => 'eq', 'value' => 'NEXO']], 'hours_1' => ['hours'], 'msg_1' => ['message', ['text' => '{#a}', 'delay' => 3, 'mode' => 'voice', 'retention' => true]], 'jump_1' => ['redirect', ['variable' => 'destino']], 'jump_2' => ['redirect', ['flow_id' => $destination->id]], 'end_1' => ['end']], ['dec_1' => ['yes' => 'hours_1', 'else' => 'end_1'], 'hours_1' => ['inside' => 'jump_2', 'outside' => 'msg_1'], 'jump_1' => [], 'jump_2' => []]);
        $g['groups'] = [['id' => 'g1', 'title' => 'Grupo', 'node_ids' => ['hours_1', 'msg_1']]];
        $this->postJson($url.'simulate', ['definition' => $g, 'inputs' => [null]])->assertOk()->assertJsonPath('state.status', 'menu')->assertJsonFragment(['text' => 'NEXO']);
        $n->save('itwan_work_hours', [['id' => 'full', 'slots' => [['days' => [0, 1, 2, 3, 4, 5, 6], 'start' => '00:00', 'end' => '24:00']]]]);
        $n->save('nx_default_shift', 'full');
        $this->postJson($url.'simulate', ['definition' => $g, 'inputs' => ['1']])->assertOk()->assertJsonPath('state.status', 'handoff');
        $g['nodes'][2]['config']['value'] = 'other';
        $this->postJson($url.'simulate', ['definition' => $g])->assertOk()->assertJsonPath('state.status', 'ended');
        $this->assertSame(0, $n->table('messages')->count());
    }

    public function test_social_channels_utility_template_and_rejected_bindings(): void
    {
        [$n,$v,$line] = $this->bindFlow($this->graph(['start_1' => ['start'], 'msg_1' => ['message', ['text' => 'Olá {#primeiro_nome} {#protocolo}', 'hsm' => 'aviso', 'force' => false]], 'end_1' => ['end']]));
        $catalog = new ChannelCatalog($n);
        foreach (['instagram' => '12345', 'webchat' => 'https://example.org'] as $type => $ref) {
            $data = ['name' => 'Teste', 'type' => $type, 'active' => true, 'ref' => $ref];
            $this->postJson(self::BASE.'/connectors', $data + ['flow_id' => 'foreign'])->assertStatus(422);
            $id = $this->postJson(self::BASE.'/connectors', $data + ['flow_id' => $v['id']])->assertOk()->json('id');
            $channel = $catalog->find($type, $id);
            $this->assertSame($v['id'], $channel->settings['flow_id']);
            (new Inbox($n))->accept(new InboundMessage($channel, 'visitor', 'event', 'oi', 'Ana Souza'));
            $this->assertTrue($n->table('messages')->where('channel_id', $id)->where('body', 'like', 'Olá Ana%')->exists());
        }
        $version = $n->table('wa_numeros')->where('id', $line)->value('atualizado_em');
        $n->add('itwan_meta_catalog', ['number' => $line, 'config_version' => $version, 'models' => json_encode([['name' => 'aviso', 'status' => 'APPROVED', 'category' => 'UTILITY', 'language' => 'pt_BR', 'simple' => true, 'body' => 'Aviso']])]);
        $g = $v['definition'];
        $g['nodes'][1]['config']['force'] = true;
        (new FlowStore($n))->save('owner', ['definition' => $g], $v['id'], 'publish');
        $this->inbound('hsm', 'oi');
        $this->assertTrue($n->table('messages')->where('channel_id', $line)->where('meta_json', 'like', '%flow_hsm%')->exists());
        $n->table('itwan_meta_catalog')->update(['models' => '[]']);
        $this->inbound('hsm2', 'oi', '5591999999998');
        $this->assertSame(1, $n->table('flow_sessions')->where('status', 'failed')->count());
        Http::assertNothingSent();
    }

    public function test_resume_policy_and_redirect_switch(): void
    {
        [$n] = $this->bindFlow($this->menu());
        $this->inbound('a', 'oi');
        $this->inbound('b', '1');
        $pid = $n->table('atendimento_protocolos')->value('id');
        foreach (['keep', 'agent', 'offline', 'queue', 'flow'] as $policy) {
            $n->save('nx_service_s', ['resume' => $policy]);
            $n->put('painel_estado', ['protocolo' => $pid], ['pendente' => 1]);
            $n->table('contacts')->update(['atendente_id' => 'owner']);
            $this->inbound('event-'.$policy, 'oi');
            $this->assertSame($policy === 'keep', (bool) $n->table('painel_estado')->value('pendente'));
            $this->assertSame(in_array($policy, ['keep', 'agent']) ? 'owner' : null, $n->table('contacts')->value('atendente_id'));
        }
        $this->assertSame(1, $n->table('flow_sessions')->where('is_open', 1)->count());
        $this->assertSame(2, $n->table('flow_sessions')->count());
        $this->postJson(self::BASE.'/business', ['action' => 'line', 'active' => true, 'unit' => 'alpha', 'phone' => '333', 'waba' => '111', 'name' => 'Sem fluxo', 'token' => 'fake', 'secret' => 'test-secret', 'auto' => true])->assertOk();
        $line = (new ChannelCatalog($n))->all('whatsapp')->first(fn ($ch) => $ch->name === 'Sem fluxo');
        $inbox = new Inbox($n);
        $inbox->accept(new InboundMessage($line, '5591990000001', 'fallback', 'oi'));
        $this->assertSame('s', $n->table('contacts')->where('phone', '5591990000001')->value('setor_id'));
        $this->assertSame(2, $n->table('flow_sessions')->count());
        DB::table('nexo_auth_users')->where('id', 'owner')->update(['dono' => 0]);
        $this->getJson('/api/admin/flows')->assertUnauthorized();
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
        $this->getJson('/api/admin/flows')->assertForbidden();
    }

    public function test_agent_capacity_and_reversible_migration(): void
    {
        $n = new Nexo('alpha');
        $n->add('wa_setor_membros', ['setor_id' => 's', 'user_id' => 'owner']);
        $n->add('wa_presenca', ['user_id' => 'owner', 'disponivel' => 1, 'visto_em' => Nexo::now()]);
        DB::table('nexo_rede_cargos')->insert(['id' => 'agent', 'permissoes_json' => json_encode(['especiais' => ['painel_agente']])]);
        DB::table('nexo_rede_acessos')->insert(['user_id' => 'owner', 'tipo' => 'unidade', 'alvo_id' => 'alpha', 'cargo_id' => 'agent']);
        $n->save('atendimento_distribuicao', ['ligada' => true]);
        $n->save('itwan_agent_owner', ['inbound' => 1]);
        $n->save('itwan_work_hours', [['id' => 'full', 'slots' => [['days' => [0, 1, 2, 3, 4, 5, 6], 'start' => '00:00', 'end' => '24:00']]]]);
        $n->save('nx_default_shift', 'full');
        $this->bindFlow($this->graph(['start_1' => ['start'], 'svc_1' => ['handoff', ['service' => 's', 'agent' => 'owner']]]));
        $this->inbound('capacity1', 'Oi');
        $this->assertSame('owner', $n->table('contacts')->value('atendente_id'));
        $this->inbound('capacity2', 'Oi', '5591999999998');
        $queued = $n->table('contacts')->where('phone', '5591999999998')->first();
        $this->assertNull($queued->atendente_id);
        $this->assertSame('s', $queued->setor_id);
        $migration = require database_path('migrations/2026_12_22_000014_flows.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('nexo_flow_sessions'));
        $migration->up();
        $this->assertSame(0, $n->table('flow_sessions')->count());
        $this->assertSame(2, $n->table('atendimento_protocolos')->count());
    }

    public function test_editor_revision_restore_usage_and_graph_guards(): void
    {
        $url = '/api/admin/flows';
        [$n,$v] = $this->bindFlow($this->menu());
        $this->getJson($url)->assertOk()->assertJsonPath('flows.0.channels.0', 'Linha');
        $uri = $url.'/'.$v['id'];
        $draft = $this->putJson($uri, ['revision' => $v['version'], 'definition' => $this->graph(['start_1' => ['start'], 'msg_1' => ['message']])])->assertOk()->json();
        $this->putJson($uri, ['revision' => $v['version'], 'name' => 'Conflict'])->assertStatus(409);
        $this->postJson($uri.'/publish', ['revision' => $draft['version']])->assertStatus(422);
        $this->putJson($uri, ['restore' => $v['version_id'], 'revision' => $draft['version']])->assertOk()->assertJsonPath('definition.nodes.1.id', 'ura_1');
        $this->assertSame($v['version_id'], $n->table('flows')->value('current_version_id'));
        $this->postJson($url.'/validate', ['definition' => $this->graph(['start_1' => ['start'], 'wait_1' => ['wait', ['seconds' => 0]]], ['wait_1' => ['next' => 'wait_1']])])->assertStatus(422);
        $this->postJson($url.'/validate', ['definition' => $this->graph(['start_1' => ['start'], 'msg_1' => ['message', ['text' => '{#ausente}']], 'end_1' => ['end']])])->assertStatus(422);
        $g = $this->menu();
        $g['groups'] = [['id' => 'grp', 'node_ids' => ['ura_1'], 'title' => 'Opções', 'x' => 1, 'y' => 2, 'width' => 400, 'height' => 500, 'rotation' => 20, 'locked' => false]];
        $g['nodes'][1]['config']['details'] = [['id' => 'a', 'description' => 'Vendas', 'synonyms' => 'imóvel'], ['id' => 'b', 'description' => 'Suporte', 'synonyms' => 'ajuda']];
        $this->postJson($url.'/simulate', ['definition' => $g, 'inputs' => ['imóvel']])->assertOk()->assertJsonPath('state.status', 'handoff')->assertJsonPath('variables.opcao', '1');
        $g['nodes'][1]['config']['details'][1]['synonyms'] = 'imóvel';
        $this->postJson($url.'/validate', ['definition' => $g])->assertStatus(422);
        $this->postJson(self::BASE.'/connectors', ['name' => 'Site', 'type' => 'webchat', 'active' => true, 'ref' => 'https://example.org', 'destination' => 'flow'])->assertStatus(422);
        $this->putJson($url.'/globals', ['name' => '_bad', 'value' => 'invalid', 'type' => 'text'])->assertStatus(422);
    }

    public function test_header_buttons_and_note_on_published_menu(): void
    {
        Storage::fake('local');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $this->postJson('/api/admin/flows/header', ['file' => base64_encode('<svg/>')])->assertStatus(422);
        $key = $this->postJson('/api/admin/flows/header', ['file' => base64_encode($png)])->assertOk()->json('header');
        $g = $this->menu();
        $g['nodes'][1]['config'] += ['header' => $key, 'filename' => 'banner.png', 'display' => 'buttons'];
        $g['groups'] = [['id' => 'note1', 'title' => 'Nota', 'note' => 'Orientação', 'x' => 8, 'y' => 2, 'width' => 220, 'height' => 150, 'node_ids' => []]];
        [$n] = $this->bindFlow($g);
        $this->inbound('header', 'oi');
        $this->assertSame(1, $n->table('media')->count());
        $this->assertTrue($n->table('messages')->where('meta_json', 'like', '%flow_buttons%')->exists());
        Http::assertNothingSent();
    }

    public function test_menu_upgrade_and_channel_migration(): void
    {
        $n = new Nexo('alpha');
        $store = new FlowStore($n);
        $source = ['contactClasses' => ['Comprador'], 'direct' => 'Comercial', 'days' => [1, 2, 3, 4, 5], 'start' => '08:00', 'end' => '18:00', 'handoff' => 'Equipe {servico}', 'away' => 'Fechado {inicio} a {fim}'];
        $n->save('leal_atendimento', $source);
        $nodes = ['start_1' => ['start']];
        foreach (['Relacionamento', 'CX', 'Comercial'] as $i => $name) {
            $id = 's'.$i;
            $n->add('wa_setores', compact('id') + ['nome' => $name]);
            $nodes['svc_'.($i + 1)] = ['handoff', ['service' => $id]];
        }
        foreach ([1, 2] as $i) {
            $nodes['ura_'.$i] = ['ura', ['options' => ['1', '2', '3', '4'], 'text' => 'Menu '.$i]];
        }
        $v = $store->save('owner', ['name' => 'Padrão Leal Moreira', 'definition' => $this->graph($nodes, array_fill_keys(array_keys($nodes), []))]);
        $upgrade = new MenuUpgrade($n);
        $graph = $upgrade->definition($v['definition'], $source);
        $published = $store->save('owner', ['definition' => $graph], $v['id'], 'publish');
        $catalog = new ChannelCatalog($n);
        $catalog->save(new Channel('alpha', 'chat', 'webchat', 'Chat', 'active', null, ['ref' => 'test'], []));
        $this->applyMenu($n);
        $this->assertSame(['Comprador'], $n->settings('nx_desk_options')['contactClasses']);
        $this->assertSame($v['id'], $catalog->find('webchat', 'chat')->settings['flow_id']);
        foreach ([[['oi', '4', '1'], 's0'], [['4', '2'], 's1'], [['4', '3'], 's0'], [['4', '4'], 's0'], [['oi', '1'], 's2'], [['oi', '2'], 's2'], [['oi', '3'], 's2'], [['oi', 'meu boleto'], 's0'], [['assistência'], 's1'], [['quero comprar'], 's2'], [['oi', 'x', 'x'], 's2'], [['oi', '4', 'x', '2'], 's1'], [['humano'], 's2']] as [$inputs,$expected]) {
            $state = (object) ['status' => 'running', 'steps' => 0, 'attempts' => 0];
            $runner = new Runner($n, $state, [], $published['definition']);
            foreach ($inputs as $input) {
                $events = $runner->run($input);
            }
            $this->assertSame($expected, collect($events)->firstWhere('kind', 'handoff')['service'] ?? null, implode(',', $inputs));
        }
        $this->travelTo(now('America/Belem')->next('Monday')->setTime(19, 0));
        $chat = $catalog->find('webchat', 'chat');
        (new Inbox($n))->accept(new InboundMessage($chat, 'visitor', 'event1', 'boleto'));
        $this->assertTrue($n->table('messages')->where('body', 'like', 'Fechado 08:00 a 18:00%')->exists());
        $this->assertSame('s0', $n->table('contacts')->value('setor_id'));
        $store->save('owner', ['definition' => $this->graph(['start_1' => ['start'], 'end_1' => ['end']])], $v['id'], 'publish');
        $store->save('owner', ['restore' => $published['version_id']], $v['id']);
        $restored = $store->save('owner', [], $v['id'], 'publish');
        $this->assertSame(1, $restored['definition']['counters']['end']);
        foreach (['nodes', 'edges', 'groups'] as $key) {
            $this->assertEquals($published['definition'][$key], $restored['definition'][$key]);
        }
        Http::assertNothingSent();
    }

    private function applyMenu(Nexo $n): array
    {
        $op = new MenuMigration($n);
        $preview = $op->run([], null);
        $this->assertTrue($preview['changes']);
        $report = $op->run([], null, $preview['plan']);
        try {
            $data = json_decode(Crypt::decryptString(file_get_contents($report['backup'])), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($n->unit, $data['unit']);
            $this->assertFalse($op->run([], null, $preview['plan'])['changes']);

            return $data;
        } finally {
            unlink($report['backup']);
        }
    }

    private function departments(): Nexo
    {
        $n = new Nexo('alpha');
        foreach (['CX' => 'support', 'Comercial' => 'sales', 'Relacionamento' => 'care'] as $name => $id) {
            $n->add('wa_setores', ['id' => $id, 'nome' => $name]);
        }

        return $n;
    }

    public function test_dry_run_and_service_conflicts(): void
    {
        $command = 'nexo:flow-migrate-leal alpha';
        $this->artisan($command)->assertFailed();
        $this->artisan($command.' --dry-run')->expectsOutputToContain('ausente')->assertFailed();
        $n = $this->departments();
        $this->artisan($command.' --dry-run')->assertSuccessful();
        $this->artisan($command.' --apply=bad --confirm=alpha')->assertFailed();
        $this->assertSame(0, $n->table('flows')->count());
        $this->assertSame(0, $n->table('channels')->count());
        $this->assertSame(0, $n->table('settings')->count());
        $n->add('wa_setores', ['id' => 'double', 'nome' => 'CX']);
        $this->artisan($command.' --dry-run')->expectsOutputToContain('duplicado')->assertFailed();
        $n->table('wa_setores')->where('id', 'double')->update(['nome' => 'Suporte']);
        $this->artisan($command.' --dry-run --cx=Suporte')->assertSuccessful();
        $this->expectExceptionMessage('divergente');
        (new MenuUpgrade($n))->destinations(['nodes' => [['id' => 'svc_91', 'type' => 'handoff', 'config' => ['service' => 'another']]]], ['CX' => 'support']);
    }

    public function test_preserve_explicit_bindings_and_clean_mirrors(): void
    {
        $n = $this->departments();
        $store = new FlowStore($n);
        $v = $store->save('owner', ['name' => 'Outro', 'definition' => $this->graph(['start_1' => ['start'], 'end_1' => ['end']])], null, 'publish');
        $catalog = new ChannelCatalog($n);
        $catalog->save(new Channel('alpha', 'line', 'whatsapp', 'Test', 'disabled', 'care', ['destination' => 'legacy'], []));
        $n->save('nx_channel_line', ['service' => 'care', 'destination' => 'legacy', 'sign' => true]);
        $item = ['type' => 'instagram', 'id' => 'ig', 'ref' => 'fake', 'destination' => 'legacy', 'flow_id' => $v['id']];
        $catalog->save(new Channel('alpha', 'ig', 'instagram', 'Test', 'disabled', null, $item, []));
        $n->save('itwan_connectors', [$item, ['type' => 'webchat', 'id' => 'chat', 'ref' => 'https://example.test', 'destination' => 'legacy'], ['type' => 'sienge', 'id' => 'other', 'destination' => 'retain']]);
        $saved = $this->applyMenu($n);
        $this->assertCount(2, $saved['channels']);
        $this->assertSame('care', $catalog->find('whatsapp', 'line')->service);
        $this->assertSame($v['id'], $catalog->find('instagram', 'ig')->settings['flow_id']);
        $items = $n->settings('itwan_connectors');
        $this->assertSame('retain', $items[2]['destination']);
        $this->assertTrue($n->settings('nx_channel_line')['sign']);
        foreach ([$items[0], $items[1], $n->settings('nx_channel_line'), ...$catalog->all()->pluck('settings')->all()] as $cfg) {
            $this->assertArrayNotHasKey('destination', $cfg);
            $this->assertTrue($cfg['routing_migrated']);
        }
        $this->assertSame(1, $n->table('flow_versions')->where('flow_id', $items[1]['flow_id'])->count());
    }

    public function test_migrated_inbox_replays_without_duplicate_adapter_calls(): void
    {
        $n = $this->departments();
        $this->travelTo(now('America/Belem')->next('Monday')->setTime(10, 0));
        $n->save('leal_atendimento', ['start' => '08:00', 'end' => '18:00', 'days' => [1]]);
        $catalog = new ChannelCatalog($n);
        $catalog->save(new Channel('alpha', 'chat', 'webchat', 'Test', 'active', null, ['ref' => 'https://example.test'], []));
        $this->applyMenu($n);
        $adapter = \Mockery::mock(ChannelAdapter::class);
        $adapter->shouldReceive('ready')->andReturn(true);
        $sent = [];
        $adapter->shouldReceive('send')->times(4)->andReturnUsing(function ($unit, $message) use (&$sent) {
            $sent[] = $message->body;

            return (new WebchatAdapter)->send($unit, $message);
        });
        $this->app->instance(WebchatAdapter::class, $adapter);
        $chat = $catalog->find('webchat', 'chat');
        foreach (['oi', '???', '4', '2'] as $i => $body) {
            $input = new InboundMessage($chat, 'visitor', 'e'.$i, $body);
            (new Inbox($n))->accept($input);
            (new Inbox($n))->accept($input);
        }
        $this->assertCount(4, $sent);
        $this->assertStringContainsString('Empreendimentos', $sent[0]);
        $this->assertStringContainsString('não entendi', $sent[1]);
        $this->assertStringContainsString('Pagamentos', $sent[2]);
        $this->assertStringContainsString('CX', $sent[3]);
        $this->assertSame('support', $n->table('contacts')->value('setor_id'));
        $this->assertSame(8, $n->table('messages')->count());
        $this->assertSame('handoff', $n->table('flow_sessions')->sole()->status);
        Http::assertNothingSent();
    }

    public function test_cli_confirm_backup_and_replay(): void
    {
        $n = $this->departments();
        $n->save('leal_atendimento', ['replies' => ['Resposta']]);
        $args = ['unit' => 'alpha', '--company' => 'Construtora Teste'];
        $name = 'nexo:flow-migrate-leal';
        $call = function ($options) use ($name, $args) {
            $this->assertSame(0, Artisan::call($name, $args + $options));

            return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        };
        $dry = $call(['--dry-run' => true]);
        $this->assertTrue($dry['publish']);
        $this->assertSame([], $n->settings('nx_desk_options'));
        $apply = ['--apply' => $dry['plan'], '--confirm' => 'alpha'];
        $result = $call($apply);
        try {
            $snapshot = json_decode(Crypt::decryptString(file_get_contents($result['backup'])), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['replies' => ['Resposta']], json_decode(Crypt::decryptString($snapshot['settings'][0]['value']), true));
            $this->assertSame(1, $result['published']);
            $hash = hash_file('sha256', $result['backup']);
            $again = $call($apply);
            $this->assertFalse($again['changes']);
            $this->assertArrayNotHasKey('backup', $again);
            $this->assertSame($hash, hash_file('sha256', $result['backup']));
            $this->assertSame(1, $n->table('flow_versions')->count());
            $this->assertStringContainsString('Construtora Teste', $n->table('flow_versions')->value('definition_json'));
        } finally {
            unlink($result['backup']);
        }
    }

    public function test_bindings_only_preserves_legacy_until_complete_migration(): void
    {
        $n = $this->departments();
        $source = ['contactClasses' => ['Cliente'], 'replies' => ['Oi'], 'direct' => 'Comercial'];
        $n->save('leal_atendimento', $source);
        $migration = new MenuMigration($n);
        $dry = $migration->run([], null, null, true);
        $this->assertTrue($dry['changes']);
        $this->assertFalse($dry['remove_source']);
        $this->assertFalse($dry['publish']);
        $this->assertSame($source, $n->settings('leal_atendimento'));
        $applied = $migration->run([], null, $dry['plan'], true);
        try {
            $this->assertFalse($applied['remove_source']);
            $this->assertSame($source, $n->settings('leal_atendimento'));
            $options = $n->settings('nx_desk_options');
            $this->assertSame(['Cliente'], $options['contactClasses']);
            $this->assertSame(['Oi'], $options['replies']);
            $this->assertSame(0, $n->table('flows')->count());
        } finally {
            unlink($applied['backup']);
        }
        $fullDry = $migration->run([], null);
        $this->assertTrue($fullDry['changes']);
        $this->assertTrue($fullDry['remove_source']);
        $this->assertTrue($fullDry['publish']);
        $this->assertSame($source, $n->settings('leal_atendimento'));
        $full = $migration->run([], null, $fullDry['plan']);
        try {
            $this->assertTrue($full['remove_source']);
            $this->assertFalse($n->table('settings')->where('key', 'leal_atendimento')->exists());
            $this->assertSame(['Cliente'], $n->settings('nx_desk_options')['contactClasses']);
            $this->assertSame(['Oi'], $n->settings('nx_desk_options')['replies']);
            $this->assertSame(1, $n->table('flows')->count());
            $this->assertFalse($migration->run([], null)['changes']);
        } finally {
            unlink($full['backup']);
        }
    }

    public function test_failed_apply_removes_backup_file(): void
    {
        $n = $this->departments();
        $n->save('leal_atendimento', ['replies' => ['Resposta']]);
        $dir = storage_path('app/private/flow-migrations');
        $before = is_dir($dir) ? (glob($dir.'/*.enc') ?: []) : [];
        $op = new MenuMigration($n);
        $preview = $op->run([], null);
        $this->assertTrue($preview['changes']);
        $armed = true;
        DB::connection()->beforeExecuting(function ($query) use (&$armed) {
            if ($armed && stripos($query, 'flow_versions') !== false && stripos($query, 'insert') !== false) {
                $armed = false;
                throw new \RuntimeException('falha simulada após o backup');
            }
        });
        try {
            $caught = null;
            try {
                $op->run([], null, $preview['plan']);
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught);
            $this->assertSame('falha simulada após o backup', $caught->getMessage());
            $after = is_dir($dir) ? (glob($dir.'/*.enc') ?: []) : [];
            $this->assertSame($before, $after);
            $this->assertSame(0, $n->table('flows')->count());
            $this->assertSame(0, $n->table('flow_versions')->count());
            $this->assertSame(['Resposta'], $n->settings('leal_atendimento')['replies']);
        } finally {
            $armed = false;
        }
    }

    public function test_bindings_without_publication_preserve_human_queue(): void
    {
        $n = $this->departments();
        $catalog = new ChannelCatalog($n);
        $catalog->save(new Channel('alpha', 'chat', 'webchat', 'Test', 'active', 'care', ['destination' => 'legacy', 'ref' => 'https://example.test'], []));
        $migration = new MenuMigration($n);
        $plan = $migration->run([], null, null, true);
        $result = $migration->run([], null, $plan['plan'], true);
        try {
            $channel = $catalog->find('webchat', 'chat');
            $this->assertArrayNotHasKey('destination', $channel->settings);
            (new Inbox($n))->accept(new InboundMessage($channel, 'test', 'in', 'oi'));
            $this->assertSame('care', $n->table('contacts')->value('setor_id'));
            $this->assertSame(0, $n->table('flow_sessions')->count());
            $this->assertSame(1, $n->table('messages')->count());
            Http::assertNothingSent();
        } finally {
            unlink($result['backup']);
        }
    }
}
