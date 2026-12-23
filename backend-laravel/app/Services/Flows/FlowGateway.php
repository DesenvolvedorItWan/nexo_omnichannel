<?php

namespace App\Services\Flows;

final class FlowGateway
{
    public function __construct(private FlowTransport $http, private FlowMysql $mysql) {}

    public static function sheetId(string $s): string
    {
        abort_unless(preg_match('~^(?:https://docs\.google\.com/spreadsheets/d/)?([a-zA-Z0-9_-]{10,160})(?:/edit(?:[?#].*)?)?$~D', $s, $m), 422, 'ID ou URL da planilha inválido.');

        return $m[1];
    }

    private function template(mixed $s, array $vars): mixed
    {
        if (is_array($s)) {
            return array_map(fn ($v) => $this->template($v, $vars), $s);
        }
        if (! is_string($s)) {
            return $s;
        }

        return preg_replace_callback('/\{#([A-Za-z]\w*)\}/', function ($m) use ($vars) {
            if (! is_scalar($vars[$m[1]] ?? null)) {
                throw new \RuntimeException('missing');
            }

            return (string) $vars[$m[1]];
        }, $s);
    }

    private function headers(array $c, array $vars): array
    {
        $headers = $this->template($c['headers'] ?? [], $vars);

        return match ($c['auth'] ?? 'bearer') {
            'basic' => ['Authorization' => 'Basic '.base64_encode($c['user'].':'.$c['token'])] + $headers,
            'bearer' => ['Authorization' => 'Bearer '.$c['token']] + $headers,
            'key' => [$c['keyName'] => $c['token']] + $headers,
            default => $headers,
        };
    }

    public function test(#[\SensitiveParameter] array $row): string
    {
        $type = $row['type'];
        $c = $row['config'];
        if (! FlowConnections::enabled($type)) {
            return 'disabled';
        }
        try {
            if (($c['provider'] ?? null) === 'dialogflow') {
                $agent = $this->http->request('https://dialogflow.googleapis.com/v2/projects/'.$c['bot'].'/agent', 'GET', $this->headers($c, []), [], 4);
                if (empty($agent['displayName'])) {
                    return 'invalid';
                }
            } elseif ($type === 'mysql') {
                $this->mysql->query($c, [], []);
            } elseif ($type === 'sheets') {
                $this->sheets($c, ['range' => 'A1:A1', 'timeout' => 4, 'header' => false]);
            } else {
                if (! isset($c['health']) || FlowTransport::host($c['health']) !== FlowTransport::host($c['url'])) {
                    return 'health';
                }
                unset($c['headers']);
                $data = $this->http->request($c['health'], 'GET', $this->headers($c, []), [], 4);
                if (($data['ok'] ?? false) !== true) {
                    return 'invalid';
                }
            }

            return 'ok';
        } catch (\Throwable $e) {
            return self::reason($e);
        }
    }

    public static function reason(\Throwable $e): string
    {
        return $e->getMessage() === 'timeout' || ($e instanceof \PDOException && in_array($e->errorInfo[1] ?? 0, [1205, 3024], true)) ? 'timeout' : 'error';
    }

    private function sheets(array $c, array $step): array
    {
        $id = self::sheetId($c['sheet']);
        $range = "'".str_replace("'", "''", $c['tab'])."'!".$step['range'];
        $url = 'https://sheets.googleapis.com/v4/spreadsheets/'.$id.'/values/'.rawurlencode($range);
        $rows = $this->http->request($url, 'GET', $this->headers($c, []), [], $step['timeout'])['values'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 501) {
            throw new \RuntimeException('invalid');
        }
        if ($step['header']) {
            $keys = array_shift($rows);
            if (! $keys || count(array_unique($keys)) !== count($keys)) {
                throw new \RuntimeException('invalid');
            }
            foreach ($keys as $key) {
                if (! is_string($key) || $key === '' || str_contains($key, '.')) {
                    throw new \RuntimeException('invalid');
                }
            }
            $rows = array_map(fn ($r) => array_combine($keys, array_pad($r, count($keys), '')), $rows);
        }

        return ['results' => $rows];
    }

    private function redact(string $s, array $vars): string
    {
        foreach (['nome', 'primeiro_nome', 'telefone', 'email', 'cpf', 'cnpj', 'endereco', 'contato_codigo', 'protocolo'] as $key) {
            if (is_scalar($vars[$key] ?? null) && trim((string) $vars[$key]) !== '') {
                $s = str_ireplace((string) $vars[$key], '[privado]', $s);
            }
        }

        return preg_replace('~[\w.+-]+@[\w.-]+|\+?\d[\d\s()./-]{6,}\d|https?://\S+~iu', '[privado]', $s);
    }

    public function invoke(string $type, #[\SensitiveParameter] array $c, array $step, #[\SensitiveParameter] array $vars, string $identity): array
    {
        if (! FlowConnections::enabled($type)) {
            throw new \RuntimeException('disabled');
        }
        if ($type === 'mysql') {
            return $this->mysql->query($c, $step, $vars);
        }
        if ($type === 'sheets') {
            return $this->sheets($c, $step);
        }
        $headers = $this->headers($c, $vars);
        $method = 'POST';
        $value = function ($key) use ($vars, $step) {
            if (! isset($step[$key])) {
                return '';
            }
            $v = $vars[$step[$key]] ?? null;
            if (! is_scalar($v)) {
                throw new \RuntimeException('missing');
            }

            return mb_substr((string) $v, 0, 4000);
        };
        switch ($type) {
            case 'rest':
                $method = $step['method'];
                if ($method !== $c['method']) {
                    throw new \RuntimeException('invalid');
                }
                $body = $this->template($c['body'] ?? [], $vars);
                if ($method === 'POST') {
                    $key = trim($value('idempotency'));
                    if ($key === '') {
                        throw new \RuntimeException('missing');
                    }
                    $headers['Idempotency-Key'] = hash('sha256', $identity.'|'.$key);
                }
                break;
            case 'bot':
                if (($c['provider'] ?? null) === 'dialogflow') {
                    $session = 'projects/'.$c['bot'].'/agent/sessions/'.substr(hash('sha256', implode('|', array_slice(explode('|', $identity), 0, 2))), 0, 32);
                    $c['url'] = 'https://dialogflow.googleapis.com/v2/'.$session.':detectIntent';
                    $body = ['queryInput' => ['text' => ['text' => mb_substr($value('inputVar'), 0, 256), 'languageCode' => 'pt-BR']]];
                    $context = $value('contextVar');
                    if ($context !== '') {
                        if (! preg_match('/^[a-z0-9_-]{1,80}$/D', $context)) {
                            throw new \RuntimeException('invalid');
                        }
                        $body['queryParams']['contexts'] = [['name' => $session.'/contexts/'.$context, 'lifespanCount' => 1]];
                    }
                    break;
                }
                $body = ['bot' => $c['bot'], 'message' => $value('inputVar'), 'context' => $value('contextVar'), 'mode' => $step['mode'], 'session' => hash('sha256', $identity)];
                break;
            case 'morpheus':
                $body = ['model' => $c['model'], 'prompt' => $c['prompt'], 'instructions' => $c['instructions'], 'input' => $value('inputVar'), 'context' => $value('contextVar'), 'max_tokens' => $step['tokens'], 'store' => false, 'training' => false];
                foreach (['input', 'context', 'instructions', 'prompt'] as $k) {
                    $body[$k] = $this->redact($body[$k], $vars);
                }
                $estimate = strlen(json_encode($body, JSON_THROW_ON_ERROR)) + $step['tokens'];
                if (! $c['noTraining'] || $estimate * $c['pricePerMillion'] / 1000000 > $c['maxCost']) {
                    throw new \RuntimeException('budget');
                }
                $body['max_cost'] = $c['maxCost'];
                break;
            case 'genesys':
                if (trim($vars['entrada'] ?? '') === $step['escape']) {
                    throw new \RuntimeException('escape');
                }
                $body = ['contact' => $value('contactVar'), 'subject' => $value('subjectVar'), 'summary' => $value('summaryVar'), 'history' => $value('historyVar'), 'userData' => $this->template($c['userData'] ?? [], $vars), 'fields' => $this->template($c['fields'] ?? [], $vars), 'inactivityMinutes' => $step['inactivity'], 'escape' => $step['escape']];
                $headers['Idempotency-Key'] = hash('sha256', $identity);
                break;
            default:throw new \RuntimeException('invalid');
        }
        if (strlen(json_encode($body, JSON_THROW_ON_ERROR)) > 65536) {
            throw new \RuntimeException('invalid');
        }
        $data = $this->http->request($c['url'], $method, $headers, $body, $step['timeout']);
        if (($c['provider'] ?? null) === 'dialogflow') {
            $query = $data['queryResult'] ?? [];
            if ($query['intent']['isFallback'] ?? false) {
                throw new \RuntimeException('fallback');
            }
            $data = ['intent' => $query['intent']['displayName'] ?? null, 'message' => $query['fulfillmentText'] ?? '', 'parameters' => $query['parameters'] ?? [], 'confidence' => $query['intentDetectionConfidence'] ?? null];
        }
        if ($type === 'rest' && isset($c['filter'])) {
            $data = data_get($data, $c['filter']);
        }

        return self::validateResponse($type, $data, $c, $step);
    }

    public static function validateResponse(string $type, mixed $data, array $c, array $step): array
    {
        $valid = match ($type) {
            'morpheus' => is_string($data['text'] ?? null) && $data['text'] !== '' && ($data['training'] ?? true) === false && is_numeric($data['cost'] ?? null) && $data['cost'] >= 0 && $data['cost'] <= $c['maxCost'],
            'bot' => is_string($data['intent'] ?? null) && $data['intent'] !== '' && is_numeric($data['confidence'] ?? null) && $data['confidence'] >= $step['confidence'] && $data['confidence'] <= 1,
            'genesys' => is_string($data['sessionId'] ?? null) && $data['sessionId'] !== '',
            default => is_array($data)
        };
        if (! $valid) {
            throw new \RuntimeException('invalid');
        }

        return $data;
    }

    public static function project(array $data, array $step, #[\SensitiveParameter] array $c): array
    {
        $out = [];
        foreach (FlowConnections::mapping($step['mapping']) as $path => $key) {
            $v = data_get($data, $path);
            if (! is_scalar($v) || strlen((string) $v) > 4000 || preg_match('/token|authorization|secret|password|api[_-]?key|cookie/i', $path)) {
                throw new \RuntimeException('invalid');
            }
            $secrets = [$c['token'] ?? '', $c['password'] ?? '', $c['writePassword'] ?? ''];
            if (($c['auth'] ?? '') === 'basic') {
                $secrets[] = base64_encode($c['user'].':'.$c['token']);
            }
            foreach ($c['headers'] ?? [] as $header) {
                if (! str_contains($header, '{#')) {
                    $secrets[] = $header;
                }
            }
            foreach ($secrets as $secret) {
                if ($secret !== '' && str_contains((string) $v, $secret)) {
                    throw new \RuntimeException('secret');
                }
            }
            $out[$key] = ($step['strip'] ?? false) ? str_replace(["\r", "\n"], ' ', (string) $v) : (string) $v;
        }

        return $out;
    }
}
