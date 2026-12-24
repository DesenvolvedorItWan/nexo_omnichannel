<?php

// Mounted only as the ephemeral container's artisan, never in the deployed application.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Console\Input\ArgvInput;

if (PHP_SAPI !== 'cli' || ! is_file('/.dockerenv') || getenv('P25_LAB') !== 'synthetic' || getenv('APP_ENV') !== 'testing' || getenv('DB_HOST') !== 'p25sql' || getenv('REDIS_HOST') !== 'p25redis' || getenv('DB_DATABASE') !== 'NexoP25' || ! in_array(getenv('P25_CASE'), ['100', '500', '1400', 'kill', 'deploy'], true)) {
    exit(2);
}
require '/var/www/html/vendor/autoload.php';
$app = require '/var/www/html/bootstrap/app.php';
$app->loadEnvironmentFrom('.p25-no-env');
if ($app->configurationIsCached()) {
    exit(2);
}
$app->make(Kernel::class)->bootstrap();
if (config('database.redis.default.url') || config('database.redis.cache.url') || config('database.connections.sqlsrv.url') || config('queue.default') !== 'redis' || config('cache.default') !== 'redis' || config('nexo.dispatch') || config('nexo.campaigns')) {
    exit(2);
}
Http::preventStrayRequests();
Http::fake(function ($req) {
    if ($req->method() !== 'POST' || ! str_ends_with($req->url(), '/10/messages') || ! $req['to']) {
        throw new RuntimeException('Unexpected synthetic request');
    }
    $id = hash('sha256', $req['to']);
    Redis::hincrby('lab:calls', $id, 1);
    if (getenv('P25_CASE') === 'kill' && Redis::setnx('lab:killed', getmypid())) {
        posix_kill(getmypid(), SIGKILL);
        throw new RuntimeException('Worker did not stop');
    }
    usleep(25000);

    return Http::response(['messages' => [['id' => 'lab-'.$id]]]);
});
config(['nexo.dispatch' => true, 'nexo.campaigns' => true, 'nexo.realtime' => false, 'queue.failed.driver' => 'null', 'queue.connections.redis.retry_after' => 65,
    'horizon.environments' => ['testing' => ['marketing' => ['connection' => 'redis', 'queue' => ['campaigns'], 'balance' => 'simple', 'maxProcesses' => 2, 'tries' => 1, 'timeout' => 50]]]]);
Queue::before(function ($event) {
    Redis::sadd('lab:workers', getmypid());
    $GLOBALS['labStart'] = hrtime(true);
});
Queue::after(function ($event) {
    Redis::rpush('lab:ms', (int) ((hrtime(true) - $GLOBALS['labStart']) / 1000));
    Redis::hset('lab:memory', getmypid(), memory_get_peak_usage(true));
});
Queue::failing(fn () => Redis::incr('lab:failed'));
if (realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) {
    exit($app->handleCommand(new ArgvInput));
}
