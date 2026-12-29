<?php

namespace App\Http\Controllers;

use App\Services\AgentPresence;
use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\MessageScope;
use App\Services\DeskPages;
use App\Services\Distribution;
use App\Services\Nexo;
use App\Services\PasswordPolicy;
use App\Services\ServiceClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class TeamController
{
    // Serviços anteriores ao cadastro explícito de opções usavam estes padrões.
    private const LEGACY_FLAGS = ['active' => true, 'balance' => true, 'transfer' => true, 'direct' => true, 'survey' => true];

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
                'presence' => (new AgentPresence($n))->state($u->id), 'online' => (new Distribution($n))->online($u->id)] + $policy;
        })->filter(fn ($a) => $a['role'])->values();
    }

    public function supervision(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $user = $r->attributes->get('actor');
        abort_unless($n->grants($user->id)->contains('painel_supervisor') && ($n->settings('itwan_agent_'.$user->id)['enabled'] ?? true), 403);
        $scope = $n->table('wa_setor_membros')->where('user_id', $user->id)->pluck('setor_id');
        $policy = (new Distribution($n))->policy($user->id);
        abort_unless($policy['enabled'], 403);
        if (! empty($policy['services'])) {
            $scope = $scope->intersect($policy['services']);
        }
        $data = $this->index($r);
        if ($policy['accounts']) {
            $data['contacts'] = $data['contacts']->whereIn('account', $policy['accounts']);
            $data['agents'] = $data['agents']->filter(fn ($a) => count(array_intersect($policy['accounts'], (new Distribution($n))->policy($a['id'])['accounts'])) > 0);
        }
        $agents = $data['agents']->filter(fn ($a) => $a['services']->intersect($scope)->isNotEmpty())->map(function ($a) use ($scope) {
            $a['services'] = $a['services']->intersect($scope)->values();

            return array_intersect_key($a, array_flip(['id', 'nome', 'alias', 'created_at', 'services', 'profile', 'presence', 'online', 'shift', 'balance', 'enabled']));
        })->values();
        $data['agents'] = $agents;
        $data['contacts'] = $data['contacts']->whereIn('service', $scope)->values();
        $data['services'] = $data['services']->whereIn('id', $scope)->map(fn ($s) => ['id' => $s['id'], 'nome' => $s['nome']])->values();
        $data['profiles'] = collect($data['profiles'])->whereIn('id', $agents->pluck('profile'))->map(fn ($p) => array_diff_key($p, array_flip(['accounts', 'services', 'priorities'])))->values();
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
            $n->table('wa_setores')->where('id', $id)->lockForUpdate()->firstOrFail();
            $busy = $n->table('contacts')->where(fn ($q) => $q->where('setor_id', $id)->orWhere('carteira_setor', $id))->exists()
                || DB::table('nexo_flow_versions')->whereIn('flow_id', $n->table('flows')->select('id'))
                    ->whereRaw('CHARINDEX(?, definition_json) > 0', [json_encode($id, JSON_THROW_ON_ERROR)])->exists()
                || $n->table('marketing_batches')->where('fallback_service_id', $id)->exists()
                || collect($n->settings('itwan_connectors'))->contains('service', $id)
                || (new ChannelCatalog($n))->all()->contains(fn ($ch) => $ch->service === $id);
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
            abort_if($busy, 409, 'Serviço com vínculos. Desative-o para preservar o histórico.');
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
            $cfg = $n->settings('nx_service_'.$s->id) + self::LEGACY_FLAGS;

            return ['id' => $s->id, 'nome' => $s->nome, 'ordem' => $s->ordem > 0 ? (int) $s->ordem : null, 'criado_em' => $s->criado_em,
                'membros' => $members->filter(fn ($m) => $m['services']->containsStrict($s->id))->pluck('id')->values()] + $cfg;
        });
        $flow = $n->settings('nx_desk_options');
        if ($r->is('*/services')) {
            $channels = (new ChannelCatalog($n))->all()->map(fn ($ch) => ['name' => $ch->name, 'type' => $ch->label()]);

            return ['queueStats' => (new ServiceClock($n))->stats(), 'channels' => $channels, 'unit' => $n->unit, 'groups' => $groups, 'rows' => $services, 'members' => $members,
                'bots' => $n->table('agents')->get(['id', 'name']), 'distribution' => $n->settings('atendimento_distribuicao', ['ligada' => false, 'limite' => 10, 'voltaParaQuem' => false]),
                'closing' => $n->settings('atendimento_encerramento', ['ligada' => false, 'texto' => ''])];
        }
        $query = $n->table('contacts')->whereIn('id', $n->table('atendimento_protocolos')->select('contact_id')->whereNull('encerrado_em'));
        $actor = $r->attributes->get('actor');
        if (! $actor->dono) {
            $policy = (new Distribution($n))->policy($actor->id);
            $query->whereIn('setor_id', $n->table('wa_setor_membros')->where('user_id', $actor->id)->select('setor_id'));
            if (! empty($policy['services'])) {
                $query->whereIn('setor_id', $policy['services']);
            }
            if ($policy['accounts']) {
                $query->whereIn('wa_numero_id', $policy['accounts']);
            }
        }
        if ($r->filled('service')) {
            $query->where('setor_id', $r->input('service'));
        }
        $loads = (clone $query)->whereNotNull('atendente_id')->select('atendente_id')->selectRaw('COUNT(*) AS qty')->groupBy('atendente_id')->pluck('qty', 'atendente_id');
        $paging = null;
        if ($r->boolean('summary')) {
            $query->whereRaw('1=0');
        } else {
            [$paging,$pageRows] = DeskPages::page($r, $n, $query, $actor->id);
            $query->whereIn('id', $pageRows->pluck('id'));
        }
        $open = $n->table('atendimento_protocolos')->whereIn('contact_id', (clone $query)->select('id'))->whereNull('encerrado_em')->get()->keyBy('contact_id');
        $states = $n->table('painel_estado')->whereIn('protocolo', $open->pluck('id'))->pluck('pendente', 'protocolo');
        $summaries = MessageScope::summaries($n, $query, $actor->id);
        $clock = new ServiceClock($n);
        $contacts = $query->orderByDesc('last_message_at')->orderBy('id')->get()->filter(fn ($c) => isset($open[$c->id]))->values()
            ->map(function ($c) use ($open, $states, $clock, $summaries, $n) {
                $p = $open[$c->id];
                $answered = (bool) ($summaries[$p->id]->replied ?? false);

                return ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone, 'service' => $c->setor_id, 'owner' => $c->atendente_id, 'ownerName' => $c->atendente_nome,
                    'channel' => match ($p->channel_type) {
                        'whatsapp' => 'WhatsApp','instagram' => 'Instagram','webchat' => 'Webchat',default => null
                    }, 'account' => $c->wa_numero_id, 'protocol' => $p->id, 'code' => (string) $c->code, 'protocolCode' => (string) $p->code, 'started' => $p->aberto_em, 'answered' => $answered, 'sla' => $answered ? null : $clock->sla($n->settings('nx_service_'.$c->setor_id), $p->aberto_em), 'pending' => $states[$p->id] ?? 0];
            });

        return ['paging' => $paging, 'loads' => $loads, 'pauseTypes' => (new AgentPresence($n))->types(), 'unit' => $n->unit, 'agents' => $members->where('role', 'agente')->values(), 'supervisors' => $members->where('role', 'supervisor')->values(),
            'services' => $services, 'profiles' => $n->settings('itwan_profiles'), 'timezone' => (new ServiceClock($n))->zone, 'defaultShift' => (new ServiceClock($n))->defaultShift, 'shifts' => $this->preview($n, $groups), 'accounts' => (new ChannelCatalog($n))->lines()->map(fn ($l) => ['id' => $l->id, 'nome' => $l->nome]),
            'revision' => $n->settings('itwan_policy_revision', 0), 'contacts' => $contacts, 'classes' => $flow['classes'] ?? ['Informação', 'Solicitação', 'Reclamação'],
            'categories' => $flow['categories'] ?? ['Comercial', 'CX', 'Relacionamento'], 'contactClasses' => $flow['contactClasses'] ?? []];
    }

    private function preview(Nexo $n, array $groups): array
    {
        $clock = new ServiceClock($n);

        return array_map(function ($g) use ($clock) {
            $open = $clock->working($g['id']);

            return array_merge(ServiceClock::normalize($g), ['openNow' => $open, 'nextOpen' => $open ? null : $clock->next($g['id'])]);
        }, $groups);
    }

    public function update(Request $r, string $section)
    {
        $n = $r->attributes->get('nexo');
        abort_if($r->input('unit') !== $n->unit, 409);

        if ($section === 'edit' && ! $r->input('id')) {
            abort_unless($r->attributes->get('actor')->dono, 403);
            $r->validate(['email' => 'required|email|max:240', 'password' => 'required|string|max:72']);
            PasswordPolicy::check($r->input('password'));
        }

        return Cache::lock('team:'.$n->unit, 60)->block(3, fn () => DB::transaction(function () use ($r, $section, $n) {
            $id = $r->input('id');
            if (in_array($section, ['distribuicao', 'encerramento'], true)) {
                abort_unless($r->attributes->get('actor')->dono, 403);
            }
            if (in_array($section, ['services', 'distribuicao'], true)) {
                DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            }
            if (in_array($section, ['edit', 'profile'], true) && $r->filled('shift')) {
                abort_unless(collect($n->settings('itwan_work_hours'))->containsStrict('id', $r->input('shift')), 422, 'Turno inválido.');
            }

            $now = Nexo::now();
            $ids = $n->table('wa_setores')->pluck('id');
            $members = $this->members($n);
            if (in_array($section, ['edit', 'profile'])) {
                DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
                $revision = $n->settings('itwan_policy_revision', 0);
                abort_unless($r->input('revision') === $revision, 409, 'A equipe mudou. Recarregue antes de salvar.');
                $n->save('itwan_policy_revision', $revision + 1);
                $r->validate(['services' => 'sometimes|array|list', 'services.*' => 'string|distinct', 'priorities' => 'sometimes|array', 'priorities.*' => 'integer|between:1,99', 'accounts' => 'sometimes|array|list', 'accounts.*' => 'distinct|string', 'account' => 'nullable|string', 'profile' => 'nullable|string', 'supervisor' => 'nullable|string', 'id' => 'nullable|string']);
                abort_if(array_diff([...($r->input('services') ?? []), ...array_keys($r->input('priorities') ?? [])], $ids->all()), 422, 'Serviço inválido.');
                $lines = (new ChannelCatalog($n))->lines()->pluck('id')->all();
                abort_if(array_diff(array_filter([...($r->input('accounts') ?? []), $r->input('account')]), $lines), 422, 'Conta inválida.');
                if ($r->filled('supervisor')) {
                    abort_unless($members->where('role', 'supervisor')->containsStrict('id', $r->input('supervisor')), 422);
                }
                if ($r->filled('profile')) {
                    $selected = collect($n->settings('itwan_profiles'))->firstWhere('id', $r->input('profile'));
                    $role = $members->firstWhere('id', $id)['role'] ?? $r->input('role', 'agente');
                    abort_unless($selected && (($selected['kind'] ?? 'agent') === 'supervisor') === ($role === 'supervisor'), 422, 'Perfil incompatível com o cargo.');
                    abort_if(! empty($selected['accounts']) && $r->filled('account') && ! in_array($r->input('account'), $selected['accounts'], true), 422, 'Conta fora do perfil.');
                }
                $n->save(Nexo::id('nx_policy_log'), ['actor' => $r->attributes->get('actor')->id, 'at' => $now, 'section' => $section, 'revision' => $revision + 1, 'id' => $id]);
            }
            if ($section === 'services') {
                $r->validate(['nome' => 'required|string|max:100', 'membros' => 'array', 'targets' => 'array', 'target' => 'sometimes|integer|min:1|max:1440', 'alert' => 'sometimes|integer|between:1,1440', 'note' => 'boolean', 'survey' => 'boolean', 'transfer' => 'boolean', 'direct' => 'boolean', 'membros.*' => 'string|distinct', 'active' => 'boolean']);
                $r->validate(['mode' => 'in:load,rotate', 'resume' => 'in:keep,agent,offline,queue,flow',
                    'balance' => 'boolean', 'fixed' => 'boolean', 'closeAtEnd' => 'boolean', 'withinHours' => 'boolean',
                    'pendingMinutes' => 'integer|min:0|max:1440', 'closePending' => 'integer|min:0|max:43200', 'closeQueue' => 'integer|min:0|max:43200',
                    'shift' => 'nullable|string', 'targets' => 'array', 'targets.*' => 'string|distinct', 'closing' => 'nullable|string|max:500', 'questions' => 'nullable|string|max:5000']);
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
                abort_if(($rule['alert'] ?? 10) < ($rule['target'] ?? 5), 422, 'Alerta anterior ao SLA.');
                unset($rule['queueStats']);
                $existing = $r->filled('id') ? $n->settings('nx_service_'.$id) : [];
                foreach (['active', 'survey', 'balance', 'transfer', 'direct', 'note', 'fixed', 'withinHours', 'closeAtEnd'] as $flag) {
                    $rule[$flag] = $r->boolean($flag, $existing[$flag] ?? ($r->filled('id') && isset(self::LEGACY_FLAGS[$flag])));
                }
                $rule['requireNote'] = $rule['note'];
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
                    $email = strtolower($r->input('email'));
                    abort_if(DB::table('nexo_auth_users')->where('email', $email)->exists(), 409);
                    $kind = $r->input('role', 'agente');
                    abort_unless(in_array($kind, ['agente', 'supervisor'], true), 422);
                    $companyId = $n->company()->id;
                    $permission = 'painel_'.$kind;
                    $role = DB::table('nexo_rede_cargos')->where('empresa_id', $companyId)->get()
                        ->first(fn ($c) => strtolower($c->nome) === $kind && (json_decode($c->permissoes_json, true)['especiais'] ?? []) === [$permission]);
                    if (! $role) {
                        $role = (object) ['id' => Nexo::id('cargo')];
                        DB::table('nexo_rede_cargos')->insert(['id' => $role->id, 'empresa_id' => $companyId, 'nome' => ucfirst($kind), 'permissoes_json' => json_encode(['especiais' => [$permission]], JSON_THROW_ON_ERROR)]);
                    }
                    $id = Nexo::id('usr');
                    DB::table('nexo_auth_users')->insert(['id' => $id, 'name' => $r->input('nome'), 'email' => $email, 'role' => 'user', 'dono' => 0, 'ativo' => 1,
                        'password_hash' => Hash::make($r->input('password')), 'created_at' => $now, 'updated_at' => $now]);
                    DB::table('nexo_rede_acessos')->insert(['user_id' => $id, 'tipo' => 'unidade', 'alvo_id' => $n->unit, 'cargo_id' => $role->id, 'criado_em' => $now]);
                } else {
                    abort_unless($members->whereIn('role', ['agente', 'supervisor'])->firstWhere('id', $id), 403);
                    DB::table('nexo_auth_users')->where('id', $id)->update(['name' => $r->input('nome'), 'updated_at' => $now]);
                }
                $r->validate(['priorities' => 'nullable|array', 'priorities.*' => 'integer|min:1|max:99', 'balance' => 'boolean', 'enabled' => 'boolean']);
                $policy = $r->only('alias', 'enabled', 'balance', 'priorities', 'profile', 'shift', 'account', 'supervisor');
                if (! $r->filled('id')) {
                    $policy += ['enabled' => false, 'balance' => false];
                }
                $n->save('itwan_agent_'.$id, $policy);
                $n->table('wa_setor_membros')->where('user_id', $id)->delete();
                foreach (array_unique($r->input('services')) as $s) {
                    $n->add('wa_setor_membros', ['user_id' => $id, 'setor_id' => $s]);
                }
            } elseif (in_array($section, ['profile', 'shifts'])) {
                $r->validate(['name' => 'required|string|max:100']);
                $key = $section === 'profile' ? 'itwan_profiles' : 'itwan_work_hours';
                $items = collect($n->settings($key));
                abort_if($id && ! $items->contains('id', $id), 409);
                $uid = $id ?: Nexo::id('cfg');
                $data = $r->except('unit', 'revision');
                if ($section === 'profile') {
                    $rules = ['name' => 'required|string|max:100', 'kind' => 'sometimes|in:agent,supervisor', 'shift' => 'nullable|string', 'accounts' => 'array', 'services' => 'array', 'priorities' => 'array'];
                    foreach (['inbound', 'outbound', 'capacity', 'receptive'] as $field) {
                        $rules[$field] = 'sometimes|integer|between:0,999';
                    }
                    foreach (['enabled', 'balance', 'pickup', 'start', 'signature', 'hsm', 'transfer', 'finish'] as $field) {
                        $rules[$field] = 'sometimes|boolean';
                    }
                    $data = $r->validate($rules);
                    if ($id) {
                        abort_if(($items->firstWhere('id', $id)['kind'] ?? 'agent') !== ($data['kind'] ?? 'agent') && $members->contains('profile', $id), 409, 'Perfil vinculado. Crie outro perfil para alterar o cargo.');
                    }
                    foreach (['enabled', 'balance', 'pickup', 'start', 'signature', 'hsm', 'transfer', 'finish'] as $field) {
                        if (! $id) {
                            $data[$field] ??= false;
                        }
                        if (isset($data[$field])) {
                            $data[$field] = (bool) $data[$field];
                        }
                    }
                }
                if ($section === 'shifts') {
                    $r->validate(['timezone' => 'sometimes|required|string|timezone', 'defaultGroup' => 'sometimes|boolean', 'exceptions' => 'sometimes|array', 'id' => 'nullable|string']);
                    if (! $id) {
                        $data['active'] ??= false;
                    }
                    $data = ServiceClock::validate($data);
                    $zone = $n->settings('nx_timezone', 'America/Belem');
                    $default = $n->settings('nx_default_shift', '');
                    $newDefault = $r->boolean('defaultGroup') ? $uid : ($default === $uid && $r->has('defaultGroup') ? '' : $default);
                    $n->save('nx_default_shift', $newDefault);
                    $n->save('nx_timezone', $r->input('timezone', $zone));
                    $n->save(Nexo::id('nx_hours_audit'), ['actor' => $r->attributes->get('actor')->id, 'at' => $now, 'group' => $uid, 'before' => $items->firstWhere('id', $uid), 'after' => $data, 'zones' => [$zone, $r->input('timezone', $zone)], 'defaults' => [$default, $newDefault]]);
                }
                $n->save($key, $items->reject(fn ($x) => $x['id'] === $id)->push(['id' => $uid] + $data)->values()->all());
            } elseif (in_array($section, ['distribuicao', 'encerramento'])) {
                if ($section === 'distribuicao') {
                    $r->validate(['ligada' => 'required|boolean', 'batchSize' => 'sometimes|integer|between:1,100', 'limite' => 'required|integer|min:0|max:99', 'voltaParaQuem' => 'required|boolean']);
                }
                $n->save('atendimento_'.$section, $r->except('unit'));
                if ($section === 'distribuicao' && $r->boolean('ligada')) {
                    (new Distribution($n))->schedule();
                }
            } else {
                abort(404);
            }

            return ['ok' => true];
        }));
    }
}
