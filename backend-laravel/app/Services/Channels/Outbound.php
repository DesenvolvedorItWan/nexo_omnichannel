<?php

namespace App\Services\Channels;

use App\Jobs\SendUtility;
use App\Services\Media;
use App\Services\Nexo;
use Illuminate\Support\Facades\DB;

final class Outbound
{
    public function __construct(private Nexo $n) {}

    public function enqueue(string $contact, string $protocol, string $body, string $sender, ?string $name, array $extra): string
    {
        $n = $this->n;

        return DB::transaction(function () use ($n, $contact, $protocol, $body, $sender, $name, $extra) {
            $p = $n->table('atendimento_protocolos')->where(['id' => $protocol, 'contact_id' => $contact])->lockForUpdate()->first();
            abort_unless($p, 409);
            try {
                [$channel,$remote] = ChannelOrigin::resolve($n, $p);
            } catch (DispatchBlocked $e) {
                abort(409, $e->getMessage());
            }
            $web = $channel->type === 'webchat';
            if ($sender === 'human' && ! $web) {
                abort_unless(config('nexo.dispatch'), 409, 'Envio externo desabilitado.');
                abort_unless($this->openWindow($p), 409, 'Janela de atendimento encerrada.');
            }
            if ($channel->type === 'instagram' && isset($extra['media'])) {
                abort_unless(in_array($extra['kind'] ?? '', ['image', 'audio', 'video'], true) && str_starts_with(config('nexo.origin'), 'https://'), 422, 'Instagram exige mídia compatível e URL pública HTTPS.');
            }
            $id = Nexo::id('msg');
            $meta = ['canal' => $channel->label(), 'numeroId' => $channel->id, 'sent' => false, 'state' => 'queued'] + $extra;
            $row = ChannelOrigin::fields($channel, $remote) + ['origin_send_id' => $p->origin_send_id, 'attribution' => $p->origin_send_id ? 'inherited' : null, 'id' => $id, 'contact_id' => $contact, 'protocolo_id' => $protocol, 'sender' => $sender, 'agent_name' => $name, 'body' => $body, 'created_at' => Nexo::now(), 'delivery_status' => 'queued', 'meta_json' => json_encode($meta, JSON_THROW_ON_ERROR)];
            if (isset($extra['media'])) {
                Media::bind($n, $extra, (object) $row, 'agent');
            }
            if ($web) {
                $delivery = new Delivery($n, 'reply', $id, $channel->type, $channel->id);
                abort_unless($delivery->claim() === ClaimResult::Acquired, 409);
                $delivery->transmit(new OutboundMessage($channel, $remote, $body, $name, $meta, null, (object) $row));
            } else {
                $n->add('messages', $row);
                if (config('nexo.dispatch')) {
                    ReplyOutbox::stage($n, $id);
                    $line = $channel->id;
                    DB::afterCommit(fn () => ReplyOutbox::publish($n, $id, $line));
                } else {
                    $delivery = new Delivery($n, 'reply', $id, $channel->type, $channel->id);
                    if ($delivery->claim() === ClaimResult::Acquired) {
                        $delivery->failure(new DispatchBlocked('Envio externo desabilitado.'));
                    }
                }
            }

            return $id;
        });
    }

    public function openWindow(object $p): bool
    {
        $last = $this->n->table('messages')->where(['contact_id' => $p->contact_id, 'channel_binding' => $p->channel_binding, 'sender' => 'client'])->max('created_at');

        return $last && strtotime($last) > time() - 86400;
    }

    public function approvedTemplate(object $p, string $name): array
    {
        $line = (new ChannelCatalog($this->n))->lines()->firstWhere('id', $p->channel_id);
        if ($p->channel_type !== 'whatsapp' || ! $line?->ativo || ! SendUtility::models($this->n, $line)->containsStrict($name)) {
            throw new DispatchBlocked('Modelo de utilidade indisponível nesta linha.');
        }

        return ['name' => $name, 'language' => ['code' => 'pt_BR']];
    }

    public function process(string $id, ?string $expected): ?bool
    {
        $n = $this->n;
        $msg = $n->table('messages')->where('id', $id)->first();
        if (! $msg) {
            return null;
        }
        $meta = json_decode($msg->meta_json, true, flags: JSON_THROW_ON_ERROR);
        if (($msg->delivery_status ?? $meta['state'] ?? null) !== 'queued' || $msg->sender === 'client') {
            return null;
        }
        $delivery = new Delivery($n, 'reply', $id, $msg->channel_type, $msg->channel_id);
        if ($delivery->claim() !== ClaimResult::Acquired) {
            return null;
        }
        try {
            $expires = $n->table('reply_outbox')->where('message_id', $id)->value('expires');
            if ($expires !== null && $expires <= now()->timestamp) {
                throw new DispatchBlocked('Tempo de envio da resposta expirado.');
            }
            $n->company();
            $p = $n->table('atendimento_protocolos')->where(['id' => $msg->protocolo_id, 'contact_id' => $msg->contact_id])->first();
            if (! $p || ! $msg->channel_id || ($expected !== null && $expected !== $msg->channel_id)
                || ! in_array($msg->channel_type, ['whatsapp', 'instagram'], true)
                || $msg->channel_id !== $p->channel_id || $msg->channel_type !== $p->channel_type || $msg->channel_binding !== $p->channel_binding) {
                throw new DispatchBlocked('Canal da mensagem não corresponde ao atendimento.');
            }
            [$channel,$remote] = ChannelOrigin::resolve($n, $p);
            if (($meta['canal'] ?? null) !== $channel->label() || ($meta['numeroId'] ?? null) !== $channel->id) {
                throw new DispatchBlocked('Origem divergente na fila.');
            }
            if (! config('nexo.dispatch')) {
                throw new DispatchBlocked('Envio externo desabilitado.');
            }
            $template = isset($meta['flow_hsm']) && $msg->sender === 'ai' ? $this->approvedTemplate($p, $meta['flow_hsm']) : null;
            if (! $template && ! $this->openWindow($p)) {
                throw new DispatchBlocked('Janela de atendimento encerrada.');
            }
            if (isset($meta['media']) && ! Media::matches($n, $msg, $meta['media'])) {
                throw new DispatchBlocked('Anexo divergente.');
            }
            $outbound = new OutboundMessage($channel, $remote, $msg->body, $msg->agent_name, $meta, $template);
        } catch (\Throwable $e) {
            $delivery->failure($e);
            if (! $e instanceof DispatchBlocked) {
                throw $e;
            }

            return null;
        }

        return $delivery->transmit($outbound) !== null;
    }
}
