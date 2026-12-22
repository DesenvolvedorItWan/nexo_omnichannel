<?php

use App\Services\Nexo;
use App\Services\ServiceClock;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->convert(false);
    }

    public function down(): void
    {
        $this->convert(true);
    }

    private function convert(bool $rollback): void
    {
        foreach (DB::table('nexo_settings')->where('key', 'itwan_work_hours')->pluck('scope_id') as $unit) {
            $n = new Nexo($unit);
            $groups = $n->settings('itwan_work_hours');
            foreach ($groups as &$g) {
                if (! $rollback) {
                    $g = ServiceClock::normalize($g);
                } else {
                    $g['exceptions'] = array_map(fn ($e) => is_array($e) && $e['type'] === 'date' && empty($e['start']) ? $e['date'] : $e, $g['exceptions'] ?? []);
                }
            }
            unset($g);
            $n->save('itwan_work_hours', $groups);
        }
    }
};
