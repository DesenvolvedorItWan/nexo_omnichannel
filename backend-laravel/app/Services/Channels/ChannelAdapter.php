<?php

namespace App\Services\Channels;

use App\Services\Nexo;
use Illuminate\Http\Request;

interface ChannelAdapter
{
    public function receive(Nexo $n, Request $r, ?string $connector = null);

    public function capabilities(): array;

    public function ready(Channel $channel): bool;

    public function verifyWebhook(Channel $channel, Request $request): void;

    /** @return iterable<InboundMessage> */
    public function normalize(Channel $channel, array $payload): iterable;

    public function send(Nexo $n, OutboundMessage $message): string;
}
