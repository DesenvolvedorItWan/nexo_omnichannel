<?php

namespace App\Services\Flows;

use App\Services\Nexo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class FlowConnections
{
    const TYPES = ['rest' => 'API REST', 'bot' => 'Robô / Dialogflow', 'mysql' => 'MySQL', 'sheets' => 'Google Sheets', 'morpheus' => 'IA / Morpheus', 'genesys' => 'Genesys Mobile Service'];

    const KEY = 'fx_connection_';

    public static function enabled(string $type): bool
    {
        return isset(self::TYPES[$type]) && config('services.flow.'.$type) === true;
    }

    public static function nodes(callable $node, string $var): array
    {
        $items = [];
        foreach (self::TYPES as $type => $label) {
            $rules = ['connection' => 'required|string|regex:/^fc_[0-9a-f-]{36}$/D', 'timeout' => 'integer|between:1,10', 'statusVar' => 'required|'.$var, 'mapping' => 'required|string|max:1000'];
            $defaults = ['timeout' => 4, 'statusVar' => 'estado_'.$type];
            [$extra,$init] = match ($type) {
                'rest' => [['method' => 'required|in:GET,POST', 'async' => 'boolean', 'strip' => 'boolean', 'idempotency' => 'sometimes|'.$var], ['method' => 'GET', 'async' => false, 'strip' => false]],
                'bot' => [['inputVar' => 'required|'.$var, 'confidence' => 'numeric|between:0,1', 'mode' => 'in:text,voice', 'contextVar' => $var, 'fallback' => 'string|max:200'], ['inputVar' => 'entrada', 'confidence' => 0.6, 'mode' => 'text']],
                'mysql' => [['operation' => 'in:select,insert', 'limit' => 'integer|between:1,100', 'order' => 'in:asc,desc'], ['operation' => 'select', 'limit' => 10, 'order' => 'asc']],
                'sheets' => [['range' => 'required|string|regex:/^[A-Z]{1,3}[1-9]\d{0,5}:[A-Z]{1,3}[1-9]\d{0,5}$/D', 'header' => 'boolean', 'retention' => 'boolean'], ['range' => 'A1:C20', 'header' => true, 'retention' => false]],
                'morpheus' => [['inputVar' => 'required|'.$var, 'contextVar' => $var, 'fallback' => 'string|max:200', 'tokens' => 'integer|between:1,1024'], ['inputVar' => 'entrada', 'tokens' => 150]],
                'genesys' => [['contactVar' => 'required|'.$var, 'subjectVar' => 'required|'.$var, 'summaryVar' => 'required|'.$var, 'historyVar' => $var, 'inactivity' => 'integer|between:1,1440', 'escape' => 'string|max:40'], ['contactVar' => 'contato_codigo', 'subjectVar' => 'entrada', 'summaryVar' => 'entrada', 'inactivity' => 15, 'escape' => 'sair']],
            };
            $items[$type] = $node($label, $type, $rules + $extra, $defaults + $init, ['next', 'error', 'timeout']);
            $items[$type]['handler'] = 'integrate';
        }

        return $items;
    }

    public static function mapping(string $s): array
    {
        $map = [];
        foreach (preg_split('/\R/u', trim($s)) as $line) {
            abort_unless(preg_match('/^([A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+){0,9})\s*=\s*([a-zA-Z][a-zA-Z_0-9]{0,63})$/D', trim($line), $m) && ! isset($map[$m[1]]) && ! in_array($m[2], $map, true) && count($map) < 20, 422, 'Use uma linha por caminho, como results.0.email=correio.');
            $map[$m[1]] = $m[2];
        }

        return $map;
    }

    public static function graph(string $type, array $cfg): void
    {
        if (! isset(self::TYPES[$type])) {
            return;
        }
        $map = self::mapping($cfg['mapping']);
        abort_if(in_array($cfg['statusVar'], $map, true) || str_starts_with($cfg['statusVar'], '_'), 422, 'Use uma variável de status distinta.');
        abort_if(($cfg['method'] ?? '') === 'POST' && empty($cfg['idempotency']), 422, 'POST exige variável de idempotência.');
    }

    public static function read(Nexo $n, string $id, ?string $type = null): array
    {
        abort_unless(preg_match('/^fc_[0-9a-f-]{36}$/D', $id), 422);
        $row = $n->settings(self::KEY.$id, null);
        abort_unless($row && (! $type || $row['type'] === $type), 422, 'Conexão indisponível nesta unidade.');

        return $row;
    }

    public static function listing(Nexo $n): array
    {
        $items = [];
        foreach ($n->table('settings')->where('key', 'like', 'fx[_]connection[_]%')->orderBy('key')->pluck('key') as $key) {
            $row = $n->settings($key);
            $items[] = array_intersect_key($row, array_flip(['id', 'type', 'name', 'active', 'tested', 'result', 'audit'])) + ['enabled' => self::enabled($row['type'])];
        }

        return $items;
    }

    public static function change(Nexo $n, string $actor, array $d): array
    {
        $action = $d['action'];
        $id = $d['id'] ?? Nexo::id('fc');
        $row = isset($d['id']) ? self::read($n, $id) : null;
        abort_unless($row || $action === 'save', 422);
        if ($action === 'save') {
            $type = $row['type'] ?? ($d['type'] ?? '');
            abort_unless(isset(self::TYPES[$type]) && isset($d['name'],$d['config']), 422, 'Informe nome, tipo e configuração.');
            self::validate($type, $d['config']);
            $row = ['id' => $id, 'type' => $type, 'name' => $d['name'], 'active' => false, 'tested' => null, 'result' => null, 'config' => $d['config'], 'audit' => $row['audit'] ?? []];
        } elseif ($action === 'test') {
            $row['result'] = app(FlowGateway::class)->test($row);
            $row['tested'] = Nexo::now();
        } else {
            abort_if($action === 'activate' && (! self::enabled($row['type']) || $row['result'] !== 'ok'), 422, 'Habilite a integração no servidor e teste a conexão.');
            $row['active'] = $action === 'activate';
        }
        $row['audit'] = array_slice([...$row['audit'], ['actor' => $actor, 'action' => $action, 'at' => Nexo::now()]], -50);
        DB::transaction(function () use ($n, $row, $id) {
            $n->save(self::KEY.$id, $row);
            $n->save('fx_audit_'.Nexo::id('evt'), ['connection' => $id] + last($row['audit']));
        });

        return ['id' => $id, 'result' => $row['result']];
    }

    public static function validate(string $type, array $c): void
    {
        $base = ['url' => 'required|string|max:2048', 'token' => 'required|string|max:4096', 'health' => 'sometimes|string|max:2048'];
        $rules = match ($type) {
            'rest' => ['auth' => 'required|in:none,basic,bearer,key', 'token' => 'required_unless:auth,none|string|max:4096', 'user' => 'required_if:auth,basic|string|max:255', 'keyName' => 'required_if:auth,key|string|max:70', 'headers' => 'array|max:20', 'headers.*' => 'string|max:500', 'body' => 'array|max:100', 'filter' => 'string|max:128', 'method' => 'required|in:GET,POST'] + $base,
            'bot' => ($c['provider'] ?? 'gateway') === 'dialogflow' ? ['provider' => 'in:dialogflow', 'bot' => 'required|string|regex:/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/D', 'token' => 'required|string|max:4096'] : ['provider' => 'in:gateway', 'bot' => 'required|string|max:128'] + $base,
            'genesys' => ['userData' => 'array|max:30', 'fields' => 'array|max:30'] + $base,
            'morpheus' => ['prompt' => 'required|string|max:2000', 'instructions' => 'required|string|max:1500', 'model' => 'required|string|max:100', 'noTraining' => 'accepted', 'pricePerMillion' => 'required|numeric|min:0.001', 'maxCost' => 'required|numeric|min:0.000001|max:1'] + $base,
            'sheets' => ['sheet' => 'required|string|max:400', 'tab' => 'required|string|max:80', 'token' => 'required|string|max:4096'],
            'mysql' => ['host' => 'required|string|max:253', 'database' => 'required|string', 'user' => 'required|string', 'password' => 'required|string', 'table' => 'required|string', 'columns' => 'required|array|list|min:1|max:25', 'where' => 'array|max:10', 'sort' => 'sometimes|string', 'insert' => 'array|max:10', 'writeUser' => 'required_with:insert|string', 'writePassword' => 'required_with:insert|string'],
        };
        abort_if(array_diff(array_keys($c), array_map(fn ($key) => explode('.', $key)[0], array_keys($rules))) || Validator::make($c, $rules)->fails() || strlen(json_encode($c)) > 24000, 422, 'Configuração incompleta ou com campos não permitidos. Confira o modelo do tipo escolhido.');
        if ($type === 'mysql') {
            FlowMysql::plan($c, [], []);

            return;
        }
        if ($type === 'sheets') {
            FlowGateway::sheetId($c['sheet']);

            return;
        }
        if ($type === 'bot' && ($c['provider'] ?? null) === 'dialogflow') {
            return;
        }
        FlowTransport::host($c['url']);
        if (isset($c['health'])) {
            FlowTransport::host($c['health']);
        }
        if ($type === 'rest') {
            foreach ([...array_keys($c['headers'] ?? []), $c['keyName'] ?? 'X-Key'] as $h) {
                abort_unless(is_string($h) && preg_match('/^[a-zA-Z0-9-]{1,70}$/D', $h) && ! in_array(strtolower($h), ['host', 'authorization', 'content-length', 'transfer-encoding', 'connection', 'expect', 'proxy-authorization', 'idempotency-key']), 422, 'Cabeçalho não permitido.');
            }
        }
    }
}
