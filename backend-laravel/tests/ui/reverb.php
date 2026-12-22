<?php

use App\Services\Realtime;
use Illuminate\Contracts\Console\Kernel;

// CLI-only bridge for the optional local Reverb smoke test, with a random test binding.
if (PHP_SAPI !== 'cli') {
    exit;
}
require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$binding = hash('sha256', 'nexo-ui-test:'.$argv[1]);
if (($argv[2] ?? null) === 'refresh') {
    Realtime::visitorChanged($binding);
} else {
    echo json_encode(Realtime::visitorTicket($binding, $argv[2] ?? null));
}
