<?php

namespace App\Services\Channels;

final readonly class InboundMessage
{
    public function __construct(public Channel $channel, public string $remote, public string $externalId, public string $body, public string $name = '', public array $meta = [], public array $downloads = [])
    {
        abort_if($remote === '' || $externalId === '' || mb_strlen($externalId) > 320, 422);
    }
}
