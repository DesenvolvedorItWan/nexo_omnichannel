<?php

namespace App\Services\Flows;

use App\Services\Distribution;
use App\Services\Nexo;
use App\Services\ServiceClock;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

final class Emulator
{
    public Carbon $clock;

    private array $options;

    private array $requests = [];

    private array $path = [];

    private array $sources = [];

    private array $refs = [];

    private ?array $handoff = null;

    public function __construct(private Nexo $n, Request $r)
    {
        $this->options = $r->validate([
            'unit' => 'sometimes|string|max:100', 'channel' => 'in:whatsapp,instagram,webchat', 'name' => 'string|max:100', 'code' => 'integer|min:1', 'project' => 'nullable|string|max:120', 'phone' => 'nullable|string|max:32', 'time' => 'nullable|date_format:Y-m-d\TH:i', 'useMocks' => 'boolean',
            'mocks' => 'array|max:40', 'mocks.*' => 'array:status,ms,body', 'mocks.*.status' => 'required|integer|between:100,599', 'mocks.*.ms' => 'required|integer|between:0,60000', 'mocks.*.body' => 'present|array',
        ]);
        abort_unless(($this->options['unit'] ?? $n->unit) === $n->unit, 403);
        abort_if(strlen(json_encode($this->options)) > 65536, 422, 'Respostas simuladas muito grandes.');
        $this->clock = Carbon::parse($this->options['time'] ?? 'now', (new ServiceClock($this->n))->zone)->startOfMinute();
    }

    public function channel(): string
    {
        return $this->options['channel'] ?? 'webchat';
    }

    public function request(string $type, array $cfg, object $s, #[\SensitiveParameter] array $private): array
    {
        $key = ($s->flow_id ?? 'principal').'/'.$s->current_node_id;
        $method = match ($type) {
            'rest' => $cfg['method'],'mysql' => strtoupper($cfg['operation']),'sheets' => 'GET',default => 'POST'
        };
        $url = match ($type) {
            'mysql' => 'mysql://conexao/tabela','sheets' => 'https://sheets.googleapis.com/v4/spreadsheets/…',default => ($private['provider'] ?? '') === 'dialogflow' ? 'https://dialogflow.googleapis.com/v2/…:detectIntent' : 'https://'.parse_url($private['url'], PHP_URL_HOST).'/…'
        };
        $mock = $this->options['mocks'][$key] ?? ['status' => 200, 'ms' => 50, 'body' => match ($type) {
            'bot' => ['intent' => 'comercial', 'confidence' => 0.96, 'message' => 'Posso ajudar?'],
            'morpheus' => ['text' => 'Resposta de teste', 'training' => false, 'cost' => 0],
            'genesys' => ['sessionId' => 'demo'],
            default => ['results' => [['id' => 1, 'email' => 'teste@example.org']], 'insertId' => 1]
        }];
        $enabled = $this->options['useMocks'] ?? false;
        $result = match (true) {
            ! $enabled => 'bloqueado',$mock['ms'] >= $cfg['timeout'] * 1000 => 'timeout',$mock['status'] < 200 || $mock['status'] >= 300 => 'erro',default => 'ok'
        };
        $this->requests[] = compact('key', 'method', 'url', 'result') + $mock;
        if ($result !== 'ok') {
            throw new \RuntimeException($result);
        }
        try {
            $data = $mock['body'];
            if ($type === 'rest' && isset($private['filter'])) {
                $data = data_get($data, $private['filter']);
            }

            return FlowGateway::validateResponse($type, $data, $private, $cfg);
        } catch (\Throwable $e) {
            $this->requests[array_key_last($this->requests)]['result'] = 'resposta inválida';
            throw $e;
        }
    }

    public function step(string $flow, array $node, ?string $port, object $state, array $vars): void
    {
        $id = $node['id'];
        $type = $node['type'];
        $c = $node['config'];
        if (isset(FlowConnections::TYPES[$type]) && $port === 'error' && $this->requests) {
            $i = array_key_last($this->requests);
            if ($this->requests[$i]['key'] === $flow.'/'.$id && $this->requests[$i]['result'] === 'ok') {
                $this->requests[$i]['result'] = 'mapeamento inválido';
            }
        }
        $label = match ($port) {
            'timeout' => 'Tempo esgotado','invalid' => 'Resposta inválida','error' => 'Erro','outside' => 'Fora do horário','inside' => 'Dentro do horário','yes' => 'Condição atendida','else' => 'Senão','unsupported' => 'Sem suporte','default' => 'Resposta padrão',
            default => str_starts_with((string) $port, 'option_') ? 'Opção '.substr($port, 7) : (str_starts_with((string) $port, 'rule_') ? 'Regra '.substr($port, 5) : ($port === 'next' && isset(FlowConnections::TYPES[$type]) ? 'Integração bem-sucedida' : null))
        };
        if ($type === 'handoff') {
            $service = $c['service'];
            $rule = $this->n->settings('nx_service_'.$service);
            $open = (new Distribution($this->n))->working($rule['shift'] ?? null, $this->clock);
            $last = collect($this->path)->reverse()->first(fn ($p) => $p['label'] !== null) ?? last($this->path);
            $reason = $last ? ($last['id'].' → '.$last['port'].' → '.$id) : $id;
            $agent = Variables::render($c['agent'] ?? '', $vars);
            $this->handoff = compact('flow', 'id', 'service', 'agent', 'open', 'reason') + ['cause' => $last['label'] ?? 'Encaminhamento direto', 'overflow' => $vars[$c['overflow'] ?? ''] ?? null, 'message' => Variables::render($open ? ($c['message'] ?? '') : ($c['away'] ?? $rule['away'] ?? 'Fora do horário. Atendimento na fila.'), $vars)];
        }
        $this->path[] = compact('flow', 'id', 'type', 'port', 'label') + ['status' => $state->status, 'at' => $this->clock->format('H:i:s')];
    }

    public function play(array $g, array $d): array
    {
        $o = $this->options;
        $p = (object) ['code' => 1, 'channel_type' => $o['channel'] ?? 'webchat'];
        $c = (object) ['code' => $o['code'] ?? 1, 'name' => $o['name'] ?? 'Visitante', 'dossier_json' => json_encode(['empreendimento' => $o['project'] ?? ''])];
        $state = (object) ['id' => 'teste', 'steps' => 0, 'status' => 'running', 'attempts' => 0];
        $vars = Variables::defaults($this->n, $p, $c, $this->clock);
        $vars['telefone'] = $o['phone'] ?? '';
        $vars['conta'] = $this->n->unit;
        foreach ($vars as $k => $v) {
            $this->sources[$k] = in_array($k, ['nome', 'primeiro_nome', 'canal', 'empreendimento', 'hora', 'dia', 'contato_codigo', 'protocolo', 'telefone', 'conta']) ? 'Sistema' : 'Global';
        }
        foreach ($d['variables'] ?? [] as $k => $v) {
            abort_unless(is_string($k) && preg_match('/^[a-zA-Z]\w{0,63}$/D', $k) && ! isset($this->sources[$k]), 422, 'Variável de teste reservada.');
            $vars[$k] = $v;
            $this->sources[$k] = 'Teste';
        }
        foreach ($g['nodes'] as $node) {
            $cfg = $node['config'];
            preg_match_all('/\{#([a-zA-Z_]\w*)/', json_encode($cfg), $matches);
            foreach ($matches[1] as $key) {
                if ($key !== 'CONT') {
                    $this->refs[$key] = true;
                }
            }
            foreach ($cfg as $key => $value) {
                if (is_string($value) && ($key === 'variable' || str_ends_with($key, 'Var') || $key === 'idempotency')) {
                    $this->refs[$value] = true;
                }
            }
            if (isset($cfg['mapping'])) {
                foreach (FlowConnections::mapping($cfg['mapping']) as $target) {
                    $this->sources[$target] = 'Integração';
                }
            }
        }
        $runner = new Runner($this->n, $state, $vars, $g, emulator: $this);
        $events = $runner->run();
        foreach ($d['inputs'] ?? [] as $input) {
            if (! in_array($state->status, ['waiting', 'menu', 'collecting', 'uploading'], true)) {
                break;
            }
            if ($input === null && isset($state->wait_until)) {
                $this->clock = Carbon::parse($state->wait_until, (new ServiceClock($this->n))->zone);
                $current = Variables::defaults($this->n, $p, $c, $this->clock);
                foreach (['dia', 'hora'] as $key) {
                    $runner->vars[$key] = $current[$key];
                }
            }
            $events[] = ['kind' => 'answer', 'text' => $input === null ? ($state->status === 'waiting' ? 'Espera concluída' : 'Tempo esgotado') : (in_array($state->status, ['collecting', 'uploading']) ? '[Resposta protegida]' : $input)];
            array_push($events, ...$runner->run($input, $input === null));
        }
        $values = array_filter($runner->vars, fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY);
        $details = [];
        foreach (array_keys($values + $this->refs + $this->sources) as $key) {
            $missing = ! isset($values[$key]) || $values[$key] === '';
            $details[] = ['name' => $key, 'origin' => $this->sources[$key] ?? 'Fluxo / coleta', 'missing' => $missing, 'value' => $values[$key] ?? null];
        }
        $trace = ['schema' => 'nexo.trace/1', 'channel' => $p->channel_type, 'path' => $this->path, 'status' => $state->status, 'requests' => array_map(fn ($r) => array_diff_key($r, ['body' => true]), $this->requests), 'handoff' => $this->handoff ? array_intersect_key($this->handoff, array_flip(['id', 'service', 'reason', 'open', 'cause'])) : null];

        return ['events' => $events, 'state' => $state, 'variables' => $values, 'details' => $details, 'trace' => $trace, 'requests' => $this->requests, 'handoff' => $this->handoff];
    }
}
