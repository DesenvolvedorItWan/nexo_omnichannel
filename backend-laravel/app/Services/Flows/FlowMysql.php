<?php

namespace App\Services\Flows;

use PDO;

class FlowMysql
{
    public static function plan(#[\SensitiveParameter] array $c, array $step, #[\SensitiveParameter] array $vars): array
    {
        FlowTransport::host('https://'.$c['host']);
        $columns = $c['columns'];
        $write = ($step['operation'] ?? 'select') === 'insert';
        $bindings = $write ? ($c['insert'] ?? []) : ($c['where'] ?? []);
        foreach ([$c['database'], $c['table'], ...$columns] as $name) {
            abort_unless(is_string($name) && preg_match('/^[a-zA-Z_]\w{0,63}$/D', $name), 422, 'Identificador inválido.');
        }
        foreach ([...($c['where'] ?? []), ...($c['insert'] ?? [])] as $key => $var) {
            abort_unless(in_array($key, $columns, true) && is_string($var) && preg_match('/^[A-Za-z]\w{0,63}$/D', $var), 422, 'Coluna ou variável não permitida.');
        }
        $values = [];
        foreach ($bindings as $key => $var) {
            if ($step && ! is_scalar($vars[$var] ?? null)) {
                throw new \RuntimeException('invalid');
            }
            $values[] = $vars[$var] ?? '';
        }
        $table = '`'.$c['table'].'`';
        if ($write) {
            abort_unless(config('services.flow.write') && $bindings && $c['user'] !== $c['writeUser'] && $c['password'] !== $c['writePassword'], 422, 'Escrita exige usuário separado e permissão explícita.');

            return ['INSERT INTO '.$table.' (`'.implode('`,`', array_keys($bindings)).'`) VALUES ('.implode(',', array_fill(0, count($bindings), '?')).')', $values];
        }
        $sql = 'SELECT /*+ MAX_EXECUTION_TIME('.(1000 * min(10, max(1, (int) ($step['timeout'] ?? 4)))).') */ `'.implode('`,`', $columns).'` FROM '.$table;
        if ($bindings) {
            $sql .= ' WHERE '.implode(' AND ', array_map(fn ($key) => '`'.$key.'` = ?', array_keys($bindings)));
        }
        if (isset($c['sort'])) {
            abort_unless(in_array($c['sort'], $columns, true), 422, 'Ordenação fora da lista.');
            $sql .= ' ORDER BY `'.$c['sort'].'` '.(($step['order'] ?? 'asc') === 'desc' ? 'DESC' : 'ASC');
        }

        return [$sql.' LIMIT '.min(100, max(1, (int) ($step['limit'] ?? 10))), $values];
    }

    public function query(#[\SensitiveParameter] array $c, array $step, #[\SensitiveParameter] array $vars): array
    {
        [$sql,$values] = self::plan($c, $step, $vars);
        $write = ($step['operation'] ?? '') === 'insert';
        $ca = config('services.flow.mysql_ca');
        if (! $ca || ! is_readable($ca)) {
            throw new \RuntimeException('invalid');
        }
        $ips = gethostbynamel($c['host']);
        if (! $ips) {
            throw new \RuntimeException('network');
        }
        foreach ($ips as $ip) {
            FlowTransport::publicIp($ip);
        }
        $db = new PDO("mysql:host={$ips[0]};dbname={$c['database']};charset=utf8mb4", $c[$write ? 'writeUser' : 'user'], $c[$write ? 'writePassword' : 'password'], [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => $step['timeout'] ?? 4, PDO::MYSQL_ATTR_SSL_CA => $ca, PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true, PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false]);
        if (! $write) {
            $db->exec('SET SESSION TRANSACTION READ ONLY');
        }
        $stmt = $db->prepare($sql);
        $stmt->execute($values);
        if ($write) {
            return ['insertId' => $db->lastInsertId()];
        }
        $rows = [];
        $size = 0;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (($size += strlen(json_encode($row, JSON_THROW_ON_ERROR))) > 262144) {
                throw new \RuntimeException('invalid');
            }
            $rows[] = $row;
        }

        return ['results' => $rows];
    }
}
