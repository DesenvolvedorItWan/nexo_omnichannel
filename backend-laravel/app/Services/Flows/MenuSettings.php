<?php

namespace App\Services\Flows;

use App\Services\Nexo;
use App\Services\ServiceClock;

final class MenuSettings
{
    const SOURCE = 'leal_atendimento';

    public function __construct(private Nexo $n) {}

    public function plan(array $source): array
    {
        $updates = [];
        $desk = $this->n->settings('nx_desk_options');
        $merged = $desk + array_intersect_key($source, array_flip(['contactClasses', 'classes', 'categories', 'replies']));
        if ($merged !== $desk) {
            $updates['nx_desk_options'] = $merged;
        }
        if (! $this->n->settings('nx_default_shift') && isset($source['days'],$source['start'],$source['end']) && $source['days']) {
            $groups = $this->n->settings('itwan_work_hours');
            $slot = array_intersect_key($source, array_flip(['days', 'start', 'end']));
            $group = ServiceClock::validate(['name' => 'Expediente de atendimento', 'slots' => [$slot], 'exceptions' => []]);
            $id = 'shift_'.substr(hash('sha256', $this->n->unit.json_encode($slot)), 0, 20);
            $existing = collect($groups)->firstWhere('id', $id);
            abort_if($existing && $existing['slots'] != $group['slots'], 422, 'O grupo de horário existente diverge.');
            if (! $existing) {
                $updates['itwan_work_hours'] = [...$groups, ['id' => $id] + $group];
            }
            $updates['nx_default_shift'] = $id;
        }

        return $updates;
    }

    public function apply(array $changes, bool $removeSource = false): void
    {
        foreach ($changes as $key => $value) {
            $this->n->save($key, $value);
        }
        if ($removeSource) {
            $this->n->table('settings')->where('key', self::SOURCE)->delete();
        }
    }
}
