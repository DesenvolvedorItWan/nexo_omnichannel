<?php

namespace App\Services\Channels;

final readonly class OutboundMessage
{
    public function __construct(public Channel $channel, public string $recipient, public string $body, public ?string $agent = null, public array $meta = [], public ?array $template = null, public ?object $row = null) {}
}
