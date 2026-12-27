<?php

namespace Tests\Feature;

use App\Services\Nexo;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BusinessCodeTest extends TestCase
{
    public function test_independent_counters_rollback_and_no_reuse(): void
    {
        foreach (['a', 'b'] as $unit) {
            $n = new Nexo($unit);
            $this->assertSame(1, $n->add('contacts', ['id' => 'existing', 'code' => 999]));
            DB::beginTransaction();
            $this->assertSame(2, $n->add('contacts', ['id' => 'rollback']));
            $this->assertSame(1, $n->add('atendimento_protocolos', ['id' => 'rollback']));
            DB::rollBack();
            $this->assertSame(2, $n->add('contacts', ['id' => 'second']));
            $this->assertSame(1, $n->add('atendimento_protocolos', ['id' => 'ticket']));
            $n->table('contacts')->where('id', 'second')->delete();
            $n->table('atendimento_protocolos')->delete();
            $this->assertSame(3, $n->add('contacts', ['id' => 'third']));
            $this->assertSame(2, $n->add('atendimento_protocolos', ['id' => 'next']));
        }
    }

    public function test_retries_first_counter_race_and_deadlock(): void
    {
        $n = new Nexo('retry');
        $mode = null;
        $hits = [];
        DB::connection()->beforeExecuting(function ($query) use (&$mode, &$hits) {
            $sql = strtolower((string) $query);
            if ($mode === 'unique' && str_contains($query, 'code_counters') && str_contains($sql, 'insert')) {
                $mode = null;
                $hits[] = 'unique';
                $previous = new \PDOException("Cannot insert duplicate key row in object 'dbo.nexo_code_counters' with unique index 'nexo_code_counters_scope_id_kind_unique'.");
                $previous->errorInfo = ['23000', 2627, $previous->getMessage()];
                throw new UniqueConstraintViolationException('sqlsrv', $query, [], $previous);
            }
            if ($mode === 'deadlock' && str_contains($query, 'code_counters') && str_contains($sql, 'select')) {
                $mode = null;
                $hits[] = 'deadlock';
                $previous = new \PDOException('Transaction was deadlocked on lock resources with another process and has been chosen as the deadlock victim. Rerun the transaction.', 40001);
                $previous->errorInfo = ['40001', 1205, $previous->getMessage()];
                throw new QueryException('sqlsrv', $query, [], $previous);
            }
        });
        try {
            $mode = 'unique';
            $this->assertSame(1, $n->add('contacts', ['id' => 'unique']));
            $this->assertSame(1, (int) $n->table('code_counters')->where('kind', 'contacts')->value('last_code'));
            $mode = 'deadlock';
            $this->assertSame(2, $n->add('contacts', ['id' => 'deadlock']));
            $this->assertSame(['unique', 'deadlock'], $hits);
            $this->assertSame(2, (int) $n->table('code_counters')->where('kind', 'contacts')->value('last_code'));
            $this->assertSame([1, 2], $n->table('contacts')->orderBy('code')->pluck('code')->map(fn ($v) => (int) $v)->all());
        } finally {
            $mode = null;
        }
    }

    public function test_backfill_in_stable_date_then_id_order_preserves_keys(): void
    {
        $migration = require database_path('migrations/2026_12_21_000013_business_codes.php');
        $migration->down();
        foreach (['contacts' => 'created_at', 'atendimento_protocolos' => 'aberto_em'] as $table => $date) {
            foreach (['z' => '2020-01-02', 'b' => '2020-01-01', 'a' => '2020-01-01', 'missing' => null] as $id => $at) {
                DB::table('nexo_'.$table)->insert(['scope_id' => 'a', 'id' => $id, $date => $at] + ($table === 'contacts' ? [] : ['contact_id' => 'z']));
            }
            DB::table('nexo_'.$table)->insert(['scope_id' => 'b', 'id' => 'z', $date => '2020-01-04']);
        }
        $migration->up();
        $n = new Nexo('a');
        foreach (['contacts', 'atendimento_protocolos'] as $table) {
            $this->assertSame(['a', 'b', 'z', 'missing'], $n->table($table)->orderBy('code')->pluck('id')->all());
            $this->assertSame(5, $n->add($table, ['id' => 'new']));
            $this->assertSame(2, (new Nexo('b'))->add($table, ['id' => 'new']));
        }
        $this->assertSame('z', $n->table('atendimento_protocolos')->where('id', 'b')->value('contact_id'));
    }
}
