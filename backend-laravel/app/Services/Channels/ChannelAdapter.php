<?php

namespace App\Services\Channels;

use App\Services\Nexo;
use Illuminate\Http\Request;

interface ChannelAdapter
{
    public function capabilities(): array;

    public function ready(Channel $channel): bool;

    public function verifyWebhook(Channel $channel, Request $request): void;

    /** Tuplas para Inbox::accept, sem o nome do canal e o identificador local. */
    public function normalize(Channel $channel, array $payload): iterable;

    public function send(Nexo $n, Channel $channel, object $contact, object $message, array $meta): string;
}
