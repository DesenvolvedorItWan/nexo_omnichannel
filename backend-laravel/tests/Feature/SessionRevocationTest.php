<?php

namespace Tests\Feature;

use App\Services\Nexo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class SessionRevocationTest extends TestCase
{
    private const REVOKE = '/api/admin/agents/revoke-sessions';

    private string $pass;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->pass = bin2hex(random_bytes(18));
        $hash = Hash::make($this->pass);
        DB::table('nexo_rede_empresas')->insert(['id' => 'alpha', 'nome' => 'Empresa', 'status' => 'ativa']);
        DB::table('nexo_rede_unidades')->insert(['id' => 'alpha', 'nome' => 'Empresa', 'empresa_id' => 'alpha', 'status' => 'ativa', 'principal' => 1]);
        DB::table('nexo_rede_cargos')->insert(['id' => 'agent', 'permissoes_json' => json_encode(['especiais' => ['painel_agente']])]);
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

    public function test_password_change_invalidates_both_devices_and_preserves_other_users(): void
    {
        $first = $this->device('agent');
        $a = session()->getId();
        $second = $this->device('agent');
        $this->assertNotSame($a, session()->getId());
        $owner = $this->device('owner');
        $this->pass = bin2hex(random_bytes(18));
        DB::table('nexo_auth_users')->where('id', 'agent')->update(['password_hash' => Hash::make($this->pass)]);
        $this->withSession($first)->getJson('/api/rede')->assertUnauthorized();
        $this->withSession($second)->getJson('/api/auth/status')->assertJsonPath('authenticated', false)->assertSessionMissing('nexo_user');
        $this->withSession($owner)->getJson('/api/rede')->assertOk();
        $this->device('agent');
        $this->getJson('/api/auth/status')->assertJsonPath('authenticated', true);
    }

    public function test_global_logout_requires_authorized_admin_and_records_only_audit_metadata(): void
    {
        $data = ['id' => 'agent', 'confirm' => true];
        $this->postJson(self::REVOKE, $data)->assertUnauthorized();
        $old = $this->device('agent');
        $this->postJson(self::REVOKE, $data)->assertForbidden();
        $this->device('owner');
        $this->postJson(self::REVOKE, ['id' => 'agent'])->assertUnprocessable();
        foreach (['other', 'owner'] as $id) {
            $this->postJson(self::REVOKE, ['id' => $id, 'confirm' => true])->assertNotFound();
        }
        $this->postJson(self::REVOKE, $data)->assertOk();
        $this->getJson('/api/rede')->assertOk();
        $row = (new Nexo('alpha'))->table('settings')->where('key', 'like', 'nx_session_audit%')->sole();
        $audit = (new Nexo('alpha'))->settings($row->key);
        $this->assertEqualsCanonicalizing(['event', 'actor', 'target', 'at'], array_keys($audit));
        $this->assertSame('owner', $audit['actor']);
        $this->assertSame('agent', $audit['target']);
        $this->withSession($old)->getJson('/api/rede')->assertUnauthorized()->assertHeader('X-Nexo-Session', 'ended')->assertSessionMissing('nexo_user');
        $this->device('agent');
        $this->getJson('/api/auth/status')->assertJsonPath('authenticated', true);
    }

    public function test_legacy_and_mismatched_sessions_are_rejected(): void
    {
        $this->session(['nexo_user' => 'owner']);
        $this->getJson('/api/rede')->assertUnauthorized();
        $device = $this->device('agent');
        $device['nexo_user'] = 'owner';
        $this->withSession($device)->getJson('/api/admin/agents')->assertUnauthorized();
    }

    public function test_rollback_preserves_accounts(): void
    {
        $migration = require database_path('migrations/2026_12_27_000022_session_version.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('nexo_auth_users', 'session_version'));
        $this->assertSame(3, DB::table('nexo_auth_users')->count());
        $migration->up();
        $this->device('owner');
    }
}
