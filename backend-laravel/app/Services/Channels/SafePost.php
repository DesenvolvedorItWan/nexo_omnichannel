<?php

namespace App\Services\Channels;

use GuzzleHttp\TransferStats;
use Illuminate\Http\Client\ConnectionException;

final class SafePost
{
    public static function run(callable $post)
    {
        for ($i = 0; ; $i++) {
            $safe = false;
            $stats = static function (TransferStats $stats) use (&$safe) {
                $safe = ! $stats->hasResponse() && in_array($stats->getHandlerErrorData(), [6, 7], true) && $stats->getHandlerStat('request_size') === 0;
            };
            try {
                return $post($stats);
            } catch (ConnectionException $e) {
                if ($i >= 2 || ! $safe) {
                    throw $e;
                }
                usleep((150000 << $i) + random_int(0, 50000));
            }
        }
    }
}
