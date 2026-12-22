<?php

namespace App\Services\Channels;

use App\Services\Nexo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class MessageScope
{
    // Only fully unbound legacy messages may inherit a protocol's origin.
    private static function matching(Nexo $n): Builder
    {
        $wrap = DB::connection()->getQueryGrammar()->wrap(...);
        $json = $wrap('m.meta_json');
        $valid = "CASE WHEN ISJSON($json) = 1 THEN $json ELSE N'{}' END";
        $type = $wrap('p.channel_type');
        $id = $wrap('p.channel_id');

        return DB::table('nexo_messages as m')
            ->join('nexo_atendimento_protocolos as p', fn ($j) => $j->on('p.scope_id', '=', 'm.scope_id')->on('p.id', '=', 'm.protocolo_id')->on('p.contact_id', '=', 'm.contact_id'))
            ->where('m.scope_id', $n->unit)
            ->where(fn ($q) => $q->where(fn ($bound) => $bound->whereColumn('m.channel_id', 'p.channel_id')->whereColumn('m.channel_type', 'p.channel_type')->whereColumn('m.channel_binding', 'p.channel_binding'))
                ->orWhere(fn ($legacy) => $legacy->whereNull('m.channel_id')->whereNull('m.channel_type')->whereNull('m.channel_binding')
                    ->whereRaw("($type IS NULL OR COALESCE(LOWER(JSON_VALUE($valid, '$.canal')) COLLATE Latin1_General_100_BIN2, $type) = $type)")
                    ->whereRaw("($id IS NULL OR COALESCE(JSON_VALUE($valid, '$.numeroId') COLLATE Latin1_General_100_BIN2, $id) = $id)")));
    }

    public static function history(Nexo $n, string $contact): Builder
    {
        return self::matching($n)->where('m.contact_id', $contact)->select('m.*');
    }

    // Keep the timeline on the server. The list only needs one preview per visible protocol.
    public static function summaries(Nexo $n, Builder $contacts, string $user)
    {
        return self::previewQuery($n, $contacts, $user)->get()->keyBy('protocolo_id');
    }

    public static function previewQuery(Nexo $n, Builder $contacts, string $user): Builder
    {
        $source = self::matching($n)
            ->whereNull('p.encerrado_em')->whereIn('m.contact_id', (clone $contacts)->select('id'))
            ->leftJoin('nexo_painel_leitura as l', fn ($j) => $j->on('l.scope_id', '=', 'm.scope_id')
                ->on('l.protocolo', '=', 'm.protocolo_id')->where('l.usuario', $user))
            ->select(['m.protocolo_id', 'm.id', 'm.sender', 'm.created_at', 'm.body', 'l.ultima']);
        $order = 'PARTITION BY protocolo_id ORDER BY created_at DESC, id DESC';
        $ranked = DB::query()->fromSub($source, 'visible_messages')
            ->selectRaw("protocolo_id, sender, LEFT(body,160) AS preview,
                ROW_NUMBER() OVER ($order) AS position,
                MAX(CASE WHEN sender = 'client' THEN created_at END) OVER (PARTITION BY protocolo_id) AS incoming,
                MAX(CASE WHEN sender = 'human' THEN 1 ELSE 0 END) OVER (PARTITION BY protocolo_id) AS replied,
                MIN(CASE WHEN id = ultima AND sender = 'client' THEN 0 ELSE 1 END) OVER ($order ROWS UNBOUNDED PRECEDING) AS after_marker");
        $counted = DB::query()->fromSub($ranked, 'ranked_messages')
            ->selectRaw("*, SUM(CASE WHEN sender = 'client' THEN after_marker ELSE 0 END) OVER (PARTITION BY protocolo_id) AS unread");

        return DB::query()->fromSub($counted, 'previews')->where('position', 1);
    }
}
