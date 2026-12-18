<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pusher\Pusher;
use Throwable;

final class Realtime
{
    private static function channel(string $unit): string
    {
        return 'private-desk-'.hash_hmac('sha256', $unit, config('app.key'));
    }

    private static function client(): Pusher
    {
        $a = config('reverb.apps.apps.0');

        return new Pusher($a['key'], $a['secret'], $a['app_id'], $a['options'] + ['timeout' => 2]);
    }

    public function ticket(Request $r): array
    {
        if (! config('nexo.realtime')) {
            return ['enabled' => false];
        }
        $channel = self::channel($r->attributes->get('nexo')->unit);
        $a = config('reverb.apps.apps.0');
        if ($r->filled('socket_id')) {
            $r->validate(['socket_id' => 'required|string|max:64|regex:/^\d+\.\d+$/D']);

            return json_decode(self::client()->authorizeChannel($channel, $r->input('socket_id')), true);
        }

        return ['enabled' => true, 'channel' => $channel, 'key' => $a['key'], 'url' => config('nexo.ws')];
    }

    public static function changed(string $unit): void
    {
        if (! config('nexo.realtime')) {
            return;
        }
        DB::afterCommit(function () use ($unit) {
            try {
                self::client()->trigger(self::channel($unit), 'refresh', ['v' => 1]);
            } catch (Throwable $e) {
                logger()->warning('Reverb indisponível. Painel em atualização periódica.', ['type' => $e::class]);
            }
        });
    }
}
