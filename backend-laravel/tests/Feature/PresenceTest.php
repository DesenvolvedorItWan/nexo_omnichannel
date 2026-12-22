<?php

namespace Tests\Feature;

use App\Services\AgentPresence;
use App\Services\Distribution;
use App\Services\Nexo;
use App\Services\ServiceClock;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PresenceTest extends TestCase
{
    private Nexo $n;

    const URL = '/api/conversas/presenca';

    protected function setUp(): void
    {
        parent::setUp();
        $n = $this->n = new Nexo('alpha');
        DB::table('nexo_rede_empresas')->insert(['id' => 'alpha', 'nome' => 'Empresa', 'status' => 'ativa']);
        DB::table('nexo_rede_unidades')->insert(['id' => 'alpha', 'nome' => 'Empresa', 'empresa_id' => 'alpha', 'status' => 'ativa', 'principal' => 1]);
        foreach (['a' => 'agente', 'b' => 'supervisor', 'x' => 'supervisor'] as $id => $role) {
            DB::table('nexo_auth_users')->insert(['id' => $id, 'email' => $id.'@example.org', 'name' => $id, 'dono' => 0, 'role' => 'user', 'ativo' => 1, 'password_hash' => 'unused']);
            DB::table('nexo_rede_cargos')->insert(['id' => $id, 'permissoes_json' => json_encode(['especiais' => ['painel_'.$role]])]);
            DB::table('nexo_rede_acessos')->insert(['user_id' => $id, 'tipo' => 'unidade', 'alvo_id' => 'alpha', 'cargo_id' => $id]);
            $n->add('wa_setor_membros', ['user_id' => $id, 'setor_id' => $id === 'x' ? 'other' : 's']);
        }
        $n->save('leal_atendimento', ['days' => range(0, 6), 'start' => '00:00', 'end' => '24:00']);
        $n->save('atendimento_distribuicao', ['ligada' => true]);
        $n->add('wa_presenca', ['user_id' => 'a', 'disponivel' => 1, 'visto_em' => Nexo::now()]);
        foreach (['c1', 'c2'] as $id) {
            $n->add('contacts', ['id' => $id, 'name' => $id, 'phone' => $id, 'setor_id' => 's', 'wa_numero_id' => 'l', 'created_at' => Nexo::now()]);
            $n->add('atendimento_protocolos', ['id' => $id, 'contact_id' => $id, 'aberto_em' => Nexo::now()]);
        }
        $this->loginAs('a');
    }

    private function loginAs(string $id): void
    {
        $this->withSession(['nexo_user' => $id, 'nexo_unit' => 'alpha']);
    }

    public function test_pause_expiry_heartbeat_and_audit(): void
    {
        $this->postJson(self::URL, ['action' => 'pause', 'type' => 'Almoço', 'minutes' => 1, 'reason' => 'Refeição'])->assertOk()->assertJsonPath('presence.status', 'paused');
        $d = new Distribution($this->n);
        $this->assertSame(0, $d->run());
        $this->travel(61)->seconds();
        $this->assertSame('online', (new AgentPresence($this->n))->beat('a')['status']);
        $this->assertSame(2, $d->run());
        $this->assertSame(2, $this->n->table('settings')->where('key', 'like', 'nx_presence_log%')->count());
        $this->travel(91)->seconds();
        $this->assertFalse($d->online('a'));
    }

    public function test_supervisor_suspension_and_scope(): void
    {
        $v = ['action' => 'suspend', 'target' => 'a', 'minutes' => 60, 'reason' => 'Treinamento'];
        $this->loginAs('x');
        $this->postJson(self::URL, $v)->assertForbidden();
        $this->loginAs('b');
        $this->postJson(self::URL, $v)->assertOk()->assertJsonPath('presence.author', 'b');
        $this->loginAs('a');
        $this->postJson(self::URL, ['action' => 'resume'])->assertForbidden();
        $this->postJson(self::URL, ['action' => 'types', 'types' => ['Teste']])->assertForbidden();
        $this->assertSame(0, (new Distribution($this->n))->run());
        $this->loginAs('b');
        $this->postJson(self::URL, ['action' => 'release', 'target' => 'a'])->assertOk();
    }

    public function test_limits_and_accounts(): void
    {
        $d = new Distribution($this->n);
        $this->n->save('itwan_agent_a', ['profile' => 'p']);
        foreach ([['receptive' => 0], ['capacity' => 0], ['accounts' => ['other']], ['services' => ['other']], ['balance' => false], ['enabled' => false]] as $v) {
            $this->n->save('itwan_profiles', [['id' => 'p'] + $v]);
            $this->assertSame(0, $d->run());
        }
        $this->n->save('itwan_profiles', [['id' => 'p', 'accounts' => ['l'], 'receptive' => 1]]);
        $this->assertSame(1, $d->run());
        $this->assertSame(0, $d->run());
        $this->travel(60)->seconds();
        $this->assertSame(1, $d->run());
    }

    public function test_revision_and_server_permissions(): void
    {
        DB::table('nexo_auth_users')->where('id', 'b')->update(['dono' => 1]);
        $this->loginAs('b');
        $profile = ['name' => 'Operação', 'unit' => 'alpha', 'revision' => 0, 'start' => false, 'pickup' => false, 'transfer' => false, 'finish' => false, 'hsm' => false];
        $this->postJson('/api/admin/agents/profile', $profile)->assertOk();
        $this->postJson('/api/admin/agents/profile', $profile)->assertConflict();
        $this->n->save('itwan_agent_a', ['profile' => $this->n->settings('itwan_profiles')[0]['id']]);
        $this->loginAs('a');
        $this->postJson('/api/conversas/c1/atendimento', ['acao' => 'assumir'])->assertStatus(409);
        $this->postJson('/api/conversas/campanha', [])->assertForbidden();
        $n = $this->n;
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Equipe', 'ordem' => 1, 'criado_em' => Nexo::now(), 'cor' => '#123456']);
        $this->postJson('/api/conversas/contato', ['nome' => 'Teste', 'telefone' => '91999999999', 'setor' => 's'])->assertForbidden();
        $n->table('contacts')->where('id', 'c1')->update(['atendente_id' => 'a']);
        $this->postJson('/api/conversas/c1/atendimento', ['acao' => 'transferir', 'userId' => 'b', 'protocolo' => 'c1'])->assertForbidden();
        $this->postJson('/api/conversas/c1/atendimento', ['acao' => 'finalizar', 'classificacao' => 'Ok', 'protocolo' => 'c1'])->assertForbidden();
    }

    public function test_restricted_supervisor_and_manual_pickup(): void
    {
        $n = $this->n;
        $n->save('itwan_agent_b', ['account' => 'other']);
        $n->save('itwan_agent_a', ['account' => 'l']);
        $this->loginAs('b');
        $this->postJson(self::URL, ['action' => 'suspend', 'target' => 'a', 'minutes' => 15, 'reason' => 'Teste'])->assertForbidden();
        $this->getJson('/api/conversas/gestao')->assertOk()->assertJsonCount(0, 'contacts')->assertJsonCount(0, 'agents');
        $this->loginAs('a');
        $this->postJson(self::URL, ['disponivel' => false])->assertOk();
        $this->postJson('/api/conversas/c1/atendimento', ['acao' => 'assumir', 'protocolo' => 'c1'])->assertConflict();
        $this->postJson(self::URL, ['disponivel' => true])->assertOk();
        $this->postJson('/api/conversas/c1/atendimento', ['acao' => 'assumir', 'protocolo' => 'c1'])->assertOk();
        $this->assertSame('a', $n->table('contacts')->where('id', 'c1')->value('atendente_id'));
    }

    public function test_queue_guards_priority_and_restart(): void
    {
        $n = $this->n;
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Fila']);
        $d = new Distribution($n);
        $n->save('atendimento_distribuicao', ['ligada' => false]);
        $this->assertSame(0, $d->run());
        $n->save('atendimento_distribuicao', ['ligada' => true, 'batchSize' => 1]);
        foreach ([['balance' => false], ['active' => false], ['shift' => 'closed']] as $rule) {
            $n->save('nx_service_s', $rule);
            $this->assertSame(0, $d->run());
        }
        $n->save('nx_service_s', ['active' => true, 'fixed' => true]);
        $n->save('nx_queue_offset', 0);
        $n->save('priority_c2', true);
        $this->assertSame(1, $d->run());
        $this->assertSame('a', $n->table('contacts')->where('id', 'c2')->value('atendente_id'));
        $n->table('contacts')->where('id', 'c1')->update(['vendedor_id' => 'x']);
        $this->assertSame(0, $d->run());
        $n->table('contacts')->where('id', 'c1')->update(['vendedor_id' => 'a']);
        $n->put('painel_estado', ['protocolo' => 'c1'], ['pendente' => 1]);
        $this->assertSame(0, $d->run());
        $n->put('painel_estado', ['protocolo' => 'c1'], ['pendente' => 0]);
        $this->assertSame(1, (new Distribution($n))->run());
        $this->assertSame(0, $d->run());
        $this->assertSame(2, $n->table('atendimento_eventos')->where('tipo', 'distribuicao')->count());
    }

    public function test_pending_sla_thresholds_and_elapsed_expiration(): void
    {
        $n = $this->n;
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Fila']);
        $n->save('nx_service_s', ['active' => true, 'target' => 5, 'alert' => 6, 'closePending' => 10]);
        $this->travelTo(now()->parse('2026-12-21T12:00Z'));
        $n->table('atendimento_protocolos')->update(['aberto_em' => Nexo::now()]);
        $n->put('painel_estado', ['protocolo' => 'c1'], ['pendente' => 1]);
        $clock = new ServiceClock($n);
        $this->travel(299)->seconds();
        $clock->expire();
        $this->assertSame(0, $clock->stats()['s']['late']);
        $this->travel(1)->seconds();
        $clock->expire();
        $clock->expire();
        $this->assertSame(['waiting' => 1, 'pending' => 1, 'late' => 2, 'alerts' => 0], $clock->stats()['s']);
        $this->travel(60)->seconds();
        $clock->expire();
        $clock->expire();
        foreach (['sla_alert', 'sla_violation'] as $event) {
            $this->assertSame(2, $n->table('atendimento_eventos')->where('tipo', $event)->count());
        }
        $this->travel(240)->seconds();
        $clock->expire();
        $this->assertNotNull($n->table('atendimento_protocolos')->where('id', 'c1')->value('encerrado_em'));
    }

    public function test_service_order_and_transfer_denied(): void
    {
        $n = $this->n;
        $m = require database_path('migrations/2026_12_23_000017_service_order.php');
        $m->down();
        foreach (['s' => null, 'other' => 0, 'third' => 3, 'zzz' => 3] as $id => $ordem) {
            $n->add('wa_setores', compact('id', 'ordem') + ['nome' => $id]);
        }
        $m->up();
        $this->assertSame([3, 4, 5, 6], $n->table('wa_setores')->orderBy('ordem')->pluck('ordem')->map(fn ($i) => (int) $i)->all());
        $n->table('contacts')->where('id', 'c1')->update(['atendente_id' => 'a']);
        $n->add('wa_setor_membros', ['user_id' => 'a', 'setor_id' => 'other']);
        $n->save('nx_service_other', ['transfer' => false]);
        $this->postJson('/api/conversas/c1/atendimento', ['acao' => 'setor', 'setorId' => 'other', 'protocolo' => 'c1'])->assertConflict();
        $this->assertSame('a', $n->table('contacts')->where('id', 'c1')->value('atendente_id'));
        $n->save('nx_service_s', ['requireNote' => true, 'questions' => 'Como resolveu?']);
        $this->postJson('/api/conversas/c1/atendimento', ['acao' => 'finalizar', 'classificacao' => 'Ok', 'protocolo' => 'c1'])->assertUnprocessable();
        $m->down();
        $this->assertNull($n->table('wa_setores')->where('id', 's')->value('ordem'));
    }

    public function test_server_pagination_filters_and_export_permissions(): void
    {
        $n = $this->n;
        $this->getJson('/api/admin/agents/archive')->assertForbidden();
        $a = $b = [];
        for ($i = 3; $i <= 1400; $i++) {
            $a[] = ['scope_id' => 'alpha', 'id' => 'c'.$i, 'code' => $i, 'name' => 'Nome '.$i, 'phone' => '919000'.$i, 'setor_id' => 's', 'wa_numero_id' => 'l', 'created_at' => Nexo::now()];
            $b[] = ['scope_id' => 'alpha', 'id' => 'p'.$i, 'contact_id' => 'c'.$i, 'code' => $i, 'channel_type' => 'whatsapp', 'aberto_em' => Nexo::now()];
        }
        foreach (array_chunk($a, 100) as $batch) {
            DB::table('nexo_contacts')->insert($batch);
        }
        foreach (array_chunk($b, 100) as $batch) {
            DB::table('nexo_atendimento_protocolos')->insert($batch);
        }
        $path = '/api/conversas/painel?area=queue&size=50&page=';
        $first = $this->getJson($path.'1')->assertOk()->assertJsonPath('paging.total', 1400)->assertJsonCount(50, 'contatos')->json('contatos');
        $second = $this->getJson($path.'2')->assertOk()->assertJsonCount(50, 'contatos')->json('contatos');
        $this->assertEmpty(array_intersect(array_column($first, 'id'), array_column($second, 'id')));
        $this->getJson($path.'28')->assertOk()->assertJsonCount(50, 'contatos');
        $this->getJson($path.'1&channel=WhatsApp&q=Nome%201400')->assertOk()->assertJsonCount(1, 'contatos');
        $this->getJson($path.'1&status=unread')->assertOk()->assertJsonCount(0, 'contatos');
        DB::table('nexo_auth_users')->where('id', 'a')->update(['dono' => 1]);
        $n->table('atendimento_protocolos')->where('id', 'p1400')->update(['encerrado_em' => Nexo::now()]);
        $this->getJson('/api/admin/agents/archive?scope=closed')->assertOk()->assertJsonPath('paging.total', 1)->assertJsonPath('rows.0.Protocolo', '1400');
        $this->getJson('/api/admin/agents/archive?scope=open&page=28')->assertOk()->assertJsonCount(49, 'rows');
    }
}
