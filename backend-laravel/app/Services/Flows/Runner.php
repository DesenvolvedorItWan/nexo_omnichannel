<?php

namespace App\Services\Flows;

use App\Services\Distribution;
use App\Services\Nexo;

final class Runner
{
    use AdvancedSteps;

    public array $ephemeral = [];

    private int $requests = 0;

    private function integrate(?string $input, bool $due): ?string
    {
        $cfg = $this->cfg;
        $s = $this->state;
        $type = $this->nodes[$s->current_node_id]['type'];
        $status = $cfg['statusVar'];
        $fields = array_values(FlowConnections::mapping($cfg['mapping']));
        try {
            if (! $this->emulator && (! $this->protocol || ! FlowConnections::enabled($type))) {
                throw new \RuntimeException('disabled');
            }
            $row = FlowConnections::read($this->n, $cfg['connection'], $type);
            if (! $this->emulator && ! $row['active']) {
                throw new \RuntimeException('disabled');
            }
            if (($cfg['async'] ?? false) && $s->status !== 'waiting') {
                $this->pause('waiting', 1);

                return null;
            }
            if (++$this->requests > 3) {
                throw new \RuntimeException('budget');
            }
            $identity = implode('|', [$this->n->unit, $s->id, $s->current_node_id, $s->steps]);
            $data = $this->emulator ? $this->emulator->request($type, $cfg, $s, $row['config']) : app(FlowGateway::class)->invoke($type, $row['config'], $cfg, $this->vars, $identity);
            $out = FlowGateway::project($data, $cfg, $row['config']);
            $this->vars = array_replace($this->vars, $out);
            if ($type === 'sheets' && ! $cfg['retention']) {
                array_push($this->ephemeral, ...$fields);
            } else {
                $this->ephemeral = array_diff($this->ephemeral, $fields);
            }
            $this->vars[$status] = 'ok';

            return 'next';
        } catch (\Throwable $error) {
            foreach ($fields as $key) {
                unset($this->vars[$key]);
            }
            $reason = FlowGateway::reason($error);
            $this->vars[$status] = $reason;
            if (isset($cfg['fallback'])) {
                $this->emit($cfg['fallback']);
            }
            $this->events[] = ['kind' => 'integration', 'reason' => $reason, 'node' => $s->current_node_id];

            return $reason;
        }
    }

    private array $nodes = [];

    private array $links = [];

    public array $events = [];

    private array $cfg = [];

    public function __construct(private Nexo $n, public object $state, public array $vars, array $graph, private ?object $protocol = null, private ?string $message = null, private ?Emulator $emulator = null)
    {
        $this->load($graph);
    }

    private function load(array $graph): void
    {
        $this->nodes = array_column($graph['nodes'], null, 'id');
        $this->links = [];
        foreach ($graph['edges'] as $e) {
            $this->links[$e['source']][$e['source_port']] = $e['target'];
        }
        // Stop unsupported published graphs before any side effects. Engine handles the handoff.
        $registry = Graph::registry();
        foreach ($this->nodes as $node) {
            abort_unless(isset($registry[$node['type']]), 422, 'Componente indisponível. Revise a versão do fluxo.');
        }
        $this->state->current_node_id ??= collect($graph['nodes'])->firstWhere('type', 'start')['id'];
    }

    public function run(?string $input = null, bool $due = false): array
    {
        $this->events = [];
        $s = $this->state;
        if ($s->status === 'waiting' && ! $due && $input !== null) {
            return [];
        }

        if ($input !== null) {
            $this->vars['entrada'] = in_array($s->status, ['collecting', 'uploading'], true) ? '[protegido]' : trim($input);
        }
        if ($s->status === 'menu' && $due) {
            $input = null;
        }
        for ($i = 0; $i < 50; $i++) {
            abort_if(++$s->steps > 500, 422, 'Limite de execução.');
            $node = $this->nodes[$s->current_node_id];
            $this->cfg = $node['config'];
            $handler = Graph::registry()[$node['type']]['handler'];
            $this->events[] = ['kind' => 'visit', 'node' => $node['id']];
            $flow = $s->flow_id ?? 'principal';
            $port = $this->$handler($input, $due);
            $this->emulator?->step($flow, $node, $port, $s, $this->vars);
            $input = null;
            $due = false;
            if ($port === null) {
                return $this->events;
            }
            if ($port !== 'redirect') {
                $s->current_node_id = $this->links[$node['id']][$port];
            }
            $s->status = 'running';
            $s->attempts = 0;
            $s->wait_until = null;
        }
        abort(422, 'Ciclo ou limite de passos.');
    }

    private function pause(string $status, int $seconds): void
    {
        $this->state->status = $status;
        $this->state->wait_until = ($this->emulator?->clock->copy() ?? now())->addSeconds($seconds)->format('Ymd H:i:s');
    }

    private function start(): string
    {
        return 'next';
    }

    private function msg(): ?string
    {
        $c = $this->cfg;
        if ($c['delay'] && $this->state->status !== 'waiting') {
            $this->pause('waiting', (int) $c['delay']);

            return null;
        }
        $this->events[] = ['kind' => 'message', 'text' => Variables::render($c['text'] ?? '', $this->vars), 'config' => $c];

        return 'next';
    }

    private function wait(): ?string
    {
        if (! $this->cfg['seconds'] || $this->state->status === 'waiting') {
            return 'next';
        }
        $this->pause('waiting', (int) $this->cfg['seconds']);

        return null;
    }

    private function ura(?string $input, bool $due): ?string
    {
        $s = $this->state;
        $c = $this->cfg;
        if ($s->status === 'menu') {
            if ($due) {
                return 'timeout';
            }
            foreach ($c['options'] as $i => $option) {
                $tokens = array_map(fn ($a) => mb_strtolower(trim($a)), explode(',', $c['details'][$i]['synonyms'] ?? ''));
                $tokens[] = mb_strtolower($option);
                if (trim((string) $input) !== '' && in_array(mb_strtolower(trim((string) $input)), $tokens, true)) {
                    $this->vars[$c['variable']] = $option;

                    return 'option_'.($i + 1);
                }
            }
            if (++$s->attempts > $c['retries']) {
                return 'invalid';
            }
        }
        $lines = [$c['title'] ?? '', $s->attempts ? ($c['alternate'] ?? $c['text']) : $c['text']];
        foreach ($c['details'] ?? [] as $i => $detail) {
            if ($detail['visible'] ?? true) {
                $lines[] = trim($c['options'][$i].' '.($detail['description'] ?? '').' '.($detail['extra'] ?? ''));
            }
        }
        $lines[] = $c['footer'] ?? '';
        $this->events[] = ['kind' => 'message', 'text' => Variables::render(implode("\n", array_filter($lines, 'strlen')), $this->vars), 'config' => $c];
        $this->pause('menu', (int) $c['timeout']);

        return null;
    }

    private function set(): string
    {
        $this->vars[$this->cfg['variable']] = Variables::render($this->cfg['value'], $this->vars);
        foreach ($this->cfg['assignments'] ?? [] as $pair) {
            $this->vars[$pair['variable']] = Variables::render($pair['value'], $this->vars);
        }
        abort_if(strlen(json_encode($this->vars, JSON_THROW_ON_ERROR)) > 131072, 422);

        return 'next';
    }

    private function dec(): string
    {
        $c = $this->cfg;
        $a = trim((string) ($this->vars[$c['variable']] ?? ''));
        $b = Variables::render($c['value'], $this->vars);
        $numeric = is_numeric($a) && is_numeric($b);
        $yes = match ($c['operator']) {
            'eq' => $a === $b,'ne' => $a !== $b,'contains' => str_contains(mb_strtolower($a), mb_strtolower($b)),
            'lt' => $numeric && $a < $b,'gt' => $numeric && $a > $b,'lte' => $numeric && $a <= $b,'gte' => $numeric && $a >= $b
        };

        return $yes ? 'yes' : 'else';
    }

    private function hours(): string
    {
        return (new Distribution($this->n))->working($this->cfg['shift'] ?? null, $this->emulator?->clock) ? 'inside' : 'outside';
    }

    private function jump(): string
    {
        if (isset($this->cfg['node_id'])) {
            $id = $this->cfg['node_id'];
            abort_unless(isset($this->nodes[$id]) && $this->nodes[$id]['type'] !== 'start' && $id !== $this->state->current_node_id, 422);
            $this->state->current_node_id = $id;

            return 'redirect';
        }
        $target = $this->cfg['flow_id'] ?? $this->vars[$this->cfg['variable']] ?? null;
        $store = new FlowStore($this->n);
        $flow = $store->active($target);
        abort_unless($flow, 422);
        $this->state->flow_id = $flow->id;
        $this->state->flow_version_id = $flow->current_version_id;
        $this->state->current_node_id = null;
        $this->load($store->version($flow->current_version_id, $flow->id));

        return 'redirect';
    }

    private function svc(): null
    {
        $this->state->status = 'handoff';
        $this->events[] = ['kind' => 'handoff', 'service' => $this->cfg['service'], 'agent' => Variables::render($this->cfg['agent'] ?? '', $this->vars), 'config' => $this->cfg];

        return null;
    }

    private function end(): null
    {
        $this->state->status = 'ended';

        return null;
    }

    private function finish(): null
    {
        $this->state->finishConfig = $this->cfg;
        $this->state->status = 'finished';

        return null;
    }
}
