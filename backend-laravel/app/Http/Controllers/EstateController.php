<?php

namespace App\Http\Controllers;

use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EstateController
{
    public function index(Request $r, ?string $id = null): array
    {
        $n = $r->attributes->get('nexo');
        $projects = $n->table('estate_projects')->orderBy('name')->get()->keyBy('id');
        $properties = $n->table('estate_properties')->orderBy('number')->get();
        $groups = $properties->groupBy('project');
        foreach ($projects as $project) {
            $items = $groups->get($project->id, collect());
            $project->total = $items->count();
            $project->available = $items->where('status', 'Disponível')->count();
        }
        $services = $n->table('wa_setores')->pluck('nome', 'id');
        $clients = $n->table('estate_clients')->get()->keyBy('contact');
        $people = $n->table('contacts')->when($id !== null, fn ($q) => $q->where('id', $id))->orderBy('name')->get()
            ->map(fn ($c) => ['id' => $c->id, 'code' => (string) $c->code, 'name' => $c->name, 'phone' => str_starts_with((string) $c->phone, 'social:') ? '' : $c->phone, 'stage' => $c->stage, 'origin' => $c->origin_source,
                'imported' => json_decode($c->dossier_json ?? '{}', true)['empreendimento'] ?? '', 'broker' => $clients->get($c->id)->broker ?? '',
                'service' => $services->get($c->setor_id), 'agent' => $c->atendente_nome, 'last_message_at' => $c->last_message_at]);
        if ($id !== null) {
            abort_unless($people->count(), 404);
            $interests = $n->table('estate_interests')->where('contact', $id)->pluck('project');

            return $people->first() + ['notes' => $clients->get($id)->notes ?? '',
                'interests' => $projects->only($interests->all())->values(),
                'properties' => $properties->where('owner', $id)->values()->map(fn ($u) => ['name' => $projects->get($u->project)->name ?? '', 'number' => $u->number, 'tower' => $u->tower, 'contract' => $u->contract]),
                'protocols' => $n->table('atendimento_protocolos')->where('contact_id', $id)->orderByDesc('aberto_em')->get(['id', 'code', 'aberto_em', 'resultado'])->each(function ($row) {
                    $row->code = (string) $row->code;
                })];
        }
        foreach ($properties as $u) {
            $u->price = $u->cents === null ? null : $u->cents / 100;
        }

        return ['unit' => $n->unit, 'projects' => $projects->values(), 'properties' => $properties, 'clients' => $people];
    }

    public function save(Request $r, string $kind): array
    {
        $n = $r->attributes->get('nexo');
        $r->validate(['id' => 'nullable|string|max:120', 'unit' => 'required|string']);

        return DB::transaction(function () use ($n, $r, $kind) {
            DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            $id = $r->input('id');
            if ($kind === 'clients') {
                $data = $r->validate(['broker' => 'nullable|string|max:150', 'notes' => 'nullable|string|max:5000', 'interests' => 'array|max:200', 'interests.*' => 'string|distinct']);
                abort_unless($n->table('contacts')->where('id', $id)->exists(), 404);
                $ids = $data['interests'] ?? [];
                abort_unless($n->table('estate_projects')->whereIn('id', $ids)->count() === count($ids), 422);
                $n->put('estate_clients', ['contact' => $id], ['broker' => $data['broker'] ?? '', 'notes' => $data['notes'] ?? '']);
                $n->table('estate_interests')->where('contact', $id)->delete();
                foreach ($ids as $project) {
                    $n->add('estate_interests', ['contact' => $id, 'project' => $project]);
                }

                return ['id' => $id];
            }
            $table = 'estate_'.$kind;
            if ($id) {
                abort_unless($n->table($table)->where('id', $id)->exists(), 404);
            }
            $id = $id ?: Nexo::id('im');
            $others = $n->table($table)->where('id', '<>', $id);
            if ($kind === 'projects') {
                $row = $r->validate(['name' => 'required|string|max:150', 'phase' => 'required|in:Pré-lançamento,Lançamento,Em obras,Entregue',
                    'material' => 'nullable|url:http,https|max:2048', 'delivery' => 'nullable|string|max:50'] +
                    array_fill_keys(['code', 'broker', 'location', 'cv', 'sienge'], 'nullable|string|max:250'));
                $row['name_key'] = Str::lower(Str::ascii(Str::squish($row['name'])));
                abort_if($others->where('name_key', $row['name_key'])->exists(), 409, 'Empreendimento já cadastrado.');
            } else {
                $row = $r->validate(['project' => 'required|string', 'number' => 'required|string|max:80', 'area' => 'nullable|numeric|min:0.01|max:10000000',
                    'parking' => 'nullable|integer|min:0|max:10000', 'price' => 'nullable|numeric|min:0|max:90000000000',
                    'status' => 'required|in:Disponível,Reservada,Vendida,Indisponível'] + array_fill_keys(['tower', 'layout', 'floor', 'contract', 'owner'], 'nullable|string|max:160'));
                abort_unless($n->table('estate_projects')->where('id', $row['project'])->exists(), 422);
                if (! empty($row['owner'])) {
                    abort_unless($row['status'] === 'Vendida' && $n->table('contacts')->where('id', $row['owner'])->exists(), 422, 'Confira o proprietário e a situação da unidade.');
                }
                $row['cents'] = isset($row['price']) ? (int) round($row['price'] * 100) : null;
                unset($row['price']);
                $row['tower'] ??= '';
                $row['owner'] ??= null;
                abort_if($others->where(['project' => $row['project'], 'number' => $row['number']])->get()->contains(fn ($u) => ($u->tower ?? '') === $row['tower']), 409, 'Unidade já cadastrada.');
            }
            $n->put($table, ['id' => $id], $row);

            return ['id' => $id];
        });
    }
}
