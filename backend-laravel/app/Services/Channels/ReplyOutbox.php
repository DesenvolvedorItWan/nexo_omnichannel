<?php

namespace App\Services\Channels;

use App\Jobs\SendReply;
use App\Services\Nexo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

final class ReplyOutbox
{
    // Only new, explicitly authorized messages enter the outbox. Never replay old history.
    public static function stage(Nexo $n, string $id): void
    {
        $now = now()->timestamp;
        $n->add('reply_outbox', ['message_id' => $id, 'available' => $now + 180, 'expires' => $now + 900]);
    }

    public static function publish(Nexo $n, string $id, string $line): void
    {
        try {
            Queue::pushOn('replies', new SendReply($n->unit, $id, $line));
        } catch (Throwable $e) {
            // The SQL commit is final. Do not invite a second submission by the agent.
            Log::error('nexo.reply.publish_failed', ['type' => $e::class, 'trace' => hash('sha256', $n->unit.':'.$id)]);
        }
    }

    public static function complete(Nexo $n, string $id): void
    {
        $n->table('reply_outbox')->where('message_id', $id)->delete();
    }

    public static function recover(): void
    {
        $now = now()->timestamp;
        $rows = DB::table('nexo_reply_outbox')->where('available', '<=', $now)->orderBy('available')->orderBy('seq')->limit(100)->get();
        foreach ($rows as $row) {
            try {
                if (! DB::table('nexo_reply_outbox')->where('seq', $row->seq)->where('available', '<=', $now)->update(['available' => $now + 180])) {
                    continue;
                }
                $n = new Nexo($row->scope_id);
                $id = $row->message_id;
                $msg = $n->table('messages')->where('id', $id)->first();
                if (! $msg) {
                    self::complete($n, $id);

                    continue;
                }
                $attempt = $n->table('send_attempts')->where(['kind' => 'reply', 'local_id' => $id])->first();
                $delivery = new Delivery($n, 'reply', $id, $msg->channel_type, $msg->channel_id);
                if ($attempt) {
                    if ($attempt->external_message_id) {
                        $delivery->syncReply($attempt->external_message_id);
                    } elseif ($attempt->status === 'queued') {
                        if ($n->table('send_attempts')->where(['kind' => 'reply', 'local_id' => $id])->whereRaw('updated_at < DATEADD(second,-180,GETUTCDATE())')->exists()) {
                            Delivery::interrupted($n, 'reply', $id, new \RuntimeException('Resultado incerto.'));
                        }
                    } else {
                        self::complete($n, $id);
                    }

                    continue;
                }
                if ($msg->delivery_status !== 'queued' || $msg->external_message_id || $msg->sender === 'client') {
                    self::complete($n, $id);

                    continue;
                }
                if (! config('nexo.dispatch') || $row->expires <= $now) {
                    if ($delivery->claim() === ClaimResult::Acquired) {
                        $delivery->failure(new DispatchBlocked('Recuperação expirada ou envio desativado.'));
                    }

                    continue;
                }
                self::publish($n, $id, $msg->channel_id);
            } catch (Throwable $e) {
                Log::error('nexo.reply.recovery_failed', ['seq' => $row->seq, 'type' => $e::class]);
            }
        }
    }
}
