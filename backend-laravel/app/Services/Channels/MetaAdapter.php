<?php

namespace App\Services\Channels;

use Illuminate\Http\Request;

abstract class MetaAdapter implements ChannelAdapter
{
    public function ready(Channel $channel): bool
    {
        $cfg = $channel->config();

        return ! empty($cfg['token']) && ! empty($cfg['appSecret']) && ! empty($cfg['verifyToken']);
    }

    public function verifyWebhook(Channel $channel, Request $request): void
    {
        abort_unless($channel->active(), 403);
        $cfg = $channel->config();
        if ($request->isMethod('GET')) {
            self::verifyChallenge($request, $cfg['verifyToken'] ?? null);

            return;
        }
        self::signature($request, $cfg['appSecret'] ?? null);
    }

    public static function verifyChallenge(Request $request, ?string $expected): void
    {
        $token = $request->query('hub_verify_token');
        abort_unless($request->query('hub_mode') === 'subscribe' && is_string($token)
            && $expected && hash_equals($expected, $token), 403);
    }

    public static function signature(Request $request, ?string $secret): void
    {
        abort_unless($secret && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret),
            $request->header('X-Hub-Signature-256', '')), 403);
    }
}
