<?php

namespace Tests\Feature;

use App\Services\AudienceFile;
use App\Services\Dialogflow;
use App\Services\Media;
use App\Services\Nexo;
use App\Services\UploadScanner;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class NexoNativeTest extends TestCase
{
    private function fixture(): void
    {
        DB::table('nexo_rede_empresas')->insert(['id' => 'corp', 'nome' => 'Demo', 'status' => 'ativa']);
        DB::table('nexo_rede_unidades')->insert(['id' => 'uni', 'nome' => 'Sede', 'empresa_id' => 'corp', 'status' => 'ativa', 'principal' => 1]);
        DB::table('nexo_auth_users')->insert(['id' => 'user', 'email' => 'admin@example.org', 'name' => 'Teste', 'ativo' => 1, 'dono' => 1, 'role' => 'admin',
            'password_hash' => 'scrypt$'.str_repeat('1', 32).'$e4628d92ba6c73d4f4c5d5c565b4ea32a1328a104c2b3c11fdcfe2b30024a3b8411cb4effd87aa59995d39d13c3c6222966c9c1a67570bed833fb76defc74f40']);
    }

    public function test_login_and_scope(): void
    {
        $this->fixture();
        $this->getJson('/api/admin/company/business')->assertUnauthorized();
        $this->postJson('/api/auth/login', ['email' => 'admin@example.org', 'password' => 'test'])->assertOk();
        $this->assertTrue(Hash::check('test', DB::table('nexo_auth_users')->value('password_hash')));
        $this->getJson('/api/auth/status')->assertJsonPath('authenticated', true);
        $this->getJson('/api/rede')->assertJsonPath('unidadeAtual.id', 'uni');
        $this->getJson('/api/admin/company/business', ['x-nexo-unidade' => 'other'])->assertForbidden();
        $this->postJson('/api/admin/company/services', ['unit' => 'uni'])->assertOk();
        $this->getJson('/api/admin/agents/services')->assertJsonCount(3, 'rows');
        $this->postJson('/api/auth/logout')->assertOk();
        $this->getJson('/api/admin/agents')->assertUnauthorized();
    }

    public function test_meta_and_signed_webhook(): void
    {
        $this->fixture();
        Http::preventStrayRequests();
        $this->withSession(['nexo_user' => 'user']);
        $this->postJson('/api/admin/company/business', ['unit' => 'uni', 'action' => 'line', 'name' => 'Canal', 'phone' => '222', 'waba' => '111', 'token' => 'hidden', 'secret' => 'mysecret', 'verify' => 'validation'])->assertOk();
        $this->getJson('/api/admin/company/business')->assertOk()->assertDontSee('hidden')->assertDontSee('mysecret');
        $this->getJson('/api/admin/company/meta')->assertJsonCount(1, 'numbers');
        $url = '/api/whatsapp/webhook?u=uni';
        $v = ['metadata' => ['phone_number_id' => '222'], 'messages' => [['from' => '5591000000000', 'id' => 'external', 'type' => 'text', 'text' => ['body' => 'oi']]]];
        $payload = ['object' => 'whatsapp_business_account', 'entry' => [['id' => '111', 'changes' => [['value' => $v]]]]];
        $this->postJson($url, $payload)->assertForbidden();
        $headers = ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($payload), 'mysecret')];
        $this->postJson($url, $payload, $headers)->assertOk();
        $this->postJson($url, $payload, $headers)->assertOk();
        $this->assertDatabaseCount('nexo_messages', 1);
        $this->getJson('/api/admin/agents/archive')->assertJsonCount(1, 'rows');
        Http::assertNothingSent();
    }

    public function test_admin_menus_and_tenant_boundaries(): void
    {
        $this->fixture();
        $this->withSession(['nexo_user' => 'user']);
        $this->postJson('/api/admin/company/services', ['unit' => 'uni'])->assertOk();
        $this->postJson('/api/admin/leal', ['start' => '08:00', 'end' => '18:00', 'enabled' => true, 'days' => [1, 2, 3, 4, 5]])->assertOk();
        $this->postJson('/api/admin/leal', ['start' => '18:00', 'end' => '08:00'])->assertUnprocessable();
        $this->postJson('/api/admin/leal', ['replies' => ['Olá']])->assertJsonPath('enabled', true);
        $this->getJson('/api/admin/company/estate')->assertOk();
        $this->getJson('/api/admin/company/insights?from=2026-12-01&to=2026-12-15')->assertJsonCount(3, 'rows');
        $this->getJson('/api/admin/company/campaigns?overview=1')->assertOk();
        $this->postJson('/api/admin/company/campaigns', ['unit' => 'uni', 'action' => 'createCampaign', 'name' => 'Convites'])->assertOk();
        $company = $this->postJson('/api/rede/empresas', ['nome' => 'Segunda empresa'])->assertOk()->json('id');
        $this->patchJson('/api/rede/empresas/'.$company, ['nome' => 'Outra conta'])->assertOk();
        $other = DB::table('nexo_rede_unidades')->where('empresa_id', $company)->value('id');
        $this->getJson('/api/admin/company/campaigns?catalog=1', ['x-nexo-unidade' => $other])->assertJsonCount(0, 'campaigns');
        $this->getJson('/api/admin/company/campaigns?catalog=1')->assertJsonCount(1, 'campaigns');
    }

    public function test_flow_contacts_and_private_channels(): void
    {
        $this->fixture();
        $this->getJson('/horizon')->assertUnauthorized();
        $this->getJson('/api/admin/operations')->assertUnauthorized();
        $this->postJson('/api/conversas/bilhete')->assertUnauthorized();
        $this->withSession(['nexo_user' => 'user']);
        $this->postJson('/api/admin/company/services', ['unit' => 'uni'])->assertOk();
        $this->getJson('/api/admin/leal/flow')->assertOk()->assertJsonPath('ready', false);
        $this->postJson('/api/admin/leal/dialogflow', ['enabled' => true, 'project' => 'nexo-test'])->assertUnprocessable();
        $this->getJson('/api/admin/operations')->assertOk()->assertJsonCount(4, 'queues')->assertJsonFragment(['name' => 'Mídias']);
        $this->postJson('/api/admin/leal', ['enabled' => true, 'days' => [1, 2, 3, 4, 5]])->assertOk();
        $args = ['channel' => 'WhatsApp', 'day' => 1, 'time' => '18:00', 'text' => 'boleto'];
        $this->postJson('/api/admin/leal/test', $args)->assertOk()->assertJsonPath('service', 'Relacionamento')->assertJsonPath('open', false);
        $this->assertDatabaseCount('nexo_messages', 0);
        $id = $this->postJson('/api/customers', ['name' => 'Contato', 'phone' => '91999999999', 'classificacao' => 'Lead'])->assertOk()->json('id');
        $this->patchJson('/api/admin/contact-labels/'.$id, ['classification' => 'Cliente'])->assertOk();
        $this->getJson('/api/admin/agents/archive?contacts=1')->assertJsonPath('rows.0.Classificação', 'Cliente');
        config(['nexo.realtime' => true, 'reverb.apps.apps.0.key' => 'test', 'reverb.apps.apps.0.secret' => 'secret', 'reverb.apps.apps.0.app_id' => 'test', 'reverb.apps.apps.0.options.host' => '127.0.0.1']);
        $this->postJson('/api/conversas/bilhete', ['socket_id' => '12.12'])->assertOk()->assertJsonStructure(['auth']);
    }

    public function test_sources_and_linked_contracts(): void
    {
        $this->fixture();
        $this->withSession(['nexo_user' => 'user']);
        $this->postJson('/api/admin/company/services', ['unit' => 'uni'])->assertOk();
        $n = new Nexo('uni');
        $n->save('itwan_connectors', [['id' => 'a', 'type' => 'sienge', 'ref' => 'https://example.sienge.com.br', 'name' => 'ERP']]);
        config(['nexo.credentials' => ['ITWAN_SIENGE_A_TENANT' => 'example', 'ITWAN_SIENGE_A_USER' => 'fake', 'ITWAN_SIENGE_A_PASSWORD' => 'test']]);
        $row = ['id' => 123, 'name' => 'Cliente', 'phones' => [['number' => '91999999999']]];
        Http::preventStrayRequests();
        Http::fake(['*/customers?*' => Http::response(['results' => [$row]]), '*/customers/123' => Http::response($row),
            '*/sales-contracts?*' => Http::response(['results' => [['customerId' => 123, 'number' => 'OK'], ['customerId' => 999, 'number' => 'OUTRO']]])]);
        $args = ['connector' => 'a', 'page' => 1, 'unit' => 'uni'];
        $data = $this->postJson('/api/admin/company/preview', $args)->assertOk()->json();
        $this->postJson('/api/admin/company/import', $args + $data)->assertOk()->assertJsonPath('created', 1);
        $this->postJson('/api/admin/company/import', $args + $data)->assertOk()->assertJsonPath('updated', 1);
        $id = $n->table('contacts')->value('id');
        $this->getJson('/api/conversas/'.$id.'/sienge')->assertOk()->assertJsonCount(1, 'contracts')->assertJsonPath('contracts.0.number', 'OK');
        $this->assertDatabaseCount('nexo_messages', 0);
    }

    public function test_personal_views_are_scoped_to_the_session(): void
    {
        $this->fixture();
        $url = '/api/conversas/views';
        $this->getJson($url)->assertUnauthorized();
        $this->withSession(['nexo_user' => 'user']);
        $body = ['user' => 'other', 'company' => 'other', 'name' => 'Minha fila', 'action' => 'save',
            'criteria' => ['service' => '', 'status' => 'all', 'sort' => 'newest']];
        $this->postJson($url, $body)->assertOk()->assertJsonCount(1, 'views');
        $this->assertDatabaseHas('itwan_inbox_views', ['company_key' => 'uni', 'user_key' => 'user']);
        $id = $this->getJson($url.'?action=delete')->assertOk()->json('views.0.id');
        $body['criteria']['service'] = 'other';
        $this->postJson($url, $body)->assertForbidden();
        $this->postJson($url, ['action' => 'delete', 'id' => $id])->assertOk()->assertJsonCount(0, 'views');
    }

    public function test_entra_fails_closed_without_configuration_or_state(): void
    {
        Http::preventStrayRequests();
        config(['services.entra.secret' => null]);
        $this->get('/api/auth/microsoft')->assertRedirect('/?acesso=indisponivel');
        config(['nexo.entra_enabled' => true, 'services.entra.tenant' => (string) Str::uuid(),
            'services.entra.client' => (string) Str::uuid(),
            'services.entra.secret' => 'fixture', 'app.url' => 'https://example.org']);
        $this->get('/api/auth/microsoft')->assertRedirect()->assertSessionHas('nexo_oidc');
        $this->get('/api/auth/microsoft/callback?code=fake&state=invalid')->assertRedirect('/?acesso=negado')
            ->assertSessionMissing('nexo_user')->assertSessionMissing('nexo_oidc');
    }

    public function test_entra_timeout_consumes_state_and_never_replays_code(): void
    {
        config(['nexo.entra_enabled' => true, 'services.entra.tenant' => (string) Str::uuid(), 'services.entra.client' => (string) Str::uuid(), 'services.entra.secret' => 'fixture', 'app.url' => 'https://example.org']);
        $requests = 0;
        Http::preventStrayRequests();
        Http::fake(function () use (&$requests) {
            $requests++;
            throw new ConnectionException('fake');
        });
        $this->get('/api/auth/microsoft')->assertSessionHas('nexo_oidc');
        $state = session('nexo_oidc');
        foreach ([1, 2] as $i) {
            $this->withSession(['nexo_oidc' => $state])->get('/api/auth/microsoft/callback?'.http_build_query(['state' => $state, 'code' => 'fixture']))->assertRedirect('/?acesso=negado')->assertSessionMissing('nexo_user');
        }
        $this->assertSame(1, $requests);
    }

    public function test_scoped_connector_retry_and_contract(): void
    {
        $this->fixture();
        $this->withSession(['nexo_user' => 'user']);
        $n = new Nexo('uni');
        $n->add('wa_setores', ['id' => 's', 'nome' => 'SDR']);
        $n->save('itwan_connectors', [['id' => 'x', 'name' => 'CV', 'type' => 'cvcrm', 'ref' => 'https://example.cvcrm.com.br', 'service' => 's']]);
        $keys = ['ITWAN_CVCRM_X_TENANT' => 'example', 'ITWAN_CVCRM_X_EMAIL' => 'example@example.invalid', 'ITWAN_CVCRM_X_TOKEN' => 'synthetic-private'];
        $body = ['connector' => 'x', 'unit' => 'uni', 'page' => 1];
        $url = '/api/admin/company/preview';
        Http::preventStrayRequests();
        config(['nexo.credentials' => ['units' => ['other' => ['services' => ['s' => $keys]]]]]);
        $this->postJson($url, $body)->assertStatus(409);
        Http::assertNothingSent();
        config(['nexo.credentials' => ['units' => ['uni' => ['services' => ['s' => $keys]]]]]);
        $i = 0;
        Http::fake(function ($r) use (&$i) {
            $this->assertTrue($r->hasHeader('token', 'synthetic-private'));
            $this->assertStringStartsWith('https://example.cvcrm.com.br/api/v1/cvdw/leads?', $r->url());

            return match (++$i) {
                1 => throw new ConnectionException('synthetic-private'),
                2 => Http::response(['dados' => [['idlead' => 12, 'nome' => 'Teste', 'telefone' => '91999999999']]]),
                3 => Http::response(['error' => 'synthetic-private'], 401),
                default => Http::response([], 503),
            };
        });
        $data = $this->postJson($url, $body)->assertOk()->assertDontSee('synthetic-private')->json();
        $this->postJson('/api/admin/company/import', $body + $data)->assertOk()->assertJsonPath('created', 1);
        $this->assertSame('s', $n->table('contacts')->value('setor_id'));
        $this->postJson($url, $body)->assertStatus(502)->assertDontSee('synthetic-private');
        $this->assertSame(3, $i);
        $this->postJson($url, $body)->assertStatus(502);
        $this->assertSame(5, $i);
    }

    public function test_service_dialogflow_timeout_is_not_replayed(): void
    {
        $this->fixture();
        $this->withSession(['nexo_user' => 'user']);
        $n = new Nexo('uni');
        $n->add('wa_setores', ['id' => 's', 'nome' => 'SDR']);
        $file = tempnam(sys_get_temp_dir(), 'nxdf');
        try {
            file_put_contents($file, json_encode(['type' => 'service_account', 'project_id' => 'synthetic', 'client_email' => 'bot@example.invalid', 'private_key' => 'not-a-key']));
            config(['nexo.dialogflow_enabled' => true, 'nexo.dialogflow' => ['uni' => ['s' => $file]]]);
            $args = ['unit' => 'uni', 'enabled' => true, 'service' => 's', 'project' => 'synthetic'];
            $this->postJson('/api/admin/leal/dialogflow', $args)->assertOk()->assertJsonPath('ready', true)->assertDontSee('not-a-key');
            $this->postJson('/api/admin/leal/dialogflow', ['service' => 'unknown'] + $args)->assertStatus(422);
            $this->postJson('/api/admin/leal/dialogflow', ['project' => 'wrong'] + $args)->assertStatus(422);
            $cache = 'df:'.hash('sha256', 'uni|s|bot@example.invalidnot-a-key');
            Cache::put($cache, Crypt::encryptString('fake-token'), 60);
            $i = 0;
            Http::preventStrayRequests();
            Http::fake(function ($r) use (&$i) {
                $i++;
                if ($i === 2) {
                    throw new ConnectionException('fake-token');
                }

                return Http::response(['queryResult' => ['intentDetectionConfidence' => 0.9, 'intent' => ['displayName' => 'Comercial']]]);
            });
            $df = new Dialogflow;
            $this->assertNull($df->intent($n, 'a', 'Teste'));
            $this->assertSame('comercial', $df->intent($n, 'a', 'Teste', 's'));
            Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer fake-token') && str_contains($r->url(), '/projects/synthetic/') && $r['queryInput']['text']['languageCode'] === 'pt-BR');
            $this->assertNull($df->intent($n, 'a', 'Teste', 's'));
            $this->assertSame(2, $i);
        } finally {
            unlink($file);
        }
    }

    public function test_panel_limits_staff_admin_and_upload(): void
    {
        $this->fixture();
        config(['nexo.limits.panel_read' => 1, 'nexo.limits.panel_upload' => 1, 'nexo.limits.panel_write' => 2]);
        $this->withSession(['nexo_user' => 'user']);
        $this->getJson('/api/conversas/views')->assertOk();
        $this->getJson('/api/admin/company/business')->assertStatus(429)->assertHeader('Retry-After');
        $this->postJson('/api/admin/flows/header', [])->assertStatus(422);
        $this->postJson('/api/admin/flows/header', [])->assertStatus(429)->assertHeader('Retry-After');
        $this->postJson('/api/admin/company/services', ['unit' => 'uni'])->assertOk();
        $this->postJson('/api/admin/company/services', ['unit' => 'uni'])->assertStatus(429);
    }

    public function test_scanner_and_file_validation_before_storage(): void
    {
        $this->fixture();
        $n = new Nexo('uni');
        $scanner = new class extends UploadScanner
        {
            public int $result = 0;

            public int $calls = 0;

            protected function scan(string $binary, mixed $input): int
            {
                $this->calls++;

                return $this->result;
            }
        };
        app()->instance(UploadScanner::class, $scanner);
        config(['nexo.scanner' => 'fake']);
        $pdf = "%PDF-1.4\n%%EOF";
        $save = fn ($bytes, $file = 'private.pdf', $mime = 'application/pdf') => Media::store($n, 'c', 'p', $bytes, $file, $mime);
        $save($pdf);
        $blocked = function ($fn, $code = 422) {
            try {
                $fn();
                $this->fail('Arquivo aceito');
            } catch (HttpExceptionInterface $e) {
                $this->assertSame($code, $e->getStatusCode());
            }
        };
        $blocked(fn () => $save($pdf, 'a.php'));
        $blocked(fn () => $save($pdf, 'a.pdf', 'image/jpeg'));
        $blocked(fn () => $save(str_repeat('x', 6291457)));
        $blocked(fn () => Media::signature('application/pdf', '<html>'));
        $this->assertSame(1, $scanner->calls);
        Log::spy();
        $scanner->result = 1;
        $blocked(fn () => $save($pdf));
        $sheet = UploadedFile::fake()->createWithContent('private.csv', "telefone;nome\n");
        $blocked(fn () => AudienceFile::parse($sheet));
        $this->assertSame(3, $scanner->calls);
        $scanner->result = 2;
        $blocked(fn () => $save($pdf), 503);
        config(['nexo.scanner' => null]);
        app()->detectEnvironment(fn () => 'production');
        try {
            $blocked(fn () => $save($pdf), 503);
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
        foreach (['detected', 'unavailable', 'missing'] as $reason) {
            Log::shouldHaveReceived('warning')->with('nexo.upload.rejected', ['reason' => $reason])->times($reason === 'detected' ? 2 : 1);
        }
        $this->assertDatabaseCount('nexo_media', 1);
    }
}
