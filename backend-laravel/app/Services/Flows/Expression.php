<?php

namespace App\Services\Flows;

final class Expression
{
    private int $at = 0;

    private array $tokens = [];

    public function __construct(private array $vars = []) {}

    public function matches(string $source): bool
    {
        $source = trim($source);
        $this->tokens = [];
        $this->at = 0;
        abort_if(strlen($source) > 1024, 422, 'Expressão longa demais.');
        for ($p = 0; $p < strlen($source); $p += strlen($m[0])) {
            abort_unless(count($this->tokens) < 100 && preg_match('~\G\s*(\{#[A-Za-z_]\w{0,63}\}|"[^"\r\n]*"|\'[^\'\r\n]*\'|-?\d+(?:\.\d+)?|true\b|false\b|contains\b|>=|<=|==|!=|&&|\|\||[!<>()])~', $source, $m, 0, $p), 422, 'Símbolo não permitido na posição '.($p + 1).'.');
            $this->tokens[] = $m[1];
        }
        $answer = $this->either();
        abort_unless($this->at === count($this->tokens), 422, 'Operador lógico ou fim da expressão esperado.');

        return $answer;
    }

    private function take(string $token): bool
    {
        if (($this->tokens[$this->at] ?? null) !== $token) {
            return false;
        }
        $this->at++;

        return true;
    }

    private function either(): bool
    {
        $v = $this->both();
        while ($this->take('||')) {
            $v = $this->both() || $v;
        }

        return $v;
    }

    private function both(): bool
    {
        $v = $this->predicate();
        while ($this->take('&&')) {
            $v = $this->predicate() && $v;
        }

        return $v;
    }

    private function predicate(): bool
    {
        if ($this->take('!')) {
            return ! $this->predicate();
        }
        if ($this->take('(')) {
            $result = $this->either();
            abort_unless($this->take(')'), 422, 'Feche o parêntese.');

            return $result;
        }
        $a = $this->operand();
        $op = $this->tokens[$this->at++] ?? '';
        abort_unless(in_array($op, ['==', '!=', 'contains', '>', '<', '>=', '<='], true), 422, 'Comparação obrigatória.');
        $b = $this->operand();
        if ($a === null || $b === null) {
            return false;
        }

        return match ($op) {
            '==' => $a === $b,'!=' => $a !== $b,'contains' => str_contains(mb_strtolower($a), mb_strtolower($b)),
            default => is_numeric($a) && is_numeric($b) && match ($op) {
                '>' => $a > $b,'<' => $a < $b,'>=' => $a >= $b,'<=' => $a <= $b
            },
        };
    }

    private function operand(): ?string
    {
        $token = $this->tokens[$this->at++] ?? '';
        if (str_starts_with($token, '{#')) {
            $v = $this->vars[substr($token, 2, -1)] ?? null;

            return is_scalar($v) ? trim((string) $v) : null;
        }
        if (str_starts_with($token, '"') || str_starts_with($token, "'")) {
            return substr($token, 1, -1);
        }
        abort_unless(is_numeric($token) || in_array($token, ['true', 'false'], true), 422, 'Use uma variável, número ou texto entre aspas.');

        return $token;
    }
}
