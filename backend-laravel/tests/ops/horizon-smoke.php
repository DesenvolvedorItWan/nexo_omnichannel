<?php

use App\Jobs\SendCampaign;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

if (PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'p25') {
    require __DIR__.'/p25-horizon.php';
    exit;
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing') || config('nexo.dispatch') || config('nexo.campaigns') || config('queue.default') !== 'redis' || config('cache.default') !== 'redis' || config('database.redis.default.host') !== '127.0.0.1' || (int) config('database.redis.default.port') !== 16379 || config('database.redis.default.url')) {
    throw new RuntimeException('Ambiente isolado obrigatório.');
}
if (Queue::size('campaigns') || Cache::has('nexo:campaign-progress')) {
    throw new RuntimeException('Redis de laboratório deve estar vazio.');
}
for ($i = 0; $i < 1400; $i++) {
    SendCampaign::dispatch('lab', 'hsm_'.$i)->onQueue('campaigns');
}
$until = time() + 120;
do {
    usleep(250000);
    if (! Queue::size('campaigns') && Cache::has('nexo:campaign-progress')) {
        echo "Horizon drained synthetic jobs with dispatch disabled\n";
        exit(0);
    }
} while (time() < $until);
throw new RuntimeException('Sem progresso confirmado.');
