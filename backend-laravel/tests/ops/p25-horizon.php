<?php

use App\Services\CampaignDispatch;
use App\Services\Channels\ChannelCatalog;
use App\Services\Nexo;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

require '/var/www/html/artisan';
$case = getenv('P25_CASE');
$size = is_numeric($case) ? (int) $case : 100;
$report = ['scenario' => $case, 'utc' => gmdate('c'), 'commit' => getenv('P25_COMMIT'), 'owner' => 'Codex', 'environment' => 'Docker internal, Horizon x2, Redis, SQL Developer, HTTP fake', 'command' => 'python tests/ops/p25-run.py '.$case];
$startWorker = function () {
    $p = new Process([PHP_BINARY, 'artisan', 'horizon'], base_path());
    $p->setTimeout(null);
    $p->disableOutput();
    $p->start();

    return $p;
};
try {
    config(['database.connections.setup' => array_replace(config('database.connections.sqlsrv'), ['database' => 'master'])]);
    $until = time() + 90;
    while (true) {
        try {
            DB::connection('setup')->getPdo();
            Redis::ping();
            break;
        } catch (Throwable $e) {
            if (time() > $until) {
                throw $e;
            }
            DB::purge('setup');
            sleep(2);
        }
    }
    if (Queue::size('campaigns') || Redis::exists('lab:calls')) {
        throw new RuntimeException;
    }
    DB::connection('setup')->statement('CREATE DATABASE NexoP25');
    if (DB::selectOne('SELECT DB_NAME() dbn')->dbn !== 'NexoP25') {
        throw new RuntimeException;
    }
    $n = new Nexo('uni');
    $cat = new ChannelCatalog($n);
    $phone = fn ($i) => '559190000'.sprintf('%04d', $i);
    $request = function ($data) use ($n) {
        $r = Request::create('/', 'POST', $data + ['unit' => 'uni']);
        $r->attributes->add(['nexo' => $n, 'actor' => (object) ['id' => 'admin', 'dono' => true]]);

        return $r;
    };
    require __DIR__.'/campaign-seed.php';
    if ($n->table('painel_envios')->count() !== $size) {
        throw new RuntimeException;
    }
    $h = $startWorker();
    $start = microtime(true);
    $restart = false;
    $restartedWith = 0;
    $deadline = time() + 1200;
    do {
        if (! $h->isRunning()) {
            throw new RuntimeException;
        }
        CampaignDispatch::pump();
        $depth = Queue::size('campaigns');
        if ($case === 'deploy' && ! $restart && $depth > 1 && Redis::hlen('lab:calls') >= 3) {
            $restartedWith = $depth;
            $h->signal(SIGTERM);
            $stop = time() + 70;
            while ($h->isRunning() && time() < $stop) {
                usleep(100000);
            }
            if ($h->isRunning() || ! Queue::size('campaigns')) {
                throw new RuntimeException;
            }
            $h = $startWorker();
            $restart = true;
        }
        if ($case === 'kill') {
            CampaignDispatch::reconcile();
        }
        $active = $n->table('painel_envios')->whereIn('status', CampaignDispatch::ACTIVE)->count();
        if (! $active && ! $depth) {
            break;
        }
        usleep(250000);
    } while (time() < $deadline);
    $elapsed = microtime(true) - $start;
    $sent = $n->table('painel_envios')->where('status', 'Enviada')->count();
    $review = $n->table('painel_envios')->where('status', 'revisar')->count();
    $receipts = $n->table('marketing_receipts')->count();
    $attempts = $n->table('send_attempts')->count();
    $calls = array_map('intval', Redis::hvals('lab:calls'));
    $failed = (int) Redis::get('lab:failed');
    $workers = Redis::scard('lab:workers');
    $lat = Redis::lrange('lab:ms', 0, -1);
    sort($lat, SORT_NUMERIC);
    $killed = (bool) Redis::get('lab:killed');
    $expected = (int) ($case === 'kill');
    $report['metrics'] = compact('size', 'sent', 'review', 'attempts', 'receipts', 'failed', 'active', 'depth', 'workers', 'restart', 'restartedWith', 'killed') + [
        'http_fake' => array_sum($calls), 'unique' => count($calls), 'seconds' => round($elapsed, 3), 'sent_per_s' => round($sent / $elapsed, 2),
        'worker_p95_ms' => $lat ? $lat[ceil(count($lat) * .95) - 1] / 1000 : null, 'max_worker_bytes' => max([0, ...Redis::hvals('lab:memory')])];
    $report['status'] = ($active === 0 && $depth === 0 && $sent === $size - $expected && $receipts === $sent && $attempts === $size && $review === $expected && $failed === $expected && $killed === ($case === 'kill') && $restart === ($case === 'deploy') && $workers >= ($case === '100' || is_numeric($case) ? 2 : 3) && count($calls) === $size && array_sum($calls) === $size && count($lat) >= $sent) ? 'PASS' : 'FAIL';
} catch (Throwable $e) {
    if ($e instanceof QueryException) {
        $report['sql_error'] = (int) ($e->errorInfo[1] ?? 0);
        $report['origin'] = collect($e->getTrace())->filter(fn ($frame) => str_contains($frame['file'] ?? '', '/app/'))
            ->map(fn ($frame) => basename($frame['file']).':'.$frame['line'])->values()->take(3)->all();
    }
    $report += ['status' => 'FAIL', 'type' => $e::class, 'line' => basename($e->getFile()).':'.$e->getLine()];
} finally {
    if (isset($h) && $h->isRunning()) {
        $h->stop(60);
    }
}
echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
exit($report['status'] === 'PASS' ? 0 : 1);
