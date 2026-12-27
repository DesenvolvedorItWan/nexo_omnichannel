<?php

use App\Http\Controllers\ChannelController;
use App\Http\Controllers\DeskController;
use App\Services\CampaignDispatch;
use App\Services\Channels\ChannelCatalog;
use App\Services\DeskPages;
use App\Services\Nexo;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
function ensure25($ok, string $step): void
{
    if (! $ok) {
        throw new RuntimeException('p25.'.$step);
    }
}
function metrics25(array $samples, float $seconds): array
{
    sort($samples);

    return ['operations' => count($samples), 'seconds' => round($seconds, 3), 'per_s' => round(count($samples) / max(.000001, $seconds), 2), 'p50_ms' => round($samples[ceil(count($samples) * .5) - 1], 2), 'p95_ms' => round($samples[ceil(count($samples) * .95) - 1], 2), 'max_ms' => round(max($samples), 2)];
}
function emit25(array $data): void
{
    echo json_encode($data, JSON_THROW_ON_ERROR).PHP_EOL;
}
function child25($mode, $db, $id): Process
{
    $p = new Process([PHP_BINARY, __FILE__, $mode, $db, (string) $id]);
    $p->setTimeout(180);
    $p->start();

    return $p;
}
function query25($connection, string $sql): void
{
    $s = $connection->getPdo()->query($sql);
    while ($s->nextRowset()) {
    }
    $s->closeCursor();
}
function parallel25($mode, $db, $n): array
{
    $count = $mode === 'panel' ? (getenv('P25_AGENTS') === '20' ? 20 : 10) : 4;
    $workers = [];
    try {
        for ($i = 0; $i < $count; $i++) {
            $workers[] = child25($mode.'-child', $db, $i);
        }
        $until = time() + 60;
        while (DB::table('lab25')->count() < $count) {
            ensure25(time() < $until, 'barrier');
            foreach ($workers as $w) {
                ensure25($w->isRunning(), 'startup');
            }
            usleep(20000);
        }
        $start = microtime(true);
        DB::table('lab25')->insert(['id' => -1]);
        $observed = ['samples' => 0, 'peak_grant_kb' => 0, 'peak_requested_kb' => 0, 'peak_waiters' => 0, 'peak_blocked' => 0, 'waits' => []];
        if ($mode === 'panel') {
            while (collect($workers)->contains(fn ($w) => $w->isRunning())) {
                $rows = DB::select('SELECT r.wait_type, r.blocking_session_id, g.granted_memory_kb, g.requested_memory_kb FROM sys.dm_exec_requests r LEFT JOIN sys.dm_exec_query_memory_grants g ON g.session_id=r.session_id AND g.request_id=r.request_id WHERE r.database_id=DB_ID() AND r.session_id<>@@SPID');
                $observed['samples']++;
                $observed['peak_grant_kb'] = max($observed['peak_grant_kb'], array_sum(array_column($rows, 'granted_memory_kb')));
                $observed['peak_requested_kb'] = max($observed['peak_requested_kb'], array_sum(array_column($rows, 'requested_memory_kb')));
                $observed['peak_waiters'] = max($observed['peak_waiters'], count(array_filter($rows, fn ($r) => $r->requested_memory_kb && ! $r->granted_memory_kb)));
                $observed['peak_blocked'] = max($observed['peak_blocked'], count(array_filter($rows, fn ($r) => $r->blocking_session_id > 0)));
                foreach ($rows as $row) {
                    $key = $row->wait_type ?: 'running';
                    $observed['waits'][$key] = ($observed['waits'][$key] ?? 0) + 1;
                }
                if (microtime(true) - $start > 160) {
                    break;
                }
                usleep(200000);
            }
        }
        $times = $starts = $ends = $first = $remaining = [];
        $memory = 0;
        $slowest = ['ms' => 0];
        $queries = 0;
        foreach ($workers as $worker) {
            $worker->wait();
            $out = json_decode($worker->getOutput(), true);
            ensure25($worker->isSuccessful() && isset($out['samples']), 'child_'.($out['line'] ?? 0));
            $first[] = $out['samples'][0];
            if ($out['slowest']['ms'] > $slowest['ms']) {
                $slowest = $out['slowest'];
            }
            $queries = max($queries, $out['queries']);
            array_push($remaining, ...array_slice($out['samples'], 1));
            array_push($times, ...$out['samples']);
            $starts[] = $out['start'];
            $ends[] = $out['end'];
            $memory = max($memory, $out['peak']);
        }
        $m = metrics25($times, max($ends) - $start) + ['processes' => $count, 'overlap_ms' => round((min($ends) - max($starts)) * 1000, 2), 'max_process_bytes' => $memory];
        $m['sql_observations'] = $observed;
        $m['slowest_sql'] = $slowest;
        $m['queries_per_worker'] = $queries;
        $m['first_p95_ms'] = metrics25($first, 1)['p95_ms'];
        $m['remaining_p95_ms'] = metrics25($remaining, 1)['p95_ms'];
        $m['messages'] = $n->table('messages')->count();
        $m['protocols'] = $n->table('atendimento_protocolos')->count();
        if ($mode === 'webhook') {
            $m['unique_inbound'] = $n->table('messages')->where('sender', 'client')->count();
            $m['replays'] = 100;
        }

        return $m + ['errors' => (int) ($m['overlap_ms'] <= 0 || ($mode === 'panel' ? $m['protocols'] !== 1400 : ($m['unique_inbound'] !== 100 || $m['protocols'] !== 100)))];
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop(1);
            }
        }
    }
}
$mode = $argv[1] ?? '';
$child = in_array($mode, ['panel-child', 'webhook-child', 'writer'], true);
$db = $child ? ($argv[2] ?? '') : 'NexoLab'.bin2hex(random_bytes(6));
$report = ['scenario' => $mode, 'utc' => gmdate('c'), 'commit' => getenv('P25_COMMIT'), 'owner' => 'Codex', 'php' => PHP_VERSION, 'os' => PHP_OS_FAMILY, 'command' => 'php tests/ops/p25.php '.$mode];
$created = $restored = false;
try {
    $offline = PHP_OS_FAMILY === 'Linux' && is_file('/.dockerenv') && glob('/sys/class/net/*') === ['/sys/class/net/lo']
        && preg_match('/^[a-f0-9]{48}X!2a$/D', (string) getenv('MSSQL_SA_PASSWORD'));
    ensure25(PHP_SAPI === 'cli' && (PHP_OS_FAMILY === 'Windows' || $offline) && getenv('P25_LAB') === 'synthetic' && getenv('APP_ENV') === 'testing' && getenv('APP_KEY') && preg_match('/^NexoLab[a-f0-9]{12}$/D', $db) && ($child || in_array($mode, ['panel', 'webhook', 'deadlock', 'backup'], true)), 'guard');
    foreach (['CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null', 'BROADCAST_CONNECTION' => 'null'] as $k => $v) {
        putenv($k.'='.$v);
        $_SERVER[$k] = $_ENV[$k] = $v;
    }
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->loadEnvironmentFrom('.p25-no-env');
    ensure25(! $app->configurationIsCached(), 'cached');
    $app->make(Kernel::class)->bootstrap();
    $sql = ['driver' => 'sqlsrv', 'pooling' => false, 'host' => 'lpc:localhost', 'database' => $db, 'username' => null, 'password' => null, 'encrypt' => 'yes', 'trust_server_certificate' => 'true', 'charset' => 'utf8'];
    if ($offline) {
        $sql = array_replace($sql, ['host' => '127.0.0.1', 'username' => 'sa', 'password' => getenv('MSSQL_SA_PASSWORD')]);
    }
    config(['database.default' => 'sqlsrv', 'database.connections' => ['sqlsrv' => $sql, 'control' => array_replace($sql, ['database' => 'master'])], 'cache.default' => 'array', 'session.driver' => 'array', 'logging.default' => 'null', 'queue.default' => 'sync', 'nexo.dispatch' => false, 'nexo.campaigns' => false, 'nexo.realtime' => false, 'nexo.credentials' => [], 'nexo.dialogflow' => []]);
    Http::preventStrayRequests();
    $n = new Nexo('uni');
    if (! $child) {
        $master = DB::connection('control');
        $info = $master->selectOne("SELECT SERVERPROPERTY('Edition') edition, SERVERPROPERTY('ProductVersion') version, CONNECTIONPROPERTY('physical_net_transport') transport");
        $report['sql'] = $info;
        ensure25(preg_match('/Developer|Express/i', $info->edition) && $info->transport === ($offline ? 'TCP' : 'Shared memory'), 'local_only');
        $report['lab'] = $db;
        $master->statement("CREATE DATABASE [$db]");
        $created = true;
        $master->statement("ALTER DATABASE [$db] SET READ_COMMITTED_SNAPSHOT ON");
        DB::statement('CREATE TABLE lab25 (id int primary key, stamp datetime2 default sysutcdatetime())');
        if ($mode !== 'deadlock' || $offline) {
            foreach (glob(database_path('migrations/2026*.php')) as $file) {
                (require $file)->up();
            }
            DB::table('nexo_rede_empresas')->insert(['id' => 'corp', 'nome' => 'Lab', 'status' => 'ativa']);
            DB::table('nexo_rede_unidades')->insert(['id' => 'uni', 'nome' => 'Demo', 'empresa_id' => 'corp', 'status' => 'ativa', 'principal' => 1]);
            $n->add('wa_setores', ['id' => 's', 'nome' => 'Lab', 'ordem' => 1]);
            $n->add('wa_numeros', ['id' => 'line', 'ativo' => 1, 'nome' => 'Lab', 'provedor' => 'meta', 'atualizado_em' => 'x', 'config_json' => Crypt::encryptString(json_encode(['phoneNumberId' => '222', 'wabaId' => '111', 'appSecret' => 'lab-secret', 'token' => 'fake']))]);
            (new ChannelCatalog($n))->backfill();
        }
    }
    ensure25(DB::selectOne('SELECT DB_NAME() dbn')->dbn === $db, 'database');
    if ($child) {
        $id = (int) $argv[3];
        if ($mode === 'writer') {
            for ($i = 1; $i <= 3000; $i++) {
                if (DB::table('lab25')->where('id', -1)->exists()) {
                    break;
                }
                DB::table('lab25')->insert(['id' => $i]);
                usleep(10000);
            }
            exit;
        }
        DB::table('lab25')->insert(['id' => $id]);
        $until = time() + 65;
        while (! DB::table('lab25')->where('id', -1)->exists()) {
            ensure25(time() < $until, 'wait');
            usleep(5000);
        }
        $start = microtime(true);
        $samples = [];
        $slowest = ['ms' => 0];
        $queries = 0;
        DB::listen(function ($event) use (&$slowest, &$queries) {
            $queries++;
            if ($event->time > $slowest['ms']) {
                $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
                $frame = collect($frames)->first(fn ($f) => str_contains(str_replace(chr(92), '/', $f['file'] ?? ''), '/app/'));
                $slowest = ['ms' => $event->time, 'at' => basename($frame['file'] ?? 'unknown').':'.($frame['line'] ?? 0)];
            }
        });
        $panel = $mode === 'panel-child';
        for ($i = 0; $i < ($panel ? 5 : 50); $i++) {
            $t = hrtime(true);
            if ($panel) {
                $r = Request::create('/api/conversas/painel', 'GET', ['page' => $i + 1]);
                $r->attributes->add(['nexo' => $n, 'actor' => (object) ['id' => 'agent'.$id, 'dono' => false]]);
                $res = (new DeskController)->panel($r);
                if (getenv('P25_HISTORY') === '1') {
                    ensure25($res['contatos'][0]['lastSender'] === 'client', 'summary');
                }
                ensure25($res['paging']['total'] == 1400 && count($res['contatos']) > 0, 'panel');
            } else {
                $index = $id * 25 + intdiv($i, 2);
                $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/Channels/whatsapp.json'), true);
                $v = &$data['entry'][0]['changes'][0]['value'];
                $v['contacts'][0]['wa_id'] = $v['messages'][0]['from'] = '1202555'.sprintf('%04d', 100 + $index);
                $v['messages'][0]['id'] = 'fixture-'.$index;
                $json = json_encode($data);
                $r = Request::create('/?u=uni', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, 'lab-secret')], $json);
                $response = (new ChannelController)->whatsapp($r);
                ensure25(($response['ok'] ?? false) === true, 'hook');
            }
            $samples[] = (hrtime(true) - $t) / 1e6;
        }
        emit25(compact('samples', 'start', 'slowest', 'queries') + ['end' => microtime(true), 'peak' => memory_get_peak_usage(true)]);
        exit;
    }
    if ($mode === 'deadlock') {
        $attempts = $accepted = 0;
        $t = hrtime(true);
        CampaignDispatch::beforeSend(function () use (&$attempts) {
            DB::table('lab25')->insert(['id' => 1]);
            if (++$attempts === 1) {
                $e = new PDOException('synthetic');
                $e->errorInfo = ['40001', 1205];
                throw $e;
            }
        });
        $accepted++;
        $rows = DB::table('lab25')->count();
        $metrics = compact('attempts', 'rows', 'accepted') + ['ms' => round((hrtime(true) - $t) / 1e6, 2), 'errors' => (int) ($rows !== 1 || $attempts !== 2 || $accepted !== 1)];
        if ($offline) {
            $reads = 0;
            DB::connection()->beforeExecuting(function ($sql) use (&$reads) {
                if (str_contains($sql, 'nexo_painel_envios') && ++$reads === 1) {
                    $error = new PDOException('synthetic reconciliation victim');
                    $error->errorInfo = ['40001', 1205];
                    throw $error;
                }
            });
            ensure25(CampaignDispatch::reconcile() === 0 && $reads === 2, 'reconcile_retry');
            $metrics['reconcile_reads'] = $reads;
        }
    } elseif ($mode === 'backup') {
        require __DIR__.'/p25-backup.php';
    } else {
        if ($mode === 'panel') {
            foreach (range(0, getenv('P25_AGENTS') === '20' ? 19 : 9) as $a) {
                DB::table('nexo_auth_users')->insert(['id' => 'agent'.$a, 'name' => 'Lab', 'email' => 'a'.$a.'@lab.invalid', 'ativo' => 1, 'dono' => 0]);
            }
            foreach (range(0, getenv('P25_AGENTS') === '20' ? 19 : 9) as $a) {
                $n->add('wa_setor_membros', ['user_id' => 'agent'.$a, 'setor_id' => 's']);
            }
            for ($i = 0; $i < 1400; $i += 100) {
                $c = $p = [];
                foreach (range($i + 1, $i + 100) as $j) {
                    $c[] = ['scope_id' => 'uni', 'id' => 'c'.$j, 'name' => 'Demo', 'setor_id' => 's', 'code' => $j, 'wa_numero_id' => 'line', 'created_at' => Nexo::now()];
                    $p[] = ['scope_id' => 'uni', 'id' => 'p'.$j, 'contact_id' => 'c'.$j, 'code' => $j, 'aberto_em' => Nexo::now(), 'channel_id' => 'line', 'channel_type' => 'whatsapp'];
                }
                DB::table('nexo_contacts')->insert($c);
                DB::table('nexo_atendimento_protocolos')->insert($p);
                if (getenv('P25_HISTORY') === '1') {
                    for ($k = 0; $k < 10; $k++) {
                        $messages = [];
                        foreach (range($i + 1, $i + 100) as $j) {
                            $messages[] = ['scope_id' => 'uni', 'id' => 'm'.$j.'-'.$k, 'contact_id' => 'c'.$j, 'protocolo_id' => 'p'.$j, 'sender' => $k % 2 ? 'client' : 'human', 'body' => 'synthetic-'.$k, 'created_at' => now()->subMinutes(10 - $k)->toISOString(), 'meta_json' => '{}'];
                        }
                        DB::table('nexo_messages')->insert($messages);
                    }
                }
            }
        }
        $warm = null;
        if ($mode === 'panel' && getenv('P25_WARM') === '1') {
            $begin = hrtime(true);
            ensure25(DeskPages::warm($n) === 50, 'warm');
            $warm = round((hrtime(true) - $begin) / 1e6, 2);
        }
        $metrics = parallel25($mode, $db, $n);
        $metrics['warm_ms'] = $warm;
    }
    $report['metrics'] = $metrics;
    $report['status'] = $metrics['errors'] ? 'FAIL' : 'PASS';
} catch (Throwable $e) {
    $report += ['status' => $created || $child ? 'FAIL' : 'BLOQUEADO', 'type' => $e::class, 'line' => basename($e->getFile()).':'.$e->getLine(), 'reason' => str_starts_with($e->getMessage(), 'p25.') ? $e->getMessage() : $e->getCode()];
} finally {
    if ($created) {
        try {
            DB::disconnect('sqlsrv');
            DB::purge('sqlsrv');
            DB::purge('restored');
            if ($restored) {
                $master->statement("DROP DATABASE [$target]");
            }
            $master->statement("DROP DATABASE [$db]");
            $report['cleanup'] = true;
        } catch (Throwable) {
            $report['cleanup'] = false;
            $report['status'] = 'FAIL';
        }
    }
}
emit25($report);
exit($report['status'] === 'PASS' ? 0 : 1);
