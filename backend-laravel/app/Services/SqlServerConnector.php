<?php

namespace App\Services;

use Illuminate\Database\Connectors\SqlServerConnector as LaravelConnector;
use PDO;

final class SqlServerConnector extends LaravelConnector
{
    public function connect(array $config): PDO
    {
        $pdo = parent::connect($config);
        $pdo->exec('SET DATEFORMAT ymd');

        return $pdo;
    }
}
