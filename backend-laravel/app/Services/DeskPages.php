<?php

namespace App\Services;

use App\Services\Channels\MessageScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class DeskPages
{
    public static function page(Request $r, Nexo $n, $contacts, ?string $uid = null): array
    {
        $r->validate(['page' => 'integer|min:1|max:1000000', 'size' => 'integer|min:1|max:100', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'q' => 'nullable|string|max:150', 'status' => 'nullable|string|max:50', 'channel' => 'nullable|string|max:50', 'service' => 'nullable|string|max:200', 'agent' => 'nullable|string|max:200', 'campaign' => 'nullable|string|max:200', 'focus' => 'nullable|string|max:200']);
        $size = $r->integer('size', 50);
        $page = $r->integer('page', 1);
        $people = ! $uid && $r->boolean('contacts');
        $q = DB::query()->fromSub((clone $contacts)->select(['id', 'name', 'phone', 'setor_id', 'atendente_id', 'atendente_nome', 'last_message_at', 'code', 'dossier_json']), 'c');
        $wrap = DB::connection()->getQueryGrammar()->wrap(...);
        $search = trim((string) $r->input('q'));
        $searchable = ['c.name', 'c.phone', 'c.code'];
        $counts = [];
        if (! $people) {
            $q->join('nexo_atendimento_protocolos as p', fn ($j) => $j->on('p.contact_id', '=', 'c.id')->where('p.scope_id', $n->unit))
                ->leftJoin('nexo_painel_estado as e', fn ($j) => $j->on('e.protocolo', '=', 'p.id')->on('e.scope_id', '=', 'p.scope_id'));
            if ($uid) {
                $q->whereNull('p.encerrado_em');
                $pending = $wrap('e.pendente');
                $owner = $wrap('c.atendente_id');
                $counts = (array) (clone $q)->selectRaw("COUNT(CASE WHEN $pending=1 THEN 1 END) AS pending,COUNT(CASE WHEN COALESCE($pending,0)=0 AND $owner IS NULL THEN 1 END) AS waiting")->first();
            }
            if ($r->filled('protocolCode') || (! $uid && $r->filled('code'))) {
                $q->where('p.code', BusinessCode::parse($r->input('protocolCode', $r->input('code'))));
            }
            if ($r->filled('channel')) {
                $q->where('p.channel_type', strtolower($r->input('channel')));
            }
            if ($r->filled('service')) {
                if ($uid) {
                    $q->where('c.setor_id', $r->input('service'));
                } else {
                    $ids = $n->table('wa_setores')->where('nome', $r->input('service'))->select('id');
                    $q->where(fn ($f) => $f->where(fn ($a) => $a->whereNull('p.encerrado_em')->whereIn('c.setor_id', $ids))->orWhere(fn ($a) => $a->whereNotNull('p.encerrado_em')->whereIn('p.id', $n->table('service_results')->whereIn('service', $ids)->select('protocol'))));
                }
            }
            if ($r->filled('agent')) {
                $who = $r->input('agent');
                if ($uid) {
                    $q->where('c.atendente_id', $who);
                } else {
                    $q->where(fn ($f) => $f->where(fn ($a) => $a->whereNull('p.encerrado_em')->where('c.atendente_nome', $who))->orWhere(fn ($a) => $a->whereNotNull('p.encerrado_em')->whereIn('p.encerrado_por', DB::table('nexo_auth_users')->where('name', $who)->select('id'))));
                }
            }
            if ($r->filled('campaign')) {
                $campaign = $r->input('campaign');
                if (in_array($campaign, ['none', '__none'])) {
                    $q->whereNull('p.origin_send_id');
                } else {
                    $q->whereIn('p.origin_send_id', $n->table('campaign_sends')->where($uid ? 'campaign_id' : 'campaign_name', $campaign)->select('send_id'));
                }
            }
            $clock = new ServiceClock($n);
            foreach (['from', 'to'] as $key) {
                if ($r->filled($key)) {
                    $date = CarbonImmutable::parse($r->input($key), $clock->zone)->startOfDay();
                    $q->where('p.aberto_em', $key === 'from' ? '>=' : '<', ($key === 'to' ? $date->addDay() : $date)->utc()->format('Y-m-d\TH:i:s.v\Z'));
                }
            }
            $searchable[] = 'p.code';
            $active = fn ($f) => $f->whereNull('e.pendente')->orWhere('e.pendente', 0);
            $status = $r->input('status');
            if ($uid) {
                $area = $r->input('area');
                if ($area === 'mine' && $status !== 'queue') {
                    $q->where('c.atendente_id', $uid);
                }
                if ($area === 'pending') {
                    $q->where('e.pendente', 1);
                }
                if ($area === 'queue') {
                    $q->whereNull('c.atendente_id')->where($active);
                }
                if ($area === 'mine' && $status !== 'pending') {
                    $q->where($active);
                }
            }
            if ($r->input('scope') === 'closed' || $status === 'Fechado') {
                $q->whereNotNull('p.encerrado_em');
            } elseif ($r->input('scope') === 'open' || in_array($status, ['Pendente', 'Na fila', 'Em atendimento', 'Aberto'])) {
                $q->whereNull('p.encerrado_em');
            }
            if (in_array($status, ['pending', 'Pendente'])) {
                $q->where('e.pendente', 1);
            }
            if (in_array($status, ['queue', 'Na fila', 'Aberto'])) {
                $q->whereNull('c.atendente_id')->where($active);
                if ($status === 'Na fila') {
                    $q->whereNotNull('c.setor_id');
                }
                if ($status === 'Aberto') {
                    $q->whereNull('c.setor_id');
                }
            }
            if (in_array($status, ['assigned', 'Em atendimento'])) {
                $q->whereNotNull('c.atendente_id')->where($active);
            }
            if ($uid && in_array($status, ['waiting', 'unread', 'late'])) {
                $previews = MessageScope::previewQuery($n, $contacts, $uid);
                $q->leftJoinSub($previews, 'preview', 'preview.protocolo_id', '=', 'p.id');
                if ($status === 'waiting') {
                    $q->where('preview.sender', 'client');
                }
                if ($status === 'unread') {
                    $q->where('preview.unread', '>', 0);
                }
                if ($status === 'late') {
                    $q->where(fn ($a) => $a->whereNull('preview.replied')->orWhere('preview.replied', 0));
                }
            }
        } elseif ($r->filled('classification')) {
            $json = $wrap('c.dossier_json');
            $q->whereRaw("JSON_VALUE(CASE WHEN ISJSON($json)=1 THEN $json ELSE '{}' END,'$.classificacao')=?", [$r->input('classification')]);
        }
        if ($search !== '') {
            $needle = '%'.str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $search).'%';
            $q->where(function ($f) use ($searchable, $needle, $n, $people) {
                foreach ($searchable as $col) {
                    $f->orWhere($col, 'like', $needle);
                }
                if (! $people) {
                    $f->orWhereIn('p.origin_send_id', $n->table('campaign_sends')->where('campaign_name', 'like', $needle)->select('send_id'));
                }
            });
        }
        $cols = $people ? ['c.id'] : ['c.id', 'p.id as protocol', 'p.aberto_em', 'c.setor_id'];
        if ($people) {
            $q->orderBy('c.code');
        } elseif ($uid) {
            $q->orderBy('c.last_message_at', $r->input('sort') === 'oldest' ? 'asc' : 'desc')->orderByDesc('p.code');
        } else {
            $q->orderByDesc('p.aberto_em')->orderByDesc('p.code');
        }
        $q->orderBy('c.id');
        if ($uid && $status === 'late') {
            $rules = [];
            $total = 0;
            $rows = collect();
            foreach ($q->select($cols)->cursor() as $row) {
                $rules[$row->setor_id] ??= $n->settings('nx_service_'.$row->setor_id);
                if (! $clock->sla($rules[$row->setor_id], $row->aberto_em)['late']) {
                    continue;
                }
                if ($total++ >= ($page - 1) * $size && $rows->count() < $size) {
                    $rows->push($row);
                }
            }
        } else {
            $total = (clone $q)->count();
            $rows = $q->forPage($page, $size)->get($cols);
        }

        return [compact('total', 'size', 'page', 'counts'), $rows];
    }
}
