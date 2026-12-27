<?php

namespace App\Http\Controllers;

use App\Services\BusinessCode;
use App\Services\CampaignAudience;
use App\Services\CampaignOrigin;
use App\Services\CampaignRouting;
use App\Services\Distribution;
use App\Services\Marketing;
use App\Services\Nexo;
use App\Services\ServiceClock;
use App\Services\TemplateRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class CampaignController
{
    public function __invoke(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $user = $r->attributes->get('actor');
        $admin = (bool) $user->dono;
        $services = $n->table('wa_setores');
        if (! $admin) {
            abort_unless($n->grants($user->id)->contains('painel_supervisor') && ($n->settings('itwan_agent_'.$user->id)['enabled'] ?? true), 403);
            $policy = (new Distribution($n))->policy($user->id);
            if (! empty($policy['services'])) {
                $services->whereIn('id', $policy['services']);
            }
            abort_if(! empty($policy['accounts']), 403, 'Campanhas gerais exigem acesso às linhas da unidade.');
            $services->whereIn('id', $n->table('wa_setor_membros')->where('user_id', $user->id)->select('setor_id'));
        }
        $services = $services->orderBy('nome')->get(['id', 'nome'])->map(function ($s) use ($n) {
            $s->active = $n->settings('nx_service_'.$s->id)['active'] ?? true;

            return $s;
        });
        $service = $r->input('service') ?: $services->first()?->id;
        if ($service !== null) {
            abort_unless(is_string($service) && $services->containsStrict('id', $service), 403);
        }
        $marketing = new Marketing($n);
        $routing = new CampaignRouting($n, $services->pluck('id')->all());
        if ($r->isMethod('POST')) {
            $r->validate(['unit' => 'required|string', 'action' => 'required|string', 'id' => 'nullable|string|max:100']);

            abort_unless($r->unit === $n->unit, 409);
            if (in_array($r->action, ['sourcePage', 'previewAudience', 'acceptAudience', 'mergeAudience'], true)) {
                abort_unless($service && $r->service === $service, 403);
                $audience = new CampaignAudience($n, $service, $user->id);
                if ($r->action === 'sourcePage') {
                    $sources = new SourcesController;
                    $c = $sources->source($n, (string) $r->connector);
                    $destination = ($c['service'] ?? '') ?: $n->table('wa_setores')->where('nome', $c['type'] === 'cvcrm' ? 'Comercial' : 'Relacionamento')->value('id');
                    abort_unless($destination === $service && ! $r->filled('demo'), 403);
                    $r->merge(['forCampaign' => true]);

                    return $sources->preview($r);
                }
                if ($r->action === 'previewAudience') {
                    return $audience->preview($r);
                }

                return DB::transaction(function () use ($n, $r, $admin, $audience) {
                    DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
                    if ($r->action === 'mergeAudience') {
                        abort_unless($admin, 403);

                        return $audience->merge($r);
                    }

                    return $audience->accept($r);
                });
            }

            return DB::transaction(function () use ($r, $marketing, $n, $admin, $user, $service, $routing) {
                DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();

                return $this->change($r, $marketing, $admin, $user->id, $service, $routing);
            });
        }
        $data = ['unit' => $n->unit, 'company' => $n->company()->nome, 'campaigns' => $n->table('nx_campaigns')->orderBy('name')->get()];
        if ($r->boolean('catalog')) {
            return $data;
        }
        $overview = $r->boolean('overview');
        $batches = $n->table('marketing_batches')->whereIn('service', $services->pluck('id'))->orderByDesc('changed');
        if (! $overview) {
            $batches->where('service', $service);
        }
        if ($r->filled('batch')) {
            $batches->where('id', $r->query('batch'));
        }
        if ($r->filled('export')) {
            $batch = $batches->where('id', $r->query('export'))->firstOrFail();
            abort_unless(json_decode($batch->draft, true)['exportLog'] ?? false, 403);

            return ['unit' => $n->unit, 'rows' => CampaignOrigin::trace($n, $batch->id)];
        }
        $page = max(1, min(100000, $r->integer('page', 1)));
        $people = $overview || ! $service ? collect() : $marketing->audience($service, null, null, $page, mb_substr((string) $r->query('q', $r->query('code', '')), 0, 120));
        $more = $people->count() > 100;
        $people = $people->take(100);
        if ($r->boolean('directory')) {
            return ['people' => $people->values(), 'more' => $more];
        }
        if ($r->boolean('form') && ! $r->filled('batch')) {
            $batches->whereRaw('1=0');
        }
        $connectors = collect($n->settings('itwan_connectors'))->filter(fn ($c) => in_array($c['type'] ?? '', ['cvcrm', 'sienge']) && ($c['active'] ?? true) && ((($c['service'] ?? '') ?: $services->firstWhere('nome', $c['type'] === 'cvcrm' ? 'Comercial' : 'Relacionamento')?->id) === $service))->map(fn ($c) => array_intersect_key($c, array_flip(['id', 'name', 'type'])))->values();
        $rows = [];
        foreach ($batches->get() as $batch) {
            $d = json_decode($batch->draft, true);
            $sends = $n->table('painel_envios')->where('lote', $batch->id)->get(['contato', 'status']);
            $answers = $n->table('marketing_receipts')->where('batch', $batch->id)->whereNotNull('answered')->get()->keyBy('contact');
            $counts = $sends->groupBy('status')->map(fn ($group, $status) => ['status' => $status, 'total' => $group->count()])->values();
            $targets = collect($d['targets'] ?? []);
            if (! $overview) {
                $people = $people->union($marketing->audience($service, null, $targets->pluck('id')->all()));
                $d['columns'] = $n->table('recipient_data')->where('batch', $batch->id)->get()->filter(fn ($v) => $people->has($v->contact))->mapWithKeys(fn ($v) => [$v->contact => json_decode(Crypt::decryptString($v->payload), true)]);
            } else {
                unset($d['names']);
            }
            $open = ! empty($d['skipOpen']) && ! $overview ? $marketing->openContacts() : collect();
            $planned = $targets->sum('copies');
            $contacts = $targets->count();
            $grouped = $sends->groupBy('contato');
            $d['targets'] = $overview ? [] : $targets->filter(fn ($t) => $people->has($t['id']))->values()->map(function ($t) use ($grouped, $open, $answers, $d, $batch, $people) {
                $id = $t['id'];

                return ['id' => $id, 'code' => $people->get($id)['code'], 'copies' => $t['copies'], 'statuses' => $grouped->get($id, collect())->pluck('status'),
                    'skipped' => ! empty($d['skipOpen']) && ($batch->state === 'rascunho' ? $open->has($id) : ! $grouped->has($id)),
                    'reply' => $answers->get($id)->reply ?? null];
            });
            $state = $batch->state;
            if (in_array($state, ['agendada', 'pausada']) && $sends->count() && ! $sends->whereIn('status', ['agendado', 'enfileirado', 'processando'])->count()) {
                $state = 'concluída';
            }
            $rows[] = ['response_flow_id' => $batch->response_flow_id, 'fallback_service_id' => $batch->fallback_service_id, 'funnel' => CampaignOrigin::funnel($n, $batch->id), 'id' => $batch->id, 'service' => $batch->service, 'title' => $batch->title, 'revision' => (int) $batch->revision, 'changed' => $batch->changed,
                'draft' => $d, 'state' => $state, 'total' => $sends->count(), 'answered' => $answers->count(), 'counts' => $counts, 'contacts' => $contacts, 'planned' => $planned,
                'ended' => $n->table('nx_batch_end')->where('batch', $batch->id)->value('ended')];
        }

        return $data + ['responseFlows' => $routing->options(), 'fallbackServices' => $services->where('active', true)->values(), 'limit' => config('nexo.audience_limit'), 'connectors' => $connectors, 'more' => $more, 'attribution' => $admin ? CampaignOrigin::overview($n) : null, 'service' => $service ?? '', 'services' => $services, 'batches' => $rows, 'people' => ($r->filled('code') ? $people->whereStrict('code', (string) BusinessCode::parse($r->query('code'))) : $people)->values(), 'numbers' => $marketing->numbers(),
            'projects' => $n->table('estate_projects')->get(['id', 'name']), 'shifts' => $n->settings('itwan_work_hours'), 'dispatch' => (config('nexo.dispatch') && config('nexo.campaigns'))];
    }

    private function change(Request $r, Marketing $m, bool $admin, string $actor, ?string $service, CampaignRouting $routing): array
    {
        $n = $m->n;
        $action = $r->input('action');
        $hasRoute = $r->hasAny(['response_flow_id', 'fallback_service_id']);
        abort_if($hasRoute && $action !== 'save', 422, 'Configure a resposta somente no rascunho do disparo.');
        $id = $r->input('id');
        if (in_array($action, ['createCampaign', 'editCampaign'])) {
            abort_unless($admin, 403);
            $row = $r->validate(['name' => 'required|string|max:150', 'description' => 'nullable|string|max:1500']);
            $row['description'] ??= '';
            if ($action === 'editCampaign') {
                $old = $n->table('nx_campaigns')->where('id', $id)->firstOrFail();
                abort_unless($old->name === $r->input('previous.name') && ($old->description ?: null) === $r->input('previous.description'), 409);
            } else {
                $id = Nexo::id('camp');
            }
            abort_if($n->table('nx_campaigns')->where('name', $row['name'])->where('id', '<>', $id)->exists(), 409, 'Campanha já cadastrada.');
            $n->put('nx_campaigns', ['id' => $id], $row);

            return ['id' => $id, 'message' => 'Campanha salva.'];
        }
        abort_unless($service && $service === $r->input('service'), 422);
        $people = collect();
        if ($action === 'consent') {
            $people = $m->audience($service, $r->filled('code') ? BusinessCode::resolve($n, 'contacts', (string) $r->input('code')) : (string) $r->input('contact'));
        }
        if ($action === 'consent') {
            $r->validate(['contact' => 'required_without:code|string', 'allowed' => 'required|boolean', 'source' => 'required|string|min:3|max:160']);
            $p = $r->filled('code') ? $people->whereStrict('code', (string) BusinessCode::parse($r->input('code')))->first() : $people->get($r->input('contact'));
            abort_unless($p && $p['phone'] === $r->input('phone'), 403);
            abort_if($r->boolean('allowed') && ($p['consent']['allowed'] ?? null) === 0 && (! $admin || $p['consent']['changed'] !== $r->input('previous')), 409);
            $m->record($p['phone'], $r->boolean('allowed'), $r->input('source'), $actor);

            return ['message' => 'Preferência registrada.'];
        }
        $batch = $id ? $n->table('marketing_batches')->where(['id' => $id, 'service' => $service])->lockForUpdate()->firstOrFail() : null;
        if ($batch) {
            abort_unless((int) $batch->revision === $r->input('revision'), 409, 'Atualize o agendamento.');
        }
        $row = ['changed' => Nexo::now(), 'revision' => 1 + ($batch->revision ?? 0)];
        $limit = config('nexo.audience_limit');
        if ($action === 'save') {
            abort_if($r->has('ids') && $r->has('codes'), 422);
            $list = $r->input('ids', $r->input('codes', []));
            abort_unless(is_array($list) && array_is_list($list) && count($list) <= $limit && count(array_filter($list, fn ($v) => is_string($v) || is_int($v))) === count($list) && count(array_unique($list)) === count($list), 422, 'Lista inválida ou duplicada.');
            $keys = $list;
            if ($r->has('codes')) {
                $keys = [];
                foreach (array_chunk(array_map(fn ($code) => BusinessCode::parse($code), $list), 800) as $block) {
                    $keys = array_merge($keys, $n->table('contacts')->whereIn('code', $block)->pluck('id')->all());
                }
            }
            $people = $m->audience($service, null, $keys);
            abort_if($batch && $batch->state !== 'rascunho', 409);
            $route = $hasRoute
                ? $r->validate(['response_flow_id' => 'present|nullable|string|max:220', 'fallback_service_id' => 'present|nullable|string|max:220'])
                : ['response_flow_id' => $batch?->response_flow_id, 'fallback_service_id' => $batch?->fallback_service_id];
            $routing->validate($route['response_flow_id'], $route['fallback_service_id']);
            $row += $route;
            $d = $r->validate(['title' => 'required|string|max:150', 'campaign' => 'required|string', 'body' => 'required|string|max:4000',
                'date' => 'nullable|date', 'skipOpen' => 'required|boolean', 'duplicate' => 'required|in:keep,skip,reject',
                'codes' => 'array|max:5000|prohibits:ids',  'ids' => 'array|max:5000',  'copies' => 'array',
                'names' => 'array', 'mapping' => 'array|list|max:512', 'mapping.*' => 'nullable|string|max:50', 'import' => 'nullable|string|max:100', 'buttons' => 'array|max:10', 'buttons.*' => 'string|max:200',
                'values' => 'array|list', 'values.*' => 'nullable|string|max:1024', 'model' => 'nullable|string|max:512', 'footer' => 'nullable|string|max:60', 'media' => 'nullable|string|max:64'] +
                array_fill_keys(['notify', 'exportLog', 'updateName', 'personalized', 'byCode'], 'boolean') +
                array_fill_keys(['kind', 'number', 'header', 'origin', 'stage', 'project', 'file', 'shift'], 'nullable|string|max:255'));
            abort_unless($n->table('nx_campaigns')->where('id', $d['campaign'])->exists(), 422);
            $d['native'] = true;
            $d['targets'] = [];
            $d['values'] ??= [];
            $d['buttons'] ??= [];
            if (isset($d['codes'])) {
                $map = $people->keyBy('code');
                $names = $copies = [];
                foreach ($d['codes'] as $value) {
                    $code = BusinessCode::parse($value);
                    $person = $map->get($code);
                    abort_unless($person, 422, 'Código fora do público deste serviço.');
                    $key = $person['id'];
                    $d['ids'][] = $key;
                    if (isset($d['names'][$code])) {
                        $names[$key] = $d['names'][$code];
                    }
                    if (isset($d['copies'][$code])) {
                        $copies[$key] = $d['copies'][$code];
                    }
                }
                $d['names'] = $names;
                $d['copies'] = $copies;
                unset($d['codes']);
            }
            $columns = $r->input('columns', []);
            $limitFields = $d['ids'] ?? [];
            abort_unless(is_array($columns) && ! array_diff(array_keys($d['names'] ?? []), $limitFields) && ! array_diff(array_keys($d['copies'] ?? []), $limitFields), 422);
            abort_if(count($columns) > $limit, 422);
            foreach ($d['names'] ?? [] as $name) {
                abort_unless(is_string($name) && mb_strlen($name) <= 200, 422);
            }
            foreach ($d['copies'] ?? [] as $amount) {
                abort_unless(is_int($amount) && $amount >= 1 && $amount <= 20, 422);
            }
            foreach ($d['mapping'] ?? [] as $idx => $col) {
                if ($col !== null && $col !== '') {
                    abort_unless(array_key_exists($idx, $d['values']), 422);
                    $d['values'][$idx] = '['.$col.']';
                }
            }
            $id = $id ?: Nexo::id('batch');
            if (! empty($d['import'])) {
                $event = $n->table('audience_events')->where(['id' => $d['import'], 'campaign' => $d['campaign'], 'service' => $service])->first();
                abort_unless($event && ($event->batch === $id || (! $event->batch && $event->actor === $actor)), 409);
                $n->table('audience_events')->where('id', $event->id)->update(['batch' => $id]);
            }
            $stored = [];
            $seen = [];
            foreach ($d['ids'] ?? [] as $key) {
                $fields = $columns[$key] ?? [];
                abort_unless(is_array($fields) && count($fields) <= 40 && ! array_filter($fields, fn ($v) => $v !== null && (! is_string($v) || mb_strlen($v) > 200)), 422);
                TemplateRules::recipient($d, $fields);
                if ($fields) {
                    $stored[] = ['batch' => $id, 'contact' => $key, 'payload' => Crypt::encryptString(json_encode($fields, JSON_THROW_ON_ERROR))];
                }
                $p = $people->get($key);
                abort_unless($m->eligible($p, $d), 409, 'Revise o público e as autorizações.');
                $canonical = Marketing::phone($p['phone']);
                abort_if(isset($seen[$canonical]), 422, 'Dois cadastros apontam para o mesmo telefone. Revise os duplicados.');
                $seen[$canonical] = true;
                $copies = (int) ($d['copies'][$key] ?? 1);
                abort_if($copies > 1 && $d['duplicate'] === 'reject', 422);
                $d['targets'][] = ['id' => $key, 'phone' => $p['phone'], 'copies' => $d['duplicate'] === 'keep' ? $copies : 1];
            }
            unset($d['ids'],$d['copies']);
            abort_if(array_sum(array_column($d['targets'], 'copies')) > $limit, 422, 'Limite de mensagens excedido.');
            $n->table('recipient_data')->where('batch', $id)->delete();
            CampaignAudience::bulk($n, 'recipient_data', $stored);
            $row += ['title' => $d['title'], 'author' => $actor, 'service' => $service, 'state' => 'rascunho', 'draft' => json_encode($d, JSON_THROW_ON_ERROR)];
        } else {
            abort_unless($batch, 404);
            $d = json_decode($batch->draft, true);
            $sends = $n->table('painel_envios')->where('lote', $id);
            if ($action === 'approve' && $batch->state === 'rascunho') {
                abort_unless($admin && $r->boolean('confirm'), 403);
                $routing->validate($batch->response_flow_id, $batch->fallback_service_id);
                abort_unless((config('nexo.dispatch') && config('nexo.campaigns')), 409, 'Envios externos desativados neste ambiente.');
                abort_unless(! empty($d['number']) && ! empty($d['model']), 422, 'Selecione uma linha com HSM de marketing aprovado para agendar.');
                abort_unless(! empty($d['date']) && strtotime($d['date']) > now()->timestamp, 422, 'Escolha uma data e hora futuras.');
                abort_unless($n->settings('nx_service_'.$service)['active'] ?? true, 422, 'Serviço inativo. Escolha um serviço ativo.');
                abort_unless($n->table('nx_campaigns')->where('id', $d['campaign'] ?? '')->exists(), 409, 'Campanha indisponível nesta conta.');
                // A closed but valid shift may be scheduled for later.
                (new ServiceClock($n))->campaignOpen($d['shift'] ?? null);
                $m->template($d);
                $project = empty($d['project']) ? '' : (string) $n->table('estate_projects')->where('id', $d['project'])->value('name');
                $planned = array_sum(array_column($d['targets'], 'copies'));
                abort_unless($planned > 0 && $planned <= $limit && $planned === $r->input('confirmCopies'), 409);
                $people = $m->audience($service, null, array_column($d['targets'], 'id'));
                $open = $d['skipOpen'] ? $m->openContacts() : collect();
                $columns = $n->table('recipient_data')->where('batch', $id)->pluck('payload', 'contact');
                $targets = $sendRows = [];
                $count = 0;
                foreach ($d['targets'] as $t) {
                    $p = $people->get($t['id']);
                    abort_unless($m->eligible($p, $d) && $p['phone'] === ($t['phone'] ?? null), 409, 'Revise os destinatários.');
                    if ($d['skipOpen'] && $open->has($t['id'])) {
                        continue;
                    }
                    $name = (! empty($d['updateName']) ? ($d['names'][$p['id']] ?? null) : null) ?: $p['name'];
                    $fields = $columns->has($t['id']) ? json_decode(Crypt::decryptString($columns[$t['id']]), true) : [];
                    TemplateRules::personalized(TemplateRules::recipient($d, $fields), (string) $name, $project);
                    if (! empty($d['updateName']) && $p['name'] !== $name) {
                        $n->table('contacts')->where('id', $p['id'])->update(['name' => $name]);
                    }
                    $targets[] = ['batch' => $id, 'contact' => $t['id'], 'phone' => $p['phone']];
                    for ($i = 0; $i < $t['copies']; $i++) {
                        $sendRows[] = ['id' => Nexo::id('hsm'), 'lote' => $id, 'setor' => $service, 'contato' => $t['id'], 'numero' => $d['number'],
                            'autor' => $actor, 'modelo' => $d['model'], 'data' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime($d['date'])), 'status' => 'agendado'];
                        $count++;
                    }
                }
                CampaignAudience::bulk($n, 'marketing_targets', $targets);
                CampaignAudience::bulk($n, 'painel_envios', $sendRows);
                abort_unless($count, 409, 'Todos os contatos foram excluídos pela regra de atendimento aberto.');
                $row += ['state' => 'agendada', 'approved_by' => $actor];
            } elseif ($action === 'pause' && $batch->state === 'agendada') {
                $sends->where('status', 'enfileirado')->update(['status' => 'agendado', 'queue_token' => null, 'lease_until' => null]);
                $row['state'] = 'pausada';
            } elseif ($action === 'resume' && $admin && $r->boolean('confirm') && $batch->state === 'pausada') {
                $row['state'] = 'agendada';
            } elseif ($action === 'cancel' && $r->boolean('confirm') && in_array($batch->state, ['rascunho', 'agendada', 'pausada'])) {
                $sends->whereIn('status', ['agendado', 'enfileirado'])->update(['status' => 'cancelado', 'queue_token' => null, 'lease_until' => null]);
                $row['state'] = 'cancelada';
            } elseif ($action === 'reopen' && $admin && in_array($batch->state, ['agendada', 'pausada'])) {
                abort_if((clone $sends)->where('status', '<>', 'agendado')->exists(), 409);
                $sends->delete();
                $n->table('marketing_targets')->where('batch', $id)->delete();
                $row += ['state' => 'rascunho', 'approved_by' => null];
            } else {
                abort(409, 'Operação indisponível.');
            }
        }
        $n->put('marketing_batches', ['id' => $id], $row);

        return ['id' => $id, 'message' => 'Agendamento atualizado.'];
    }
}
