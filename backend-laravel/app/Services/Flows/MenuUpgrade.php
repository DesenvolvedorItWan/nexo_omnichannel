<?php

namespace App\Services\Flows;

use App\Services\Nexo;

final class MenuUpgrade
{
    public function __construct(private Nexo $n) {}

    public const NAME = 'Padrão Leal Moreira';

    public function services(array $map = []): array
    {
        $roles = ['Relacionamento', 'CX', 'Comercial'];
        abort_if(array_diff(array_keys($map), $roles), 422, 'Papel desconhecido no mapa de serviços.');
        $services = [];
        foreach ($roles as $role) {
            $name = trim($map[$role] ?? $role);
            $matches = $this->n->table('wa_setores')->where('nome', $name)->lockForUpdate()->pluck('id');
            abort_unless($matches->count() === 1, 422, "Serviço $role ausente ou duplicado na unidade.");
            $id = $matches->first();
            abort_unless($id && ($this->n->settings('nx_service_'.$id)['active'] ?? true), 422, "Serviço $role inativo.");
            $services[$role] = $id;
        }
        abort_if(count(array_unique($services)) !== 3, 422, 'Serviços de destino repetidos.');

        return $services;
    }

    public function destinations(array $graph, array $services): array
    {
        $routes = [];
        foreach ($graph['nodes'] as $node) {
            if ($node['type'] !== 'handoff') {
                continue;
            }
            $role = array_search($node['config']['service'] ?? null, $services, true);
            abort_if($role === false || isset($routes[$role]), 422, 'Destino divergente ou repetido no grafo.');
            $routes[$role] = $node['id'];
        }
        abort_if(array_diff_key($services, $routes), 422, 'Falta destino de serviço no grafo.');

        return $routes;
    }

    public function definition(array $graph, array $source, array $map = [], ?string $company = null): array
    {
        $services = $this->services($map);
        $old = array_column($graph['nodes'] ?? [], null, 'id');
        $company = trim($company ?? $this->n->company()->nome);
        abort_if($company === '' || str_contains($company, '{'), 422, 'Informe o nome de exibição da empresa.');
        if (! $old) {
            foreach ($services as $role => $service) {
                $old['@'.$role] = ['type' => 'handoff', 'id' => '@'.$role, 'config' => compact('service')];
            }
            foreach ([1 => ['Empreendimentos', 'Financiamento', 'Atendente', 'Cliente'], 2 => ['Pagamentos', 'Reclamações', 'Documentos', 'Atendente']] as $index => $labels) {
                $details = [];
                foreach ($labels as $i => $label) {
                    $details[] = ['id' => "item-$index-$i", 'visible' => true, 'description' => $label];
                }
                $old['ura_'.$index] = ['type' => 'ura', 'config' => ['options' => ['1', '2', '3', '4'], 'details' => $details, 'text' => $index === 1 ? "*Olá! 😊 Aqui é da {#nome_empresa}.*\nComo podemos ajudar você hoje?" : 'Posso ajudar com:']];
            }
        }
        foreach (['ura_1', 'ura_2'] as $menu) {
            abort_unless(($old[$menu]['config']['options'] ?? []) === ['1', '2', '3', '4'], 422, 'Menu incompatível com o modelo.');
        }
        $routes = $this->destinations(['nodes' => $old], $services);
        $sales = $routes['Comercial'];
        $cx = $routes['CX'];
        $relationship = $routes['Relacionamento'];
        $direct = $routes[$source['direct'] ?? 'Comercial'] ?? null;
        abort_unless($direct, 422, 'Serviço padrão desconhecido.');
        $nodes = [];
        $edges = [];
        $add = function ($id, $type, $config, $paths) use (&$nodes, &$edges, $old) {
            $i = count($nodes);
            $position = $old[$id]['position'] ?? ['x' => -600 + ($i % 6) * 350, 'y' => 1600 + intdiv($i, 6) * 280];
            $nodes[] = compact('id', 'type', 'config', 'position');
            foreach ($paths as $port => $target) {
                $edges[] = ['id' => 'link_'.count($edges), 'source' => $id, 'source_port' => $port, 'target' => $target];
            }
        };
        $add('start_1', 'start', [], ['next' => '@company']);
        $add('@company', 'set', ['variable' => 'nome_empresa', 'value' => $company], ['next' => '@number1']);
        foreach (['1' => $sales, '2' => $sales, '3' => $direct, '4' => 'ura_2'] as $i => $dest) {
            $add('@number'.$i, 'decision', ['variable' => 'entrada', 'operator' => 'eq', 'value' => (string) $i], ['yes' => $dest, 'else' => $i === 4 ? '@keyword0' : '@number'.($i + 1)]);
        }
        $words = [];
        foreach ([[$direct, 'atendimento atendente humano'], [$cx, 'cx defeito vazamento assistencia assistência garantia reclamacao reclamação manutencao manutenção'], [$relationship, 'boleto contrato relacionamento chaves pagamento parcela'], [$sales, 'comercial comprar venda preco preço financiar corretor']] as [$target,$tokens]) {
            foreach (explode(' ', $tokens) as $word) {
                $words[$word] = $target;
            }
        }
        $i = 0;
        foreach ($words as $word => $dest) {
            $add('@keyword'.$i, 'decision', ['variable' => 'entrada', 'operator' => 'contains', 'value' => $word], ['yes' => $dest, 'else' => ++$i === count($words) ? '@attempt' : '@keyword'.$i]);
        }
        $add('@attempt', 'decision', ['variable' => 'tentativa_menu', 'operator' => 'eq', 'value' => '2'], ['yes' => $direct, 'else' => '@submenu']);
        $add('@submenu', 'decision', ['variable' => 'tentativa_menu', 'operator' => 'eq', 'value' => 'cliente'], ['yes' => '@retryClient', 'else' => '@main']);
        $add('@main', 'decision', ['variable' => 'tentativa_menu', 'operator' => 'eq', 'value' => 'principal'], ['yes' => '@retryMain', 'else' => 'ura_1']);
        foreach (['ura_1' => [$sales, $sales, $direct, 'ura_2'], 'ura_2' => [$relationship, $cx, $relationship, $relationship]] as $id => $targets) {
            $main = $id === 'ura_1';
            $cfg = $old[$id]['config'];
            $cfg['retries'] = 0;
            $paths = ['timeout' => $direct, 'invalid' => '@invalid'.$id];
            foreach ($targets as $j => $dest) {
                $paths['option_'.($j + 1)] = $dest;
            }
            $add($id, 'ura', $cfg, $paths);
            $add('@invalid'.$id, 'set', ['variable' => 'tentativa_menu', 'value' => $main ? 'principal' : 'cliente'], ['next' => '@keyword0']);
            $cfg['text'] = $source['fallback'] ?? 'Desculpe, não entendi. Pode escrever de outra forma? Se precisar falar com uma pessoa, digite atendimento.';
            $add($main ? '@retryMain' : '@retryClient', 'ura', $cfg, ['invalid' => '@last'] + $paths);
        }
        $add('@last', 'set', ['variable' => 'tentativa_menu', 'value' => '2'], ['next' => '@keyword0']);
        foreach ($routes as $name => $id) {
            abort_unless(isset($services[$name]) && $old[$id]['config']['service'] === $services[$name], 422, 'Confira os serviços do rascunho.');
            $add($id, 'handoff', $old[$id]['config'] + ['message' => $source['handoff'] ?? 'Vou encaminhar sua mensagem para a equipe de {servico}. Se quiser acrescentar algum detalhe, pode enviar por aqui.', 'away' => $source['away'] ?? 'Nosso atendimento humano funciona das {inicio} às {fim}, nos dias de atendimento. Sua mensagem ficou registrada para o próximo período disponível.'], []);
        }

        // Reserve existing IDs before Graph assigns IDs to the retry menus.
        usort($nodes, static fn ($a, $b) => str_starts_with($a['id'], '@') <=> str_starts_with($b['id'], '@'));

        return compact('nodes', 'edges');
    }
}
