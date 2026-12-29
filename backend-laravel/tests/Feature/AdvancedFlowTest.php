<?php

namespace Tests\Feature;

use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\DispatchBlocked;
use App\Services\Channels\OutboundMessage;
use App\Services\Channels\WhatsAppAdapter;
use App\Services\Flows\Advanced;
use App\Services\Flows\Expression;
use App\Services\Flows\FlowData;
use App\Services\Flows\Graph;
use App\Services\Flows\Runner;
use App\Services\Media;
use App\Services\Nexo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class AdvancedFlowTest extends TestCase
{
    private const BASE = '/api/admin/company';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.mock']]])]);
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

    private function single(string $type, array $cfg): array
    {
        $spec = Graph::registry()[$type];
        $id = $spec['prefix'].'_1';
        $nodes = ['start_1' => ['start'], $id => [$type, $cfg]];
        $paths = [$id => []];
        $ports = $spec['outputs'];
        if ($type === 'advanced') {
            foreach ($cfg['rules'] as $i => $rule) {
                $ports[] = 'rule_'.($i + 1);
            }
        }
        foreach ($ports as $i => $port) {
            $end = 'end_'.($i + 1);
            $nodes[$end] = ['end'];
            $paths[$end] = [];
            $paths[$id][$port] = $end;
        }

        return $this->graph($nodes, $paths);
    }

    private function runner(string $type, array $cfg, array $vars = [], ?object $p = null): Runner
    {
        return new Runner(new Nexo('alpha'), (object) ['status' => 'running', 'steps' => 0, 'attempts' => 0], $vars, Graph::normalize($this->single($type, $cfg)), $p);
    }

    public function test_private_capture_and_category_in_signed_conversation(): void
    {
        $g = $this->graph(['start_1' => ['start'], 'ask_1' => ['collect', ['variable' => 'correio', 'field' => 'email', 'validation' => 'email', 'text' => 'Seu e-mail?']], 'cat_1' => ['categorize', ['category' => 'Lead', 'add' => 'novo, campanha', 'remove' => 'novo']], 'grp_1' => ['group', ['title' => 'Pronto']], 'done_1' => ['processEnd', ['closing' => 'queue']], 'end_1' => ['end']], ['ask_1' => ['next' => 'cat_1', 'timeout' => 'end_1', 'error' => 'end_1'], 'done_1' => []]);
        [$n] = $this->bindFlow($g);
        $this->inbound('first', 'Oi');
        $this->inbound('answer', 'exemplo@example.org');
        $p = $n->table('atendimento_protocolos')->first();
        $key = FlowData::datedKey($p->id, 'email');
        $this->assertSame('exemplo@example.org', $n->settings($key)['value'] ?? null);
        $this->assertStringNotContainsString('exemplo@example.org', $n->table('settings')->where('key', $key)->value('value'));
        $this->assertFalse($n->table('messages')->where('body', 'like', '%example.org%')->exists());
        $this->assertSame(['campanha'], $n->settings('flow_tags_'.$p->id));
        $this->assertSame('Lead', $n->table('painel_estado')->value('categoria'));
        $this->assertSame(1, $n->table('atendimento_eventos')->where('tipo', 'Categorização')->count());
        Http::assertNothingSent();
    }

    public function test_collect_without_message_waits_for_input(): void
    {
        foreach ([[], ['text' => ''], ['text' => null]] as $textConfig) {
            $r = $this->runner('collect', $textConfig + ['variable' => 'teste', 'validation' => 'email'], [], (object) ['id' => 'test-protocol']);
            $this->assertSame(['visit', 'visit'], array_column($r->run(), 'kind'));
            $capture = collect($r->run('teste@example.org'))->sole('kind', 'capture');
            $this->assertSame('teste@example.org', $capture['value']);
            $this->assertSame('••••', $r->vars['teste']);
        }
        $r = $this->runner('collect', ['text' => 'Pergunta', 'variable' => 'teste', 'validation' => 'email']);
        $events = $r->run();
        $this->assertSame(['visit', 'visit', 'message'], array_column($events, 'kind'));
        $this->assertSame('Pergunta', $events[2]['text']);
    }

    public function test_required_message_diagnostic_identifies_node(): void
    {
        $id = Graph::registry()['message']['prefix'].'_1';
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("Nó {$id}:");
        Graph::normalize($this->single('message', ['text' => '']), true);
    }

    public function test_validations_mask_errors_and_timeouts(): void
    {
        foreach (['cpf' => '529.982.247-25', 'cnpj' => '04.252.011/0001-10', 'phone' => '+55 (91) 99999-9999', 'email' => 'x@example.org', 'date' => '2024-02-29', 'regex' => '1234'] as $k => $v) {
            $this->assertNotNull(FlowData::validate($k, $v, '\d{4}'), $k);
            $this->assertNull(FlowData::validate($k, 'xxx', '\d{4}'));
        }
        $this->assertNull(FlowData::validate('cpf', '11111111111'));
        $this->assertNull(FlowData::validate('date', '2026-02-29'));
        foreach (['collect' => ['validation' => 'cpf', 'mask' => 'last2', 'mode' => 'voice'], 'dynamic' => ['source' => 'list', 'items' => 'A|Alpha'], 'cards' => ['cards' => [['text' => 'A']]]] as $type => $cfg) {
            foreach ([true, false] as $due) {
                $r = $this->runner($type, $cfg + ['text' => 'Teste', 'variable' => 'teste', 'timeoutVar' => 'tempo'], ['tempo' => '42']);
                $r->run();
                $r->run($due ? null : 'invalido', $due);
                $this->assertSame($type === 'dynamic' ? ($due ? 'end_4' : 'end_3') : ($due ? 'end_3' : 'end_2'), $r->state->current_node_id);
            }
        }
        $r = $this->runner('collect', ['text' => 'CPF', 'validation' => 'cpf', 'variable' => 'doc', 'mask' => 'last2']);
        $r->run();
        $r->run('52998224725');
        $this->assertSame('••••25', $r->vars['doc']);
        $this->assertSame('[protegido]', $r->vars['entrada']);
    }

    public function test_source_snapshot_default_variable_and_limit(): void
    {
        $cfg = ['source' => 'api', 'sourceVar' => 'lojas', 'variable' => 'loja', 'text' => 'Loja', 'extras' => 'outro|Outra', 'default' => '{#CONT}'];
        $sync = fn ($x) => $this->putJson('/api/admin/flows/source', ['name' => 'lojas', 'options' => [['value' => $x, 'label' => 'Centro']]])->assertOk();
        $sync('a');
        $r = $this->runner('dynamic', $cfg);
        $r->run();
        $sync('b');
        $r->run('1');
        $this->assertSame('a', $r->vars['loja']);
        $r = $this->runner('dynamic', $cfg);
        $r->run();
        $r->run('9');
        $this->assertSame('3', $r->vars['loja']);
        $r = $this->runner('dynamic', ['source' => 'variable'] + $cfg, ['lojas' => 'A|Serviço']);
        $r->run();
        $r->run('2');
        $this->assertSame('outro', $r->vars['loja']);
        $this->putJson('/api/admin/flows/source', ['name' => 'lista', 'options' => range(1, 31)])->assertUnprocessable();
        $this->assertCount(30, Advanced::options(implode("\n", range(1, 30))));
    }

    public function test_rules_pure_functions_and_end(): void
    {
        $this->assertTrue((new Expression)->matches('1 == 1 || 1 == 2 && 2 == 3'));
        $this->assertFalse((new Expression)->matches('(1 == 1 || 1 == 2) && 2 == 3'));
        $r = $this->runner('advanced', ['rules' => ['{#x} >= 1', '{#x} == 2']], ['x' => '2']);
        $r->run();
        $this->assertSame('end_2', $r->state->current_node_id);
        $r = $this->runner('internal', ['action' => 'days', 'argument' => '2024-02-28', 'second' => '2024-03-01', 'variable' => 'dias']);
        $r->run();
        $this->assertSame('2', $r->vars['dias']);
        $r = $this->runner('return', ['resultType' => 'number', 'variable' => 'retorno', 'value' => '{#dias}'], $r->vars);
        $r->run();
        $this->assertSame('2', $r->vars['retorno']);
        $r = $this->runner('processEnd', ['closing' => 'finish', 'result' => 'Sucesso', 'resultVar' => 'resultado']);
        $r->run();
        $this->assertSame('finished', $r->state->status);
        $this->assertSame('Sucesso', $r->vars['resultado']);
        $this->assertSame('abc@example.org', FlowData::pure('email', 'ABC@example.org', '', []));
    }

    public function test_invalid_configurations(): void
    {
        foreach (['collect' => ['text' => 'CPF', 'validation' => 'regex', 'pattern' => '(a+)+', 'variable' => 'resposta'], 'dynamic' => ['source' => 'list', 'items' => "A\nA", 'variable' => 'x', 'text' => 'Escolha'], 'advanced' => ['rules' => ['system("id")']], 'categorize' => ['category' => ''], 'file' => ['name' => 'x'], 'cards' => ['text' => 'a', 'variable' => 'x', 'cards' => [['text' => 'oi', 'url' => 'http://example.org']]], 'catalog' => ['text' => str_repeat('x', 1025), 'catalog' => '123'], 'internal' => ['action' => 'exec', 'variable' => 'x'], 'return' => ['resultType' => 'code', 'value' => 'x', 'variable' => 'x'], 'group' => ['title' => ''], 'processEnd' => ['closing' => 'invalid']] as $type => $cfg) {
            $this->postJson('/api/admin/flows/validate', ['name' => 'Teste '.$type, 'definition' => $this->single($type, $cfg)])->assertStatus(422);
        }
    }

    public function test_upload_isolation_cards_and_catalog(): void
    {
        Storage::fake('local');
        $url = '/api/admin/flows/asset';
        $this->postJson($url, ['file' => base64_encode('<svg/>')])->assertUnprocessable();
        $pdf = "%PDF-1.4\n%%EOF";
        $asset = $this->postJson($url, ['file' => base64_encode($pdf)])->assertOk()->json('asset');
        $cfg = ['name' => 'Guia.pdf', 'asset' => $asset];
        $r = $this->runner('file', $cfg);
        $r->run();
        $this->assertSame('end_1', $r->state->current_node_id);
        $r = $this->runner('file', $cfg, [], (object) ['channel_type' => 'instagram']);
        $r->run();
        $this->assertSame('end_2', $r->state->current_node_id);
        $r = $this->runner('file', ['name' => 'Guia', 'fileVar' => 'arquivo']);
        $r->run();
        $this->assertSame('end_3', $r->state->current_node_id);
        $this->assertFalse(Storage::disk('local')->exists(Advanced::path(new Nexo('beta'), $asset)));
        $this->assertStringNotContainsString('PDF-', Storage::disk('local')->get(Advanced::path(new Nexo('alpha'), $asset)));
        $r = $this->runner('cards', ['text' => 'Ofertas', 'variable' => 'item', 'cards' => [['text' => 'A'], ['text' => 'B', 'buttons' => [['type' => 'reply', 'text' => 'Quero', 'value' => 'b']]]]]);
        $r->run();
        $r->run('mais');
        $r->run('voltar');
        $r->run('mais');
        $r->run('1');
        $this->assertSame('b', $r->vars['item']);
        [$n,,$line] = $this->bindFlow($this->menu());
        $cfg = ['text' => 'Catálogo', 'catalog' => '123'];
        $this->assertEmpty(Advanced::catalogs($n));
        $r = $this->runner('catalog', $cfg, [], (object) ['channel_type' => 'webchat']);
        $r->run();
        $this->assertSame('end_2', $r->state->current_node_id);
        config(['nexo.flow_catalog_enabled' => true]);
        $this->artisan('nexo:flow-catalog alpha 111 123')->assertExitCode(1);
        $this->artisan('nexo:flow-catalog alpha 111 123 --inventory-confirmed')->assertExitCode(0);
        $map = Advanced::catalogs($n);
        $this->assertContains('123', $map);
        $r = $this->runner('catalog', $cfg, [], (object) ['channel_type' => 'whatsapp', 'channel_id' => array_key_first($map)]);
        $r->run();
        $this->assertSame('end_1', $r->state->current_node_id);
    }

    public function test_upload_link_to_original_message_retention_and_simulator(): void
    {
        [$n] = $this->bindFlow($this->menu());
        $this->inbound('attachment', 'Olá');
        $p = $n->table('atendimento_protocolos')->first();
        $m = $n->table('messages')->where('sender', 'client')->first();
        $meta = Media::store($n, $m->contact_id, $p->id, "%PDF-1.4\n%%EOF", 'doc.pdf');
        Media::bind($n, $meta, $m, 'whatsapp');
        $cfg = ['text' => 'Anexo', 'variable' => 'anexo', 'validation' => 'file'];
        $r = new Runner($n, (object) ['status' => 'running', 'steps' => 0, 'attempts' => 0], [], Graph::normalize($this->single('collect', $cfg)), $p, $m->id);
        $r->run();
        $r->run('arquivo');
        $this->assertSame($meta['media'], $r->vars['anexo']);
        $r = $this->runner('file', ['fileVar' => 'anexo', 'name' => 'Documento'], $r->vars, $p);
        $r->run();
        $this->assertSame('end_1', $r->state->current_node_id);
        $p->channel_binding = 'another';
        $r = $this->runner('file', ['fileVar' => 'anexo', 'name' => 'Documento'], $r->vars, $p);
        $r->run();
        $this->assertSame('end_3', $r->state->current_node_id);
        $n->save('flow_private_20010101_example', 'old');
        $this->artisan('nexo:flow-purge')->assertExitCode(0);
        $this->assertNull($n->settings('flow_private_20010101_example', null));
        $response = $this->postJson('/api/admin/flows/simulate', ['definition' => $this->single('collect', ['validation' => 'email'] + $cfg), 'inputs' => ['private@example.org']])->assertOk();
        $this->assertStringNotContainsString('private@example.org', $response->getContent());
    }

    public function test_catalog_adapter_checks_the_line_again_before_posting(): void
    {
        [$n,,$line] = $this->bindFlow($this->menu());
        config(['nexo.flow_catalog_enabled' => true, 'nexo.dispatch' => true]);
        $this->artisan('nexo:flow-catalog alpha 111 123 --inventory-confirmed')->assertExitCode(0);
        $channel = (new ChannelCatalog($n))->find('whatsapp', $line);
        $adapter = new WhatsAppAdapter;
        $message = new OutboundMessage($channel, '5591999999999', 'Portfólio', meta: ['flow_catalog' => ['catalog' => '123', 'sku' => 'SKU1', 'footer' => 'Detalhes']]);
        $this->assertSame('wamid.mock', $adapter->send($n, $message));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/222/messages') && $r['interactive'] === ['type' => 'catalog_message', 'body' => ['text' => 'Portfólio'], 'action' => ['name' => 'catalog_message', 'parameters' => ['thumbnail_product_retailer_id' => 'SKU1']], 'footer' => ['text' => 'Detalhes']]);
        $n->save('flow_verified_catalogs', []);
        try {
            $adapter->send($n, $message);
            $this->fail('Catálogo desvinculado.');
        } catch (DispatchBlocked) {
            Http::assertSentCount(1);
        }
    }
}
