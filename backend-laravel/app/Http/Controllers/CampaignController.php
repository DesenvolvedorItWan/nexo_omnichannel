<?php

namespace App\Http\Controllers;

use App\Services\Marketing;
use App\Services\Nexo;
use Illuminate\Http\Request;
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
        if ($r->isMethod('POST')) {
            $r->validate(['unit' => 'required|string', 'action' => 'required|string', 'id' => 'nullable|string|max:100']);

            return DB::transaction(function () use ($r, $marketing, $n, $admin, $user, $service) {
                DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();

                return $this->change($r, $marketing, $admin, $user->id, $service);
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
            $ids = $n->table('marketing_receipts')->where('batch', $batch->id)->whereNotNull('answered')->pluck('reply');

            return ['unit' => $n->unit, 'rows' => $n->table('messages')->whereIn('id', $ids)->get(['protocolo_id', 'created_at'])];
        }
        $people = $overview || ! $service ? collect() : $marketing->audience($service);
        $rows = [];
        foreach ($batches->get() as $batch) {
            $d = json_decode($batch->draft, true);
            $sends = $n->table('painel_envios')->where('lote', $batch->id)->get(['contato', 'status']);
            $answers = $n->table('marketing_receipts')->where('batch', $batch->id)->whereNotNull('answered')->get()->keyBy('contact');
            $counts = $sends->groupBy('status')->map(fn ($group, $status) => ['status' => $status, 'total' => $group->count()])->values();
            $targets = collect($d['targets'] ?? []);
            $planned = $targets->sum('copies');
            $contacts = $targets->count();
            $grouped = $sends->groupBy('contato');
            $d['targets'] = $overview ? [] : $targets->filter(fn ($t) => $people->has($t['id']))->values()->map(function ($t) use ($grouped, $marketing, $answers, $d, $batch) {
                $id = $t['id'];

                return ['id' => $id, 'copies' => $t['copies'], 'statuses' => $grouped->get($id, collect())->pluck('status'),
                    'skipped' => ! empty($d['skipOpen']) && ($batch->state === 'rascunho' ? $marketing->open($id) : ! $grouped->has($id)),
                    'reply' => $answers->get($id)->reply ?? null];
            });
            $state = $batch->state;
            if (in_array($state, ['agendada', 'pausada']) && $sends->count() && ! $sends->whereIn('status', ['agendado', 'processando'])->count()) {
                $state = 'concluída';
            }
            $rows[] = ['id' => $batch->id, 'service' => $batch->service, 'title' => $batch->title, 'revision' => (int) $batch->revision, 'changed' => $batch->changed,
                'draft' => $d, 'state' => $state, 'total' => $sends->count(), 'answered' => $answers->count(), 'counts' => $counts, 'contacts' => $contacts, 'planned' => $planned,
                'ended' => $n->table('nx_batch_end')->where('batch', $batch->id)->value('ended')];
        }

        return $data + ['service' => $service ?? '', 'services' => $services, 'batches' => $rows, 'people' => $people->values(), 'numbers' => $marketing->numbers(),
            'projects' => $n->table('estate_projects')->get(['id', 'name']), 'shifts' => $n->settings('itwan_work_hours'), 'dispatch' => (config('nexo.dispatch') && config('nexo.campaigns'))];
    }

    private function change(Request $r, Marketing $m, bool $admin, string $actor, ?string $service): array
    {
        $n = $m->n;
        $action = $r->input('action');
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
        $people = $m->audience($service);
        if ($action === 'consent') {
            $r->validate(['contact' => 'required|string', 'allowed' => 'required|boolean', 'source' => 'required|string|min:3|max:160']);
            $p = $people->get($r->input('contact'));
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
        if ($action === 'save') {
            abort_if($batch && $batch->state !== 'rascunho', 409);
            $d = $r->validate(['title' => 'required|string|max:150', 'campaign' => 'required|string', 'body' => 'required|string|max:4000',
                'date' => 'nullable|date', 'skipOpen' => 'required|boolean', 'duplicate' => 'required|in:keep,skip,reject',
                'ids' => 'array|max:5000', 'ids.*' => 'string|distinct', 'copies' => 'array', 'copies.*' => 'integer|min:1|max:20',
                'names' => 'array', 'names.*' => 'nullable|string|max:200', 'buttons' => 'array|max:10', 'buttons.*' => 'string|max:200',
                'values' => 'array|max:100', 'values.*' => 'nullable|string|max:1024', 'media' => 'nullable|url:https|max:2048'] +
                array_fill_keys(['notify', 'exportLog', 'updateName', 'personalized', 'byCode'], 'boolean') +
                array_fill_keys(['kind', 'model', 'number', 'header', 'origin', 'stage', 'project', 'file', 'shift'], 'nullable|string|max:255'));
            abort_unless($n->table('nx_campaigns')->where('id', $d['campaign'])->exists(), 422);
            $d['native'] = true;
            $d['targets'] = [];
            $d['values'] ??= [];
            $d['buttons'] ??= [];
            foreach ($d['ids'] ?? [] as $key) {
                $p = $people->get($key);
                abort_unless($m->eligible($p, $d), 409, 'Revise o público e as autorizações.');
                $copies = (int) ($d['copies'][$key] ?? 1);
                abort_if($copies > 1 && $d['duplicate'] === 'reject', 422);
                $d['targets'][] = ['id' => $key, 'phone' => $p['phone'], 'copies' => $d['duplicate'] === 'keep' ? $copies : 1];
            }
            unset($d['ids'],$d['copies']);
            $id = $id ?: Nexo::id('batch');
            $row += ['title' => $d['title'], 'author' => $actor, 'service' => $service, 'state' => 'rascunho', 'draft' => json_encode($d, JSON_THROW_ON_ERROR)];
        } else {
            abort_unless($batch, 404);
            $d = json_decode($batch->draft, true);
            $sends = $n->table('painel_envios')->where('lote', $id);
            if ($action === 'approve' && $batch->state === 'rascunho') {
                abort_unless($admin && $r->boolean('confirm'), 403);
                abort_unless((config('nexo.dispatch') && config('nexo.campaigns')), 409, 'Envios externos desativados neste ambiente.');
                abort_unless(! empty($d['date']) && strtotime($d['date']) > time() && ! empty($d['number']) && ! empty($d['model']) && ($n->settings('nx_service_'.$service)['active'] ?? true), 422);
                $m->template($d);
                $planned = array_sum(array_column($d['targets'], 'copies'));
                abort_unless($planned > 0 && $planned <= 5000 && $planned === $r->input('confirmCopies'), 409);
                $count = 0;
                foreach ($d['targets'] as $t) {
                    $p = $people->get($t['id']);
                    abort_unless($m->eligible($p, $d) && $p['phone'] === ($t['phone'] ?? null), 409, 'Revise os destinatários.');
                    if ($d['skipOpen'] && $m->open($t['id'])) {
                        continue;
                    }
                    $n->add('marketing_targets', ['batch' => $id, 'contact' => $t['id'], 'phone' => $p['phone']]);
                    for ($i = 0; $i < $t['copies']; $i++) {
                        $n->add('painel_envios', ['id' => Nexo::id('hsm'), 'lote' => $id, 'setor' => $service, 'contato' => $t['id'], 'numero' => $d['number'],
                            'autor' => $actor, 'modelo' => $d['model'], 'data' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime($d['date'])), 'status' => 'agendado']);
                        $count++;
                    }
                }
                abort_unless($count, 409, 'Todos os contatos foram excluídos pela regra de atendimento aberto.');
                $row += ['state' => 'agendada', 'approved_by' => $actor];
            } elseif ($action === 'pause' && $batch->state === 'agendada') {
                $row['state'] = 'pausada';
            } elseif ($action === 'resume' && $admin && $r->boolean('confirm') && $batch->state === 'pausada') {
                $row['state'] = 'agendada';
            } elseif ($action === 'cancel' && $r->boolean('confirm') && in_array($batch->state, ['rascunho', 'agendada', 'pausada'])) {
                $sends->where('status', 'agendado')->update(['status' => 'cancelado']);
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
