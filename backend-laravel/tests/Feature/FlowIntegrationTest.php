<?php

namespace Tests\Feature;

use App\Services\Flows\FlowConnections;
use App\Services\Flows\FlowMysql;
use App\Services\Flows\FlowTransport;
use App\Services\Flows\Graph;
use App\Services\Flows\Runner;
use App\Services\Nexo;
use App\Services\ServiceClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class FlowIntegrationTest extends TestCase
{
    private const BASE = '/api/admin/company';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.flow.hosts' => ['api.example.org', 'sheets.googleapis.com']]);
        $this->app->instance(FlowTransport::class, new StubTransport);
        $this->app->instance(FlowMysql::class, new StubMysql);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.mock']]])]);
        foreach (['alpha', 'beta'] as $unit) {
            DB::table('nexo_rede_empresas')->insert(['id' => $unit, 'nome' => $unit, 'status' => 'ativa']);
            DB::table('nexo_rede_unidades')->insert(['id' => $unit, 'nome' => $unit, 'empresa_id' => $unit, 'status' => 'ativa', 'principal' => 1]);
        }
        DB::table('nexo_auth_users')->insert(['id' => 'owner', 'email' => 'owner@example.org', 'name' => 'Owner', 'admin_company_id' => 'alpha', 'dono' => 1, 'role' => 'admin', 'ativo' => 1, 'password_hash' => 'unused']);
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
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

    private const URL = '/api/admin/flows/connections';

    private const SECRET = 'token-secret-12345';

    private function register(string $type, array $cfg): string
    {
        config(['services.flow.'.$type => true]);
        $id = $this->postJson(self::URL, ['action' => 'save', 'type' => $type, 'name' => 'Teste '.$type, 'config' => $cfg])->assertOk()->json('id');
        $this->postJson(self::URL, ['action' => 'test', 'id' => $id])->assertOk()->assertJsonPath('result', 'ok');
        $this->postJson(self::URL, ['action' => 'activate', 'id' => $id])->assertOk();

        return $id;
    }

    private function runStep(string $type, array $step, array $vars = []): Runner
    {
        $r = new Runner(new Nexo('alpha'), (object) ['status' => 'running', 'steps' => 0, 'attempts' => 0, 'id' => 'session'], $vars + ['entrada' => 'nome teste@example.org 123.456.789-00', 'contato_codigo' => '3'], Graph::normalize($this->single($type, $step)), (object) ['id' => 'p']);
        $r->run();

        return $r;
    }

    private function base(): array
    {
        return ['url' => 'https://api.example.org/send', 'health' => 'https://api.example.org/health', 'token' => self::SECRET];
    }

    public function test_emulator_requests_replay_branches_and_no_real_effects(): void
    {
        $id = $this->register('rest', $this->base() + ['auth' => 'bearer', 'method' => 'GET']);
        $stub = app(FlowTransport::class);
        $stub->calls = 0;
        $g = $this->single('rest', ['connection' => $id, 'mapping' => 'results.0.email=correio', 'timeout' => 2]);
        $endpoint = '/api/admin/flows/simulate';
        foreach ([[true, 200, 20, 'next'], [true, 500, 20, 'error'], [true, 200, 2000, 'timeout'], [false, 200, 10, 'error']] as [$use,$status,$ms,$port]) {
            $request = ['definition' => $g, 'unit' => 'alpha', 'useMocks' => $use, 'mocks' => ['principal/rest_1' => ['status' => $status, 'ms' => $ms, 'body' => ['results' => [['email' => 'fake@example.org']]]]]];
            $res = $this->postJson($endpoint, $request)->assertOk()->assertJsonPath('trace.path.1.port', $port)->assertJsonPath('requests.0.method', 'GET')->assertJsonPath('requests.0.ms', $ms);
            $this->assertStringNotContainsString(self::SECRET, $res->getContent());
            $this->assertStringNotContainsString('fake@example.org', json_encode($res->json('trace')));
            if ($port === 'next') {
                $res->assertJsonPath('variables.correio', 'fake@example.org');
            } else {
                $res->assertJsonFragment(['name' => 'correio', 'missing' => true]);
            }
        }
        $this->postJson($endpoint, ['unit' => 'beta', 'definition' => $g])->assertStatus(409);
        $this->assertSame(0, $stub->calls);
        Http::assertNothingSent();
    }

    public function test_emulator_clock_contact_all_menu_ports_and_handoff(): void
    {
        $n = new Nexo('alpha');
        $n->add('wa_setores', ['id' => 'sales', 'nome' => 'Comercial']);
        $this->assertFalse((new ServiceClock($n))->working(null, new \DateTimeImmutable('2026-12-21T10:00:00-03:00')));
        $n->save('itwan_work_hours', [['id' => 'office', 'slots' => [['days' => [1, 2, 3, 4, 5], 'start' => '08:00', 'end' => '18:00']]]]);
        $n->save('nx_default_shift', 'office');
        $g = $this->graph(['start_1' => ['start'], 'ura_1' => ['ura', ['options' => ['1', '2'], 'text' => 'Oi {#primeiro_nome}', 'variable' => 'escolha', 'retries' => 0, 'timeout' => 120]], 'svc_1' => ['handoff', ['service' => 'sales']], 'end_1' => ['end']], ['ura_1' => ['option_1' => 'svc_1', 'option_2' => 'end_1', 'invalid' => 'end_1', 'timeout' => 'svc_1'], 'svc_1' => []]);
        foreach ([['1', 'option_1'], ['2', 'option_2'], ['x', 'invalid'], [null, 'timeout']] as [$input,$port]) {
            $res = $this->postJson('/api/admin/flows/simulate', ['definition' => $g, 'inputs' => [$input], 'channel' => 'instagram', 'name' => 'Ana Exemplo', 'time' => '2026-12-21T17:59'])->assertOk()->assertJsonPath('trace.path.2.port', $port)->assertJsonPath('variables.canal', 'Instagram')->assertJsonFragment(['text' => 'Oi Ana']);
            if ($port === 'timeout' || $port === 'option_1') {
                $res->assertJsonPath('handoff.id', 'svc_1')->assertJsonPath('handoff.service', 'sales')->assertJsonPath('handoff.open', $port === 'option_1')->assertJsonPath('handoff.reason', 'ura_1 → '.$port.' → svc_1');
            } else {
                $res->assertJsonPath('state.status', 'ended');
            }
        }
        foreach (['07:59' => 'outside', '08:00' => 'inside'] as $time => $port) {
            $this->postJson('/api/admin/flows/simulate', ['time' => '2026-12-21T'.$time, 'definition' => $this->single('hours', [])])->assertOk()->assertJsonPath('trace.path.1.port', $port);
        }
        foreach (['flow_sessions', 'messages', 'atendimento_protocolos'] as $table) {
            $this->assertSame(0, $n->table($table)->count());
        }
        Http::assertNothingSent();
    }

    public function test_contracts_failure_timeout_schema_and_mapping(): void
    {
        $base = $this->base();
        $stub = app(FlowTransport::class);
        foreach ([
            'rest' => [$base + ['auth' => 'bearer', 'headers' => ['X-Unit' => '{#contato_codigo}'], 'method' => 'GET', 'filter' => 'data'], ['data' => ['results' => [['email' => 'value']]]], 'results.0.email'],
            'bot' => [$base + ['bot' => 'triagem'], ['intent' => 'value', 'confidence' => 0.94], 'intent'],
            'mysql' => [['host' => 'api.example.org', 'user' => 'ro', 'password' => self::SECRET, 'database' => 'sample', 'table' => 'items', 'columns' => ['name']], ['results' => [['name' => 'value']]], 'results.0.name'],
            'sheets' => [['sheet' => 'https://docs.google.com/spreadsheets/d/abcdefghijkl/edit', 'tab' => 'Vendas', 'token' => self::SECRET], ['values' => [['name'], ['value']]], 'results.0.name'],
            'genesys' => [$base + ['userData' => ['code' => '{#contato_codigo}'], 'fields' => ['empresa' => 'demo']], ['sessionId' => 'value'], 'sessionId'],
        ] as $type => [$cfg,$ok,$path]) {
            $stub->answer = $ok;
            $id = $this->register($type, $cfg);
            $step = ['connection' => $id, 'mapping' => $path.'=dest', 'statusVar' => 'status'];
            $json = $this->postJson('/api/admin/flows/validate', ['definition' => $this->single($type, $step)]);
            $this->assertSame(200, $json->status(), $type.' '.$json->json('message'));
            $json = $json->getContent();
            $this->assertStringNotContainsString(self::SECRET, $json);
            $r = $this->runStep($type, $step);
            $this->assertSame('value', $r->vars['dest'] ?? null, $type);
            $this->assertSame('ok', $r->vars['status']);
            if ($type === 'sheets') {
                $this->assertSame(['dest'], $r->ephemeral);
            }
            if ($type === 'rest') {
                $this->assertSame('3', $stub->last['headers']['X-Unit']);
            }
            if ($type === 'genesys') {
                $this->assertSame('3', $stub->last['body']['userData']['code']);
            }
            foreach (['timeout', 'error', []] as $failure) {
                $stub->answer = $failure;
                $r = $this->runStep($type, $step, ['dest' => 'old']);
                $this->assertSame($failure === 'timeout' ? 'end_3' : 'end_2', $r->state->current_node_id, $type);
                $this->assertArrayNotHasKey('dest', $r->vars);
                $this->assertStringNotContainsString(self::SECRET, json_encode($r->events));
            }
            $this->postJson(self::URL, ['id' => $id, 'action' => 'disable'])->assertOk();
            $this->assertSame('error', $this->runStep($type, $step)->vars['status']);
        }
        Http::assertNothingSent();
    }

    public function test_isolation_secret_code_simulation_and_flags(): void
    {
        Log::spy();
        $cfg = $this->base() + ['method' => 'POST', 'auth' => 'key', 'keyName' => 'X-Key', 'body' => ['code' => '{#contato_codigo}']];
        $id = $this->register('rest', $cfg);
        $n = new Nexo('alpha');
        $this->assertStringNotContainsString(self::SECRET, $n->table('settings')->where('key', FlowConnections::KEY.$id)->value('value'));
        $step = ['connection' => $id, 'method' => 'POST', 'mapping' => 'value=dest'];
        $this->postJson('/api/admin/flows/validate', ['definition' => $this->single('rest', $step)])->assertUnprocessable();
        $step += ['idempotency' => 'contato_codigo', 'async' => true];
        $g = $this->single('rest', $step);
        $this->postJson('/api/admin/flows/validate', ['definition' => $this->single('rest', $step + ['token' => self::SECRET])])->assertUnprocessable();
        $flow = $this->postJson('/api/admin/flows', ['definition' => $g, 'name' => 'Fluxo'])->assertOk()->json('id');
        foreach (['/api/admin/flows', '/api/admin/flows/'.$flow.'/versions'] as $url) {
            $this->assertStringNotContainsString(self::SECRET, $this->getJson($url)->assertOk()->getContent());
        }
        $stub = app(FlowTransport::class);
        $stub->answer = ['value' => 'ok'];
        $stub->calls = 0;
        $this->postJson('/api/admin/flows/simulate', ['definition' => $g])->assertOk();
        $r = $this->runStep('rest', $step);
        $this->assertSame(0, $stub->calls);
        $r->run(null, true);
        $this->assertSame('ok', $r->vars['dest']);
        $this->assertSame(1, $stub->calls);
        $this->assertNotEmpty($stub->last['headers']['Idempotency-Key']);
        $this->assertSame(['code' => '3'], $stub->last['body']);
        $stub->answer = ['value' => self::SECRET];
        $r = $this->runStep('rest', $step);
        $r->run(null, true);
        $this->assertArrayNotHasKey('dest', $r->vars);
        config(['services.flow.rest' => false]);
        $this->assertSame('error', $this->runStep('rest', $step)->vars['estado_rest']);
        DB::table('nexo_auth_users')->insert(['id' => 'other-admin', 'email' => 'beta@example.org', 'admin_company_id' => 'beta', 'ativo' => 1, 'dono' => 1, 'password_hash' => 'unused', 'role' => 'admin', 'name' => 'Beta']);
        $this->withSession(['nexo_user' => 'other-admin', 'nexo_unit' => 'beta']);
        $this->postJson(self::URL, ['action' => 'test', 'id' => $id])->assertUnprocessable();
        $this->postJson('/api/admin/flows/validate', ['definition' => $g])->assertUnprocessable();
        $g['nodes'][1]['type'] = 'code';
        $this->postJson('/api/admin/flows/validate', ['definition' => $g])->assertUnprocessable()->assertSee('sandbox');
        foreach (['error', 'warning', 'info', 'debug'] as $level) {
            Log::shouldNotHaveReceived($level, fn (...$args) => str_contains(json_encode($args), self::SECRET));
        }
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
        DB::table('nexo_auth_users')->where('id', 'owner')->update(['dono' => 0]);
        $this->postJson(self::URL, ['action' => 'test', 'id' => $id])->assertUnauthorized();
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
        $this->postJson(self::URL, ['action' => 'test', 'id' => $id])->assertForbidden();
    }

    public function test_dialogflow_uses_text_context_and_falls_back_locally(): void
    {
        $stub = app(FlowTransport::class);
        $id = $this->register('bot', ['bot' => 'project-demo', 'provider' => 'dialogflow', 'token' => self::SECRET]);
        $stub->answer = ['queryResult' => ['intent' => ['displayName' => 'comercial'], 'intentDetectionConfidence' => 0.91, 'fulfillmentText' => 'Vendas']];
        $cfg = ['connection' => $id, 'contextVar' => 'contexto', 'mapping' => "intent=rota\nmessage=texto", 'fallback' => 'Menu local'];
        $r = $this->runStep('bot', $cfg, ['contexto' => 'vendas']);
        $this->assertSame('comercial', $r->vars['rota']);
        $this->assertSame('Vendas', $r->vars['texto']);
        $this->assertStringEndsWith(':detectIntent', $stub->last['url']);
        $this->assertStringEndsWith('/contexts/vendas', $stub->last['body']['queryParams']['contexts'][0]['name']);
        $stub->answer['queryResult']['intentDetectionConfidence'] = 0.12;
        $r = $this->runStep('bot', $cfg, ['contexto' => 'vendas']);
        $this->assertSame('error', $r->vars['estado_bot']);
        $this->assertContains('Menu local', array_column($r->events, 'text'));
    }

    public function test_http_retries_only_get_and_limits_payload(): void
    {
        $t = new class extends FlowTransport
        {
            public int $calls = 0;

            public array $responses = [];

            protected function resolve(string $host): string
            {
                return '8.8.8.8';
            }

            protected function transfer(string $url, string $host, string $ip, array $lines, string $method, array $body, int $left): array
            {
                $this->calls++;

                return array_shift($this->responses);
            }
        };
        $t->responses = [[0, 503, ''], [0, 200, '{"ok":true}']];
        $this->assertTrue($t->request('https://api.example.org', 'GET', [], [], 3)['ok']);
        $this->assertSame(2, $t->calls);
        foreach ([[0, 503, ''], [0, 301, ''], [0, 200, str_repeat(' ', 262145).'{}'], [0, 200, 'true']] as $sample) {
            $t->calls = 0;
            $t->responses = [$sample];
            try {
                $t->request('https://api.example.org', 'POST', [], [], 2);
                $this->fail();
            } catch (\RuntimeException) {
                $this->assertSame(1, $t->calls);
            }
        }
    }

    public function test_removed_integrations_are_hidden_and_never_called(): void
    {
        $this->assertSame(['rest', 'bot', 'mysql', 'sheets', 'genesys'], array_keys(FlowConnections::TYPES));
        $n = new Nexo('alpha');
        $type = 'retired_provider';
        $id = Nexo::id('fc');
        config(['services.flow.'.$type => true]);
        $row = ['type' => $type, 'id' => $id, 'name' => 'Desativada', 'active' => true, 'config' => $this->base()];
        $n->save(FlowConnections::KEY.$id, $row);
        $this->assertSame([], FlowConnections::listing($n));
        $this->postJson(self::URL, ['action' => 'save', 'type' => $type, 'config' => [], 'name' => 'Teste'])->assertUnprocessable();
        foreach (['test', 'activate', 'disable'] as $action) {
            $this->postJson(self::URL, compact('action', 'id'))->assertUnprocessable();
        }
        $graph = $this->graph(['start_1' => ['start'], 'old_1' => [$type], 'end_1' => ['end']]);
        $this->postJson('/api/admin/flows/validate', ['definition' => $graph])->assertUnprocessable();
        $this->assertTrue($n->settings(FlowConnections::KEY.$id)['active']);
        $this->assertSame(0, app(FlowTransport::class)->calls);
        Http::assertNothingSent();
        $this->expectException(HttpException::class);
        new Runner($n, (object) [], [], $graph);
    }

    public function test_authorized_insert_and_escape(): void
    {
        config(['services.flow.write' => true]);
        $c = ['host' => 'api.example.org', 'database' => 'db', 'table' => 'items', 'columns' => ['name'], 'insert' => ['name' => 'nome'], 'user' => 'reader', 'password' => 'a', 'writeUser' => 'writer', 'writePassword' => 'b'];
        [$sql,$values] = FlowMysql::plan($c, ['operation' => 'insert'], ['nome' => 'example']);
        $this->assertStringStartsWith('INSERT INTO', $sql);
        $this->assertSame(['example'], $values);
        $stub = app(FlowTransport::class);
        $stub->answer = ['insertId' => '123'];
        $id = $this->register('mysql', $c);
        $this->assertSame('123', $this->runStep('mysql', ['connection' => $id, 'operation' => 'insert', 'mapping' => 'insertId=item'])->vars['item']);
        $stub->calls = 0;
        $id = $this->register('genesys', $this->base());
        $this->assertSame('error', $this->runStep('genesys', ['connection' => $id, 'mapping' => 'sessionId=sessao'], ['entrada' => 'sair'])->vars['estado_genesys']);
        $this->assertSame(0, $stub->calls);
    }

    public function test_destinations_and_parameterized_mysql(): void
    {
        foreach (['http://api.example.org', 'https://127.0.0.1/', 'https://not.example.org/', 'https://api.example.org@localhost/', 'https://[::1]/', 'https://api.example.org:444/'] as $url) {
            $this->postJson(self::URL, ['action' => 'save', 'name' => 'x', 'type' => 'rest', 'config' => ['url' => $url, 'auth' => 'none', 'method' => 'GET']])->assertUnprocessable();
        }
        foreach (['127.0.0.1', '169.254.169.254', '10.0.0.1', '::1', '192.168.1.1', '100.64.0.1'] as $ip) {
            try {
                FlowTransport::publicIp($ip);
                $this->fail('IP reservado');
            } catch (HttpExceptionInterface $e) {
                $this->assertSame(422, $e->getStatusCode());
            }
        }
        $cfg = ['host' => 'api.example.org', 'database' => 'db', 'table' => 'items', 'columns' => ['id', 'name'], 'where' => ['id' => 'input'], 'sort' => 'name'];
        [$query,$values] = FlowMysql::plan($cfg, ['limit' => 5, 'order' => 'desc'], ['input' => 'text with quotes']);
        $this->assertStringNotContainsString('text with quotes', $query);
        $this->assertSame(['text with quotes'], $values);
        $this->assertStringEndsWith('DESC LIMIT 5', $query);
        $this->expectException(HttpExceptionInterface::class);
        FlowMysql::plan($cfg, ['operation' => 'insert'], ['input' => 'x']);
    }
}
final class StubTransport extends FlowTransport
{
    public array|string $answer = [];

    public int $calls = 0;

    public array $last = [];

    public function request(string $url, string $method, array $headers, array $body, int $timeout): array
    {
        if (str_ends_with($url, '/agent')) {
            return ['displayName' => 'demo'];
        }if (str_ends_with($url, '/health')) {
            return ['ok' => true];
        }
        $this->calls++;
        $this->last = compact('url', 'method', 'headers', 'body');
        if (is_string($this->answer)) {
            throw new \RuntimeException($this->answer === 'timeout' ? 'timeout' : 'token-secret-12345');
        }

        return $this->answer;
    }
}
final class StubMysql extends FlowMysql
{
    public function query(array $c, array $step, array $vars): array
    {
        return app(FlowTransport::class)->request('mock', 'GET', [], [], 1);
    }
}
