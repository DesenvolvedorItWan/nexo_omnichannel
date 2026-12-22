<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

final class QueueWatch
{
    public static function check(int $size, int $active): void
    {
        $key = 'nexo:campaign-observed';
        if ($size > max(1, (int) config('nexo.queue_peak'))) {
            Log::warning('nexo.queue.peak', ['queue' => 'campaigns', 'size' => $size]);
        }
        if (! $active) {
            Cache::forget($key);

            return;
        }
        $now = now()->timestamp;
        $since = Cache::rememberForever($key, fn () => $now);
        $elapsed = $now - max($since, (int) Cache::get('nexo:campaign-progress', 0));
        if ($elapsed >= max(60, (int) config('nexo.queue_stall'))) {
            Log::error('nexo.queue.stalled', ['queue' => 'campaigns', 'size' => $size, 'seconds' => $elapsed]);
        }
    }
}
