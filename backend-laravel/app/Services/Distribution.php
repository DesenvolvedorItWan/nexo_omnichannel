<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

final class Distribution
{
    public function __construct(private Nexo $n) {}

    public function working(?string $shift, ?\DateTimeInterface $instant = null): bool
    {
        return (new ServiceClock($this->n))->working($shift, $instant);
    }

    public function onDuty(string $id, ?string $service): bool
    {
        return $this->working($this->policy($id)['shift'] ?: ($this->n->settings('nx_service_'.$service)['shift'] ?? null));
    }

    public function policy(string $id): array
    {
        $a = $this->n->settings('itwan_agent_'.$id);
        $profile = collect($this->n->settings('itwan_profiles'))->firstWhere('id', $a['profile'] ?? '') ?? [];
        $a['shift'] = ($a['shift'] ?? '') ?: ($profile['shift'] ?? '');

        $accounts = $profile['accounts'] ?? [];
        if (! empty($a['account'])) {
            if ($accounts && ! in_array($a['account'], $accounts, true)) {
                $a['enabled'] = false;
            }
            $accounts = [$a['account']];
        }
        $a['accounts'] = $accounts;
        $a['priorities'] = ($a['priorities'] ?? []) + ($profile['priorities'] ?? []);
        foreach (['enabled', 'balance'] as $flag) {
            $a[$flag] = ($a[$flag] ?? true) && ($profile[$flag] ?? true);
        }
        if (! empty($a['profile']) && ! $profile) {
            $a['enabled'] = false;
        }

        return $a + $profile;
    }

    public function online(string $id): bool
    {
        return (new AgentPresence($this->n))->state($id)['status'] === 'online';
    }

    public function reserve(object $c, string $id, bool $automatic = true, bool $outbound = false): bool
    {
        $n = $this->n;
        if ($automatic && ! ($n->settings('atendimento_distribuicao')['ligada'] ?? false)) {
            return false;
        }
        if (! DB::transactionLevel()) {
            throw new \LogicException('Reserva exige transação.');
        }
        $user = DB::table('nexo_auth_users')->where('id', $id)->where('ativo', 1)->lockForUpdate()->first();
        if (! $user || $user->platform_operator || ($user->dono && $user->admin_company_id !== $n->company()->id) || (! $user->dono && (! $n->grants($id)->contains('painel_agente') || ! $n->table('wa_setor_membros')->where(['user_id' => $id, 'setor_id' => $c->setor_id])->exists()))) {
            return false;
        }
        if (! $this->available($c, $id, $automatic, $outbound)) {
            return false;
        }
        if (! $outbound) {
            $cycle = intdiv(now()->timestamp, 60);
            $counter = $n->settings('nx_cycle_'.$id);
            $n->save('nx_cycle_'.$id, ['minute' => $cycle, 'count' => 1 + (($counter['minute'] ?? null) === $cycle ? $counter['count'] : 0)]);
        }

        return true;
    }

    public function available(object $c, string $id, bool $automatic = true, bool $outbound = false): bool
    {
        $n = $this->n;
        $a = $this->policy($id);
        $service = $n->settings('nx_service_'.$c->setor_id);
        if (($automatic && ! ($service['balance'] ?? true)) || ! ($service['active'] ?? true) || ! ($a['enabled'] ?? true) || ($a['accounts'] && ! in_array($c->wa_numero_id, $a['accounts'], true)) || (! empty($a['services']) && ! in_array($c->setor_id, $a['services'], true)) || ($a['kind'] ?? 'agent') === 'supervisor') {
            return false;
        }
        if (! empty($service['fixed']) && $c->vendedor_id && $c->vendedor_id !== $id) {
            return false;
        }
        if (! $this->working($a['shift'] ?: ($service['shift'] ?? null))) {
            return false;
        }
        if (! $this->online($id) || ($automatic && ! $a['balance'])) {
            return false;
        }
        if ($outbound) {
            return ($a['start'] ?? true) && $this->load($id, $c->id) < min($a['outbound'] ?? 5, $a['capacity'] ?? 999);
        }
        $counter = $n->settings('nx_cycle_'.$id);
        if ((($counter['minute'] ?? null) === intdiv(now()->timestamp, 60) ? $counter['count'] : 0) >= ($a['receptive'] ?? 999)) {
            return false;
        }
        $cfg = $n->settings('atendimento_distribuicao');
        $limit = min($a['capacity'] ?? 999, (int) ($a['inbound'] ?? 10), ((int) ($cfg['limite'] ?? 0)) ?: PHP_INT_MAX);

        return $this->load($id, $c->id) < $limit;
    }

    private function load(string $id, string $exclude): int
    {
        $n = $this->n;

        return $n->table('contacts')->where('atendente_id', $id)->where('id', '<>', $exclude)
            ->whereIn('id', $n->table('atendimento_protocolos')->select('contact_id')->whereNull('encerrado_em'))->count();
    }

    public function schedule(): void
    {
        DB::afterCommit(function () {
            try {
                $this->run();
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    public function run(): int
    {
        $n = $this->n;

        return DB::transaction(function () use ($n) {
            DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            $cfg = $n->settings('atendimento_distribuicao');
            if (! ($cfg['ligada'] ?? false)) {
                return 0;
            }
            $limit = max(1, min(100, (int) ($cfg['batchSize'] ?? 25)));
            $skip = (int) $n->settings('nx_queue_offset', 0);
            $grammar = DB::connection()->getQueryGrammar();
            $pid = $grammar->wrap('p.id');
            $priority = $grammar->wrap('priority.key');
            $queue = DB::table('nexo_atendimento_protocolos as p')
                ->join('nexo_contacts as c', fn ($j) => $j->on('p.contact_id', '=', 'c.id')->on('c.scope_id', '=', 'p.scope_id'))
                ->leftJoin('nexo_painel_estado as e', fn ($j) => $j->on('e.protocolo', '=', 'p.id')->on('e.scope_id', '=', 'p.scope_id'))
                ->where('p.scope_id', $n->unit)->whereNull('p.encerrado_em')->whereNull('c.atendente_id')->whereNotNull('c.setor_id')
                ->where(fn ($q) => $q->whereNull('e.pendente')->orWhere('e.pendente', 0))->leftJoin('nexo_settings as priority', fn ($j) => $j->on('priority.scope_id', '=', 'p.scope_id')->whereRaw("$priority = CONCAT('priority_', $pid)"))
                ->orderByRaw("CASE WHEN $priority IS NULL THEN 1 ELSE 0 END")->orderBy('p.aberto_em')->orderBy('p.id')
                ->offset($skip)->limit($limit + 1)->get(['p.id', 'p.contact_id', 'priority.key as urgent']);
            $more = $queue->count() > $limit;
            $queue = $queue->take($limit);
            $count = 0;
            $members = $n->table('wa_setor_membros')->get()->groupBy('setor_id');
            $candidates = [];
            foreach ($queue as $p) {
                $c = $n->table('contacts')->where('id', $p->contact_id)->whereNull('atendente_id')->lockForUpdate()->first();
                if (! $c || $c->finalizada_em || ! $c->setor_id) {
                    continue;
                }
                if (! $n->table('atendimento_protocolos')->where(['id' => $p->id, 'contact_id' => $c->id])->whereNull('encerrado_em')->lockForUpdate()->first() || $n->table('painel_estado')->where('protocolo', $p->id)->lockForUpdate()->value('pendente')) {
                    continue;
                }
                $s = $c->setor_id;
                $service = $n->settings('nx_service_'.$s);
                if (! ($service['balance'] ?? true) || ! ($service['active'] ?? true)) {
                    continue;
                }
                if (! isset($candidates[$s])) {
                    $ids = $members->get($s, collect())->pluck('user_id');
                    $candidates[$s] = DB::table('nexo_auth_users')->where('ativo', 1)->whereIn('id', $ids)->get(['id', 'name'])
                        ->filter(fn ($u) => $this->online($u->id) && $n->grants($u->id)->contains('painel_agente'));
                }
                $last = ($cfg['voltaParaQuem'] ?? false) ? $n->settings('previous_'.$c->id, '') : '';
                $rank = [];
                foreach ($candidates[$s] as $u) {
                    if (! $this->available($c, $u->id)) {
                        continue;
                    }
                    $policy = $this->policy($u->id);
                    $rank[$u->id] = [(int) ($last !== $u->id), (int) ($policy['priorities'][$s] ?? 5),
                        ($service['mode'] ?? 'load') === 'rotate' ? 0 : $this->load($u->id, $c->id),
                        (int) $n->settings('rotation_'.$s.'_'.$u->id, 0), $u->id];
                }
                if (! $rank) {
                    continue;
                }
                asort($rank);
                $user = $candidates[$s]->firstWhere('id', array_key_first($rank));
                if (! $this->reserve($c, $user->id)) {
                    continue;
                }
                $now = Nexo::now();
                $ok = $n->table('contacts')->where('id', $c->id)->whereNull('atendente_id')->update(['atendente_id' => $user->id, 'atendente_nome' => $user->name, 'atendente_em' => $now]);
                if (! $ok) {
                    continue;
                }
                $seq = 1 + (int) $n->settings('rotation_seq_'.$s, 0);
                $n->save('rotation_seq_'.$s, $seq);
                $n->save('rotation_'.$s.'_'.$user->id, $seq);
                $n->add('atendimento_eventos', ['id' => random_int(100000000000, 9000000000000000), 'protocolo_id' => $p->id, 'tipo' => 'distribuicao',
                    'autor_nome' => 'NEXO', 'criado_em' => $now, 'detalhes_json' => json_encode(['userId' => $user->id, 'service' => $s])]);
                if ($p->urgent) {
                    $n->table('settings')->where('key', 'priority_'.$p->id)->delete();
                }
                $count++;
            }
            $offset = $more ? $skip + $queue->count() - $count : 0;
            if ($offset !== $skip) {
                $n->save('nx_queue_offset', $offset);
            }
            if ($count) {
                Realtime::changed($n->unit);
            }

            return $count;
        }, 3);
    }
}
