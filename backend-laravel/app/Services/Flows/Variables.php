<?php

namespace App\Services\Flows;

use App\Services\Nexo;
use App\Services\ServiceClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

final class Variables
{
    public static function defaults(Nexo $n, object $p, object $c, ?Carbon $clock = null): array
    {
        $vars = [];
        foreach ($n->table('flow_global_variables')->where('active', 1)->get() as $g) {
            $vars[$g->name] = match ($g->type) {
                'flow' => $g->flow_id,'agent' => $g->agent_id,default => Crypt::decryptString($g->value)
            };
        }
        $now = $clock ?? now((new ServiceClock($n))->zone);
        $info = json_decode($c->dossier_json ?? '{}', true);

        return ['telefone' => (string) ($c->phone ?? ''), 'conta' => $n->unit, 'nome' => trim($c->name ?? ''), 'primeiro_nome' => Str::before(trim($c->name ?? ''), ' '), 'empreendimento' => (string) ($info['empreendimento'] ?? ''), 'canal' => match ($p->channel_type) {
            'instagram' => 'Instagram','webchat' => 'Webchat',default => 'WhatsApp'
        }, 'dia' => ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'][$now->dayOfWeek], 'hora' => $now->format('H:i'), 'protocolo' => (string) $p->code, 'contato_codigo' => (string) $c->code] + $vars;
    }

    public static function validate(string $text): void
    {
        $clean = preg_replace_callback('/\{\$(CALC|DATE|TRUNC)\(([^()]{1,256})\)\}/', function ($m) {
            $fake = preg_replace('/\{#\w+\}/', $m[1] === 'DATE' ? '2026-01-01' : '1', $m[0]);
            self::render($fake, []);

            return '';
        }, $text);
        $clean = preg_replace('/\{#[A-Za-z_]\w{0,63}(?:\|(?:UPPER|LOWER|UCFIRST|UCWORDS|DATE|MONEY|CPF|CNPJ))*\}/', '', $clean);
        abort_if(str_contains($clean, '{#') || str_contains($clean, '{$'), 422, 'Expressão ou formato inválido.');
    }

    public static function render(string $text, array $vars): string
    {
        abort_if(strlen($text) > 16000, 422);
        $total = 0;
        $out = preg_replace_callback('/\{\$([A-Z]+)\(([^()]{1,256})\)\}|\{#([a-zA-Z_]\w*)((?:\|[A-Z]+)*)\}/u', function ($m) use ($vars, &$total) {
            if ($m[1] !== '') {
                $args = array_map(function ($v) use ($vars) {
                    $v = trim($v);

                    return preg_match('/^\{#(\w+)\}$/D', $v, $key) ? trim((string) ($vars[$key[1]] ?? '')) : $v;
                }, explode(',', $m[2]));
                $v = match ($m[1]) {
                    'CALC' => self::calc($args, $vars),
                    'DATE' => count($args) <= 2 ? self::date($args[0], $args[1] ?? 'd/m/Y') : abort(422),
                    'TRUNC' => self::trunc($args),
                    default => abort(422, 'Função não permitida.')
                };
            } else {
                $v = trim((string) ($vars[$m[3]] ?? ''));
                if ($v === '') {
                    return '';
                }
                foreach (array_filter(explode('|', $m[4])) as $format) {
                    $v = match ($format) {
                        'UPPER' => mb_strtoupper($v),'LOWER' => mb_strtolower($v),'UCFIRST' => Str::ucfirst($v),'UCWORDS' => mb_convert_case($v, MB_CASE_TITLE, 'UTF-8'),
                        'DATE' => self::date($v, 'd/m/Y'),
                        'MONEY' => 'R$ '.number_format(self::number($v), 2, ',', '.'),
                        'CPF' => self::mask($v, '###.###.###-##'),'CNPJ' => self::mask($v, '##.###.###/####-##'),
                        default => abort(422, 'Formato desconhecido.')
                    };
                }
            }
            $total += strlen($v);
            abort_if($total > 16000, 422);

            return $v;
        }, $text);
        abort_if($out === null || str_contains(preg_replace('/\{\$[A-Z]+\([^()]{1,256}\)\}/', '', $text), '{$'), 422, 'Expressão inválida.');

        return trim($out);
    }

    private static function number(string $x): float
    {
        abort_unless(preg_match('/^[+-]?\d{1,15}(?:\.\d{1,10})?$/D', $x), 422, 'Número inválido.');

        return (float) $x;
    }

    private static function calc(array $args, array $vars): string
    {
        if (count($args) === 1) {
            $operand = '(\{#\w+\}|[+-]?\d+(?:\.\d+)?)';
            abort_unless(preg_match('~^'.$operand.'\s*([+*/-])\s*'.$operand.'$~D', $args[0], $m), 422, 'Cálculo inválido.');
            $args = [self::render($m[1], $vars), $m[2], self::render($m[3], $vars)];
        }
        abort_unless(count($args) === 3, 422);
        $a = self::number($args[0]);
        $b = self::number($args[2]);

        return (string) match ($args[1]) {
            '+' => $a + $b,'-' => $a - $b,'*' => $a * $b,'/' => $b != 0 ? $a / $b : abort(422),default => abort(422)
        };
    }

    private static function trunc(array $args): string
    {
        $digits = $args[1] ?? '0';
        abort_unless(count($args) <= 2 && preg_match('/^[0-9]$/D', $digits), 422);
        self::number($args[0]);
        [$x,$y] = array_pad(explode('.', $args[0]), 2, '');

        return $x.($digits && $y !== '' ? '.'.substr($y, 0, (int) $digits) : '');
    }

    private static function date(string $value, string $format): string
    {
        abort_unless(in_array($format, ['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y', 'm', 'd'], true), 422);
        $date = $value === 'today' ? now('America/Belem')->toDateString() : $value;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        abort_unless($d && $d->format('Y-m-d') === $date, 422, 'Data inválida.');

        return $d->format($format);
    }

    private static function mask(string $v, string $mask): string
    {
        $digits = preg_replace('/\D/', '', $v);
        abort_unless(strlen($digits) === substr_count($mask, '#'), 422);
        $i = 0;
        foreach (str_split($mask) as $k => $char) {
            if ($char === '#') {
                $mask[$k] = $digits[$i++];
            }
        }

        return $mask;
    }
}
