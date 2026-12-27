<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class ServiceClock
{
    private array $calendar = [];

    public function __construct(private Nexo $n)
    {
        $this->zone = $n->settings('nx_timezone', 'America/Belem');
        $this->defaultShift = $n->settings('nx_default_shift', '') ?? '';
        foreach ($n->settings('itwan_work_hours') as $g) {
            $this->groups[$g['id']] = self::normalize($g);
        }
    }

    private array $groups = [];

    public function window(?string $shift): array
    {
        return $this->group($shift)['slots'][0] ?? [];
    }

    public readonly string $zone;

    public readonly string $defaultShift;

    public static function normalize(array $g): array
    {
        $g['exceptions'] = array_map(fn ($x) => is_string($x) ? ['type' => 'date', 'date' => $x] : $x, $g['exceptions'] ?? []);

        return $g;
    }

    public static function validate(array $g): array
    {
        $g = self::normalize($g);
        $v = validator($g, ['name' => 'required|string|max:100', 'slots' => 'required|array|list|max:21', 'slots.*' => 'array:days,start,end', 'slots.*.days' => 'required|array|list|max:7', 'slots.*.days.*' => 'integer|between:0,6', 'slots.*.start' => 'required|date_format:H:i', 'slots.*.end' => 'required|date_format:H:i', 'exceptions' => 'array|list|max:366', 'exceptions.*' => 'array:type,date,until,start,end', 'exceptions.*.type' => 'required|in:date,annual,range', 'exceptions.*.date' => 'required|date_format:Y-m-d', 'exceptions.*.until' => 'nullable|date_format:Y-m-d', 'exceptions.*.start' => 'nullable|date_format:H:i', 'exceptions.*.end' => 'nullable|date_format:H:i', 'active' => 'boolean'])->validate();
        $ranges = [];
        foreach ($v['slots'] as $r) {
            abort_if($r['start'] === $r['end'], 422, 'Início e fim devem ser diferentes.');
            foreach ($r['days'] as $d) {
                abort_unless(is_int($d), 422, 'Dia inválido.');
                $night = $r['end'] < $r['start'];
                $ranges[$d][] = [$r['start'], $night ? '24:00' : $r['end']];
                if ($night && $r['end'] > '00:00') {
                    $ranges[($d + 1) % 7][] = ['00:00', $r['end']];
                }
            }
        }
        foreach ($ranges as $rows) {
            sort($rows);
            $last = '';
            foreach ($rows as [$a,$b]) {
                abort_if($a < $last, 422, 'Períodos semanais sobrepostos.');
                $last = $b;
            }
        }
        $seen = [];
        $spans = [];
        foreach ($v['exceptions'] as $r) {
            $date = $r['date'];
            $kind = $r['type'];
            $key = $kind.($kind === 'annual' ? substr($date, 5) : $date);
            abort_if(isset($seen[$key]), 422, 'Exceção duplicada.');
            $seen[$key] = true;
            if ($kind === 'range') {
                abort_if(($r['until'] ?? '') < $date, 422, 'Confira o fim do intervalo.');
                foreach ($spans as [$a,$b]) {
                    abort_if($date <= $b && $r['until'] >= $a, 422, 'Intervalos sobrepostos.');
                }
                $spans[] = [$date, $r['until']];
            } else {
                abort_if(! empty($r['until']), 422, 'Fim de intervalo inesperado.');
            }
            if (! empty($r['start']) || ! empty($r['end'])) {
                abort_if(empty($r['start']) || empty($r['end']) || $r['start'] >= $r['end'], 422, 'Horário especial deve começar e terminar no mesmo dia.');
            }
        }

        return $v;
    }

    private function group(?string $shift): array
    {
        $shift = $shift ?: $this->defaultShift;
        if (! $shift) {
            return ['active' => false, 'slots' => [], 'exceptions' => []];
        }

        return $this->groups[$shift] ?? ['active' => false];
    }

    private function special(array $g, CarbonImmutable $d): ?array
    {
        $date = $d->toDateString();
        $annual = $span = null;
        foreach ($g['exceptions'] as $e) {
            if ($e['type'] === 'date' && $date === $e['date']) {
                return $e;
            }
            if ($e['type'] === 'range' && $date >= $e['date'] && $date <= $e['until']) {
                $span = $e;
            }
            if ($e['type'] === 'annual' && substr($date, 5) === substr($e['date'], 5)) {
                $annual = $e;
            }
        }

        return $span ?? $annual;
    }

    private function intervals(array $rule, CarbonImmutable $day): array
    {
        $shift = $rule['shift'] ?? '';
        $key = $day->toDateString().'|'.$shift;
        if (isset($this->calendar[$key])) {
            return $this->calendar[$key];
        }
        $g = $this->group($shift);
        if (! ($g['active'] ?? true)) {
            return [];
        }
        $day = $day->startOfDay();
        $prev = $day->subDay();
        $rows = [];
        $special = $this->special($g, $day);
        if ($special) {
            if (! empty($special['start'])) {
                $rows[] = [$day->setTimeFromTimeString($special['start'])->timestamp, $day->setTimeFromTimeString($special['end'])->timestamp];
            }
        } else {
            foreach ($g['slots'] as $r) {
                $night = $r['end'] < $r['start'];
                if (in_array($day->dayOfWeek, $r['days'])) {
                    $rows[] = [$day->setTimeFromTimeString($r['start'])->timestamp, (($night || $r['end'] === '24:00') ? $day->addDay() : $day->setTimeFromTimeString($r['end']))->timestamp];
                }
                if ($night && in_array($prev->dayOfWeek, $r['days']) && ! $this->special($g, $prev)) {
                    $rows[] = [$day->timestamp, $day->setTimeFromTimeString($r['end'])->timestamp];
                }
            }
        }
        sort($rows);

        return $this->calendar[$key] = array_values(array_filter($rows, fn ($r) => $r[1] > $r[0]));
    }

    public function campaignOpen(?string $shift): bool
    {
        if ($shift === null || $shift === '') {
            return true;
        }
        $group = $this->groups[$shift] ?? null;
        abort_unless($group && ($group['active'] ?? true) && ! empty($group['slots']), 422, 'Grupo de horário indisponível.');

        return $this->working($shift);
    }

    public function working(?string $shift = null, ?\DateTimeInterface $instant = null): bool
    {
        $at = $instant ? CarbonImmutable::instance($instant)->setTimezone($this->zone) : CarbonImmutable::now($this->zone);
        foreach ($this->intervals(['shift' => $shift], $at) as [$a,$b]) {
            if ($at->timestamp >= $a && $at->timestamp < $b) {
                return true;
            }
        }

        return false;
    }

    public function next(?string $shift = null): ?string
    {
        $now = CarbonImmutable::now($this->zone);
        $day = $now->startOfDay();
        $g = $this->group($shift);
        if (! ($g['active'] ?? true)) {
            return null;
        }
        for ($i = 0; $i < 380; $i++,$day = $day->addDay()) {
            foreach ($this->intervals(['shift' => $shift], $day) as [$a,$b]) {
                if ($a > $now->timestamp && ! $this->working($shift, $now->setTimestamp($a - 1))) {
                    return $now->setTimestamp($a)->format('d/m/Y H:i');
                }
            }
        }

        return null;
    }

    public function notice(?string $shift = null): string
    {
        $next = $this->next($shift);

        return $next ? " Próxima abertura em $next ($this->zone)." : '';
    }

    public function minutes(array $rule, string $opened): int
    {
        return intdiv($this->seconds($rule, $opened), 60);
    }

    public function seconds(array $rule, string $opened, ?string $until = null): int
    {

        $start = CarbonImmutable::parse($opened)->setTimezone($this->zone);
        $now = $until ? CarbonImmutable::parse($until)->setTimezone($this->zone) : CarbonImmutable::now($this->zone);
        $elapsed = 0;
        for ($day = $start->startOfDay(); $day <= $now; $day = $day->addDay()) {
            $cursor = $start->timestamp;
            foreach ($this->intervals($rule, $day) as [$from,$to]) {
                $elapsed += max(0, min($now->timestamp, $to) - max($from, $cursor));
                $cursor = max($cursor, $to);
            }
        }

        return $elapsed;
    }

    public function sla(array $rule, string $opened): array
    {
        $minutes = $this->minutes($rule, $opened);
        $target = max(1, (int) ($rule['target'] ?? 5));

        return ['minutes' => $minutes, 'target' => $target, 'late' => $minutes >= $target, 'alert' => $minutes >= max($target, (int) ($rule['alert'] ?? 10))];
    }

    // Latest opened epoch second whose SLA is already late at the reference instant.
    public function lateCutoff(array $rule, ?CarbonImmutable $now = null): ?int
    {
        $remaining = max(1, (int) ($rule['target'] ?? 5)) * 60;
        $at = ($now ? CarbonImmutable::instance($now) : CarbonImmutable::now())->setTimezone($this->zone);
        $group = $this->group($rule['shift'] ?? null);
        if (! ($group['active'] ?? true) || (empty($group['slots']) && empty($group['exceptions'] ?? []))) {
            return null;
        }
        $limit = $at->timestamp;
        $day = $at->startOfDay();
        for ($i = 0; $i < 3660; $i++, $day = $day->subDay()) {
            $intervals = $this->intervals($rule, $day);
            usort($intervals, static fn ($a, $b) => $b[1] <=> $a[1]);
            foreach ($intervals as [$from, $to]) {
                $end = min($to, $limit);
                if ($end <= $from) {
                    continue;
                }
                $length = $end - $from;
                if ($remaining <= $length) {
                    return $end - $remaining;
                }
                $remaining -= $length;
            }
        }

        return null;
    }

    // Caller holds the open protocol lock. SLA observations never count as customer activity.
    public function observe(object $p, string $service, array $rule): bool
    {
        $n = $this->n;
        if ($n->table('messages')->where(['protocolo_id' => $p->id, 'sender' => 'human'])->exists()) {
            return false;
        }
        $sla = $this->sla($rule, $p->aberto_em);
        $updated = false;
        foreach (['late' => 'sla_violation', 'alert' => 'sla_alert'] as $flag => $type) {
            if (! $sla[$flag] || $n->table('atendimento_eventos')->where(['protocolo_id' => $p->id, 'tipo' => $type])->exists()) {
                continue;
            }
            $n->add('atendimento_eventos', ['id' => random_int(100000000000, 9000000000000000), 'protocolo_id' => $p->id, 'tipo' => $type, 'autor_nome' => 'NEXO', 'criado_em' => Nexo::now(), 'detalhes_json' => json_encode(['service' => $service] + $sla, JSON_THROW_ON_ERROR)]);
            $updated = true;
        }

        return $updated;
    }

    public function stats(): array
    {
        $n = $this->n;
        $first = $n->table('messages')->where('sender', 'human')->select('protocolo_id')->distinct();
        $rows = DB::table('nexo_atendimento_protocolos as p')->join('nexo_contacts as c', fn ($j) => $j->on('c.scope_id', '=', 'p.scope_id')->on('c.id', '=', 'p.contact_id'))
            ->leftJoin('nexo_painel_estado as e', fn ($j) => $j->on('e.scope_id', '=', 'p.scope_id')->on('e.protocolo', '=', 'p.id'))
            ->leftJoinSub($first, 'm', 'm.protocolo_id', '=', 'p.id')->where('p.scope_id', $n->unit)->whereNull('p.encerrado_em')->whereNotNull('c.setor_id')
            ->get(['c.setor_id', 'c.atendente_id', 'e.pendente', 'p.aberto_em', 'm.protocolo_id']);
        $stats = [];
        $rules = [];
        foreach ($rows as $r) {
            $id = $r->setor_id;
            $stats[$id] ??= ['waiting' => 0, 'pending' => 0, 'late' => 0, 'alerts' => 0];
            if ($r->pendente) {
                $stats[$id]['pending']++;
            } elseif (! $r->atendente_id) {
                $stats[$id]['waiting']++;
            }
            if (! $r->protocolo_id) {
                $rules[$id] ??= $n->settings('nx_service_'.$id);
                $sla = $this->sla($rules[$id], $r->aberto_em);
                $stats[$id]['late'] += (int) $sla['late'];
                $stats[$id]['alerts'] += (int) $sla['alert'];
            }
        }

        return $stats;
    }

    public function expire(): void
    {
        $n = $this->n;
        $now = CarbonImmutable::now($this->zone);
        $changed = false;
        foreach ($n->table('wa_setores')->pluck('id') as $service) {
            $rule = $n->settings('nx_service_'.$service);
            if (! ($rule['active'] ?? true)) {
                continue;
            }
            $cutoff = 0;
            if (! empty($rule['closeAtEnd'])) {
                $end = max([0, ...array_column($this->intervals($rule, $now), 1)]);
                if (! $this->working($rule['shift'] ?? null, $now) && $now->hour === 0 && $now->minute < 2) {
                    $end = max([0, ...array_column($this->intervals($rule, $now->subDay()), 1)]);
                }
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
                    $observed = $this->observe($p, $service, $rule);
                    $state = $n->table('painel_estado')->where('protocolo', $p->id)->first();
                    $last = $n->table('messages')->where('protocolo_id', $p->id)->orderByDesc('created_at')->first(['sender', 'created_at']);
                    $event = $n->table('atendimento_eventos')->where('protocolo_id', $p->id)->whereNotIn('tipo', ['sla_violation', 'sla_alert'])->max('criado_em');
                    $at = max(strtotime($p->aberto_em), strtotime($last->created_at ?? ''), strtotime($event ?? ''));
                    if (! $at) {
                        return $observed;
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
                            return $observed;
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
