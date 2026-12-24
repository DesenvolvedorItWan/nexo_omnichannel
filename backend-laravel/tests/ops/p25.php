<?php

use App\Http\Controllers\ChannelController;
use App\Http\Controllers\DeskController;
use App\Services\CampaignDispatch;
use App\Services\Channels\ChannelCatalog;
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
    $count = $mode === 'panel' ? 10 : 4;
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
        $times = $starts = $ends = [];
        $memory = 0;
        foreach ($workers as $worker) {
            $worker->wait();
            $out = json_decode($worker->getOutput(), true);
            ensure25($worker->isSuccessful() && isset($out['samples']), 'child_'.($out['line'] ?? 0));
            array_push($times, ...$out['samples']);
            $starts[] = $out['start'];
            $ends[] = $out['end'];
            $memory = max($memory, $out['peak']);
        }
        $m = metrics25($times, max($ends) - $start) + ['processes' => $count, 'overlap_ms' => round((min($ends) - max($starts)) * 1000, 2), 'max_process_bytes' => $memory];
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
    ensure25(PHP_SAPI === 'cli' && PHP_OS_FAMILY === 'Windows' && getenv('P25_LAB') === 'synthetic' && getenv('APP_ENV') === 'testing' && getenv('APP_KEY') && preg_match('/^NexoLab[a-f0-9]{12}$/D', $db) && ($child || in_array($mode, ['panel', 'webhook', 'deadlock', 'backup'], true)), 'guard');
    foreach (['CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'LOG_CHANNEL' => 'null', 'BROADCAST_CONNECTION' => 'null'] as $k => $v) {
        putenv($k.'='.$v);
        $_SERVER[$k] = $_ENV[$k] = $v;
    }
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->loadEnvironmentFrom('.p25-no-env');
    ensure25(! $app->configurationIsCached(), 'cached');
    $app->make(Kernel::class)->bootstrap();
    $sql = ['driver' => 'sqlsrv', 'pooling' => false, 'host' => 'lpc:localhost', 'database' => $db, 'username' => null, 'password' => null, 'encrypt' => 'yes', 'trust_server_certificate' => 'true', 'charset' => 'utf8'];
    config(['database.default' => 'sqlsrv', 'database.connections' => ['sqlsrv' => $sql, 'control' => array_replace($sql, ['database' => 'master'])], 'cache.default' => 'array', 'session.driver' => 'array', 'logging.default' => 'null', 'queue.default' => 'sync', 'nexo.dispatch' => false, 'nexo.campaigns' => false, 'nexo.realtime' => false, 'nexo.credentials' => [], 'nexo.dialogflow' => []]);
    Http::preventStrayRequests();
    $n = new Nexo('uni');
    if (! $child) {
        $master = DB::connection('control');
        $info = $master->selectOne("SELECT SERVERPROPERTY('Edition') edition, SERVERPROPERTY('ProductVersion') version, CONNECTIONPROPERTY('physical_net_transport') transport");
        $report['sql'] = $info;
        ensure25(preg_match('/Developer|Express/i', $info->edition) && $info->transport === 'Shared memory', 'local_only');
        $report['lab'] = $db;
        $master->statement("CREATE DATABASE [$db]");
        $created = true;
        $master->statement("ALTER DATABASE [$db] SET READ_COMMITTED_SNAPSHOT ON");
        DB::statement('CREATE TABLE lab25 (id int primary key, stamp datetime2 default sysutcdatetime())');
        if ($mode !== 'deadlock') {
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
        $panel = $mode === 'panel-child';
        for ($i = 0; $i < ($panel ? 5 : 50); $i++) {
            $t = hrtime(true);
            if ($panel) {
                $r = Request::create('/api/conversas/painel', 'GET', ['page' => $i + 1]);
                $r->attributes->add(['nexo' => $n, 'actor' => (object) ['id' => 'agent'.$id, 'dono' => false]]);
                $res = (new DeskController)->panel($r);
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
        emit25(compact('samples', 'start') + ['end' => microtime(true), 'peak' => memory_get_peak_usage(true)]);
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
    } elseif ($mode === 'backup') {
        require __DIR__.'/p25-backup.php';
    } else {
        if ($mode === 'panel') {
            foreach (range(0, 9) as $a) {
                DB::table('nexo_auth_users')->insert(['id' => 'agent'.$a, 'name' => 'Lab', 'email' => 'a'.$a.'@lab.invalid', 'ativo' => 1, 'dono' => 0]);
            }
            foreach (range(0, 9) as $a) {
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
            }
        }
        $metrics = parallel25($mode, $db, $n);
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
