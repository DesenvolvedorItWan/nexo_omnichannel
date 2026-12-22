<?php

namespace App\Jobs;

use App\Services\Channels\Delivery;
use App\Services\Channels\Outbound;
use App\Services\Nexo;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendReply implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public ?string $channelId = null;

    public function __construct(public string $unit, public string $message, ?string $channelId = null)
    {
        $this->channelId = $channelId;
    }

    public function handle(): void
    {
        if ((new Outbound(new Nexo($this->unit)))->process($this->message, $this->channelId) === false) {
            $this->fail(new \RuntimeException('Falha de envio registrada no NEXO.'));
        }
    }

    public function failed(\Throwable $error): void
    {
        Delivery::interrupted(new Nexo($this->unit), 'reply', $this->message, $error);
    }
}
