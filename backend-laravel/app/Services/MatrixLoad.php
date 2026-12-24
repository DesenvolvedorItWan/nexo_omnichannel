<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

class MatrixLoad
{
    public function __construct(protected Nexo $n) {}

    protected function checkAccess(array $permissions): void
    {
        $this->n->company();
        foreach ($permissions as $user => $role) {
            MatrixPlan::check(DB::table('nexo_rede_acessos as a')->join('nexo_auth_users as u', 'u.id', '=', 'a.user_id')
                ->where(['a.user_id' => $user, 'a.cargo_id' => $role, 'a.tipo' => 'unidade', 'a.alvo_id' => $this->n->unit, 'u.ativo' => 0])->exists());
        }
    }

    protected function read(string $table): iterable
    {
        return $this->n->table($table)->cursor();
    }

    protected function append(string $table, array $batch): void
    {
        if ($table === 'contacts') {
            BusinessCode::contacts($this->n, array_map(fn ($row) => $row + ['finalizada_em' => null], $batch));

            return;
        }
        if ($table === 'atendimento_protocolos') {
            foreach ($batch as $row) {
                $this->n->add($table, $row);
            }

            return;
        }
        // Keep SQL Server statements below its parameter limit.
        foreach (array_chunk($batch, 100) as $chunk) {
            $this->n->table($table)->insert(array_map(fn ($row) => ['scope_id' => $this->n->unit] + $row, $chunk));
        }
    }

    protected function transaction(callable $work, bool $undo): array
    {
        DB::beginTransaction();
        try {
            DB::table('nexo_rede_unidades')->where('id', $this->n->unit)->lockForUpdate()->firstOrFail();
            $result = $work();
            if ($undo) {
                DB::rollBack();
            } else {
                DB::commit();
            }

            return $result;
        } catch (Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            throw $e;
        }
    }

    private function compare(MatrixPlan $plan): array
    {
        $report = [];
        foreach ($plan->rows as $table => $expected) {
            $key = match ($table) {
                'settings' => 'key','wa_setor_membros' => 'user_id',default => 'id'
            };
            $found = [];
            $destination = $extra = $changed = 0;
            foreach ($this->read($table) as $raw) {
                $row = (array) $raw;
                $destination++;
                $id = $row[$key];
                if (! isset($expected[$id]) || isset($found[$id])) {
                    $extra++;

                    continue;
                }
                $found[$id] = true;
                $row = MatrixPlan::transform($table, $row, false);
                foreach ($expected[$id] as $field => $value) {
                    if (! isset($row[$field]) || ! hash_equals(hash('sha256', (string) $value), hash('sha256', (string) $row[$field]))) {
                        $changed++;
                        break;
                    }
                }
            }
            $planned = count($expected);
            $missing = $planned - count($found);
            $report[$table] = compact('planned', 'destination', 'missing', 'changed', 'extra') + ['ignored' => count($found) - $changed, 'inserted' => 0];
        }

        return $report;
    }

    public function run(MatrixPlan $plan, string $mode, int $size): array
    {
        MatrixPlan::check(in_array($mode, ['dry-run', 'apply', 'reconcile', 'rehearse'], true) && $size >= 1 && $size <= 500);
        $work = function () use ($plan, $mode, $size) {
            $this->checkAccess($plan->permissions);
            $tables = $this->compare($plan);
            $errors = 0;
            foreach ($tables as $row) {
                $errors += $row['extra'] + $row['changed'];
            }
            $empty = array_sum(array_column($tables, 'destination')) === 0;
            $missing = array_sum(array_column($tables, 'missing'));
            if (! $empty || $mode === 'reconcile') {
                $errors += $missing;
            }
            if (! $errors && $empty && in_array($mode, ['apply', 'rehearse'], true)) {
                foreach ($plan->rows as $table => $rows) {
                    foreach (array_chunk($rows, $size) as $batch) {
                        $this->append($table, array_map(fn ($row) => MatrixPlan::transform($table, $row, true), $batch));
                    }
                }
                $tables = $this->compare($plan);
                foreach ($tables as $table => $row) {
                    MatrixPlan::check(! $row['extra'] && ! $row['changed'] && ! $row['missing']);
                    $tables[$table]['inserted'] = $row['planned'];
                    $tables[$table]['ignored'] = 0;
                }
            }

            return ['mode' => $mode, 'source' => $plan->source, 'tables' => $tables, 'errors' => $errors];
        };
        if (in_array($mode, ['dry-run', 'reconcile'], true)) {
            return $work();
        }
        $result = $this->transaction($work, $mode === 'rehearse');
        if ($mode === 'rehearse') {
            $result['after_rollback'] = $this->compare($plan);
            foreach ($result['tables'] as $name => $table) {
                if ($result['after_rollback'][$name]['destination'] !== $table['destination'] - $table['inserted']) {
                    $result['errors']++;
                }
            }
        }

        return $result;
    }
}
