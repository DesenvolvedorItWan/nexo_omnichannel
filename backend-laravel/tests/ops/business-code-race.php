<?php

use App\Services\BusinessCode;
use App\Services\Nexo;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$prefix = $argv[1] ?? 'nxt_code_'.bin2hex(random_bytes(8)).'_';
if (! preg_match('/^nxt_code_[a-f0-9]{16}_$/D', $prefix) || ! app()->environment(['testing', 'local'])) {
    exit(2);
}
config([
    'database.default' => 'sqlsrv',
    'database.connections.sqlsrv.database' => 'tempdb',
    'database.connections.sqlsrv.url' => null,
    'database.connections.sqlsrv.prefix' => $prefix,
    'cache.default' => 'array',
    'queue.default' => 'sync',
    'session.driver' => 'array',
    'nexo.dispatch' => false,
    'nexo.campaigns' => false,
    'nexo.realtime' => false,
]);
DB::purge('sqlsrv');
if (DB::selectOne('SELECT DB_NAME() AS name')->name !== 'tempdb') {
    exit(3);
}

$workers = 4;
$worker = isset($argv[2]) ? (int) $argv[2] : null;
$n = new Nexo('race');

if ($worker === null) {
    $tables = [
        'nexo_code_counters' => 'scope_id varchar(96), kind varchar(32), last_code bigint, primary key(scope_id, kind)',
        'nexo_contacts' => 'scope_id varchar(96), id varchar(96), code bigint null, created_at varchar(64) null, primary key(scope_id, id), unique(scope_id, code)',
        'nexo_atendimento_protocolos' => 'scope_id varchar(96), id varchar(96), code bigint null, aberto_em varchar(64) null, primary key(scope_id, id), unique(scope_id, code)',
        'lab_ready' => 'worker int not null, phase int not null, primary key(worker, phase)',
    ];
    $created = [];
    $jobs = [];
    try {
        foreach ($tables as $table => $ddl) {
            DB::statement("CREATE TABLE {$prefix}{$table} ($ddl)");
            $created[] = $table;
        }
        for ($i = 0; $i < $workers; $i++) {
            $jobs[] = new Process([PHP_BINARY, __FILE__, $prefix, (string) $i]);
            $jobs[$i]->setTimeout(120);
        }
        foreach ($jobs as $job) {
            $job->start();
        }
        foreach ($jobs as $i => $job) {
            $job->wait();
            if (! $job->isSuccessful()) {
                throw new RuntimeException("Worker {$i} falhou: ".substr($job->getOutput().$job->getErrorOutput(), 0, 500));
            }
        }
        $contacts = DB::table('nexo_contacts')->where('scope_id', 'race')->orderBy('code')->pluck('code')->map(fn ($v) => (int) $v)->all();
        $protocols = DB::table('nexo_atendimento_protocolos')->where('scope_id', 'race')->orderBy('code')->pluck('code')->map(fn ($v) => (int) $v)->all();
        if ($contacts !== range(1, 48) || $protocols !== range(1, 32)) {
            throw new RuntimeException('Sequência inválida: '.json_encode([$contacts, $protocols]));
        }
        $counters = DB::table('nexo_code_counters')->where('scope_id', 'race')->pluck('last_code', 'kind')->map(fn ($v) => (int) $v)->all();
        $expected = ['contacts' => 48, 'atendimento_protocolos' => 32];
        ksort($counters);
        ksort($expected);
        if ($counters !== $expected) {
            throw new RuntimeException('Contadores inválidos: '.json_encode($counters));
        }
        echo "OK contacts=48 protocols=32 workers={$workers}\n";
    } finally {
        foreach ($jobs as $job) {
            if ($job->isRunning()) {
                $job->stop(1);
            }
        }
        foreach (array_reverse($created) as $table) {
            DB::statement("DROP TABLE IF EXISTS {$prefix}{$table}");
        }
    }
    exit(0);
}

$barrier = function (int $phase) use ($workers) {
    DB::table('lab_ready')->insert(['worker' => getmypid(), 'phase' => $phase]);
    $until = time() + 60;
    while (DB::table('lab_ready')->where('phase', $phase)->count() < $workers) {
        if (time() >= $until) {
            throw new RuntimeException('Barreira expirada.');
        }
        usleep(2000);
    }
};

try {
    $barrier(1);
    if ($worker % 2 === 0) {
        for ($i = 1; $i <= 12; $i++) {
            $n->add('contacts', ['id' => "w{$worker}-c{$i}", 'created_at' => Nexo::now()]);
        }
    } else {
        for ($i = 1; $i <= 6; $i++) {
            $rows = [];
            for ($j = 1; $j <= 2; $j++) {
                $rows[] = ['id' => "w{$worker}-b{$i}-{$j}", 'created_at' => Nexo::now()];
            }
            BusinessCode::contacts($n, $rows);
            usleep(random_int(500, 2000));
        }
    }
    $barrier(2);
    for ($i = 1; $i <= 8; $i++) {
        $n->add('atendimento_protocolos', ['id' => "w{$worker}-p{$i}", 'aberto_em' => Nexo::now()]);
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
