<?php

namespace App\Jobs;

use App\Services\Channels\ChannelOrigin;
use App\Services\Channels\DispatchBlocked;
use App\Services\Nexo;
use App\Services\Realtime;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class InstagramProfile implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 120;

    public function __construct(public string $unit, public string $protocol, public string $binding) {}

    public function uniqueId(): string
    {
        return $this->binding;
    }

    public function handle(): void
    {
        $n = new Nexo($this->unit);
        $key = 'ig-profile:'.$this->binding;
        if (! config('nexo.dispatch') || Cache::has($key)) {
            return;
        }
        $n->company();
        $p = $n->table('atendimento_protocolos')->where(['id' => $this->protocol, 'channel_binding' => $this->binding, 'channel_type' => 'instagram'])->first();
        if (! $p) {
            return;
        }
        try {
            [$channel,$remote] = ChannelOrigin::resolve($n, $p);
            $token = $channel->config()['token'] ?? null;
            if (! $channel->usable() || ! $token || ! ctype_digit($remote)) {
                return;
            }
            Cache::put($key, [], now()->addMinutes(15));
            $res = Http::withoutRedirecting()->timeout(6)->withToken($token)->get('https://graph.instagram.com/v25.0/'.$remote, ['fields' => 'name,username']);
            if (! $res->successful() || (string) $res->json('id') !== $remote) {
                return;
            }
            $username = $res->json('username');
            $name = $res->json('name');
            $data = ['username' => is_string($username) && preg_match('/^[a-zA-Z0-9_.]{1,30}$/D', $username) ? $username : null, 'name' => is_string($name) ? mb_substr(trim($name), 0, 80) : null];
            Cache::put($key, $data, now()->addDay());
            Realtime::changed($this->unit);
        } catch (DispatchBlocked|ConnectionException) {
            return;
        }
    }
}
