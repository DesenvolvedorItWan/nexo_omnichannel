<?php

namespace Tests\Feature;

use App\Services\Media;
use App\Services\Nexo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PrivacyTest extends TestCase
{
    private const BASE = '/api/admin/privacy/';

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

    private function fixture(string $unit = 'alpha'): Nexo
    {
        $n = new Nexo($unit);
        $at = now()->subDays(90)->toISOString();
        $n->add('contacts', ['id' => 'client', 'name' => 'Exemplo', 'doc' => 'fixture', 'phone' => 'synthetic', 'created_at' => $at]);
        $n->add('atendimento_protocolos', ['id' => 'case', 'contact_id' => 'client', 'aberto_em' => $at, 'encerrado_em' => $at]);
        $n->add('messages', ['id' => 'msg', 'contact_id' => 'client', 'protocolo_id' => 'case', 'body' => 'Exemplo', 'meta_json' => '{"imageUrl":"data:fixture","visitorEncrypted":"fixture"}', 'created_at' => $at]);
        $n->add('media', ['id' => 'media'.$unit, 'contact_id' => 'client', 'protocol' => 'case', 'message_id' => 'msg', 'filename' => 'fixture', 'mime' => 'image/png', 'payload' => 'fixture']);
        $n->add('notas_internas', ['id' => 'note', 'contact_id' => 'client', 'protocolo_id' => 'case', 'corpo' => 'Exemplo', 'created_at' => $at]);

        return $n;
    }

    private function configure(int $days = 60): void
    {
        config(['nexo.privacy_apply' => true, 'nexo.privacy_operators' => ['owner']]);
        $this->device('owner');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $this->postJson(self::BASE.'policy', ['revision' => 0, 'media' => 30, 'messages' => $days, 'contact' => $days])->assertOk();
    }

    private function simulate(): array
    {
        return $this->postJson(self::BASE.'preview', ['code' => 1])->assertOk()->json();
    }

    private function body(array $preview): array
    {
        return ['ticket' => $preview['ticket'], 'confirm' => 'APLICAR 1', 'reviewed' => true, 'reason' => 'retention', 'current_password' => $this->pass];
    }

    public function test_preview_is_read_only_and_apply_is_closed_by_default(): void
    {
        $n = $this->fixture();
        $this->device('agent');
        $this->postJson(self::BASE.'preview', ['code' => 1])->assertForbidden();
        $this->device('owner');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        config(['nexo.privacy_apply' => false]);
        $before = $n->table('settings')->count();
        $p = $this->simulate();
        $this->assertNull($p['ticket']);
        $this->assertNotEmpty($p['blocked']);
        $this->assertSame($before, $n->table('settings')->count());
        $this->postJson(self::BASE.'apply', [])->assertForbidden();
        $this->assertSame('Exemplo', $n->table('contacts')->value('name'));
        $this->assertSame(1, $n->table('media')->count());
    }

    public function test_removes_content_only_in_scope_and_rejects_replay(): void
    {
        $n = $this->fixture();
        $other = $this->fixture('other');
        $n->add('marketing_choices', ['id' => 1, 'phone' => 'synthetic', 'allowed' => 0, 'source' => 'fixture', 'actor' => 'owner', 'changed' => Nexo::now()]);
        $this->configure();
        $link = Media::link($n, 'mediaalpha');
        $p = $this->simulate();
        $this->assertSame([], $p['blocked']);
        $this->assertSame(1, $p['counts']['media']);
        $this->assertSame('Exemplo', $n->table('messages')->value('body'));
        $body = $this->body($p);
        $this->postJson(self::BASE.'apply', ['confirm' => 'wrong'] + $body)->assertUnprocessable();
        $this->postJson(self::BASE.'apply', $body)->assertOk();
        $this->postJson(self::BASE.'apply', $body)->assertConflict();
        $this->getJson($link)->assertNotFound();
        $this->assertSame(1, $n->table('marketing_choices')->where('allowed', 0)->count());
        $this->assertSame(0, $n->table('media')->count());
        $this->assertNull($n->table('contacts')->value('doc'));
        $this->assertSame('Contato anonimizado', $n->table('contacts')->value('name'));
        $this->assertSame('{}', $n->table('messages')->value('meta_json'));
        $this->assertNotSame('Exemplo', $n->table('notas_internas')->value('corpo'));
        $this->assertSame(1, $other->table('media')->count());
        $this->assertSame('Exemplo', $other->table('contacts')->value('name'));
        $this->getJson('/api/admin/privacy')->assertOk()->assertJsonCount(2, 'events')->assertDontSee('Exemplo');
    }

    public function test_changed_data_active_and_recent_contacts_are_protected(): void
    {
        $n = $this->fixture();
        $this->configure();
        $p = $this->simulate();
        $n->table('messages')->update(['body' => 'changed']);
        $this->postJson(self::BASE.'apply', $this->body($p))->assertConflict();
        $n->table('atendimento_protocolos')->update(['encerrado_em' => null]);
        $this->assertNull($this->simulate()['ticket']);
        $n->table('atendimento_protocolos')->update(['encerrado_em' => Nexo::now()]);
        $this->assertNull($this->simulate()['ticket']);
        $this->assertSame(1, $n->table('media')->count());
    }

    public function test_media_only_preserves_text_and_cannot_bypass_operator_check(): void
    {
        $n = $this->fixture();
        $this->configure(180);
        $p = $this->simulate();
        $this->assertSame(['media'], $p['actions']);
        config(['nexo.privacy_operators' => []]);
        $this->postJson(self::BASE.'apply', $this->body($p))->assertForbidden();
        config(['nexo.privacy_operators' => ['owner']]);
        $this->postJson(self::BASE.'apply', $this->body($p))->assertOk();
        $this->assertSame('Exemplo', $n->table('messages')->value('body'));
        $this->assertStringNotContainsString('imageUrl', $n->table('messages')->value('meta_json'));
        $this->assertSame('Exemplo', $n->table('contacts')->value('name'));
    }

    public function test_reauthentication_expiry_and_revision_are_enforced(): void
    {
        $n = $this->fixture();
        $this->configure();
        $body = $this->body($this->simulate());
        $this->postJson(self::BASE.'policy', ['revision' => 0, 'media' => 10, 'messages' => 20, 'contact' => 30])->assertConflict();
        $this->postJson(self::BASE.'policy', ['revision' => 1, 'media' => 30, 'messages' => 20, 'contact' => 10])->assertUnprocessable();
        $this->postJson(self::BASE.'apply', ['current_password' => 'invalid'] + $body)->assertForbidden();
        $this->travel(6)->minutes();
        $this->postJson(self::BASE.'apply', $body)->assertConflict();
        $this->travelBack();
        $this->postJson(self::BASE.'policy', ['revision' => 1, 'media' => 10, 'messages' => 20, 'contact' => 30])->assertOk();
        $this->postJson(self::BASE.'apply', $body)->assertConflict();
        $this->assertSame(1, $n->table('media')->count());
    }

    public function test_queued_and_orphaned_messages_block_cleanup(): void
    {
        $n = $this->fixture();
        $this->configure();
        $n->table('messages')->update(['delivery_status' => 'queued']);
        $this->assertNull($this->simulate()['ticket']);
        $n->table('messages')->update(['delivery_status' => 'sent', 'protocolo_id' => 'unknown']);
        $this->assertNull($this->simulate()['ticket']);
    }

    public function test_media_replacement_and_campaign_link_invalidate_review(): void
    {
        $n = $this->fixture();
        $this->configure();
        $p = $this->simulate();
        $n->table('media')->update(['payload' => 'changed']);
        $this->postJson(self::BASE.'apply', $this->body($p))->assertConflict();
        $p = $this->simulate();
        $n->add('marketing_targets', ['batch' => 'sample', 'contact' => 'client', 'phone' => 'synthetic']);
        $this->postJson(self::BASE.'apply', $this->body($p))->assertConflict();
        $this->assertNull($this->simulate()['ticket']);
        $this->assertSame(1, $n->table('media')->count());
    }
}
