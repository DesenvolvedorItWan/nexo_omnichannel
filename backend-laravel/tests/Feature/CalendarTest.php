<?php

namespace Tests\Feature;

use App\Services\Distribution;
use App\Services\Nexo;
use App\Services\ServiceClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class CalendarTest extends TestCase
{
    private function setupUnit(): Nexo
    {
        $n = new Nexo('alpha');
        $n->save('itwan_work_hours', [['id' => 'a', 'name' => 'Noite', 'slots' => [['days' => [1], 'start' => '22:00', 'end' => '02:00']], 'exceptions' => ['2026-12-29', ['type' => 'annual', 'date' => '2000-12-25'], ['type' => 'date', 'date' => '2026-12-25', 'start' => '10:00', 'end' => '11:00'], ['type' => 'range', 'date' => '2027-01-01', 'until' => '2027-01-05']]], ['id' => 'b', 'slots' => [['days' => range(0, 6), 'start' => '08:00', 'end' => '18:00']], 'exceptions' => [['type' => 'annual', 'date' => '2000-12-25']]]]);

        return $n;
    }

    public function test_calendar_boundaries_sla_and_backfill(): void
    {
        $n = $this->setupUnit();
        $m = require database_path('migrations/2026_12_23_000016_calendar.php');
        $m->up();
        $m->up();
        $this->assertSame('date', $n->settings('itwan_work_hours')[0]['exceptions'][0]['type']);
        $clock = new ServiceClock($n);
        foreach (['2026-12-21 21:59' => false, '2026-12-21 22:00' => true, '2026-12-22 01:59' => true, '2026-12-22 02:00' => false, '2026-12-29 01:00' => false, '2026-12-25 10:00' => true, '2027-01-04 23:00' => false, '2027-01-05 01:00' => false] as $at => $expected) {
            $this->assertSame($expected, $clock->working('a', CarbonImmutable::parse($at, 'America/Belem')), $at);
        }
        $this->assertFalse($clock->working('b', CarbonImmutable::parse('2027-12-25T15:00Z')));
        $this->travelTo(now()->parse('2026-12-22T04:00Z'));
        $this->assertSame(180, $clock->minutes(['shift' => 'a'], '2026-12-21T23:00Z'));
        $this->assertSame('25/12/2026 10:00', $clock->next('a'));
        $m->down();
        $this->assertSame('2026-12-29', $n->settings('itwan_work_hours')[0]['exceptions'][0]);
    }

    public function test_late_cutoff_matches_sla_across_boundaries(): void
    {
        $n = $this->setupUnit();
        $clock = new ServiceClock($n);
        $rule = ['shift' => 'a', 'target' => 5];
        $cases = [
            '2026-12-22T04:00Z' => '2026-12-22T03:55:00Z',
            '2026-12-22T05:00Z' => '2026-12-22T04:55:00Z',
            '2026-12-22T05:30Z' => '2026-12-22T04:55:00Z',
            '2026-12-22T03:02Z' => '2026-12-22T02:57:00Z',
            '2026-12-25T14:00Z' => '2026-12-25T13:55:00Z',
        ];
        foreach ($cases as $now => $expected) {
            $instant = CarbonImmutable::parse($now);
            $this->travelTo($instant);
            $cutoff = $clock->lateCutoff($rule, $instant);
            $this->assertSame(CarbonImmutable::parse($expected)->timestamp, $cutoff, $now);
            $atCutoff = CarbonImmutable::createFromTimestampUTC($cutoff)->format('Y-m-d\TH:i:s.v\Z');
            $afterCutoff = CarbonImmutable::createFromTimestampUTC($cutoff + 1)->format('Y-m-d\TH:i:s.v\Z');
            $this->assertTrue($clock->sla($rule, $atCutoff)['late'], $now);
            $this->assertFalse($clock->sla($rule, $afterCutoff)['late'], $now);
        }
        $this->assertNull($clock->lateCutoff(['shift' => 'missing', 'target' => 5]));
        $n->save('itwan_work_hours', [
            ['id' => 'off', 'active' => false, 'slots' => [['days' => range(0, 6), 'start' => '00:00', 'end' => '24:00']], 'exceptions' => []],
            ['id' => 'special', 'active' => true, 'slots' => [], 'exceptions' => [['type' => 'date', 'date' => '2026-12-25', 'start' => '10:00', 'end' => '11:00']]],
            ['id' => 'empty', 'active' => true, 'slots' => [], 'exceptions' => []],
        ]);
        $clock = new ServiceClock($n);
        $this->assertNull($clock->lateCutoff(['shift' => 'off', 'target' => 5]));
        $this->assertNull($clock->lateCutoff(['shift' => 'empty', 'target' => 5]));
        $special = $clock->lateCutoff(['shift' => 'special', 'target' => 5], CarbonImmutable::parse('2026-12-25T14:00Z'));
        $this->assertSame(CarbonImmutable::parse('2026-12-25T13:55:00Z')->timestamp, $special);
    }

    public function test_scope_and_priority(): void
    {
        $n = $this->setupUnit();
        $this->travelTo(now()->parse('2026-12-21T23:00Z'));
        $n->save('nx_timezone', 'UTC');
        $n->save('nx_service_s', ['shift' => 'a']);
        $n->save('itwan_profiles', [['id' => 'p', 'shift' => 'b']]);
        $d = new Distribution($n);
        $this->assertTrue($d->onDuty('u', 's'));
        $n->save('itwan_agent_u', ['profile' => 'p']);
        $this->assertFalse($d->onDuty('u', 's'));
        $n->save('itwan_agent_u', ['profile' => 'p', 'shift' => 'a']);
        $this->assertTrue($d->onDuty('u', 's'));
        $this->assertFalse((new ServiceClock(new Nexo('beta')))->working('a'));
        $n->save('nx_timezone', 'America/Belem');
        $this->assertFalse($d->onDuty('u', 's'));
    }

    public function test_conflicts(): void
    {
        $g = $this->setupUnit()->settings('itwan_work_hours')[0];
        ServiceClock::validate($g);
        $g['slots'][] = ['days' => [2], 'start' => '01:59', 'end' => '03:00'];
        $this->expectException(HttpException::class);
        ServiceClock::validate($g);
    }

    public function test_expiration_preserves_open_agent(): void
    {
        $n = $this->setupUnit();
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Equipe', 'ordem' => 1, 'criado_em' => Nexo::now(), 'cor' => '#123456']);
        $n->save('nx_service_s', ['active' => true, 'shift' => 'a', 'closeQueue' => 20]);
        foreach (['assigned', 'queue'] as $id) {
            $n->add('contacts', ['id' => $id, 'name' => $id, 'phone' => $id, 'setor_id' => 's', 'atendente_id' => $id === 'assigned' ? 'u' : null, 'created_at' => Nexo::now()]);
            $n->add('atendimento_protocolos', ['id' => $id, 'contact_id' => $id, 'aberto_em' => now()->subHour()->toISOString()]);
        }
        (new ServiceClock($n))->expire();
        $this->assertSame(['assigned'], $n->table('atendimento_protocolos')->whereNull('encerrado_em')->pluck('id')->all());
    }

    public function test_admin_backfill_preview_and_audit(): void
    {
        foreach (['alpha', 'beta'] as $unit) {
            DB::table('nexo_rede_empresas')->insert(['id' => $unit, 'nome' => $unit, 'status' => 'ativa']);
            DB::table('nexo_rede_unidades')->insert(['id' => $unit, 'nome' => $unit, 'empresa_id' => $unit, 'status' => 'ativa', 'principal' => 1]);
        }
        DB::table('nexo_auth_users')->insert(['id' => 'owner', 'email' => 'owner@example.org', 'name' => 'Owner', 'admin_company_id' => 'alpha', 'dono' => 1, 'role' => 'admin', 'ativo' => 1, 'password_hash' => 'unused']);
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);

        $this->travelTo(now()->parse('2026-12-21T23:00Z'));
        $g = ['unit' => 'alpha', 'timezone' => 'UTC', 'name' => 'Noite', 'active' => true, 'defaultGroup' => true, 'slots' => [['days' => [1], 'start' => '22:00', 'end' => '02:00']], 'exceptions' => ['2026-12-25']];
        $this->postJson('/api/admin/agents/shifts', $g)->assertOk();
        $this->getJson('/api/admin/agents')->assertOk()->assertJsonPath('timezone', 'UTC')->assertJsonPath('shifts.0.openNow', true)->assertJsonPath('shifts.0.exceptions.0.type', 'date');
        $this->assertTrue((new Nexo('alpha'))->table('settings')->where('key', 'like', 'nx_hours_audit%')->exists());
        $this->postJson('/api/admin/agents/shifts', ['unit' => 'beta'] + $g)->assertConflict();
        $this->postJson('/api/admin/agents/shifts', ['timezone' => 'fake'] + $g)->assertUnprocessable();
        $this->postJson('/api/admin/agents/shifts', ['exceptions' => ['2026-12-25', '2026-12-25']] + $g)->assertUnprocessable();
    }
}
