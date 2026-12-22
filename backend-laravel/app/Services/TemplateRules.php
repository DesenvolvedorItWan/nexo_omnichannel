<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class TemplateRules
{
    public static function normalize(array $input): array
    {
        $d = Validator::make($input, [
            'name' => 'required|string|regex:/^[a-z0-9_]{1,512}$/D', 'category' => 'required|in:MARKETING,UTILITY', 'body' => 'required|string|max:1024', 'footer' => 'nullable|string|max:60|not_regex:/[{}]/', 'examples' => 'array|list', 'examples.*' => 'required|string', 'buttons' => 'array|list|max:10', 'buttons.*' => 'required|string|max:25|distinct', 'header' => 'nullable|in:NONE,IMAGE,VIDEO,DOCUMENT', 'media' => 'nullable|string|max:64', 'number' => 'nullable|string|max:96',
        ])->validate() + ['examples' => [], 'buttons' => [], 'language' => 'pt_BR'];
        $d['header'] = $d['header'] ?? 'NONE';
        $d['footer'] = $d['footer'] ?? '';
        self::variables($d['body'], $d['examples']);
        if ($d['header'] === 'NONE') {
            unset($d['media']);
        } else {
            abort_unless(! empty($d['media']) && ! empty($d['number']), 422, 'Escolha uma linha e envie uma amostra.');
        }

        return $d;
    }

    public static function variables(string $body, array $values): void
    {
        $pattern = '/\{\{([1-9][0-9]*)\}\}/';
        preg_match_all($pattern, $body, $matches);
        abort_if(preg_match('/[{}]/', preg_replace($pattern, '', $body)) || count($matches[1]) !== count($values), 422, 'Informe um valor por variável.');
        foreach ($matches[1] as $i => $key) {
            abort_unless((int) $key === $i + 1 && is_string($values[$i] ?? null) && trim($values[$i]) !== '', 422, 'Revise a ordem e o conteúdo das variáveis.');
        }
    }

    public static function components(array $d, ?string $handle): array
    {
        $d = self::normalize($d);
        $parts = [];
        if ($d['header'] !== 'NONE') {
            abort_unless($handle, 422, 'Amostra obrigatória.');
            $parts[] = ['type' => 'HEADER', 'format' => $d['header'], 'example' => ['header_handle' => [$handle]]];
        }
        $body = ['type' => 'BODY', 'text' => $d['body']];
        if ($d['examples']) {
            $body['example'] = ['body_text' => [$d['examples']]];
        }
        $parts[] = $body;
        if ($d['footer'] !== '') {
            $parts[] = ['type' => 'FOOTER', 'text' => $d['footer']];
        }
        if ($d['buttons']) {
            $parts[] = ['type' => 'BUTTONS', 'buttons' => array_map(fn ($text) => ['type' => 'QUICK_REPLY', 'text' => $text], $d['buttons'])];
        }

        return $parts;
    }

    public static function remote(array $t): array
    {
        $m = array_intersect_key($t, array_flip(['name', 'id', 'category', 'language', 'status', 'rejected_reason'])) + ['simple' => true, 'body' => '', 'footer' => '', 'header' => '', 'buttons' => []];
        $seen = [];
        foreach ($t['components'] ?? [] as $part) {
            $type = $part['type'] ?? '';
            if (isset($seen[$type])) {
                $m['simple'] = false;
            }
            $seen[$type] = true;
            if (in_array($type, ['BODY', 'FOOTER'], true)) {
                $m[strtolower($type)] = $part['text'] ?? '';
            } elseif ($type === 'HEADER' && isset(TemplateMedia::LIMIT[$part['format'] ?? ''])) {
                $m['header'] = $part['format'];
            } elseif ($type === 'BUTTONS') {
                foreach ($part['buttons'] ?? [] as $b) {
                    if (($b['type'] ?? '') !== 'QUICK_REPLY') {
                        $m['simple'] = false;
                    }
                    $m['buttons'][] = $b['text'] ?? '';
                }
            } else {
                $m['simple'] = false;
            }
        }
        $m['simple'] = $m['simple'] && self::compatible($m);

        return $m;
    }

    public static function compatible(array $m): bool
    {
        try {
            $m['header'] = ($m['header'] ?? '') ?: 'NONE';
            $m['number'] = 'check';
            $m['media'] = 'check';
            $m['examples'] = array_fill(0, substr_count($m['body'] ?? '', '{{'), 'example');
            self::normalize($m);

            return true;
        } catch (ValidationException|HttpExceptionInterface) {
            return false;
        }
    }

    public static function approved(Nexo $n, array $m, array $d, bool $verify = true): ?object
    {
        $kind = ($m['header'] ?? '') ?: 'NONE';
        abort_unless(($m['status'] ?? '') === 'APPROVED' && ($m['language'] ?? '') === 'pt_BR' && ($m['simple'] ?? false) && self::compatible($m) && ($m['name'] ?? null) === $d['model'] && $m['body'] === $d['body'] && $kind === (($d['header'] ?? '') ?: 'NONE') && ($m['footer'] ?? '') === ($d['footer'] ?? '') && ($m['buttons'] ?? []) === ($d['buttons'] ?? []), 409, 'Modelo alterado, inativo ou não aprovado. Sincronize novamente.');
        self::variables($m['body'], $d['values'] ?? []);
        if ($kind === 'NONE') {
            return null;
        }
        $row = TemplateMedia::get($n, $d['media'] ?? '', $kind);
        if ($verify) {
            fclose(TemplateMedia::stream($n, $row));
        }

        return $row;
    }

    public static function recipient(array $d, array $fields): array
    {
        foreach ($d['mapping'] ?? [] as $i => $column) {
            if ($column === null || $column === '') {
                continue;
            }
            $value = $fields[$column] ?? null;
            abort_unless(is_string($value) && trim($value) !== '' && mb_strlen($value) <= 200, 422, 'Valor ausente ou inválido na coluna '.$column.'.');
            $d['values'][$i] = $value;
            $d['literal'][$i] = true;
        }

        return $d;
    }

    public static function personalized(array $d, string $name, string $project): array
    {
        $vars = ['{nome}' => $name, '{primeiro_nome}' => explode(' ', trim($name))[0], '{empreendimento}' => $project];
        $values = array_map(fn ($value, $index) => empty($d['literal'][$index]) && ($d['personalized'] ?? true) && isset($vars[$value]) ? $vars[$value] : $value, $d['values'], array_keys($d['values']));
        self::variables($d['body'], $values);

        return $values;
    }

    public static function payload(array $model, array $values, ?array $header): array
    {
        self::variables($model['body'], $values);
        $components = $header ? [$header] : [];
        if ($values) {
            $components[] = ['type' => 'body', 'parameters' => array_map(fn ($text) => ['type' => 'text', 'text' => $text], $values)];
        }

        return ['name' => $model['name'], 'language' => ['code' => 'pt_BR'], 'components' => $components];
    }
}
