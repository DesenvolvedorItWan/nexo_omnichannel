<?php

namespace App\Services;

use Closure;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

final class BusinessCode
{
    public const TABLES = ['contacts', 'atendimento_protocolos'];

    private const ATTEMPTS = 8;

    private static function retryable(Throwable $e): bool
    {
        if ($e instanceof UniqueConstraintViolationException) {
            return str_contains((string) $e->getSql(), 'code_counters');
        }

        return (new ConcurrencyErrorDetector)->causedByConcurrencyError($e);
    }

    // Keep the increment and insert in one transaction, including under an outer import.
    private static function allocate(Nexo $n, string $kind, int $amount, Closure $then): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction(function () use ($n, $kind, $amount, $then) {
                    $counter = $n->table('code_counters')->where('kind', $kind);
                    $last = (clone $counter)->lockForUpdate()->value('last_code');
                    $end = (int) ($last ?? 0) + $amount;
                    if ($last === null) {
                        $n->add('code_counters', ['kind' => $kind, 'last_code' => $end]);
                    } else {
                        $counter->update(['last_code' => $end]);
                    }

                    return $then($end);
                }, 1);
            } catch (Throwable $e) {
                if ($attempt >= self::ATTEMPTS || ! self::retryable($e)) {
                    throw $e;
                }
                usleep(random_int(1000, 4000) * $attempt);
            }
        }
    }

    public static function insert(Nexo $n, string $table, array $values): int
    {
        if (! in_array($table, self::TABLES, true)) {
            throw new \InvalidArgumentException('Tabela sem numeração.');
        }

        return self::allocate($n, $table, 1, function (int $end) use ($n, $table, $values) {
            $n->table($table)->insert(['scope_id' => $n->unit, 'code' => $end] + $values);

            return $end;
        });
    }

    public static function contacts(Nexo $n, array $rows): void
    {
        if (! $rows) {
            return;
        }
        self::allocate($n, 'contacts', count($rows), function (int $end) use ($n, $rows) {
            $code = $end - count($rows);
            foreach ($rows as &$row) {
                $row['code'] = ++$code;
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
