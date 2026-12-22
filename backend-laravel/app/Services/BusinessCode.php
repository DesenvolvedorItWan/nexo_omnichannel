<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class BusinessCode
{
    public const TABLES = ['contacts', 'atendimento_protocolos'];

    // Keep the increment and insert in one transaction, including under an outer import.
    public static function insert(Nexo $n, string $table, array $values): int
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new \InvalidArgumentException('Tabela sem numeração.');
        }

        return DB::transaction(function () use ($n, $table, $values) {
            $counter = $n->table('code_counters')->where('kind', $table);
            $last = (clone $counter)->lockForUpdate()->value('last_code');
            $code = ($last ?? 0) + 1;
            if ($last === null) {
                $n->add('code_counters', ['kind' => $table, 'last_code' => $code]);
            } else {
                $counter->update(['last_code' => $code]);
            }
            $n->table($table)->insert(['scope_id' => $n->unit, 'code' => $code] + $values);

            return $code;
        });
    }

    public static function contacts(Nexo $n, array $rows): void
    {
        if (! $rows) {
            return;
        }
        DB::transaction(function () use ($n, $rows) {
            $q = $n->table('code_counters')->where('kind', 'contacts');
            $last = (clone $q)->lockForUpdate()->value('last_code');
            $end = ($last ?? 0) + count($rows);
            if ($last === null) {
                $n->add('code_counters', ['kind' => 'contacts', 'last_code' => $end]);
            } else {
                $q->update(['last_code' => $end]);
            }
            foreach ($rows as &$row) {
                $row['code'] = ++$last;
                $row['scope_id'] = $n->unit;
            }
            unset($row);
            foreach (array_chunk($rows, 100) as $chunk) {
                $n->table('contacts')->insert($chunk);
            }
        });
    }

    public static function parse(mixed $code): int
    {
        abort_unless((is_int($code) || is_string($code)) && preg_match('/^[1-9][0-9]{0,18}$/D', (string) $code) && (string) (int) $code === (string) $code, 422, 'Código numérico inválido.');

        return (int) $code;
    }

    public static function resolve(Nexo $n, string $table, string $reference): string
    {
        if (! ctype_digit($reference)) {
            return $reference;
        }
        $id = $n->table($table)->where('code', self::parse($reference))->value('id');
        abort_if($id === null, 404);

        return $id;
    }
}
