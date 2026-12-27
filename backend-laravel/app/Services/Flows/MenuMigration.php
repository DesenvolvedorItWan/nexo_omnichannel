<?php

namespace App\Services\Flows;

use App\Services\Nexo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class MenuMigration
{
    public function __construct(private Nexo $n) {}

    private function backup(array $snapshot): string
    {
        $dir = storage_path('app/private/flow-migrations');
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException('Backup indisponível.');
        }
        $path = $dir.'/'.Nexo::id('menu').'.enc';
        $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $bytes = Crypt::encryptString($json);
        $file = fopen($path, 'xb');
        if (! $file) {
            throw new \RuntimeException('Backup indisponível.');
        }
        $keep = false;
        try {
            if (fwrite($file, $bytes) !== strlen($bytes) || ! fflush($file) || ! fsync($file)) {
                throw new \RuntimeException('Backup incompleto.');
            }
            if (Crypt::decryptString(file_get_contents($path)) !== $json) {
                throw new \RuntimeException('Backup inválido.');
            }
            $keep = true;

            return $path;
        } finally {
            fclose($file);
            if (! $keep) {
                @unlink($path);
            }
        }
    }

    public function run(array $map, ?string $company, ?string $approval = null, bool $bindingsOnly = false): array
    {
        $n = $this->n;
        abort_unless(app()->environment('testing', 'local', 'homologacao', 'staging') && ! config('nexo.dispatch') && ! config('nexo.campaigns'), 403, 'Ambiente não autorizado ou disparos habilitados.');

        $backup = null;
        try {
            return DB::transaction(function () use ($n, $map, $company, $approval, $bindingsOnly, &$backup) {
                $owner = $n->company();
                $company = trim($company ?? $owner->nome);
                $flows = $n->table('flows')->where('name', MenuUpgrade::NAME)->lockForUpdate()->get();
                abort_if($flows->count() > 1, 422, 'Nome de fluxo duplicado.');
                $flow = $flows->first();
                $versions = $flow ? $n->table('flow_versions')->where('flow_id', $flow->id)->lockForUpdate()->orderByDesc('version')->get() : collect();
                $latest = $versions->first();
                $store = new FlowStore($n);
                $converter = new MenuUpgrade($n);
                $settings = new MenuSettings($n);
                $bindings = new MenuBindings($n);
                $snapshot = ['unit' => $n->unit, 'flow' => $flow, 'versions' => $versions,
                    'settings' => $n->table('settings')->where(function ($q) {
                        $q->whereIn('key', [MenuSettings::SOURCE, 'itwan_connectors', 'itwan_work_hours', 'nx_default_shift', 'nx_desk_options'])->orWhere('key', 'like', 'nx[_]channel[_]%');
                    })->lockForUpdate()->orderBy('key')->get(),
                    'channels' => $n->table('channels')->lockForUpdate()->orderBy('type')->orderBy('id')->get(['type', 'id', 'settings', 'service_id', 'archived_at']),
                    'lines' => $n->table('wa_numeros')->where('provedor', 'meta')->lockForUpdate()->orderBy('id')->pluck('id')];
                $source = $n->settings(MenuSettings::SOURCE);

                $active = $store->active($flow?->id);
                $definition = null;
                if (! $bindingsOnly) {
                    abort_if($flow && ! $active && ($flow->archived_at || $flow->current_version_id), 422, 'Fluxo arquivado ou inativo. Revise antes de migrar.');
                    $services = $converter->services($map);
                    if ($active) {
                        $converter->destinations($store->version($active->current_version_id, $active->id), $services);
                    } else {
                        $previous = $latest ? json_decode($latest->definition_json, true, flags: JSON_THROW_ON_ERROR) : [];
                        $definition = $converter->definition($previous, $source, $map, $company);
                        $store->check(Graph::normalize($definition, true, $previous));
                    }
                }
                // New installations get the reference calendar only if no groups exist.
                $calendar = $source;
                if ($definition && ! $source && ! $n->settings('itwan_work_hours')) {
                    $calendar = ['days' => [1, 2, 3, 4, 5], 'start' => '08:00', 'end' => '18:00'];
                }
                $updates = $settings->plan($calendar);
                $plan = $bindings->plan($definition ? '@nova-publicacao' : $active?->id);
                $remove = ! $bindingsOnly && ($definition !== null || $active !== null) && collect($snapshot['settings'])->contains('key', MenuSettings::SOURCE);
                $changes = (bool) ($definition || $updates || $remove || $plan['report']);
                $token = hash_hmac('sha256', json_encode([app()->environment(), $snapshot, $definition, $plan, $updates, $bindingsOnly, $company, $map], JSON_THROW_ON_ERROR), config('app.key'));
                $report = ['unit' => $n->unit, 'plan' => $token, 'changes' => $changes, 'publish' => $definition !== null, 'revision' => $latest?->version, 'services' => $services ?? [], 'settings' => array_keys($updates), 'remove_source' => $remove, 'channels' => $plan['report']];
                if ($approval === null || ! $changes) {
                    return $report;
                }
                abort_unless(hash_equals($token, $approval), 409, 'Plano divergente. Repita --dry-run.');
                $backup = $this->backup($snapshot);
                $report['backup'] = $backup;
                if ($definition) {
                    $saved = $store->save('menu-migration', ['name' => MenuUpgrade::NAME, 'definition' => $definition, 'revision' => $latest?->version], $flow?->id, 'publish');
                    $report['published'] = $saved['version'];
                    $plan = $bindings->plan($saved['id']);
                    $report['channels'] = $plan['report'];
                }
                $settings->apply($updates, $remove);
                $bindings->apply($plan);

                return $report;
            });
        } catch (\Throwable $e) {
            if ($backup !== null && is_file($backup)) {
                @unlink($backup);
            }
            throw $e;
        }
    }
}
