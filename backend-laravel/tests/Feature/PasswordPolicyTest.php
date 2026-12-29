<?php

namespace Tests\Feature;

use App\Services\Nexo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PasswordPolicyTest extends TestCase
{
    private const CHANGE = '/api/auth/password';

    private string $pass;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->pass = bin2hex(random_bytes(18));
        $hash = Hash::make($this->pass);
        DB::table('nexo_rede_empresas')->insert(['id' => 'alpha', 'nome' => 'Empresa', 'status' => 'ativa']);
        DB::table('nexo_rede_unidades')->insert(['id' => 'alpha', 'nome' => 'Empresa', 'empresa_id' => 'alpha', 'status' => 'ativa', 'principal' => 1]);
        DB::table('nexo_rede_cargos')->insert(['id' => 'agent', 'nome' => 'Agente', 'permissoes_json' => json_encode(['especiais' => ['painel_agente']])]);
        foreach (['owner', 'agent', 'other'] as $id) {
            DB::table('nexo_auth_users')->insert(['id' => $id, 'name' => $id, 'email' => $id.'@example.org', 'ativo' => 1, 'role' => 'user', 'admin_company_id' => $id === 'owner' ? 'alpha' : null, 'dono' => (int) ($id === 'owner'), 'password_hash' => $hash]);
        }
        DB::table('nexo_rede_acessos')->insert(['user_id' => 'agent', 'tipo' => 'unidade', 'alvo_id' => 'alpha', 'cargo_id' => 'agent']);
    }

    private function device(string $id): array
    {
        $this->postJson('/api/auth/login', ['email' => $id.'@example.org', 'password' => $this->pass])->assertOk();

        return session()->only(['nexo_user', 'nexo_proof']);
    }

    private function form(string $next): array
    {
        return ['current_password' => $this->pass, 'password' => $next, 'password_confirmation' => $next];
    }

    public function test_change_uses_only_prefix_revokes_sessions_and_preserves_other_accounts(): void
    {
        $next = bin2hex(random_bytes(21));
        $digest = strtoupper(sha1($next));
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::response(str_repeat('F', 35).":3\r\n".substr($digest, 5).':0')]);
        $this->postJson(self::CHANGE, $this->form($next))->assertUnauthorized();
        $old = $this->device('agent');
        $this->device('agent');
        $this->postJson(self::CHANGE, ['id' => 'owner'] + $this->form($next))->assertOk()->assertSessionMissing('nexo_user');
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => $req->url() === 'https://api.pwnedpasswords.com/range/'.substr($digest, 0, 5) && $req->body() === '' && $req->hasHeader('Add-Padding', 'true'));
        $this->withSession($old)->getJson('/api/rede')->assertUnauthorized();
        $this->postJson('/api/auth/login', ['email' => 'agent@example.org', 'password' => $this->pass])->assertUnauthorized();
        $this->device('owner');
        $this->pass = $next;
        $this->device('agent');
        $n = new Nexo('alpha');
        $key = $n->table('settings')->where('key', 'like', 'nx_session_audit%')->sole()->key;
        $this->assertEqualsCanonicalizing(['actor', 'event', 'at'], array_keys($n->settings($key)));
    }

    public function test_local_rules_confirmation_and_rate_limit_before_external_lookup(): void
    {
        Http::fake();
        $this->device('owner');
        $form = $this->form(bin2hex(random_bytes(18)));
        foreach ([['current_password' => bin2hex(random_bytes(8))] + $form, ['password_confirmation' => 'different'] + $form, $this->form($this->pass), $this->form(str_repeat('x', 16)), $this->form(str_repeat('á', 37))] as $input) {
            $this->postJson(self::CHANGE, $input)->assertUnprocessable();
        }
        $this->postJson(self::CHANGE, $form)->assertStatus(429);
        Http::assertNothingSent();
    }

    public function test_leak_and_provider_failures_keep_existing_password(): void
    {
        $next = bin2hex(random_bytes(20));
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::sequence()->push(substr(strtoupper(sha1($next)), 5).':9')->pushStatus(503)->push('invalid')->pushFailedConnection()]);
        $this->device('owner');
        foreach ([422, 503, 503, 503] as $status) {
            $this->postJson(self::CHANGE, $this->form($next))->assertStatus($status);
        }
        $this->device('owner');
    }

    public function test_initial_password_is_checked_on_server(): void
    {
        $this->device('owner');
        $next = bin2hex(random_bytes(20));
        Http::fake(['api.pwnedpasswords.com/range/*' => Http::sequence()->push(substr(strtoupper(sha1($next)), 5).':1')->push(str_repeat('F', 35).':2')]);
        $n = new Nexo('alpha');
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Equipe']);
        $data = ['nome' => 'Teste', 'unit' => 'alpha', 'email' => 'new@example.org', 'revision' => 0, 'services' => ['s']];
        $url = '/api/admin/agents/edit';
        foreach ([bin2hex(random_bytes(7)), str_repeat('a', 16), $next] as $value) {
            $this->postJson($url, ['password' => $value] + $data)->assertUnprocessable();
        }
        $this->assertSame(3, DB::table('nexo_auth_users')->count());
        $this->postJson($url, ['password' => bin2hex(random_bytes(16))] + $data)->assertOk();
        Http::assertSentCount(2);
    }
}
