<?php

namespace App\Jobs;

use App\Services\Channels\ChannelCatalog;
use App\Services\Nexo;
use App\Services\Realtime;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

final class SendReply implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $unit, public string $message) {}

    public function handle(): void
    {
        $n = new Nexo($this->unit);
        $n->company();
        $q = $n->table('messages')->where('id', $this->message);
        $msg = $q->first();
        if (! $msg) {
            return;
        }
        $meta = json_decode($msg->meta_json, true);
        if (($meta['state'] ?? null) !== 'queued') {
            return;
        }
        $meta['state'] = 'review';
        if (! (clone $q)->where('meta_json', $msg->meta_json)->update(['meta_json' => json_encode($meta)])) {
            return;
        }
        try {
            abort_unless(config('nexo.dispatch'), 409);
            $c = $n->table('contacts')->where('id', $msg->contact_id)->first();
            $last = $n->table('messages')->where(['contact_id' => $c->id, 'sender' => 'client'])->max('created_at');
            abort_unless($last && strtotime($last) > time() - 86400, 409);
            $catalog = new ChannelCatalog($n);
            $instagram = $meta['canal'] === 'Instagram';
            $line = $instagram ? $n->table('nx_social')->where('contact', $c->id)->value('connector') : $c->wa_numero_id;
            $channel = $catalog->find($instagram ? 'instagram' : 'whatsapp', (string) $line);
            abort_unless($channel && $channel->active(), 409);
            $id = $channel->adapter->send($n, $channel, $c, $msg, $meta);
            abort_unless($id, 502);
            $meta['waId'] = $id;
            $meta['sent'] = true;
            $meta['state'] = 'accepted';
        } catch (Throwable) {
            if (isset($channel)) {
                $catalog->record($channel, 'last_error_at');
            }
            $meta['reason'] = 'Entrega não confirmada. Confira o canal antes de reenviar.';
        }
        $q->update(['meta_json' => json_encode($meta)]);
        Realtime::changed($n->unit);
    }
}
