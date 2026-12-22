<?php

namespace App\Services\Flows;

use App\Services\Channels\ChannelCatalog;
use App\Services\Nexo;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class Advanced
{
    public static function nodes(callable $node, string $var): array
    {
        $timeout = ['timeout' => 'integer|between:1,604800', 'timeoutVar' => 'sometimes|'.$var];
        $v = ['variable' => 'required|'.$var];
        $text = ['text' => 'required|string|max:2000'];
        $exit = ['next', 'error'];
        $file = 'string|regex:/^[0-9a-f]{64}$/D';

        return [
            'collect' => $node('Solicitar dados', 'ask', ['text' => 'nullable|string|max:2000'] + $v + $timeout + ['validation' => 'required|in:cpf,cnpj,email,phone,date,regex,file', 'pattern' => 'string|max:128', 'field' => 'in:email,phone,document,birthdate', 'mask' => 'in:hidden,last2', 'mode' => 'in:voice,text'], ['timeout' => 120, 'mask' => 'hidden', 'mode' => 'text'], ['next', 'error', 'timeout']),
            'dynamic' => $node('URA dinâmica', 'dyn', $text + $v + $timeout + ['source' => 'required|in:list,variable,api', 'sourceVar' => 'sometimes|'.$var, 'items' => 'string|max:8000', 'extras' => 'string|max:2000', 'label' => 'string|max:100', 'description' => 'string|max:200', 'default' => 'string|max:100'], ['timeout' => 120, 'label' => '{#CONT}'], ['next', 'default', 'error', 'timeout']),
            'advanced' => $node('Decisão avançada', 'cond', ['rules' => 'required|array|list|min:1|max:20', 'rules.*' => 'required|string|distinct:strict|max:1024'], [], ['else']),
            'categorize' => $node('Categorização', 'cat', ['category' => 'required|string|max:100', 'add' => 'string|max:500', 'remove' => 'string|max:500']),
            'file' => $node('Arquivo', 'file', ['asset' => $file, 'fileVar' => 'sometimes|'.$var, 'name' => 'required|string|max:120', 'fallback' => 'string|max:500'], [], ['next', 'unsupported', 'error']),
            'cards' => $node('Rich Cards', 'cards', $text + $timeout + ['footer' => 'string|max:200', 'cards' => 'required|array|list|min:1|max:12', 'cards.*' => 'array:text,image,url,buttons', 'cards.*.text' => 'required|string|max:500', 'cards.*.image' => $file, 'cards.*.url' => 'url:https|max:500', 'cards.*.buttons' => 'array|list|max:3', 'cards.*.buttons.*' => 'array:text,type,value', 'cards.*.buttons.*.text' => 'required|string|max:60', 'cards.*.buttons.*.type' => 'required|in:reply,url', 'cards.*.buttons.*.value' => 'required|string|max:500'] + $v, ['timeout' => 120], ['next', 'error', 'timeout']),
            'catalog' => $node('Catálogo WhatsApp', 'shop', ['text' => 'required|string|max:1024', 'footer' => 'string|max:60', 'catalog' => 'required|string|regex:/^\d{1,40}$/D', 'sku' => 'string|max:120', 'fallback' => 'string|max:500'], [], ['next', 'unsupported']),
            'internal' => $node('Função interna', 'fn', $v + ['action' => 'required|in:days,tags,service,upper,lower,number,email', 'argument' => 'string|max:1000', 'second' => 'string|max:1000'], [], $exit),
            'return' => $node('Retorno de função', 'ret', $v + ['value' => 'required|string|max:1000', 'resultType' => 'required|in:text,number,boolean'], ['resultType' => 'text'], $exit),
            'group' => $node('Grupo visual', 'grp', ['title' => 'required|string|max:120']),
            'processEnd' => $node('Fim de processo', 'done', ['closing' => 'required|in:finish,queue', 'result' => 'string|max:100', 'resultVar' => 'sometimes|'.$var], ['closing' => 'queue'], []),
        ];
    }

    public static function validate(string $type, array $c): void
    {
        switch ($type) {
            case 'advanced':
                foreach ($c['rules'] as $i => $rule) {
                    try {
                        (new Expression)->matches($rule);
                    } catch (HttpExceptionInterface $e) {
                        abort(422, 'Regra '.($i + 1).' · '.$e->getMessage());
                    }
                }
                break;
            case 'collect':
                if ($c['validation'] === 'regex') {
                    self::pattern($c['pattern'] ?? '');
                }
                if (isset($c['field'])) {
                    abort_unless(in_array($c['validation'], ['email' => ['email'], 'phone' => ['phone'], 'document' => ['cpf', 'cnpj'], 'birthdate' => ['date']][$c['field']], true), 422, 'Campo incompatível com a validação.');
                }
                break;
            case 'dynamic':
                if ($c['source'] === 'list') {
                    self::options($c['items'] ?? '', $c['extras'] ?? '');
                } else {
                    abort_unless(isset($c['sourceVar']), 422, 'Informe a fonte de opções.');
                }
                break;
            case 'file':
                abort_if(isset($c['asset']) === isset($c['fileVar']), 422, 'Escolha arquivo ou variável.');
                break;
            case 'cards':
                foreach ($c['cards'] as $card) {
                    foreach ($card['buttons'] ?? [] as $button) {
                        if ($button['type'] === 'url') {
                            abort_unless(filter_var($button['value'], FILTER_VALIDATE_URL) && str_starts_with($button['value'], 'https://'), 422, 'Use link HTTPS.');
                        }
                    }
                }
                break;
            case 'internal':
                if (! in_array($c['action'], ['tags', 'service'])) {
                    abort_unless(isset($c['argument']) && ($c['action'] !== 'days' || isset($c['second'])), 422, 'Argumentos da função incompletos.');
                }
                break;
        }
    }

    public static function pattern(string $s): string
    {
        // A flat sequence of character classes and bounded quantifiers.
        abort_unless($s !== '' && strlen($s) <= 128 && preg_match('~^\^?(?:(?:[a-zA-Z0-9 _-]|\\\\[dsw]|\\[[a-zA-Z0-9 _-]{1,40}\\])(?:\\{\\d{1,3}(?:,\\d{1,3})?\\}|[+?*])?)+\$?$~D', $s), 422, 'Regex restrita. Use classes, dígitos e quantificadores simples.');
        $regex = '~(*LIMIT_MATCH=20000)(*LIMIT_DEPTH=100)\A(?:'.$s.')\z~u';
        abort_if(@preg_match($regex, '') === false, 422, 'Regex inválida.');

        return $regex;
    }

    public static function options(string $raw, string $extras = ''): array
    {
        abort_if(strlen($raw) > 8000, 422, 'Fonte muito longa.');
        $rows = str_starts_with(trim($raw), '[') ? json_decode($raw, true) : preg_split('/\R/u', trim($raw));
        abort_unless(is_array($rows) && array_is_list($rows) && count($rows) > 0, 422, 'Lista inválida.');
        if (trim($extras) !== '') {
            array_push($rows, ...preg_split('/\R/u', trim($extras)));
        }
        abort_if(count($rows) > 30, 422, 'Máximo local de 30 opções.');
        $out = [];
        foreach ($rows as $item) {
            if (is_string($item)) {
                $item = explode('|', $item, 3);
            }
            abort_unless(is_array($item), 422, 'Opção inválida.');
            $v = $item['value'] ?? $item[0] ?? null;
            $l = $item['label'] ?? $item[1] ?? $v;
            $d = $item['description'] ?? $item[2] ?? '';
            foreach ([$v, $l, $d] as $part) {
                abort_unless(is_string($part) && mb_strlen($part) <= 100 && ! preg_match('/[\r\n{}]/', $part), 422, 'Conteúdo inválido na opção.');
            }
            $v = trim($v);
            $l = trim($l);
            abort_if($v === '' || $l === '' || in_array($v, array_column($out, 'value'), true), 422, 'Opção vazia ou repetida.');
            $out[] = ['value' => $v, 'label' => $l, 'description' => trim($d)];
        }

        return $out;
    }

    public static function catalogs(Nexo $n): array
    {
        if (! config('nexo.flow_catalog_enabled')) {
            return [];
        }
        $entries = $n->settings('flow_verified_catalogs');
        $list = [];
        foreach ((new ChannelCatalog($n))->all('whatsapp') as $channel) {
            $waba = $channel->config()['wabaId'] ?? '';
            $entry = $entries[$waba] ?? null;
            if ($channel->active() && $waba && $entry && ($entry['inventory'] ?? false) === true && ($entry['until'] ?? 0) > time() && ctype_digit((string) ($entry['id'] ?? ''))) {
                $list[$channel->id] = (string) $entry['id'];
            }
        }

        return $list;
    }

    public static function check(Nexo $n, string $type, array $c): void
    {
        if ($type === 'catalog') {
            abort_unless(in_array($c['catalog'], self::catalogs($n), true), 422, 'Catálogo não habilitado ou não confirmado para a unidade.');
        }
        if ($type === 'dynamic' && $c['source'] === 'api') {
            abort_unless($n->settings('flow_source_'.$c['sourceVar'], null) !== null, 422, 'Fonte API ainda não sincronizada.');
        }
        foreach ([$c['asset'] ?? null, ...array_column($c['cards'] ?? [], 'image')] as $key) {
            if ($key && $type === 'cards') {
                FlowData::asset($n, FlowData::bytes($n, $key, null), true);
            }
            if ($key) {
                abort_unless(Storage::disk('local')->exists(self::path($n, $key)), 422, 'Arquivo ausente nesta unidade.');
            }
        }
    }

    public static function path(Nexo $n, string $key): string
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $key), 422);

        return 'flow-assets/'.hash('sha256', $n->unit).'/'.$key;
    }
}
