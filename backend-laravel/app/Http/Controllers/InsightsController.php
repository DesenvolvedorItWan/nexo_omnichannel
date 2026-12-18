<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InsightsController
{
    public const QUESTION = 'Como você avalia este atendimento? Responda NOTA 1 (muito insatisfeito) a NOTA 5 (muito satisfeito) em até 24 horas.';

    public function __invoke(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $actor = $r->attributes->get('actor');
        if ($r->isMethod('POST')) {
            abort_unless($actor->dono, 403);
            $r->validate(['enabled' => 'required|boolean', 'unit' => 'required|string']);
            $n->save('nexo_survey', $r->boolean('enabled'));

            return ['enabled' => $r->boolean('enabled')];
        }
        $r->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after_or_equal:from']);
        $from = CarbonImmutable::parse($r->query('from'), 'America/Belem');
        $to = CarbonImmutable::parse($r->query('to'), 'America/Belem')->addDay();
        abort_if($from->diffInDays($to) > 366, 422, 'Selecione até 366 dias.');
        $services = $n->table('wa_setores')->pluck('nome', 'id');
        if (! $actor->dono) {
            abort_unless($n->grants($actor->id)->contains('painel_supervisor') && ($n->settings('itwan_agent_'.$actor->id)['enabled'] ?? true), 403);
            $services = $services->only($n->table('wa_setor_membros')->where('user_id', $actor->id)->pluck('setor_id')->all());
        }
        $first = $n->table('messages')->where('sender', 'human')->selectRaw('protocolo_id, min(created_at) as reply_at')->groupBy('protocolo_id');
        $records = DB::table('nexo_atendimento_protocolos as p')->where('p.scope_id', $n->unit)
            ->leftJoin('nexo_service_results as s', fn ($j) => $j->on('s.scope_id', '=', 'p.scope_id')->on('s.protocol', '=', 'p.id'))
            ->leftJoinSub($first, 'm', 'm.protocolo_id', '=', 'p.id')
            ->where('p.encerrado_em', '>=', $from->utc()->format('Y-m-d\TH:i:s.v\Z'))->where('p.encerrado_em', '<', $to->utc()->format('Y-m-d\TH:i:s.v\Z'))
            ->when(! $actor->dono, fn ($q) => $q->whereIn('s.service', $services->keys()))
            ->get(['p.aberto_em', 'p.encerrado_em', 'p.resultado', 's.service', 's.invited', 's.score', 'm.reply_at'])->groupBy('service');
        if ($actor->dono && $records->has('')) {
            $services->put('', 'Sem serviço registrado');
        }
        $rows = [];
        foreach ($services as $id => $nome) {
            $items = $records->get($id, collect());
            $avg = function ($field) use ($items) {
                $value = $items->filter(fn ($p) => $p->$field)->avg(fn ($p) => max(0, strtotime($p->$field) - strtotime($p->aberto_em)));

                return $value === null ? null : (int) round($value);
            };
            $scores = $items->whereNotNull('score');
            $rows[] = ['id' => $id ?: null, 'nome' => $nome, 'closed' => $items->count(), 'resolved' => $items->where('resultado', 'resolvido')->count(),
                'duration' => $avg('encerrado_em'), 'first' => $avg('reply_at'), 'replied' => $items->whereNotNull('reply_at')->count(),
                'invited' => $items->whereNotNull('invited')->count(), 'answered' => $scores->count(), 'satisfied' => $scores->where('score', '>=', 4)->count(), 'low' => $scores->where('score', '<=', 2)->count()];
        }

        return ['rows' => $rows, 'unit' => $n->unit, 'question' => self::QUESTION, 'enabled' => $n->settings('nexo_survey', false)];
    }
}
