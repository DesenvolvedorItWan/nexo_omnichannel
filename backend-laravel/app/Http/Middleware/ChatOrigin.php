<?php

namespace App\Http\Middleware;

use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\WebchatAdapter;
use App\Services\Nexo;
use Closure;
use Illuminate\Http\Request;

final class ChatOrigin
{
    public function handle(Request $r, Closure $next)
    {
        $unit = $r->query('u');
        if (is_string($unit) && preg_match('/^[\w-]{1,96}$/D', $unit)) {
            $ch = (new ChannelCatalog(new Nexo($unit)))->find('webchat', $r->route('connector'));
            if ($ch && $ch->adapter instanceof WebchatAdapter) {
                // Set CORS before throttle. Invalid origins must still consume their IP budget.
                $r->attributes->set('webchat_cors', $ch->adapter->cors($ch, $r));
            }
        }

        return $next($r);
    }
}
