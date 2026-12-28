<?php

namespace App\Services\Flows;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class Graph
{
    public static function registry(): array
    {
        $var = 'string|regex:/^[a-zA-Z_][a-zA-Z_0-9]{0,63}$/';
        $node = fn ($label, $prefix, $rules = [], $defaults = [], $ports = ['next']) => ['label' => $label, 'prefix' => $prefix, 'rules' => $rules, 'defaults' => $defaults, 'inputs' => $prefix === 'start' ? [] : ['in'], 'outputs' => $ports, 'handler' => $prefix];

        $registry = [
            'start' => $node('Início', 'start'),
            'message' => $node('Mensagem', 'msg', ['text' => 'required_without:hsm|string|max:4000', 'hsm' => 'sometimes|string|regex:/^[a-z0-9_]{1,128}$/', 'force' => 'boolean', 'delay' => 'integer|between:0,604800', 'mode' => 'in:text,voice', 'retention' => 'boolean'], ['delay' => 0, 'force' => false, 'mode' => 'text', 'retention' => false]),
            'ura' => $node('URA', 'ura', ['text' => 'required|string|max:4000', 'options' => 'required|array|list|min:1|max:30', 'options.*' => 'required|string|distinct:ignore_case|max:80', 'timeout' => 'integer|between:1,604800', 'retries' => 'integer|between:0,3', 'variable' => $var], ['timeout' => 120, 'retries' => 1, 'variable' => 'opcao'], ['invalid', 'timeout']),
            'decision' => $node('Decisão', 'dec', ['variable' => 'required|'.$var, 'operator' => 'required|in:eq,ne,contains,gt,gte,lt,lte', 'value' => 'present|string|max:2000'], [], ['yes', 'else']),
            'set' => $node('Definir variável', 'set', ['variable' => 'required|'.$var, 'value' => 'present|string|max:4000']),
            'redirect' => $node('Redirecionar', 'jump', ['flow_id' => 'string|min:1|max:64', 'variable' => $var, 'node_id' => 'string|min:1|max:80'], [], []),
            'handoff' => $node('Atendimento humano', 'svc', ['service' => 'required|string|max:220', 'agent' => 'sometimes|string|max:220', 'away' => 'string|max:4000', 'message' => 'string|max:4000'], [], []),
            'wait' => $node('Espera', 'wait', ['seconds' => 'required|integer|between:0,604800']),
            'hours' => $node('Grupo de horário', 'hours', ['shift' => 'sometimes|string|max:220'], [], ['inside', 'outside']),
            'finish' => $node('Finalizar atendimento', 'finish', [], [], []),
            'end' => $node('Fim do fluxo', 'end', [], [], []),
        ];
        $delivery = ['delivery' => 'in:auto,text,hsm', 'contentType' => 'in:text,template'];
        $registry['message']['rules'] += $delivery;
        $registry['ura']['rules'] += [
            'retention' => 'boolean', 'mode' => 'in:text,voice', 'delivery' => 'in:auto,text', 'display' => 'in:text,buttons', 'title' => 'string|max:150', 'footer' => 'string|max:300', 'alternate' => 'string|max:4000',
            'header' => 'string|regex:/^[a-f0-9]{64}$/', 'filename' => 'string|max:160',
            'details' => 'array|list|max:30', 'details.*' => 'array:id,visible,description,extra,synonyms',
            'details.*.id' => 'required|string|distinct:strict|max:80', 'details.*.visible' => 'boolean', 'details.*.description' => 'string|max:150', 'details.*.extra' => 'string|max:250', 'details.*.synonyms' => 'string|max:500',
        ];
        $registry['handoff']['rules'] += ['priority' => 'boolean', 'overflow' => 'sometimes|'.$var, 'survey' => 'boolean'];
        $registry['finish']['rules'] += ['result' => 'string|max:100', 'category' => 'string|max:100', 'survey' => 'boolean', 'tags' => 'string|max:500'];
        $registry['set']['rules'] += ['assignments' => 'array|list|max:40', 'assignments.*' => 'array:variable,value', 'assignments.*.variable' => 'required|'.$var, 'assignments.*.value' => 'required|string|max:4000'];

        return $registry + Advanced::nodes($node, $var) + FlowConnections::nodes($node, $var);
    }

    public static function normalize(array $graph, bool $publish = true, array $previous = []): array
    {
        abort_if(! is_array($graph['nodes'] ?? null) || count($graph['nodes']) > 200 || ! is_array($graph['edges'] ?? null) || count($graph['edges']) > 500, 422, 'Grafo fora dos limites.');
        abort_if(array_diff(array_keys($graph), ['nodes', 'edges', 'groups', 'counters']) !== [], 422, 'Formato de grafo desconhecido.');
        abort_if(in_array('code', array_column($graph['nodes'], 'type'), true), 422, 'Code desabilitado sem sandbox isolada. Use Decisão avançada.');
        $g = Validator::make($graph, [
            'nodes' => 'required|array|list|max:200', 'edges' => 'present|array|list|max:500', 'groups' => 'sometimes|array|list|max:200',
            'nodes.*.locked' => 'boolean',
            'nodes.*' => 'array:id,type,config,position,group_id,locked', 'nodes.*.type' => 'required|string|in:'.implode(',', array_keys(self::registry())),
            'nodes.*.id' => 'sometimes|string|regex:/^@?[a-zA-Z][a-zA-Z_0-9-]{0,78}$/', 'nodes.*.config' => 'present|array',
            'nodes.*.position' => 'required|array:x,y', 'nodes.*.position.x' => 'required|numeric', 'nodes.*.position.y' => 'required|numeric', 'nodes.*.group_id' => 'nullable|string|max:80',
            'edges.*' => 'array:id,source,source_port,target,target_port,label,condition', 'edges.*.id' => 'required|string|distinct:strict|max:80', 'edges.*.source' => 'required|string', 'edges.*.target' => 'required|string', 'edges.*.source_port' => 'required|string', 'edges.*.target_port' => 'sometimes|in:in', 'edges.*.label' => 'sometimes|string|max:200', 'edges.*.condition' => 'prohibited',
            'groups.*.note' => 'string|max:1500', 'groups.*.x' => 'numeric', 'groups.*.y' => 'numeric', 'groups.*.width' => 'numeric|between:140,50000', 'groups.*.height' => 'numeric|between:60,50000', 'groups.*.rotation' => 'numeric|between:-360,360', 'groups.*.locked' => 'boolean',
            'groups.*' => 'array:id,title,node_ids,collapsed,x,y,width,height,rotation,locked,note', 'groups.*.id' => 'required|string|distinct:strict|max:80', 'groups.*.title' => 'required|string|max:160', 'groups.*.node_ids' => 'present|array|list|max:200', 'groups.*.node_ids.*' => 'string|distinct:strict', 'groups.*.collapsed' => 'boolean',
        ])->validate();
        $g['groups'] ??= [];
        $reg = self::registry();
        $marks = $previous['counters'] ?? [];
        $old = array_column($previous['nodes'] ?? [], 'type', 'id');
        $nodes = $ports = $aliases = $links = [];
        $start = null;
        foreach ($g['nodes'] as $i => $node) {
            foreach (['x', 'y'] as $axis) {
                $value = (float) $node['position'][$axis];
                abort_unless(is_finite($value) && abs($value) <= 10000000, 422, 'Posição inválida.');
                $g['nodes'][$i]['position'][$axis] = $value;
            }
            $type = $node['type'];
            $spec = $reg[$type];
            $prefix = $spec['prefix'];
            $id = $node['id'] ?? '@'.$i;
            abort_if(isset($aliases[$id]), 422, 'ID repetido.');
            $alias = $id;
            if (str_starts_with($id, '@')) {
                $marks[$prefix] = ($marks[$prefix] ?? 0) + 1;
                $id = $prefix.'_'.$marks[$prefix];
            } elseif (isset($old[$id])) {
                abort_unless($old[$id] === $type, 422, 'Tipo de nó alterado.');
            } else {
                abort_unless(preg_match('/^'.$prefix.'_([1-9][0-9]{0,8})$/D', $id, $m) && (int) $m[1] > ($previous['counters'][$prefix] ?? 0), 422, 'ID inválido ou já usado. Use @apelido para novos nós.');
                $marks[$prefix] = max($marks[$prefix] ?? 0, (int) $m[1]);
            }
            abort_if(isset($nodes[$id]), 422, 'ID repetido.');
            $aliases[$alias] = $id;
            $cfg = $node['config'] + $spec['defaults'];
            abort_if(array_diff(array_keys($cfg), array_map(fn ($k) => explode('.', $k)[0], array_keys($spec['rules']))) !== [], 422, 'Campo de configuração desconhecido.');
            $rules = $spec['rules'];
            if (! $publish) {
                foreach ($rules as $field => $rule) {
                    if (! str_contains($field, '.')) {
                        $rules[$field] = 'sometimes|'.preg_replace('/^(required_without:\\w+|present|required)\\|/', '', $rule);
                    }
                }
            }
            $validator = Validator::make($cfg, $rules);
            if ($validator->fails()) {
                $errors = [];
                foreach ($validator->errors()->messages() as $field => $messages) {
                    $errors[$field] = array_map(fn ($message) => "Nó {$id}: {$message}", $messages);
                }
                throw ValidationException::withMessages($errors);
            }
            foreach ([$cfg['variable'] ?? null, $cfg['resultVar'] ?? null, ...array_column($cfg['assignments'] ?? [], 'variable')] as $name) {
                abort_if(in_array($name, ['_page', '_deadline', '_choices', '_upload'], true), 422, 'Variável interna reservada.');
            }
            foreach ($cfg['assignments'] ?? [] as $pair) {
                Variables::validate($pair['value']);
            }
            if ($publish && $type === 'message' && (($cfg['delivery'] ?? '') === 'hsm' || ($cfg['contentType'] ?? '') === 'template')) {
                abort_unless(! empty($cfg['hsm']), 422, 'Informe o HSM.');
            }

            foreach (['text', 'title', 'footer', 'alternate', 'value', 'message', 'away', 'agent'] as $field) {
                if (isset($cfg[$field])) {
                    Variables::validate($cfg[$field]);
                }
            }
            if ($publish && $type === 'message') {
                abort_if((! empty($cfg['force']) && ! isset($cfg['hsm'])) || ($cfg['mode'] === 'voice' && empty($cfg['text'])), 422, 'Mensagem sem conteúdo compatível.');
            }
            if ($type === 'ura') {
                $cfg['options'] = array_map('trim', $cfg['options'] ?? []);
                if (isset($cfg['details'])) {
                    abort_unless(count($cfg['details']) === count($cfg['options']), 422, 'Detalhes das opções divergentes.');
                    $tokens = array_map('mb_strtolower', $cfg['options']);
                    foreach ($cfg['details'] as $detail) {
                        foreach (explode(',', $detail['synonyms'] ?? '') as $aliasValue) {
                            $key = mb_strtolower(trim($aliasValue));
                            if ($key === '') {
                                continue;
                            }
                            abort_if(in_array($key, $tokens, true), 422, 'Sinônimo repetido.');
                            $tokens[] = $key;
                        }
                    }
                }
                abort_if(count(array_unique(array_map('mb_strtolower', $cfg['options']))) !== count($cfg['options']), 422, 'Opção repetida.');
            }
            $g['nodes'][$i]['config'] = $cfg;
            $g['nodes'][$i]['id'] = $id;
            $nodes[$id] = $type;
            if ($publish) {
                Advanced::validate($type, $cfg);
                FlowConnections::graph($type, $cfg);
            }
            $ports[$id] = $spec['outputs'];
            if ($type === 'advanced') {
                foreach ($cfg['rules'] ?? [] as $j => $rule) {
                    $ports[$id][] = 'rule_'.($j + 1);
                }
            }
            if ($type === 'ura') {
                foreach ($cfg['options'] as $j => $option) {
                    $ports[$id][] = 'option_'.($j + 1);
                }
            }
            if ($type === 'start') {
                abort_if($start !== null, 422, 'Mais de um início.');
                $start = $id;
            }
        }
        abort_unless($start, 422, 'Início obrigatório.');
        foreach ($g['edges'] as $i => $edge) {
            $a = $aliases[$edge['source']] ?? null;
            $b = $aliases[$edge['target']] ?? null;
            $port = $edge['source_port'];
            abort_unless($a && $b && $b !== $start && in_array($port, $ports[$a], true) && ! isset($links[$a][$port]), 422, 'Conexão inválida ou saída já ocupada.');
            $links[$a][$port] = $b;
            $g['edges'][$i]['source'] = $a;
            $g['edges'][$i]['target'] = $b;
        }
        // Internal jumps are dependencies for validation only, never serialized as edges.
        $local = [];
        foreach ($g['nodes'] as $i => $node) {
            if ($node['type'] !== 'redirect') {
                continue;
            }
            $id = $node['id'];
            $cfg = $node['config'];
            abort_if(count($cfg) > 1 || ($publish && ! $cfg), 422, "Escolha um único destino em $id.");
            if (! isset($cfg['node_id'])) {
                continue;
            }
            $target = $aliases[$cfg['node_id']] ?? null;
            abort_unless($target && $target !== $start && $target !== $id, 422, "Componente de destino inválido em $id.");
            $g['nodes'][$i]['config']['node_id'] = $target;
            $local[$id] = true;
            $links[$id]['jump'] = $target;
            $ports[$id][] = 'jump';
        }
        $membership = [];
        foreach ($g['groups'] as $i => $group) {
            abort_if(isset($nodes[$group['id']]) || isset($aliases[$group['id']]), 422, 'ID de grupo repetido.');
            if (! $group['node_ids']) {
                abort_unless(isset($group['note'],$group['x'],$group['y'],$group['width'],$group['height']), 422, 'Grupo sem componentes.');
            }
            foreach ($group['node_ids'] as $j => $ref) {
                $id = $aliases[$ref] ?? null;
                abort_unless($id && ! isset($membership[$id]), 422, 'Grupo inconsistente.');
                $membership[$id] = $group['id'];
                $g['groups'][$i]['node_ids'][$j] = $id;
            }
        }
        foreach ($g['nodes'] as $i => $node) {
            $group = $membership[$node['id']] ?? null;
            abort_if(isset($node['group_id']) && $node['group_id'] !== $group, 422, 'Grupo inválido.');
            if ($group !== null) {
                $g['nodes'][$i]['group_id'] = $group;
            }
        }
        if ($publish) {
            $stack = [$start];
            $seen = [];
            while ($stack) {
                $id = array_pop($stack);
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                foreach ($ports[$id] as $port) {
                    abort_unless(isset($links[$id][$port]), 422, "Saída sem conexão em $id ($port).");
                    $stack[] = $links[$id][$port];
                }
            }
            abort_unless(count($seen) === count($nodes), 422, 'Nó inacessível.');
            $exits = array_filter($nodes, fn ($type) => in_array($type, ['handoff', 'finish', 'end', 'redirect', 'processEnd'], true));
            $exits = array_diff_key($exits, $local);
            do {
                $size = count($exits);
                foreach ($links as $from => $targets) {
                    if (array_intersect($targets, array_keys($exits))) {
                        $exits[$from] = true;
                    }
                }
            } while (count($exits) > $size);
            abort_unless(count($exits) === count($nodes), 422, 'Ciclo sem saída. Conecte o caminho a um destino final.');
        }
        $g['counters'] = $marks;

        return $g;
    }
}
