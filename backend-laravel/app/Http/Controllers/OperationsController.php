<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

final class OperationsController
{
    public function __invoke(): array
    {
        $driver = config('queue.default');
        $redis = false;
        $horizon = false;
        $queues = [];
        if ($driver === 'redis') {
            try {
                $redis = (bool) Redis::connection()->ping();
                $horizon = collect(app(MasterSupervisorRepository::class)->all())->contains(fn ($s) => $s->status === 'running');
            } catch (Throwable) {
                logger()->error('nexo.queue.monitor_unavailable');
            }
        }
        foreach (['replies' => 'Atendimento', 'campaigns' => 'Campanhas', 'default' => 'Sistema', 'media' => 'Mídias'] as $id => $name) {
            $count = null;
            if ($redis || $driver === 'database') {
                try {
                    $count = Queue::size($id);
                } catch (Throwable) {
                }
            }
            $queues[] = compact('name', 'count');
        }

        return compact('driver', 'redis', 'horizon', 'queues') + ['session' => config('session.driver'), 'cache' => config('cache.default')];
    }
}
