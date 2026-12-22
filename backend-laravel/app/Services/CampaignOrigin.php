<?php

namespace App\Services;

use App\Services\Channels\Channel;
use App\Services\Channels\ChannelOrigin;
use Illuminate\Support\Facades\DB;

final class CampaignOrigin
{
    public static function capture(Nexo $n, object $item, object $batch, array $draft, Channel $channel, string $phone, string $template): void
    {
        $hours = filter_var(config('nexo.attribution_hours'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 720]]);
        abort_unless($hours && $channel->scope === $n->unit && $channel->id === $item->numero, 409, 'Janela ou canal de campanha inválido.');
        $time = now()->timestamp;
        $n->add('campaign_sends', [
            'send_id' => $item->id, 'campaign_id' => $draft['campaign'], 'batch_id' => $batch->id,
            'campaign_name' => $n->table('nx_campaigns')->where('id', $draft['campaign'])->value('name') ?? $draft['campaign'],
            'batch_name' => $batch->title, 'template_name' => $template,
            'channel_binding' => ChannelOrigin::fields($channel, $phone)['channel_binding'],
            'started_at' => $time, 'expires_at' => $time + $hours * 3600,
        ]);
    }

    // Delivery owns the external ID and the monotonic status. Never join by contact.
    private static function sends(Nexo $n)
    {
        return DB::table('nexo_campaign_sends as s')
            ->join('nexo_send_attempts as a', fn ($j) => $j->on('a.scope_id', '=', 's.scope_id')->on('a.local_id', '=', 's.send_id'))
            ->where('s.scope_id', $n->unit)->where('a.kind', 'template')->where('a.channel_type', 'whatsapp')
            ->whereNotNull('a.external_message_id')
            ->select('s.*', 'a.external_message_id', 'a.channel_id', 'a.status');
    }

    public static function decide(Nexo $n, array $origin, array $meta, string $id, string $phone): array
    {
        $ts = $meta['providerAt'] ?? null;
        $at = (is_string($ts) || is_int($ts)) && preg_match('/^\d{1,10}$/D', (string) $ts) ? (int) $ts : null;
        $decision = fn ($reason, $send = null) => ['attribution' => $reason, 'origin_send_id' => $send, 'provider_at' => $at];
        if (! $at || $at > now()->timestamp + 60) {
            return $decision('invalid_time');
        }
        if (! in_array($meta['mediaType'] ?? '', ['text', 'button', 'interactive', 'audio', 'image', 'video', 'sticker', 'document', 'location', 'contacts', 'order'], true)) {
            return $decision('unsupported');
        }
        if (! empty($meta['ad'])) {
            return $decision('referral');
        }
        $line = $origin['channel_id'];
        $q = self::sends($n)->where('s.channel_binding', $origin['channel_binding'])->where('a.channel_id', $line);
        $ref = $meta['replyTo'] ?? null;
        if (! is_string($ref) || $ref === '' || strlen($ref) > 320) {
            $count = $q->where('s.started_at', '<=', $at)->where('s.expires_at', '>', $at)->whereIn('a.status', ['sent', 'delivered', 'read'])->limit(2)->get()->count();

            return $decision($count > 1 ? 'ambiguous' : ($count ? 'missing_context' : 'organic'));
        }
        $rows = $q->where('a.external_message_id', $ref)->limit(2)->get();
        if ($rows->isEmpty()) {
            return $decision('unknown_context');
        }
        $r = $rows->first();
        if ($rows->count() !== 1 || $n->table('send_attempts')->where(['channel_id' => $line, 'channel_type' => 'whatsapp', 'external_message_id' => $ref])->count() !== 1) {
            return $decision('ambiguous');
        }
        if ($r->external_message_id !== $ref || $r->channel_id !== $line || ! in_array($r->status, ['sent', 'delivered', 'read'], true)) {
            return $decision('unconfirmed');
        }
        if (isset($meta['contextTemplate']) && $meta['contextTemplate'] !== $r->template_name) {
            return $decision('template_mismatch');
        }
        if ($at < $r->started_at || $at >= $r->expires_at) {
            return $decision('outside_window');
        }
        $n->table('marketing_receipts')->where(['number' => $line, 'message' => $ref, 'phone' => $phone, 'batch' => $r->batch_id])->whereNull('answered')->update(['reply' => $id, 'answered' => Nexo::now()]);

        return $decision('direct', $r->send_id);
    }

    public static function labels(Nexo $n, $messages): array
    {
        $labels = [];
        foreach ($messages->pluck('origin_send_id')->filter()->unique()->chunk(500) as $ids) {
            foreach (self::sends($n)->whereIn('s.send_id', $ids)->get() as $r) {
                $labels[$r->send_id] = ['campaignId' => $r->campaign_id, 'campaign' => $r->campaign_name, 'batch' => $r->batch_name, 'template' => $r->template_name, 'send' => $r->send_id];
            }
        }

        return $labels;
    }

    public static function trace(Nexo $n, string $batch)
    {
        return self::sends($n)->where('s.batch_id', $batch)
            ->join('nexo_messages as m', fn ($j) => $j->on('m.scope_id', '=', 's.scope_id')->on('m.origin_send_id', '=', 's.send_id')->on('m.channel_binding', '=', 's.channel_binding'))
            ->join('nexo_atendimento_protocolos as p', fn ($j) => $j->on('p.scope_id', '=', 'm.scope_id')->on('p.id', '=', 'm.protocolo_id')->on('p.contact_id', '=', 'm.contact_id'))
            ->join('nexo_contacts as c', fn ($j) => $j->on('c.scope_id', '=', 'p.scope_id')->on('c.id', '=', 'p.contact_id'))
            ->where('m.attribution', 'direct')->where('m.sender', 'client')
            ->select('s.campaign_id', 's.batch_id', 's.send_id', 's.template_name', 's.started_at', 's.expires_at', 'a.channel_id', 'a.external_message_id as hsm_id', 'a.status',
                'm.external_message_id as reply_id', 'm.provider_at', 'm.created_at', 'p.code as protocolCode', 'c.code as contactCode', 's.campaign_name', 's.batch_name', 'p.origin_send_id as opening', 'p.encerrado_em', 'p.resultado')
            ->orderBy('m.created_at')->get()->map(function ($row) {
                $row->protocolCode = (string) $row->protocolCode;
                $row->contactCode = (string) $row->contactCode;
                $row->opened_by_send = $row->opening === $row->send_id;
                if (! $row->opened_by_send) {
                    $row->resultado = $row->encerrado_em = null;
                }
                unset($row->opening);

                return $row;
            });
    }

    public static function funnel(Nexo $n, string $batch): array
    {
        $q = self::sends($n)->where('s.batch_id', $batch);
        $ids = (clone $q)->select('s.send_id');
        $states = $q->select('a.status', DB::raw('COUNT(*) AS total'))->groupBy('a.status')->pluck('total', 'status')->map(fn ($v) => (int) $v);
        $read = $states['read'] ?? 0;
        $delivered = $read + ($states['delivered'] ?? 0);
        $sent = $delivered + ($states['sent'] ?? 0);
        $responses = $n->table('messages')->whereIn('origin_send_id', $ids)->where(['sender' => 'client', 'attribution' => 'direct'])->selectRaw('COUNT(*) AS total, COUNT(DISTINCT origin_send_id) AS answered')->first();
        $answered = (int) $responses->answered;
        $tickets = $n->table('atendimento_protocolos')->whereIn('origin_send_id', $ids)->get(['origin_send_id', 'encerrado_em', 'resultado']);
        $closed = $tickets->whereNotNull('encerrado_em');

        return ['sent' => $sent, 'delivered' => $delivered, 'read' => $read, 'responses' => (int) $responses->total, 'answeredSends' => $answered,
            'opened' => $tickets->count(), 'active' => $tickets->count() - $closed->count(), 'closed' => $closed->count(),
            'outcomes' => $closed->countBy(fn ($p) => $p->resultado ?: 'Sem classificação')->map(fn ($total, $name) => compact('name', 'total'))->values(),
            'responseRate' => $sent ? round(100 * $answered / $sent, 1) : null,
            'conversionRate' => $sent ? round(100 * $tickets->pluck('origin_send_id')->unique()->count() / $sent, 1) : null];
    }

    public static function overview(Nexo $n): array
    {
        $counts = $n->table('messages')->where(['channel_type' => 'whatsapp', 'sender' => 'client'])->whereNotNull('attribution')
            ->select('attribution', DB::raw('COUNT(*) AS total'))->groupBy('attribution')->pluck('total', 'attribution');
        $total = $counts->sum();
        $direct = (int) $counts->pull('direct', 0);
        $tickets = $n->table('atendimento_protocolos')->whereNotNull('attribution')->whereNull('origin_send_id');

        return ['attributed' => $direct, 'unattributed' => $total - $direct, 'reasons' => $counts, 'rate' => $total ? round(100 * $direct / $total, 1) : null,
            'opened' => $tickets->count(), 'closed' => $tickets->whereNotNull('encerrado_em')->count()];
    }
}
