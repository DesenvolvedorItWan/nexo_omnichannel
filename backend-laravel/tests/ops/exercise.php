<?php

use App\Http\Controllers\CampaignController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\DeskController;
use App\Jobs\SendCampaign;
use App\Services\CampaignDispatch;
use App\Services\Channels\ChannelCatalog;
use App\Services\Flows\Engine;
use App\Services\Flows\FlowStore;
use App\Services\Nexo;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;

if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$db = $argv[1] ?? '';
$mode = $argv[2] ?? '';
if (! preg_match('/^NexoLab[a-f0-9]{12}R?$/D', $db) || ! getenv('LAB_KEY') || ! $app->environment('local', 'testing')) {
    exit(2);
}
config(['database.default' => 'sqlsrv', 'database.connections.sqlsrv.host' => 'localhost', 'database.connections.sqlsrv.port' => null, 'database.connections.sqlsrv.username' => null, 'database.connections.sqlsrv.password' => null, 'database.connections.sqlsrv.url' => null, 'database.connections.sqlsrv.database' => $db, 'app.key' => getenv('LAB_KEY'), 'app.previous_keys' => [], 'cache.default' => 'array', 'queue.default' => 'sync', 'nexo.dialogflow' => [], 'nexo.credentials' => [], 'nexo.dispatch' => false, 'nexo.campaigns' => false, 'nexo.realtime' => false, 'logging.default' => 'null']);
DB::purge('sqlsrv');
// The console kernel may have resolved the limiter before the lab selected its isolated cache.
app()->forgetInstance(RateLimiter::class);
Illuminate\Support\Facades\RateLimiter::clearResolvedInstance(RateLimiter::class);
function checkLab($ok, $step)
{
    if (! $ok) {
        throw new RuntimeException($step);
    }
}
try {
    checkLab(DB::selectOne('select DB_NAME() dbn')->dbn === $db, 'database');
    Http::preventStrayRequests();
    $n = new Nexo('uni');
    $cat = new ChannelCatalog($n);
    $api = new ChannelController;
    $size = 40;
    $phone = fn ($i) => '559190000'.sprintf('%04d', $i);
    $request = function ($data = [], $actor = 'admin') use ($n) {
        $r = Request::create('/', 'POST', $data + ['unit' => 'uni']);
        $r->attributes->add(['nexo' => $n, 'actor' => (object) ['id' => $actor, 'dono' => $actor === 'admin']]);

        return $r;
    };
    if ($mode === 'codes') {
        foreach (glob(database_path('migrations/2026*.php')) as $file) {
            (require $file)->up();
        }
        DB::statement('CREATE TABLE lab_ready (worker int primary key)');
        $flowUnit = new Nexo('flow-race');
        $flowUnit->add('contacts', ['id' => 'race', 'created_at' => Nexo::now()]);
        $flowUnit->add('atendimento_protocolos', ['id' => 'race', 'contact_id' => 'race', 'aberto_em' => Nexo::now()]);
        (new FlowStore($flowUnit))->save('lab', ['name' => 'race', 'definition' => [
            'nodes' => [['type' => 'start', 'id' => 'start_1', 'config' => [], 'position' => ['x' => 0, 'y' => 0]], ['type' => 'wait', 'id' => 'wait_1', 'config' => ['seconds' => 60], 'position' => ['x' => 1, 'y' => 0]], ['type' => 'end', 'id' => 'end_1', 'config' => [], 'position' => ['x' => 2, 'y' => 0]]],
            'edges' => [['id' => 'a', 'source' => 'start_1', 'source_port' => 'next', 'target' => 'wait_1'], ['id' => 'b', 'source' => 'wait_1', 'source_port' => 'next', 'target' => 'end_1']]]], null, 'publish');
        $workers = [];
        foreach ([1, 2] as $i) {
            $p = new Process([PHP_BINARY, __FILE__, $db, 'create-codes', (string) $i]);
            $p->setTimeout(90);
            $p->start();
            $workers[] = $p;
        }
        foreach ($workers as $p) {
            $p->wait();
        }
        foreach ($workers as $p) {
            if (! $p->isSuccessful()) {
                echo substr($p->getOutput(), 0, 300);
                throw new RuntimeException('worker');
            }
        }
        foreach (['contacts', 'atendimento_protocolos'] as $table) {
            $codes = $n->table($table)->orderBy('code')->pluck('code')->map(fn ($v) => (int) $v)->all();
            checkLab($codes === range(1, 50), 'sequence');
        }
        $rcsi = DB::selectOne('SELECT is_read_committed_snapshot_on AS rcsi FROM sys.databases WHERE name=DB_NAME()')->rcsi;
        checkLab($flowUnit->table('flow_inputs')->count() === 1 && $flowUnit->table('flow_sessions')->count() === 1 && $flowUnit->table('flow_traces')->where('event', 'visit')->count() === 2, 'flow-race');
        echo "rcsi=$rcsi workers=2 flow_inputs=1 flow_sessions=1 contacts=1..50 protocols=1..50\n";
    } elseif ($mode === 'create-codes') {
        $worker = (int) $argv[3];
        DB::table('lab_ready')->insert(['worker' => $worker]);
        $until = time() + 25;
        while (DB::table('lab_ready')->count() < 2) {
            checkLab(time() < $until, 'barrier');
            usleep(10000);
        }
        $flowUnit = new Nexo('flow-race');
        (new Engine($flowUnit))->start('race', $flowUnit->table('flows')->value('id'), 'same-message', 'hello');
        for ($i = 1; $i <= 25; $i++) {
            DB::transaction(function () use ($n, $worker, $i) {
                $id = 'worker-'.$worker.'-'.$i;
                $n->add('contacts', ['id' => $id, 'created_at' => Nexo::now()]);
                usleep(10000);
                $n->add('atendimento_protocolos', ['id' => 'p-'.$id, 'contact_id' => $id, 'aberto_em' => Nexo::now()]);
            });
        }
    } elseif ($mode === 'seed') {
        foreach (glob(database_path('migrations/2026*.php')) as $file) {
            (require $file)->up();
        }
        DB::table('nexo_rede_empresas')->insert(['id' => 'corp', 'nome' => 'Demo', 'status' => 'ativa']);
        DB::table('nexo_rede_unidades')->insert(['id' => 'uni', 'nome' => 'Lab', 'empresa_id' => 'corp', 'status' => 'ativa', 'principal' => 1]);
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Comercial']);
        foreach (range(0, 3) as $a) {
            $n->add('wa_setor_membros', ['user_id' => 'agent'.$a, 'setor_id' => 's']);
        }
        $camp = new CampaignController;
        $id = $camp($request(['name' => 'Convite', 'action' => 'createCampaign']))['id'];
        $ids = [];
        foreach (range(0, $size - 1) as $i) {
            $ids[] = $cid = 'c'.$i;
            $n->add('contacts', ['id' => $cid, 'phone' => $phone($i), 'setor_id' => 's', 'name' => 'Lab']);
            $camp($request(['action' => 'consent', 'service' => 's', 'contact' => $cid, 'phone' => $phone($i), 'allowed' => true, 'source' => 'teste']));
        }
        $n->add('wa_numeros', ['id' => 'line', 'ativo' => 1, 'nome' => 'Lab', 'provedor' => 'meta', 'atualizado_em' => 'x', 'config_json' => Crypt::encryptString(json_encode(['phoneNumberId' => '10', 'wabaId' => '111', 'appSecret' => 'lab-secret', 'verifyToken' => 'ok', 'token' => 'fake']))]);
        $n->add('itwan_meta_catalog', ['number' => 'line', 'config_version' => 'x', 'models' => json_encode([['name' => 'convite', 'simple' => true, 'status' => 'APPROVED', 'language' => 'pt_BR', 'category' => 'MARKETING', 'body' => 'Convite']])]);
        $cat->backfill();
        $cat->save($cat->social(['id' => 'site', 'name' => 'Site', 'type' => 'webchat', 'ref' => 'https://lab.invalid', 'service' => 's']));
        config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
        $batch = $camp($request(['action' => 'save', 'service' => 's', 'title' => 'Agenda', 'campaign' => $id, 'body' => 'Convite', 'skipOpen' => false, 'ids' => $ids, 'duplicate' => 'skip', 'number' => 'line', 'model' => 'convite', 'date' => now()->addDay()->toISOString()]))['id'];
        $camp($request(['action' => 'approve', 'id' => $batch, 'revision' => 1, 'service' => 's', 'confirm' => true, 'confirmCopies' => $size]));
        $n->table('painel_envios')->where('lote', $batch)->update(['data' => '2024-01-01']);
        if (! config('database.redis.default.url') && in_array(config('database.redis.default.host'), ['localhost', '127.0.0.1'], true)) {
            $key = 'lab:'.$db;
            try {
                Redis::setex($key, 30, 'ok');
                checkLab(Redis::get($key) === 'ok', 'redis');
                Redis::del($key);
                echo "redis_roundtrip=ok\n";
            } catch (Throwable) {
                echo "redis_roundtrip=failed\n";
            }
        }
        echo "seed=ok\n";
    } elseif ($mode === 'contender') {
        config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
        $calls = 0;
        Http::fake(['*' => function () use (&$calls) {
            $calls++;
            usleep(150000);

            return Http::response(['messages' => [['id' => 'race-id']]]);
        }]);
        $id = $n->table('painel_envios')->where('contato', 'c0')->value('id');
        DB::table('lab_ready')->insert(['worker' => (int) $argv[3]]);
        $until = time() + 25;
        while (DB::table('lab_ready')->count() < 2) {
            checkLab(time() < $until, 'barrier');
            usleep(10000);
        }
        (new SendCampaign('uni', $id, 'generation'))->handle();
        // Force opposite lock order only in this throwaway probe table.
        $first = (int) $argv[3];
        $tries = 0;
        DB::statement('SET LOCK_TIMEOUT 15000');
        CampaignDispatch::beforeSend(function () use (&$tries, $first) {
            $tries++;
            DB::update('UPDATE lab_probe WITH (ROWLOCK) SET hits=hits+1 WHERE id=?', [$first]);
            $until = time() + 12;
            while (DB::selectOne('SELECT COUNT(*) AS n FROM lab_probe WITH (READUNCOMMITTED) WHERE hits>0')->n < 2) {
                checkLab(time() < $until, 'probe barrier');
                usleep(10000);
            }
            DB::update('UPDATE lab_probe WITH (ROWLOCK) SET hits=hits+1 WHERE id=?', [3 - $first]);
        });
        echo json_encode([$calls, $tries]);
    } elseif ($mode === 'race') {
        DB::statement('CREATE TABLE lab_probe (id int primary key,hits int not null)');
        DB::statement('INSERT INTO lab_probe VALUES (1,0),(2,0)');
        $transactions = 0;
        DB::statement('CREATE TABLE lab_ready (worker int primary key)');
        $item = $n->table('painel_envios')->where('contato', 'c0');
        $item->update(['status' => 'enfileirado', 'queue_token' => 'generation', 'lease_until' => time() + 600]);
        $workers = [];
        foreach ([1, 2] as $i) {
            $p = new Process([PHP_BINARY, __FILE__, $db, 'contender', (string) $i]);
            $p->setTimeout(60);
            $p->start();
            $workers[] = $p;
        }
        $calls = 0;
        foreach ($workers as $p) {
            $p->wait();
        }
        foreach ($workers as $p) {
            if (! $p->isSuccessful()) {
                echo substr($p->getOutput(), 0, 250);
                exit(1);
            }
            [$sent,$runs] = json_decode($p->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            $calls += $sent;
            $transactions += $runs;
        }
        checkLab($transactions === 3 && DB::table('lab_probe')->where('hits', 2)->count() === 2, 'deadlock recovery');
        checkLab($calls === 1 && $item->value('status') === 'Enviada', 'one send');
        foreach (['send_attempts', 'marketing_receipts', 'campaign_sends'] as $table) {
            checkLab($n->table($table)->count() === 1, $table);
        }
        config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
        Http::fake(['*' => Http::response([], 504)]);
        $other = $n->table('painel_envios')->where('contato', 'c1');
        $job = new SendCampaign('uni', $other->value('id'));
        $job->handle();
        $job->handle();
        checkLab(count(Http::recorded()) === 1 && $other->value('status') === 'revisar', 'http uncertainty');
        checkLab(CampaignDispatch::reconcile() === 0, 'stable');
        $tries = 0;
        CampaignDispatch::beforeSend(function () use (&$tries) {
            if (++$tries === 1) {
                throw new PDOException('synthetic', 40001);
            }
        });
        checkLab($tries === 2, 'retry');
        $tries = 0;
        try {
            CampaignDispatch::beforeSend(function () use (&$tries) {
                $tries++;
                throw new PDOException('synthetic', 42000);
            });
            throw new RuntimeException('masked');
        } catch (PDOException $e) {
            checkLab($e->getCode() === 42000 && $tries === 1, 'permanent');
        }
        $rcsi = DB::selectOne('SELECT is_read_committed_snapshot_on AS rcsi FROM sys.databases WHERE name=DB_NAME()')->rcsi;
        echo "rcsi=$rcsi workers=2 calls=$calls http504=review deadlock=ok retry=ok permanent=ok\n";
    } elseif ($mode === 'run') {
        $processes = [];
        $start = microtime(true);
        foreach (range(0, 3) as $a) {
            $p = new Process([PHP_BINARY, __FILE__, $db, 'worker', (string) $a]);
            $p->setTimeout(240);
            $p->start();
            $processes[] = $p;
        }
        $all = [];
        foreach ($processes as $worker) {
            $worker->wait();
        }
        foreach ($processes as $p) {
            if (! $p->isSuccessful()) {
                echo substr($p->getOutput(), 0, 300);
                exit(1);
            }
            foreach (json_decode($p->getOutput(), true, flags: JSON_THROW_ON_ERROR) as $op => $times) {
                $all[$op] = array_merge($all[$op] ?? [], $times);
            }
        }
        echo 'workers=4 seconds='.round(microtime(true) - $start, 2).PHP_EOL;
        foreach ($all as $op => $times) {
            sort($times);
            $k = count($times);
            echo "$op count=$k p50_ms=".$times[(int) ceil(.5 * $k) - 1].' p95_ms='.$times[(int) ceil(.95 * $k) - 1].' max_ms='.max($times).PHP_EOL;
        }
    } elseif ($mode === 'worker') {
        $a = (int) $argv[3];
        $items = $n->table('painel_envios')->orderBy('contato')->pluck('id', 'contato');
        $times = [];
        $measure = function ($op, $fn) use (&$times) {
            $t = hrtime(true);
            $result = $fn();
            $times[$op][] = round((hrtime(true) - $t) / 1e6, 1);

            return $result;
        };
        Http::fake(['*' => function () use (&$i) {
            return Http::response(['messages' => [['id' => 'external'.$i]]]);
        }]);
        foreach (range(0, 9) as $j) {
            $i = $j * 4 + $a;
            config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
            $measure('hsm', fn () => (new SendCampaign('uni', $items['c'.$i]))->handle());
            config(['nexo.dispatch' => false, 'nexo.campaigns' => false]);
            $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/Channels/whatsapp.json'), true);
            $v = &$data['entry'][0]['changes'][0]['value'];
            $v['metadata']['phone_number_id'] = '10';
            $v['contacts'][0]['wa_id'] = $phone($i);
            $v['messages'][0] = ['id' => 'in'.$i, 'timestamp' => (string) time(), 'from' => $phone($i), 'context' => ['id' => 'external'.$i]] + $v['messages'][0];
            $json = json_encode($data);
            $wa = Request::create('/?u=uni', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $json, 'lab-secret')], $json);
            $measure('reply', fn () => $api->whatsapp($wa));
            $web = Request::create('/?u=uni', 'POST', ['session' => hash('sha256', 'lab'.$i), 'event' => (string) Str::uuid(), 'text' => 'Oi'], [], [], ['HTTP_ORIGIN' => 'https://lab.invalid']);
            $res = $measure('webchat', fn () => $api->chat($web, 'site'));
            checkLab(count($res->getData(true)['messages']) > 0, 'chat');
            $measure('agent', fn () => (new DeskController)->panel($request([], 'agent'.$a)));
        }
        echo json_encode($times);
    } elseif ($mode === 'verify') {
        $stats = ['sent' => $n->table('painel_envios')->where('status', 'Enviada')->count(), 'attributed' => $n->table('messages')->where('sender', 'client')->whereNotNull('origin_send_id')->count(), 'webchat' => $n->table('messages')->where(['sender' => 'client', 'channel_type' => 'webchat'])->count(), 'protocols' => $n->table('atendimento_protocolos')->count()];
        echo json_encode($stats).PHP_EOL;
        checkLab(array_values($stats) === [40, 40, 40, 80], 'counts');
        checkLab($cat->find('whatsapp', 'line')->config()['token'] === 'fake', 'key');
        echo 'decrypt=ok'.PHP_EOL;
    }
} catch (Throwable $e) {
    echo $mode.' '.$e::class.' '.basename($e->getFile()).':'.$e->getLine().' '.($e instanceof QueryException ? $e->getCode() : '').' '.($e instanceof HttpExceptionInterface ? $e->getStatusCode() : '').PHP_EOL;
    foreach (array_slice($e->getTrace(), 0, 6) as $f) {
        echo basename($f['file'] ?? '').':'.($f['line'] ?? 0).' ';
    }
    exit(1);
}
