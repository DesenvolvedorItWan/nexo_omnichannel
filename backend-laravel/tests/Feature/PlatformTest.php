<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlatformTest extends TestCase
{
    public function test_provisioning_and_isolation(): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response(str_repeat('A', 35).':1')]);
        $password = bin2hex(random_bytes(18));
        $this->artisan('nexo:platform-user', ['email' => 'op@example.org', 'name' => 'ITWAN'])
            ->expectsQuestion('Senha exclusiva para a plataforma', $password)->assertSuccessful();

        $login = function ($email) use ($password) {
            $this->postJson('/api/auth/login', compact('email', 'password'))->assertOk();
        };
        $login('op@example.org');
        $this->getJson('/api/auth/status')->assertJsonPath('user.platform', true);
        $this->getJson('/api/conversas/painel')->assertForbidden();
        $this->getJson('/api/admin/company/business')->assertForbidden();
        foreach (['Alfa', 'Beta'] as $name) {
            $ids[] = $this->postJson('/api/rede/empresas', ['nome' => $name])->assertOk()->json('id');
        }
        $list = $this->getJson('/api/platform')->assertOk()->assertJsonMissingPath('users.0.password_hash')->json();
        [$a,$b] = $list['units'];
        $this->assertArrayNotHasKey('services', $a);
        $url = '/api/platform/companies/'.$ids[0];
        $this->patchJson($url, ['nome' => 'Alfa corrigida', 'previous' => 'Alfa'])->assertOk();
        $this->patchJson($url, ['nome' => 'Duplicada', 'previous' => 'Alfa'])->assertConflict();
        $this->patchJson($url, ['nome' => 'Beta', 'previous' => 'Alfa corrigida'])->assertConflict();
        $this->assertDatabaseHas('nexo_rede_empresas', ['id' => $ids[0], 'nome' => 'Alfa corrigida']);
        $payload = ['name' => 'Admin', 'email' => 'admin@example.org', 'password' => $password, 'company' => $a['empresa_id']];
        $this->postJson('/api/platform/users', $payload + ['profile' => 'agente'])->assertUnprocessable();
        $users['admin'] = $this->postJson('/api/platform/users', $payload)->assertOk()->json('id');
        $meta = '/api/platform/meta/'.$a['id'];
        $this->getJson($meta)->assertOk()->assertJsonMissingPath('sources')->assertJsonMissingPath('account.token');
        $this->postJson($meta, ['unit' => $a['id'], 'action' => 'line'])->assertForbidden();
        config(['nexo.app' => '123', 'nexo.signup' => '456', 'nexo.secret' => 'fake', 'nexo.verify' => 'verify', 'nexo.origin' => 'https://example.org']);
        $state = $this->postJson($meta, ['unit' => $a['id'], 'action' => 'start'])->assertOk()->json('state');
        $this->postJson('/api/platform/meta/'.$b['id'], ['unit' => $b['id'], 'action' => 'connect', 'state' => $state, 'code' => 'test', 'waba' => '123'])->assertForbidden();
        $login('admin@example.org');
        $this->postJson('/api/admin/company/business', ['unit' => $a['id'], 'action' => 'start'])->assertForbidden();
        $this->getJson($meta)->assertForbidden();
        $this->getJson('/api/admin/agents/services')->assertJsonCount(0, 'rows');
        $base = '/api/admin/company';
        $this->getJson($base)->assertJsonCount(0, 'channels')->assertJsonCount(0, 'destinations');
        $this->postJson($base.'/business', ['unit' => $a['id'], 'action' => 'line', 'phone' => '123', 'waba' => '456', 'token' => 'fixture', 'name' => 'Teste'])->assertOk();
        foreach (['instagram' => '12345', 'webchat' => 'https://example.org', 'cvcrm' => 'https://demo.cvcrm.com.br'] as $type => $ref) {
            $this->postJson($base.'/connectors', ['unit' => $a['id'], 'type' => $type, 'ref' => $ref, 'name' => $type])->assertOk();
        }
        $company = $this->getJson($base)->assertOk()->assertJsonCount(3, 'channels')->assertJsonPath('integrations.0.active', false)->json();
        foreach ($company['channels'] as $channel) {
            $this->assertFalse($channel['active']);
            $this->assertFalse($channel['survey']);
        }
        $this->postJson('/api/admin/agents/services', ['unit' => $a['id'], 'nome' => 'Fila teste'])->assertOk();
        $this->getJson('/api/admin/agents/services')->assertJsonPath('rows.0.active', false)->assertJsonPath('rows.0.survey', false);
        $this->postJson('/api/admin/agents/services', ['unit' => $a['id'], 'nome' => 'Outro'])->assertOk();
        $service = DB::table('nexo_wa_setores')->where('scope_id', $a['id'])->value('id');
        foreach (['agente', 'supervisor'] as $revision => $profile) {
            $this->postJson('/api/admin/agents/edit', ['nome' => $profile, 'role' => $profile, 'email' => $profile.'@example.org', 'password' => $password, 'unit' => $a['id'], 'revision' => $revision, 'enabled' => true, 'services' => [$service]])->assertOk();
            $users[$profile] = DB::table('nexo_auth_users')->where('email', $profile.'@example.org')->value('id');
        }
        foreach ($users as $profile => $id) {
            $login($profile.'@example.org');
            $this->getJson('/api/rede')->assertOk()->assertJsonCount(1, 'empresas')->assertJsonPath('empresaAtual.id', $a['empresa_id']);
            $this->getJson('/api/platform')->assertForbidden();
            $this->getJson('/api/conversas/painel', ['x-nexo-unidade' => $b['id']])->assertForbidden();
            $this->postJson('/api/rede/unidade-atual', ['unidadeId' => $b['id']])->assertForbidden();
            $this->patchJson('/api/rede/empresas/'.$b['empresa_id'], ['nome' => 'Invasão'])->assertForbidden();
            $this->getJson('/api/admin/company/business')->assertStatus($profile === 'admin' ? 200 : 403);
            if ($profile === 'supervisor') {
                $this->getJson('/api/conversas/gestao')->assertOk()->assertJsonCount(1, 'services')->assertJsonPath('services.0.id', $service);
            } elseif ($profile === 'agente') {
                $this->getJson('/api/conversas/gestao')->assertForbidden();
            }
            if ($profile !== 'admin') {
                $this->getJson('/api/conversas/painel')->assertOk()->assertJsonCount(1, 'setores');
            }
        }
        $login('op@example.org');
        $this->getJson('/api/platform')->assertJsonCount(1, 'users');
        $this->patchJson('/api/platform/users/'.$id, ['active' => false, 'version' => 0])->assertNotFound();
        $id = $users['admin'];
        $version = DB::table('nexo_auth_users')->where('id', $id)->value('session_version');
        $this->patchJson('/api/platform/users/'.$id, ['active' => false, 'version' => $version])->assertOk();
        $this->patchJson('/api/platform/users/'.$id, ['active' => true, 'version' => $version])->assertStatus(409);
        $this->postJson('/api/auth/login', ['email' => 'admin@example.org', 'password' => $password])->assertUnauthorized();
        $this->patchJson('/api/platform/users/'.$id, ['active' => true, 'version' => $version + 1])->assertOk();
        $newPassword = bin2hex(random_bytes(18));
        $this->patchJson('/api/platform/users/'.$id, ['email' => 'novo@example.org', 'password' => $newPassword, 'active' => true, 'version' => $version + 2])->assertOk();
        $this->postJson('/api/auth/login', ['email' => 'admin@example.org', 'password' => $password])->assertUnauthorized();
        $this->postJson('/api/auth/login', ['email' => 'novo@example.org', 'password' => $newPassword])->assertOk();
        $this->getJson('/api/rede')->assertOk();
    }

    public function test_an_unassigned_owner_needs_an_explicit_company_and_old_sessions_expire(): void
    {
        $hash = Hash::make(bin2hex(random_bytes(18)));
        foreach (['operator', 'legacy'] as $id) {
            DB::table('nexo_auth_users')->insert(['id' => $id, 'name' => $id, 'email' => $id.'@example.org', 'role' => 'user', 'ativo' => 1, 'password_hash' => $hash, 'dono' => (int) ($id === 'legacy'), 'platform_operator' => (int) ($id === 'operator')]);
        }
        $this->withSession(['nexo_user' => 'legacy'])->getJson('/api/rede')->assertForbidden();
        $this->withSession(['nexo_user' => 'operator']);
        $company = $this->postJson('/api/rede/empresas', ['nome' => 'Empresa sintética'])->assertOk()->json('id');
        $this->patchJson('/api/platform/users/legacy', ['company' => $company, 'active' => true, 'version' => 0])->assertOk();
        $this->patchJson('/api/platform/users/legacy', ['company' => $company, 'active' => true, 'version' => 1])->assertUnprocessable();
        $this->withSession(['nexo_user' => 'legacy'])->getJson('/api/rede')->assertJsonPath('empresaAtual.id', $company);
        $proof = session('nexo_proof');
        $this->withSession(['nexo_user' => 'operator'])->patchJson('/api/platform/users/legacy', ['active' => false, 'version' => 1])->assertOk();
        $this->patchJson('/api/platform/users/legacy', ['active' => true, 'version' => 2])->assertOk();
        $this->withSession(['nexo_user' => 'legacy', 'nexo_proof' => $proof])->getJson('/api/rede')->assertUnauthorized();
    }
}
