<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

final class Distribution
{
    public function __construct(private Nexo $n) {}

    public function working(?string $shift): bool
    {
        $now = now('America/Belem');
        if (! $shift) {
            $f = $this->n->settings('leal_atendimento');

            return in_array($now->dayOfWeek, $f['days'] ?? [1, 2, 3, 4, 5]) && $now->format('H:i') >= ($f['start'] ?? '08:00') && $now->format('H:i') < ($f['end'] ?? '18:00');
        }
        $g = collect($this->n->settings('itwan_work_hours'))->firstWhere('id', $shift);
        if (! $g || ! ($g['active'] ?? true) || in_array($now->toDateString(), $g['exceptions'] ?? [])) {
            return false;
        }

        return collect($g['slots'] ?? [])->contains(fn ($s) => in_array($now->dayOfWeek, $s['days']) && $s['start'] <= $now->format('H:i') && $now->format('H:i') < $s['end']);
    }

    public function policy(string $id): array
    {
        $a = $this->n->settings('itwan_agent_'.$id);
        $profile = collect($this->n->settings('itwan_profiles'))->firstWhere('id', $a['profile'] ?? '') ?? [];
        $a['shift'] = ($a['shift'] ?? '') ?: ($profile['shift'] ?? '');

        return $a + $profile;
    }

    public function online(string $id): bool
    {
        $p = $this->n->table('wa_presenca')->where('user_id', $id)->first();

        return $p && $p->disponivel && strtotime($p->visto_em) > time() - 90;
    }

    public function available(object $c, string $id, bool $automatic = true): bool
    {
        $n = $this->n;
        $a = $this->policy($id);
        $service = $n->settings('nx_service_'.$c->setor_id);
        if (! ($service['active'] ?? true) || ! ($a['enabled'] ?? true) || ! empty($a['account']) && $a['account'] !== $c->wa_numero_id) {
            return false;
        }
        if (! empty($service['fixed']) && $c->vendedor_id && $c->vendedor_id !== $id) {
            return false;
        }
        if (! $this->working($service['shift'] ?? null) || ($a['shift'] && ! $this->working($a['shift']))) {
            return false;
        }
        if ($automatic && (! ($a['balance'] ?? true) || ! $this->online($id))) {
            return false;
        }
        $cfg = $n->settings('atendimento_distribuicao');
        $limit = min((int) ($a['inbound'] ?? 10), ((int) ($cfg['limite'] ?? 0)) ?: PHP_INT_MAX);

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
        $cfg = $n->settings('atendimento_distribuicao');
        if (! ($cfg['ligada'] ?? false)) {
            return 0;
        }

        return DB::transaction(function () use ($n, $cfg) {
            DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            $queue = DB::table('nexo_atendimento_protocolos as p')
                ->join('nexo_contacts as c', fn ($j) => $j->on('p.contact_id', '=', 'c.id')->on('c.scope_id', '=', 'p.scope_id'))
                ->leftJoin('nexo_painel_estado as e', fn ($j) => $j->on('e.protocolo', '=', 'p.id')->on('e.scope_id', '=', 'p.scope_id'))
                ->where('p.scope_id', $n->unit)->whereNull('p.encerrado_em')->whereNull('c.atendente_id')->whereNotNull('c.setor_id')
                ->whereRaw('COALESCE(e.pendente,0)=0')->orderBy('p.aberto_em')->get(['p.id', 'p.contact_id']);
            $priority = $n->table('settings')->where('key', 'like', 'priority[_]%')->pluck('key')->flip();
            $queue = $queue->sortBy(fn ($p) => $priority->has('priority_'.$p->id) ? 0 : 1);
            $count = 0;
            $members = $n->table('wa_setor_membros')->get()->groupBy('setor_id');
            $candidates = [];
            foreach ($queue as $p) {
                $c = $n->table('contacts')->where('id', $p->contact_id)->whereNull('atendente_id')->lockForUpdate()->first();
                if (! $c || $c->finalizada_em || ! $c->setor_id) {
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
                if ($priority->has('priority_'.$p->id)) {
                    $n->table('settings')->where('key', 'priority_'.$p->id)->delete();
                }
                $count++;
            }
            if ($count) {
                Realtime::changed($n->unit);
            }

            return $count;
        }, 3);
    }
}
