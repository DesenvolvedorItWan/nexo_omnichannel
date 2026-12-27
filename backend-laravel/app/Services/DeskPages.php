<?php

namespace App\Services;

use App\Services\Channels\MessageScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class DeskPages
{
    // Prime the SQL plan and pages after a deployment without opening a session,
    // changing presence or storing the result in a shared application cache.
    public static function warm(Nexo $n): int
    {
        $member = $n->table('wa_setor_membros')->orderBy('user_id')->orderBy('setor_id')->first();
        if (! $member) {
            return 0;
        }
        $uid = $member->user_id;
        $contacts = $n->table('contacts')->whereIn('setor_id', [$member->setor_id])
            ->where(fn ($q) => $q->whereNull('atendente_id')->orWhere('atendente_id', $uid));
        [, $rows] = self::page(Request::create('/api/conversas/painel', 'GET'), $n, $contacts, $uid);
        [$visible] = self::snapshot($n, $contacts, $rows->pluck('id'));
        if ($visible->isNotEmpty()) {
            MessageScope::pageSummaries($n, $visible->pluck('id')->all(), $uid);
        }

        return $visible->count();
    }

    // Reapply the permission predicate to the page and optional focus. Recheck
    // the open protocol after pagination. Never expose a replacement's preview.
    public static function snapshot(Nexo $n, Builder $authorized, Collection $ids): array
    {
        if ($ids->isEmpty()) {
            return [collect(), collect(), collect(), collect()];
        }
        $keys = DB::query()->fromRaw("OPENJSON(?) WITH ([contact] nvarchar(220) '$') AS page_ids", [json_encode($ids->values(), JSON_THROW_ON_ERROR)])
            ->selectRaw('contact COLLATE Latin1_General_100_BIN2');
        $visible = (clone $authorized)->whereIn('id', $keys)
            ->select(['id', 'name', 'phone', 'wa_numero_id', 'setor_id', 'atendente_id', 'atendente_nome', 'atendente_em', 'last_message_at', 'finalizada_em', 'code'])
            ->selectSub($n->table('atendimento_protocolos')->select('id')->whereColumn('contact_id', 'nexo_contacts.id')
                ->whereNull('encerrado_em')->orderByDesc('code')->limit(1), 'active_protocol');
        $contacts = $visible->get()->filter(fn ($c) => $c->active_protocol !== null)
            ->sortBy(fn ($c) => $ids->search($c->id, true))->values();
        $open = $n->table('atendimento_protocolos')->whereIn('id', $contacts->pluck('active_protocol'))->whereNull('encerrado_em')
            ->get(['id', 'contact_id', 'aberto_em', 'code', 'channel_id', 'channel_type', 'channel_binding', 'origin_send_id'])->keyBy('contact_id');
        $contacts = $contacts->filter(fn ($c) => $open->get($c->id)?->id === $c->active_protocol)->values();
        $states = $n->table('painel_estado')->whereIn('protocolo', $open->pluck('id'))->get(['protocolo', 'pendente', 'categoria', 'classificacao'])->keyBy('protocolo');
        $legacy = $open->whereNull('channel_id')->pluck('contact_id');
        $social = $legacy->isEmpty() ? collect() : $n->table('nx_social')->whereIn('contact', $legacy)->get(['contact', 'connector'])->keyBy('contact');

        return [$contacts, $open, $states, $social];
    }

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
        $unfiltered = null;
        if (! $people) {
            $q->join('nexo_atendimento_protocolos as p', fn ($j) => $j->on('p.contact_id', '=', 'c.id')->where('p.scope_id', $n->unit))
                ->leftJoin('nexo_painel_estado as e', fn ($j) => $j->on('e.protocolo', '=', 'p.id')->on('e.scope_id', '=', 'p.scope_id'));
            if ($uid) {
                $q->whereNull('p.encerrado_em');
                $pending = $wrap('e.pendente');
                $owner = $wrap('c.atendente_id');
                $unfiltered = count($q->wheres);
                $counter = (clone $q)->selectRaw("COUNT(*) AS matches_total, COUNT(CASE WHEN $pending=1 THEN 1 END) AS pending,COUNT(CASE WHEN COALESCE($pending,0)=0 AND $owner IS NULL THEN 1 END) AS waiting");
                // Keep small, frequent queue counts from consuming parallel workers during a login burst.
                $counts = (array) DB::selectOne($counter->toSql().' OPTION (MAXDOP 1, MAX_GRANT_PERCENT=0.5)', $counter->getBindings());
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
                    self::lateFilter($q, $n, $clock);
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
        $cols = ($people || $uid) ? ['c.id'] : ['c.id', 'p.id as protocol', 'p.aberto_em', 'c.setor_id'];
        if ($people) {
            $q->orderBy('c.code');
        } elseif ($uid) {
            $q->orderBy('c.last_message_at', $r->input('sort') === 'oldest' ? 'asc' : 'desc')->orderByDesc('p.code');
        } else {
            $q->orderByDesc('p.aberto_em')->orderByDesc('p.code');
        }
        $q->orderBy('c.id');
        $total = $unfiltered !== null && $unfiltered === count($q->wheres)
            ? (int) $counts['matches_total'] : (clone $q)->count();
        unset($counts['matches_total']);
        $query = $q->forPage($page, $size)->select($cols);
        $rows = $uid ? collect(DB::select($query->toSql().' OPTION (MAX_GRANT_PERCENT=0.5)', $query->getBindings())) : $query->get();

        return [compact('total', 'size', 'page', 'counts'), $rows];
    }

    private static function lateFilter(Builder $q, Nexo $n, ServiceClock $clock): void
    {
        $ids = $n->table('wa_setores')->pluck('id')
            ->merge($n->table('settings')->where('key', 'like', 'nx[_]service[_]%')->pluck('key')->filter(fn ($key) => is_string($key) && str_starts_with($key, 'nx_service_'))->map(fn ($key) => substr($key, strlen('nx_service_'))))
            ->filter(fn ($id) => is_string($id) && $id !== '')->unique()->values()->all();
        $cache = [];
        $known = [];
        foreach ($ids as $id) {
            $rule = $n->settings('nx_service_'.$id);
            $key = json_encode([$rule['shift'] ?? null, $rule['target'] ?? null]);
            $cache[$key] ??= $clock->lateCutoff($rule);
            $known[] = [$id, $cache[$key]];
        }
        $default = $clock->lateCutoff([]);
        $q->where(function ($where) use ($ids, $known, $default) {
            $first = true;
            $add = static function ($callback) use ($where, &$first) {
                $first ? $where->where($callback) : $where->orWhere($callback);
                $first = false;
            };
            foreach ($known as [$id, $cutoff]) {
                if ($cutoff === null) {
                    continue;
                }
                $add(fn ($row) => $row->where('c.setor_id', $id)->where('p.aberto_em', '<', self::lateThreshold($cutoff)));
            }
            if ($default !== null) {
                $add(function ($row) use ($ids, $default) {
                    if ($ids) {
                        $row->where(fn ($unknown) => $unknown->whereNull('c.setor_id')->orWhereNotIn('c.setor_id', $ids));
                    }
                    $row->where('p.aberto_em', '<', self::lateThreshold($default));
                });
            }
            if ($first) {
                $where->whereRaw('1=0');
            }
        });
    }

    private static function lateThreshold(int $epoch): string
    {
        return CarbonImmutable::createFromTimestampUTC($epoch + 1)->format('Y-m-d\TH:i:s.v\Z');
    }
}
