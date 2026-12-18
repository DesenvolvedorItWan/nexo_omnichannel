<?php

namespace App\Http\Controllers;

use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class TeamController
{
    private function members(Nexo $n)
    {
        $company = $n->company();
        $ids = DB::table('nexo_rede_acessos')->where(['tipo' => 'unidade', 'alvo_id' => $n->unit])
            ->orWhere(fn ($q) => $q->where(['tipo' => 'empresa', 'alvo_id' => $company->id]))->pluck('user_id');
        $members = $n->table('wa_setor_membros')->get();

        return DB::table('nexo_auth_users')->whereIn('id', $ids)->where('dono', 0)->get()->map(function ($u) use ($n, $members) {
            $policy = $n->settings('itwan_agent_'.$u->id);
            $grants = $n->grants($u->id);
            $role = $grants->contains('painel_supervisor') ? 'supervisor' : ($grants->contains('painel_agente') ? 'agente' : null);

            return ['id' => $u->id, 'nome' => $u->name, 'email' => $u->email, 'created_at' => $u->created_at, 'role' => $role,
                'services' => $members->where('user_id', $u->id)->pluck('setor_id')->values(),
                'online' => $n->table('wa_presenca')->where(['user_id' => $u->id, 'disponivel' => 1])->where('visto_em', '>', now()->subSeconds(90)->utc()->format('Y-m-d\TH:i:s.v\Z'))->exists()] + $policy;
        })->filter(fn ($a) => $a['role'])->values();
    }

    public function supervision(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $user = $r->attributes->get('actor');
        abort_unless($n->grants($user->id)->contains('painel_supervisor') && ($n->settings('itwan_agent_'.$user->id)['enabled'] ?? true), 403);
        $scope = $n->table('wa_setor_membros')->where('user_id', $user->id)->pluck('setor_id');
        $data = $this->index($r);
        $agents = $data['agents']->filter(fn ($a) => $a['services']->intersect($scope)->isNotEmpty())->map(function ($a) use ($scope) {
            $a['services'] = $a['services']->intersect($scope)->values();

            return array_intersect_key($a, array_flip(['id', 'nome', 'alias', 'created_at', 'services', 'profile', 'online', 'shift', 'balance', 'enabled']));
        })->values();
        $data['agents'] = $agents;
        $data['contacts'] = $data['contacts']->whereIn('service', $scope)->values();
        $data['services'] = $data['services']->whereIn('id', $scope)->map(fn ($s) => ['id' => $s['id'], 'nome' => $s['nome']])->values();
        $data['profiles'] = collect($data['profiles'])->whereIn('id', $agents->pluck('profile'))->values();
        $data['shifts'] = collect($data['shifts'])->whereIn('id', $agents->pluck('shift')->merge($data['profiles']->pluck('shift')))->values();
        $data['supervisors'] = [];
        $data['accounts'] = [];

        return $data;
    }

    public function removeService(Request $r, string $id)
    {
        $n = $r->attributes->get('nexo');
        abort_unless($r->query('unit') === $n->unit, 409);

        return DB::transaction(function () use ($n, $id) {
            DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            $row = $n->table('wa_setores')->where('id', $id)->lockForUpdate()->firstOrFail();
            $busy = in_array($row->nome, ['Comercial', 'CX', 'Relacionamento'])
                || $n->table('contacts')->where(fn ($q) => $q->where('setor_id', $id)->orWhere('carteira_setor', $id))->exists()
                || collect($n->settings('itwan_connectors'))->contains('service', $id)
                || $n->lines()->contains(fn ($l) => ($n->settings('nx_channel_'.$l->id)['service'] ?? null) === $id);
            foreach (['wa_setor_membros' => 'setor_id', 'marketing_batches' => 'service', 'painel_envios' => 'setor', 'service_results' => 'service', 'itwan_external_links' => 'service'] as $table => $key) {
                if ($n->table($table)->where($key, $id)->exists()) {
                    $busy = true;
                }
            }
            foreach ($n->table('wa_setores')->pluck('id') as $sid) {
                if (in_array($id, $n->settings('nx_service_'.$sid)['destinations'] ?? [], true)) {
                    $busy = true;
                }
            }
            abort_if($busy, 409, 'Serviço padrão ou com vínculos. Desative-o para preservar o histórico.');
            $n->table('wa_setores')->where('id', $id)->delete();
            $n->table('settings')->where('key', 'nx_service_'.$id)->delete();

            return ['ok' => true];
        });
    }

    public function index(Request $r)
    {
        $n = $r->attributes->get('nexo');
        $members = $this->members($n);
        $groups = $n->settings('itwan_work_hours');
        $services = $n->table('wa_setores')->orderBy('ordem')->get()->map(function ($s) use ($n, $members) {
            $cfg = $n->settings('nx_service_'.$s->id);

            return ['id' => $s->id, 'nome' => $s->nome, 'ordem' => (int) $s->ordem, 'criado_em' => $s->criado_em,
                'membros' => $members->filter(fn ($m) => $m['services']->containsStrict($s->id))->pluck('id')->values()] + $cfg;
        });
        $flow = $n->settings('leal_atendimento');
        if ($r->is('*/services')) {
            $channels = $n->lines()->map(fn ($l) => ['name' => $l->nome, 'type' => 'WhatsApp']);
            foreach ($n->settings('itwan_connectors') as $c) {
                if (in_array($c['type'], ['instagram', 'webchat'])) {
                    $channels->push(['name' => $c['name'], 'type' => ucfirst($c['type'])]);
                }
            }

            return ['channels' => $channels, 'unit' => $n->unit, 'flow' => $flow['enabled'] ?? false, 'groups' => $groups, 'rows' => $services, 'members' => $members,
                'bots' => $n->table('agents')->get(['id', 'name']), 'distribution' => $n->settings('atendimento_distribuicao', ['ligada' => false, 'limite' => 10, 'voltaParaQuem' => false]),
                'closing' => $n->settings('atendimento_encerramento', ['ligada' => false, 'texto' => ''])];
        }
        $contacts = $n->table('contacts')->whereIn('id', $n->table('atendimento_protocolos')->select('contact_id')->whereNull('encerrado_em'))->get()
            ->map(function ($c) use ($n) {
                $p = $n->table('atendimento_protocolos')->where('contact_id', $c->id)->whereNull('encerrado_em')->first();

                return ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'service' => $c->setor_id, 'owner' => $c->atendente_id, 'ownerName' => $c->atendente_nome,
                    'account' => $c->wa_numero_id, 'protocol' => $p->id, 'started' => $p->aberto_em, 'pending' => $n->table('painel_estado')->where('protocolo', $p->id)->value('pendente') ?? 0];
            });

        return ['unit' => $n->unit, 'agents' => $members->where('role', 'agente')->values(), 'supervisors' => $members->where('role', 'supervisor')->values(),
            'services' => $services, 'profiles' => $n->settings('itwan_profiles'), 'shifts' => $groups, 'accounts' => $n->lines()->map(fn ($l) => ['id' => $l->id, 'nome' => $l->nome]),
            'revision' => $n->settings('itwan_policy_revision', 0), 'contacts' => $contacts, 'classes' => $flow['classes'] ?? ['Informação', 'Solicitação', 'Reclamação'],
            'categories' => $flow['categories'] ?? ['Comercial', 'CX', 'Relacionamento'], 'contactClasses' => $flow['contactClasses'] ?? []];
    }

    public function update(Request $r, string $section)
    {
        $n = $r->attributes->get('nexo');
        abort_if($r->input('unit') !== $n->unit, 409);

        return Cache::lock('team:'.$n->unit, 60)->block(3, fn () => DB::transaction(function () use ($r, $section, $n) {
            $id = $r->input('id');
            $now = Nexo::now();
            $ids = $n->table('wa_setores')->pluck('id');
            $members = $this->members($n);
            if ($section === 'defaults') {
                foreach (['Comercial', 'CX', 'Relacionamento'] as $name) {
                    if (! $n->table('wa_setores')->where('nome', $name)->exists()) {
                        $n->add('wa_setores', ['id' => Nexo::id('set'), 'nome' => $name, 'cor' => '#00734d', 'criado_em' => $now, 'ordem' => 1 + $n->table('wa_setores')->max('ordem')]);
                    }
                }
            } elseif ($section === 'services') {
                $r->validate(['nome' => 'required|string|max:100', 'membros' => 'array', 'targets' => 'array', 'target' => 'nullable|numeric|min:0', 'active' => 'boolean']);
                $r->validate(['mode' => 'in:load,rotate', 'resume' => 'in:keep,agent,offline,queue,flow',
                    'balance' => 'boolean', 'fixed' => 'boolean', 'closeAtEnd' => 'boolean', 'withinHours' => 'boolean',
                    'pendingMinutes' => 'integer|min:0|max:1440', 'closePending' => 'integer|min:0|max:43200', 'closeQueue' => 'integer|min:0|max:43200',
                    'shift' => 'nullable|string', 'targets' => 'array', 'targets.*' => 'string|distinct', 'questions' => 'nullable|string|max:5000']);
                if ($r->filled('shift')) {
                    abort_unless(collect($n->settings('itwan_work_hours'))->containsStrict('id', $r->input('shift')), 422, 'Confira o grupo de horário.');
                }
                if ($r->boolean('closeAtEnd') || $r->boolean('withinHours')) {
                    abort_unless($r->filled('shift'), 422, 'Selecione o grupo de horário.');
                }
                abort_if($id && ! $ids->containsStrict($id), 404);
                $name = trim($r->input('nome'));
                abort_if($n->table('wa_setores')->where('nome', $name)->where('id', '<>', $id ?: '')->exists(), 409);
                $list = $r->input('membros', []);
                abort_if(array_diff($list, $members->pluck('id')->all()) || array_diff($r->input('targets', []), $ids->all()), 422);
                $values = ['nome' => $name];
                if (! $id) {
                    $id = Nexo::id('set');
                    $values += ['cor' => '#00734d', 'criado_em' => $now, 'ordem' => 1 + $n->table('wa_setores')->max('ordem')];
                } else {
                    $current = $n->table('wa_setor_membros')->where('setor_id', $id)->pluck('user_id')->sort()->values()->all();
                    abort_unless($current === $r->input('previousMembers'), 409, 'Equipe alterada. Atualize a tela.');
                }
                $n->put('wa_setores', compact('id'), $values);
                $rule = $r->except(['unit', 'id', 'nome', 'membros', 'previousMembers', 'ordem', 'criado_em']);
                $rule['requireNote'] = $r->boolean('note');
                $rule['destinations'] = $r->input('targets', []);
                $rule['updated'] = $now;
                $n->save('nx_service_'.$id, $rule);
                $n->table('wa_setor_membros')->where('setor_id', $id)->delete();
                foreach (array_unique($list) as $user) {
                    $n->add('wa_setor_membros', ['user_id' => $user, 'setor_id' => $id]);
                }
            } elseif ($section === 'edit') {
                $r->validate(['nome' => 'required|string|max:120', 'services' => 'required|array', 'services.*' => 'string', 'alias' => 'nullable|string|max:100']);
                abort_if(array_diff($r->input('services'), $ids->all()), 422);
                if (! $id) {
                    $r->validate(['email' => 'required|email|max:240', 'password' => 'required|string|min:8|max:72']);
                    $email = strtolower($r->input('email'));
                    abort_if(DB::table('nexo_auth_users')->where('email', $email)->exists(), 409);
                    $role = DB::table('nexo_rede_cargos')->where(fn ($q) => $q->whereNull('empresa_id')->orWhere('empresa_id', $n->company()->id))->get()
                        ->first(fn ($c) => strtolower($c->nome) === 'agente' && in_array('painel_agente', json_decode($c->permissoes_json, true)['especiais'] ?? []));
                    abort_unless($role, 409, 'Perfil Agente indisponível.');
                    $id = Nexo::id('usr');
                    DB::table('nexo_auth_users')->insert(['id' => $id, 'name' => $r->input('nome'), 'email' => $email, 'role' => 'user', 'dono' => 0, 'ativo' => 1,
                        'password_hash' => Hash::make($r->input('password')), 'created_at' => $now, 'updated_at' => $now]);
                    DB::table('nexo_rede_acessos')->insert(['user_id' => $id, 'tipo' => 'unidade', 'alvo_id' => $n->unit, 'cargo_id' => $role->id, 'criado_em' => $now]);
                } else {
                    abort_unless($members->where('role', 'agente')->firstWhere('id', $id), 403);
                    DB::table('nexo_auth_users')->where('id', $id)->update(['name' => $r->input('nome'), 'updated_at' => $now]);
                }
                $r->validate(['priorities' => 'nullable|array', 'priorities.*' => 'integer|min:1|max:99', 'balance' => 'boolean', 'enabled' => 'boolean']);
                $n->save('itwan_agent_'.$id, $r->only('alias', 'enabled', 'balance', 'priorities', 'profile', 'shift', 'account', 'supervisor'));
                $n->table('wa_setor_membros')->where('user_id', $id)->delete();
                foreach (array_unique($r->input('services')) as $s) {
                    $n->add('wa_setor_membros', ['user_id' => $id, 'setor_id' => $s]);
                }
            } elseif (in_array($section, ['profile', 'shifts'])) {
                $r->validate(['name' => 'required|string|max:100']);
                $key = $section === 'profile' ? 'itwan_profiles' : 'itwan_work_hours';
                $items = collect($n->settings($key));
                abort_if($id && ! $items->contains('id', $id), 409);
                $n->save($key, $items->reject(fn ($x) => $x['id'] === $id)->push(['id' => $id ?: Nexo::id('cfg')] + $r->except('unit', 'revision'))->values()->all());
            } elseif (in_array($section, ['distribuicao', 'encerramento'])) {
                if ($section === 'distribuicao') {
                    $r->validate(['ligada' => 'required|boolean', 'limite' => 'required|integer|min:0|max:99', 'voltaParaQuem' => 'required|boolean']);
                }
                $n->save('atendimento_'.$section, $r->except('unit'));
            } else {
                abort(404);
            }

            return ['ok' => true];
        }));
    }
}
