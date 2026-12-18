<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ServiceClock
{
    public function __construct(private Nexo $n) {}

    private function intervals(array $rule, CarbonImmutable $day): array
    {
        $shift = $rule['shift'] ?? '';
        if ($shift) {
            $g = collect($this->n->settings('itwan_work_hours'))->firstWhere('id', $shift);
            if (! $g || ! ($g['active'] ?? true) || in_array($day->toDateString(), $g['exceptions'] ?? [])) {
                return [];
            }
            $slots = $g['slots'] ?? [];
        } else {
            $f = $this->n->settings('leal_atendimento');
            $slots = [['days' => $f['days'] ?? [1, 2, 3, 4, 5], 'start' => $f['start'] ?? '08:00', 'end' => $f['end'] ?? '18:00']];
        }
        $ranges = [];
        foreach ($slots as $slot) {
            if (! in_array($day->dayOfWeek, $slot['days'])) {
                continue;
            }
            $ranges[] = [$day->setTimeFromTimeString($slot['start'])->timestamp, $day->setTimeFromTimeString($slot['end'])->timestamp];
        }
        sort($ranges);

        return $ranges;
    }

    public function minutes(array $rule, string $opened): int
    {
        $start = CarbonImmutable::parse($opened)->setTimezone('America/Belem');
        $now = CarbonImmutable::now('America/Belem');
        $elapsed = 0;
        for ($day = $start->startOfDay(); $day <= $now; $day = $day->addDay()) {
            $cursor = $start->timestamp;
            foreach ($this->intervals($rule, $day) as [$from,$to]) {
                $elapsed += max(0, min($now->timestamp, $to) - max($from, $cursor));
                $cursor = max($cursor, $to);
            }
        }

        return intdiv($elapsed, 60);
    }

    public function expire(): void
    {
        $n = $this->n;
        $now = CarbonImmutable::now('America/Belem');
        $changed = false;
        foreach ($n->table('wa_setores')->pluck('id') as $service) {
            $rule = $n->settings('nx_service_'.$service);
            if (empty($rule['active']) || empty($rule['pendingMinutes']) && empty($rule['closePending']) && empty($rule['closeQueue']) && empty($rule['closeAtEnd'])) {
                continue;
            }
            $cutoff = 0;
            if (! empty($rule['closeAtEnd']) && ! empty($rule['shift'])) {
                $end = max([0, ...array_column($this->intervals($rule, $now), 1)]);
                if ($now->timestamp >= $end && $now->timestamp - $end < 90 && strtotime($rule['updated'] ?? '') < $end) {
                    $cutoff = $end;
                }
            }
            $open = $n->table('atendimento_protocolos')->whereNull('encerrado_em')->select('contact_id');
            foreach ($n->table('contacts')->where('setor_id', $service)->whereIn('id', $open)->pluck('id') as $id) {
                $updated = DB::transaction(function () use ($n, $rule, $id, $service, $cutoff, $now) {
                    $c = $n->table('contacts')->where(['id' => $id, 'setor_id' => $service])->lockForUpdate()->first();
                    if (! $c || $c->finalizada_em) {
                        return false;
                    }
                    $p = $n->table('atendimento_protocolos')->where('contact_id', $id)->whereNull('encerrado_em')->lockForUpdate()->first();
                    if (! $p) {
                        return false;
                    }
                    $state = $n->table('painel_estado')->where('protocolo', $p->id)->first();
                    $last = $n->table('messages')->where('protocolo_id', $p->id)->orderByDesc('created_at')->first(['sender', 'created_at']);
                    $event = $n->table('atendimento_eventos')->where('protocolo_id', $p->id)->max('criado_em');
                    $at = max(strtotime($p->aberto_em), strtotime($last->created_at ?? ''), strtotime($event ?? ''));
                    if (! $at) {
                        return false;
                    }
                    $elapsed = ($now->timestamp - $at) / 60;
                    $pending = ! empty($state->pendente);
                    $stamp = Nexo::now();
                    if (! $pending && $c->atendente_id && ($last->sender ?? '') === 'human' && ! empty($rule['pendingMinutes']) && $elapsed >= $rule['pendingMinutes']) {
                        $n->put('painel_estado', ['protocolo' => $p->id], ['pendente' => 1]);
                        $reason = 'Pendência automática';
                    } else {
                        $limit = $pending ? ($rule['closePending'] ?? 0) : (! $c->atendente_id ? ($rule['closeQueue'] ?? 0) : 0);
                        $end = ! $c->atendente_id && ! $pending && $at < $cutoff;
                        if (! $end && (! $limit || $elapsed < $limit)) {
                            return false;
                        }
                        $reason = $end ? 'Fim do expediente' : ($pending ? 'Pendência expirada' : 'Espera expirada');
                        $n->table('atendimento_protocolos')->where('id', $p->id)->update(['encerrado_em' => $stamp, 'resultado' => 'encerrado', 'encerrado_por' => 'Sistema']);
                        $n->put('painel_estado', ['protocolo' => $p->id], ['pendente' => 0, 'categoria' => ($state->categoria ?? '') ?: 'Encerramento automático', 'classificacao' => ($state->classificacao ?? '') ?: $reason]);
                        $n->table('contacts')->where('id', $id)->update(['finalizada_em' => $stamp]);
                        $n->add('service_results', ['protocol' => $p->id, 'service' => $service, 'number' => $c->wa_numero_id]);
                        if ($c->atendente_id) {
                            $n->save('previous_'.$id, $c->atendente_id);
                        }
                    }
                    $n->add('atendimento_eventos', ['id' => random_int(100000000000, 9000000000000000), 'protocolo_id' => $p->id,
                        'tipo' => $reason, 'autor_nome' => 'NEXO', 'criado_em' => $stamp, 'detalhes_json' => '{}']);

                    return true;
                }, 3);
                if ($updated) {
                    $changed = true;
                }
            }
        }
        if ($changed) {
            Realtime::changed($n->unit);
        }
    }
}
