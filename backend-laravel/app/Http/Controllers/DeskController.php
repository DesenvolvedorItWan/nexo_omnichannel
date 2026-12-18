<?php

namespace App\Http\Controllers;

use App\Jobs\SendUtility;
use App\Services\Distribution;
use App\Services\Inbox;
use App\Services\Media;
use App\Services\Nexo;
use App\Services\ServiceClock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeskController
{
    private function context(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $actor = $r->attributes->get('actor');
        $grants = $actor->dono ? collect() : $n->grants($actor->id);
        $profile = $actor->dono ? 'admin' : ($grants->contains('painel_supervisor') ? 'supervisor' : 'agente');
        $allowed = $actor->dono ? $n->table('wa_setores')->pluck('id') : $n->table('wa_setor_membros')->where('user_id', $actor->id)->pluck('setor_id');
        $agent = $n->settings('itwan_agent_'.$actor->id);
        $distribution = new Distribution($n);
        $policy = $distribution->policy($actor->id);
        $policy['onDuty'] = $distribution->working($policy['shift']);
        abort_if(! $actor->dono && ($policy['enabled'] ?? true) === false, 403);

        return [$n, $actor, $profile, $allowed, $policy];
    }

    private function permitted($ctx, $c, bool $owner = true): void
    {
        [,$actor,$profile,$allowed,$rules] = $ctx;
        abort_unless($c, 404);
        if ($actor->dono) {
            return;
        }
        abort_unless($allowed->containsStrict($c->setor_id), 403);
        if (! empty($rules['account'])) {
            abort_unless($c->wa_numero_id === $rules['account'], 403);
        }
        if ($profile === 'agente') {
            abort_unless($actor->id === $c->atendente_id || (! $owner && ! $c->atendente_id), 403);
        }
    }

    public function panel(Request $r)
    {
        [$n,$actor,$profile,$allowed,$rules] = $this->context($r);
        $uid = $actor->id;
        $members = $n->table('wa_setor_membros')->whereIn('setor_id', $allowed)->get();
        $services = $n->table('wa_setores')->whereIn('id', $allowed)->get()->map(fn ($s) => [
            'id' => $s->id, 'nome' => $s->nome, 'membros' => $members->where('setor_id', $s->id)->pluck('user_id')] + $n->settings('nx_service_'.$s->id));
        $presence = $n->table('wa_presenca')->get()->keyBy('user_id');
        $online = fn ($id) => ! empty($presence[$id]->disponivel) && strtotime($presence[$id]->visto_em) > time() - 90;
        $team = DB::table('nexo_auth_users')->where('ativo', 1)->whereIn('id', $members->pluck('user_id'))->get(['id', 'name'])->map(fn ($u) => [
            'id' => $u->id, 'nome' => $n->settings('itwan_agent_'.$u->id)['alias'] ?? $u->name, 'online' => $online($u->id),
            'perfil' => $n->grants($u->id)->contains('painel_supervisor') ? 'supervisor' : 'agente']);
        $n->put('wa_presenca', ['user_id' => $uid], ['visto_em' => Nexo::now(), 'disponivel' => (int) ($presence[$uid]->disponivel ?? false)]);
        $open = $n->table('atendimento_protocolos')->whereNull('encerrado_em')->get()->keyBy('contact_id');
        $states = $n->table('painel_estado')->get()->keyBy('protocolo');
        $lines = $n->lines()->keyBy('id');
        $social = $n->table('nx_social')->get()->keyBy('contact');
        $connectors = collect($n->settings('itwan_connectors'))->keyBy('id');
        $query = $n->table('contacts')->whereIn('id', $open->keys());
        if (! $actor->dono) {
            $query->whereIn('setor_id', $allowed);
            if ($rules['account'] ?? false) {
                $query->where('wa_numero_id', $rules['account']);
            }
            if ($profile === 'agente') {
                $query->where(fn ($q) => $q->whereNull('atendente_id')->orWhere('atendente_id', $uid));
            }
        }
        $contacts = $query->orderByDesc('last_message_at')->get()->map(function ($c) use ($n, $open, $states, $lines, $social, $connectors) {
            $p = $open[$c->id];
            $state = $states[$p->id] ?? null;
            $msgs = $n->table('messages')->where('protocolo_id', $p->id);
            $last = (clone $msgs)->orderByDesc('created_at')->first();
            $incoming = (clone $msgs)->where('sender', 'client')->max('created_at');
            $con = $connectors[$social[$c->id]->connector ?? ''] ?? null;
            $line = $lines[$c->wa_numero_id] ?? null;
            $channel = $con ? ucfirst($con['type']) : 'WhatsApp';
            $rule = $n->settings('nx_service_'.$c->setor_id);
            $minutes = (clone $msgs)->where('sender', 'human')->exists() ? null : (new ServiceClock($n))->minutes($rule, $p->aberto_em);
            $sla = $minutes === null ? null : ['minutes' => $minutes, 'target' => $rule['target'] ?? 5,
                'alert' => $minutes >= ($rule['alert'] ?? 10), 'late' => $minutes >= ($rule['target'] ?? 5)];

            return array_intersect_key((array) $c, array_flip(['id', 'name', 'phone', 'wa_numero_id', 'setor_id', 'atendente_id', 'atendente_nome', 'atendente_em', 'last_message_at', 'finalizada_em'])) + [
                'sla' => $sla, 'digitando' => Cache::has('typing:'.$n->unit.':'.$p->id), 'protocolo' => $p->id, 'aberto_em' => $p->aberto_em, 'pendente' => (int) ($state->pendente ?? 0), 'categoria' => $state->categoria ?? '',
                'classificacao' => $state->classificacao ?? '', 'canal' => $channel, 'linha' => $con['name'] ?? $line?->nome ?? '',
                'provedor' => $con['type'] ?? $line?->provedor ?? '', 'ultimo' => $last?->body ?? '', 'respondidas' => (int) ($last?->sender === 'human'),
                'janela' => $incoming ? gmdate('c', strtotime($incoming) + 86400) : null];
        });
        $today = now('America/Belem')->startOfDay()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $first = $n->table('messages')->where('sender', 'human')->selectRaw('protocolo_id,min(created_at) as first_at')->groupBy('protocolo_id');
        $records = DB::table('nexo_atendimento_protocolos as p')->where('p.scope_id', $n->unit)
            ->join('nexo_service_results as r', fn ($j) => $j->on('p.id', '=', 'r.protocol')->on('p.scope_id', '=', 'r.scope_id'))
            ->leftJoinSub($first, 'm', 'm.protocolo_id', '=', 'p.id')->whereIn('r.service', $allowed)->where('p.encerrado_em', '>=', $today)
            ->get(['r.service', 'p.aberto_em', 'p.encerrado_em', 'm.first_at'])->groupBy('service');
        $metrics = $services->map(function ($s) use ($records) {
            $rows = $records->get($s['id'], collect());
            $answer = $rows->whereNotNull('first_at');

            return ['setor_id' => $s['id'], 'encerrados' => $rows->count(),
                'tma' => $rows->isEmpty() ? null : round($rows->avg(fn ($p) => max(0, strtotime($p->encerrado_em) - strtotime($p->aberto_em)))),
                'primeira' => $answer->isEmpty() ? null : round($answer->avg(fn ($p) => max(0, strtotime($p->first_at) - strtotime($p->aberto_em))))];
        });
        $cfg = $n->settings('leal_atendimento');

        return ['eu' => $uid, 'perfil' => $profile, 'limite' => $rules['inbound'] ?? 10, 'disponivel' => (bool) ($presence[$uid]->disponivel ?? false),
            'contatos' => $contacts, 'setores' => $services, 'equipe' => $team, 'envios' => $n->table('painel_envios')->where('autor', $uid)->whereIn('setor', $allowed)->orderByDesc('data')->limit(200)->get(['id', 'lote', 'modelo', 'status', 'data'])->map(fn ($e) => (array) $e + ['total' => 1]),
            'utilities' => $lines->where('ativo', 1)->mapWithKeys(fn ($l) => [$l->id => SendUtility::models($n, $l)]), 'rules' => ['hsm' => (bool) ($rules['hsm'] ?? false)] + $rules, 'replies' => $cfg['replies'] ?? [],
            'classes' => $cfg['classes'] ?? ['Informação', 'Solicitação', 'Reclamação'], 'categories' => $cfg['categories'] ?? ['Comercial', 'CX', 'Relacionamento'],
            'contactClasses' => $cfg['contactClasses'] ?? ['Lead', 'Cliente', 'Perdido'], 'indicadores' => $metrics];
    }

    public function utility(Request $r)
    {
        $ctx = $this->context($r);
        [$n,$actor,,,$rules] = $ctx;
        abort_unless($rules['hsm'] ?? false, 403);
        abort_unless(config('nexo.dispatch'), 409, 'Envios externos desativados neste ambiente.');
        $v = $r->validate(['ids' => 'required|array|size:1', 'ids.0' => 'required|string', 'modelo' => 'required|string|max:150', 'data' => 'required|date|after:now', 'setor' => 'required|string']);

        return DB::transaction(function () use ($ctx, $n, $actor, $v) {
            $c = $n->table('contacts')->where('id', $v['ids'][0])->lockForUpdate()->first();
            $this->permitted($ctx, $c);
            abort_unless($actor->id === $c->atendente_id && $c->setor_id === $v['setor'] && ! $c->finalizada_em, 409);
            $line = $n->lines()->where('ativo', 1)->firstWhere('id', $c->wa_numero_id);
            abort_unless($line && SendUtility::models($n, $line)->containsStrict($v['modelo']), 422, 'Selecione um modelo de utilidade aprovado.');
            $row = ['contato' => $c->id, 'modelo' => $v['modelo'], 'data' => gmdate('Y-m-d\TH:i:s.000\Z', strtotime($v['data'])), 'status' => 'agendado'];
            abort_if($n->table('painel_envios')->where($row)->exists(), 409, 'Mensagem já agendada.');
            $id = Nexo::id('utility');
            $n->save('utility_phone_'.$id, $c->phone);
            $n->add('painel_envios', $row + ['id' => $id, 'lote' => $id, 'numero' => $line->id, 'setor' => $c->setor_id, 'autor' => $actor->id]);

            return ['ok' => true, 'id' => $id];
        });
    }

    public function cancelUtility(Request $r, string $id)
    {
        [$n,$actor,,$allowed] = $this->context($r);
        abort_unless(str_starts_with($id, 'utility_'), 403);
        abort_unless($n->table('painel_envios')->where(['id' => $id, 'autor' => $actor->id, 'status' => 'agendado'])->whereIn('setor', $allowed)->update(['status' => 'cancelado']), 409);
        $n->table('settings')->where('key', 'utility_phone_'.$id)->delete();

        return ['ok' => true];
    }

    public function customer(Request $r, ?string $id = null)
    {
        $n = $r->attributes->get('nexo');
        $label = $r->input($id ? 'classification' : 'classificacao');
        $classes = $n->settings('leal_atendimento')['contactClasses'] ?? ['Lead', 'Cliente', 'Perdido'];
        abort_if($label !== null && ! in_array($label, $classes, true), 422);

        return DB::transaction(function () use ($r, $n, $id, $label) {
            DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            if ($id) {
                $q = $n->table('contacts')->where('id', $id);
                $c = $q->lockForUpdate()->firstOrFail();
                $data = json_decode($c->dossier_json ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                $data['classificacao'] = $label ?? '';
                $q->update(['dossier_json' => json_encode($data), 'updated_at' => Nexo::now()]);
            } else {
                $r->validate(['name' => 'required|string|max:140', 'phone' => 'required|string|max:24']);
                $phone = preg_replace('/\D/', '', $r->input('phone'));
                if (strlen($phone) <= 11) {
                    $phone = '55'.$phone;
                }
                abort_unless(preg_match('/^55[1-9]\d{9,10}$/D', $phone), 422, 'Telefone inválido.');
                abort_if($n->table('contacts')->where('phone', $phone)->exists(), 409, 'Contato já cadastrado.');
                $id = Nexo::id('cnt');
                $n->add('contacts', ['id' => $id, 'name' => $r->input('name'), 'phone' => $phone, 'created_at' => Nexo::now(),
                    'dossier_json' => json_encode(['classificacao' => $label ?? ''])]);
            }

            return ['id' => $id];
        });
    }

    public function protocols(Request $r, string $id)
    {
        $ctx = $this->context($r);
        [$n,$actor,,$allowed] = $ctx;
        $this->permitted($ctx, $n->table('contacts')->where('id', $id)->first());
        $q = $n->table('atendimento_protocolos')->where('contact_id', $id);
        if (! $actor->dono) {
            $q->where(fn ($x) => $x->whereNull('encerrado_em')->orWhereIn('id', $n->table('service_results')->whereIn('service', $allowed)->select('protocol')));
        }

        return $q->orderByDesc('aberto_em')->get(['id', 'aberto_em', 'resultado']);
    }

    public function file(Request $r, string $id)
    {
        $protocols = $this->protocols($r, $id);
        $file = (new EstateController)->index($r, $id);
        $file['protocols'] = $protocols;

        return $file;
    }

    public function createContact(Request $r)
    {
        [$n,$actor,,$allowed,$rules] = $this->context($r);
        $v = $r->validate(['nome' => 'required|string|max:140', 'telefone' => 'required|string|max:24', 'setor' => 'required|string']);
        $service = $v['setor'];
        abort_unless($allowed->containsStrict($service) && ($n->settings('nx_service_'.$service)['active'] ?? true), 403);
        $phone = preg_replace('/\D/', '', $v['telefone']);
        if (strlen($phone) <= 11) {
            $phone = '55'.$phone;
        }
        abort_unless(preg_match('/^55[1-9]\d{9,10}$/D', $phone), 422, 'Informe o telefone com DDD.');
        $lines = $n->lines()->where('ativo', 1);
        $line = ! empty($rules['account']) ? $lines->firstWhere('id', $rules['account']) : ($lines->count() === 1 ? $lines->first() : null);
        abort_unless($line, 409, 'Vincule uma linha oficial ativa ao agente para iniciar uma conversa.');

        return DB::transaction(function () use ($n, $actor, $phone, $line, $v, $service, $rules) {
            DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            abort_if($n->table('contacts')->where(['phone' => $phone, 'wa_numero_id' => $line->id])->exists(), 409, 'Contato já cadastrado nesta linha.');
            $active = $n->table('contacts')->where('atendente_id', $actor->id)->whereNull('finalizada_em')->count();
            abort_if($active >= ($rules['outbound'] ?? 5), 409, 'Limite de atendimentos atingido.');
            $id = Nexo::id('cnt');
            $now = Nexo::now();
            $n->add('contacts', ['id' => $id, 'phone' => $phone, 'name' => $v['nome'], 'setor_id' => $service, 'atendente_id' => $actor->id,
                'atendente_nome' => $actor->name, 'atendente_em' => $now, 'created_at' => $now, 'wa_numero_id' => $line->id, 'dossier_json' => '{}']);
            $n->add('atendimento_protocolos', ['id' => 'AT-'.strtoupper(bin2hex(random_bytes(10))), 'contact_id' => $id, 'aberto_em' => $now]);

            return ['id' => $id];
        });
    }

    public function messages(Request $r, string $id)
    {
        $ctx = $this->context($r);
        [$n,$actor] = $ctx;
        $c = $n->table('contacts')->where('id', $id)->first();
        $this->permitted($ctx, $c);
        $p = $n->table('atendimento_protocolos')->where('contact_id', $id)->whereNull('encerrado_em')->first();
        abort_if(! $actor->dono && ! $p, 409);
        $q = $n->table('messages')->where('contact_id', $id);
        if (! $actor->dono) {
            $q->where('protocolo_id', $p->id);
        }
        $rows = $q->orderBy('created_at')->get()->map(function ($m) use ($n) {
            $meta = json_decode($m->meta_json ?? '{}', true);
            if (isset($meta['media'])) {
                $meta['fileUrl'] = Media::link($n, $meta['media']);
                if (in_array($meta['kind'], ['image', 'audio', 'video'])) {
                    $meta[$meta['kind'].'Url'] = $meta['fileUrl'];
                }
            }

            return ['id' => $m->id, 'body' => $m->body, 'agent_name' => $m->agent_name, 'sender' => $m->sender, 'created_at' => $m->created_at, 'protocolo_id' => $m->protocolo_id,
                'meta' => array_intersect_key($meta ?? [], array_flip(['sent', 'reason', 'state', 'imageUrl', 'audioUrl', 'videoUrl', 'fileUrl', 'fileName', 'canal']))];
        });
        if ($r->boolean('notas') && $p) {
            foreach ($n->table('notas_internas')->where('protocolo_id', $p->id)->get() as $note) {
                $rows->push(['id' => $note->id, 'body' => $note->corpo, 'agent_name' => $note->autor_nome, 'sender' => 'note', 'created_at' => $note->created_at]);
            }
        }

        return $rows->sortBy('created_at')->values();
    }

    public function change(Request $r, string $id, string $action)
    {
        $ctx = $this->context($r);
        [$n,$actor,$profile,$allowed,$rules] = $ctx;

        return DB::transaction(function () use ($r, $ctx, $n, $actor, $allowed, $rules, $id, $action) {
            if ($action === 'atendimento') {
                DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            }
            $c = $n->table('contacts')->where('id', $id)->lockForUpdate()->first();
            $op = $action === 'atendimento' ? $r->input('acao') : $action;
            $this->permitted($ctx, $c, $op !== 'assumir');
            $p = $n->table('atendimento_protocolos')->where('contact_id', $id)->whereNull('encerrado_em')->lockForUpdate()->first();
            abort_unless($p && ($p->id === $r->input('protocolo') || $actor->dono && ! $r->filled('protocolo')), 409, 'Atualize o atendimento.');
            $now = Nexo::now();
            $fields = [];
            $query = $n->table('contacts')->where('id', $id);
            if ($op === 'attachment') {
                $r->validate(['dataUrl' => 'required|string|max:8500000', 'filename' => 'required|string|max:255']);
                $social = $n->table('nx_social')->where('contact', $id)->value('connector');
                $type = $social ? (collect($n->settings('itwan_connectors'))->firstWhere('id', $social)['type'] ?? '') : 'whatsapp';
                if ($type !== 'webchat') {
                    abort_unless(config('nexo.dispatch'), 409, 'Envio externo desabilitado.');
                    $last = $n->table('messages')->where(['contact_id' => $id, 'sender' => 'client'])->max('created_at');
                    abort_unless($last && strtotime($last) > time() - 86400, 409, 'Janela de atendimento encerrada.');
                }
                $extra = Media::save($n, $id, $p->id, $r->input('dataUrl'), $r->input('filename'));
                if ($type === 'instagram') {
                    abort_unless($extra['kind'] !== 'document' && str_starts_with(config('nexo.origin'), 'https://'), 422, 'Instagram exige mídia compatível e URL pública HTTPS.');
                }
                $message = (new Inbox($n))->outgoing($id, $p->id, $extra['fileName'], 'human', $actor->name, $extra);
                $query->update(['last_message_at' => $now]);

                return ['ok' => true, 'queued' => $type !== 'webchat', 'id' => $message];
            }
            if ($op === 'send') {
                $r->validate(['text' => 'required|string|max:4000']);
                $social = $n->table('nx_social')->where('contact', $id)->value('connector');
                $web = collect($n->settings('itwan_connectors'))->where('type', 'webchat')->firstWhere('id', $social);
                abort_unless($web || config('nexo.dispatch'), 409, 'Envio externo desabilitado.');
                $message = (new Inbox($n))->outgoing($id, $p->id, $r->input('text'), 'human', $actor->name);
                $query->update(['last_message_at' => $now]);

                return ['ok' => true, 'queued' => ! $web, 'id' => $message];
            }
            if ($op === 'notas') {
                $r->validate(['texto' => 'required|string|max:4000']);
                $n->add('notas_internas', ['id' => Nexo::id('note'), 'protocolo_id' => $p->id, 'contact_id' => $id, 'autor_id' => $actor->id, 'autor_nome' => $actor->name, 'corpo' => $r->input('texto'), 'created_at' => $now]);

                return ['ok' => true];
            }
            if ($op === 'digitacao') {
                $key = 'typing:'.$n->unit.':'.$p->id;
                if ($r->boolean('ativo')) {
                    Cache::put($key, true, 7);
                } else {
                    Cache::forget($key);
                }

                return ['ok' => true];
            }
            if ($op === 'automation') {
                $query->update(['ai_paused_until' => null]);
                $n->save('nx_stage_'.$id, '');

                return ['ok' => true];
            }
            if ($op === 'leitura') {
                $n->put('painel_leitura', ['protocolo' => $p->id, 'usuario' => $actor->id], ['ultima' => $r->input('mensagem')]);

                return ['ok' => true];
            }
            if ($op === 'estado' || $op === 'finalizar') {
                $state = $r->validate(['classificacao' => ($op === 'finalizar' ? 'required' : 'nullable').'|string|max:150', 'categoria' => 'nullable|string|max:150', 'pendente' => 'boolean']);
                if ($state) {
                    $n->put('painel_estado', ['protocolo' => $p->id], $state);
                }
            }
            if ($op === 'finalizar') {
                $questions = preg_split('/\R/', $n->settings('nx_service_'.$c->setor_id)['questions'] ?? '', -1, PREG_SPLIT_NO_EMPTY);
                $answers = [];
                foreach ($questions as $i => $question) {
                    $r->validate(['answer'.$i => 'required|string|max:500']);
                    $answers[] = ['question' => $question, 'answer' => $r->input('answer'.$i)];
                }
                abort_if(($rules['finish'] ?? true) === false, 403);
                if ($n->settings('nx_service_'.$c->setor_id)['requireNote'] ?? false) {
                    abort_unless($r->filled('observacao'), 422);
                }
                $n->table('atendimento_protocolos')->where('id', $p->id)->update(['encerrado_em' => $now, 'encerrado_por' => $actor->id, 'resultado' => $r->input('classificacao')]);
                $fields = ['finalizada_em' => $now];
                if ($c->atendente_id) {
                    $n->save('previous_'.$c->id, $c->atendente_id);
                }
                $result = ['protocol' => $p->id, 'service' => $c->setor_id, 'number' => $c->wa_numero_id];
                if ($n->settings('nexo_survey', false)) {
                    $social = $n->table('nx_social')->where('contact', $id)->value('connector');
                    $web = collect($n->settings('itwan_connectors'))->where('type', 'webchat')->firstWhere('id', $social);
                    if ($web || config('nexo.dispatch')) {
                        $result['outbound'] = (new Inbox($n))->outgoing($id, $p->id, InsightsController::QUESTION, 'bot');
                        $result['invited'] = $now;
                    }
                }
                $n->add('service_results', $result);
            } elseif ($op === 'assumir' || $op === 'transferir') {
                if ($op === 'assumir') {
                    abort_if($c->atendente_id || ! ($rules['pickup'] ?? true), 409);
                }
                if ($op === 'transferir') {
                    abort_if(! ($rules['transfer'] ?? true) || ! ($n->settings('nx_service_'.$c->setor_id)['direct'] ?? true), 403);
                }
                $target = $op === 'assumir' ? $actor->id : $r->input('userId');
                $user = DB::table('nexo_auth_users')->where(['id' => $target, 'ativo' => 1])->lockForUpdate()->first();
                abort_unless($user && ($user->dono && $op === 'assumir' || $n->table('wa_setor_membros')->where(['user_id' => $target, 'setor_id' => $c->setor_id])->exists()), 403);
                if (! $user->dono) {
                    $router = new Distribution($n);
                    abort_unless($n->grants($target)->contains('painel_agente') && $router->available($c, $target, false)
                        && ($op === 'assumir' || $router->online($target)), 409, 'Agente fora do horário, indisponível ou sem capacidade.');
                }
                $agent = $n->settings('itwan_agent_'.$target);
                abort_if(! ($agent['enabled'] ?? true) || ! empty($agent['account']) && $agent['account'] !== $c->wa_numero_id, 403);
                $fields = ['atendente_id' => $target, 'atendente_nome' => $user->name, 'atendente_em' => $now];
            } elseif (in_array($op, ['liberar', 'setor'])) {
                abort_if(! ($rules['transfer'] ?? true), 403);
                $fields = ['atendente_id' => null, 'atendente_nome' => null, 'atendente_em' => null];
                if ($op === 'setor') {
                    $target = $r->input('setorId');
                    $restrictions = $n->settings('nx_service_'.$c->setor_id)['destinations'] ?? [];
                    abort_unless($allowed->containsStrict($target) && (! $restrictions || in_array($target, $restrictions, true)) && ($n->settings('nx_service_'.$target)['active'] ?? true), 403);
                    $rule = $n->settings('nx_service_'.$target);
                    abort_unless(($rule['transfer'] ?? true) && (! ($rule['withinHours'] ?? false) || (new Distribution($n))->working($rule['shift'] ?? null)), 409, 'Serviço indisponível para transferência.');
                    $fields['setor_id'] = $target;
                }
            } elseif ($op !== 'estado') {
                abort(422);
            }
            if ($fields) {
                $query->update($fields);
            }
            if (in_array($op, ['finalizar', 'setor', 'liberar'])) {
                (new Distribution($n))->schedule();
            }
            $n->add('atendimento_eventos', ['id' => random_int(100000000000, 9000000000000000), 'protocolo_id' => $p->id, 'tipo' => $op, 'autor_id' => $actor->id,
                'autor_nome' => $actor->name, 'criado_em' => $now, 'detalhes_json' => json_encode($r->only('resumo', 'observacao', 'userId', 'setorId') + ['answers' => $answers ?? []])]);

            return ['ok' => true];
        }, 3);
    }

    public function presence(Request $r)
    {
        [$n,$actor] = $this->context($r);
        $r->validate(['disponivel' => 'required|boolean']);
        $n->put('wa_presenca', ['user_id' => $actor->id], ['disponivel' => (int) $r->boolean('disponivel'), 'visto_em' => Nexo::now()]);
        if ($r->boolean('disponivel')) {
            (new Distribution($n))->run();
        }

        return ['ok' => true];
    }

    public function team(Request $r)
    {
        [$n,$actor,,$allowed] = $this->context($r);
        $id = $r->query('setor');
        abort_unless($allowed->containsStrict($id), 403);
        if ($r->isMethod('post')) {
            $r->validate(['texto' => 'required|string|max:4000']);
            $n->add('painel_chat', ['id' => random_int(1000000000, 9000000000000000), 'setor' => $id, 'autor' => $actor->id, 'nome' => $actor->name, 'texto' => $r->input('texto'), 'data' => Nexo::now()]);
        }

        return $n->table('painel_chat')->where('setor', $id)->orderByDesc('data')->limit(200)->get()->reverse()->values();
    }

    public function archive(Request $r, ?string $id = null)
    {
        [$n] = $this->context($r);
        if ($id) {
            $messages = $n->table('messages')->where('protocolo_id', $id)->get()->map(fn ($m) => [
                'Data' => $m->created_at, 'Autor' => $m->agent_name ?: $m->sender, 'Mensagem' => $m->body, 'Origem' => $m->sender, 'Anexo' => json_decode($m->meta_json, true)['fileName'] ?? '']);
            foreach ($n->table('atendimento_eventos')->where('protocolo_id', $id)->get() as $e) {
                $messages->push(['Data' => $e->criado_em, 'Autor' => $e->autor_nome, 'Mensagem' => $e->tipo, 'Origem' => 'evento', 'Anexo' => '']);
            }

            return $messages->sortBy('Data')->values();
        }
        $contacts = $n->table('contacts')->get()->keyBy('id');
        $rows = [];
        $name = $n->company()->nome;
        $info = fn ($c) => ['contact' => $c->id, 'Código' => $c->id, 'Contato' => $c->name, 'Telefone' => str_starts_with($c->phone, 'social:') ? '' : $c->phone,
            'Conta' => $name, 'Última interação' => $c->last_message_at, 'Classificação' => json_decode($c->dossier_json ?? '{}', true)['classificacao'] ?? ''];
        if ($r->boolean('contacts')) {
            $rows = $contacts->map($info)->values();
        } else {
            $states = $n->table('painel_estado')->get()->keyBy('protocolo');
            foreach ($n->table('atendimento_protocolos')->orderByDesc('aberto_em')->get() as $p) {
                $c = $contacts[$p->contact_id] ?? null;
                if (! $c) {
                    continue;
                }
                $meta = json_decode($n->table('messages')->where('protocolo_id', $p->id)->orderBy('created_at')->value('meta_json') ?? '{}', true);
                $rows[] = ['ref' => $p->id, 'Canal' => $meta['canal'] ?? json_decode($c->dossier_json ?? '{}', true)['canal'] ?? 'WhatsApp',
                    'Status' => $p->encerrado_em ? 'Fechado' : ($c->atendente_id ? 'Em atendimento' : ($c->setor_id ? 'Na fila' : 'Aberto')),
                    'Entrada' => $p->aberto_em, 'Término' => $p->encerrado_em, 'Categoria' => $states[$p->id]->categoria ?? '', 'Classificação' => $states[$p->id]->classificacao ?? '',
                    'Resultado' => $p->resultado, 'Responsável' => $c->atendente_nome ?? ''] + $info($c);
            }
        }

        return ['rows' => $rows, 'classes' => $n->settings('leal_atendimento')['contactClasses'] ?? ['Lead', 'Cliente', 'Perdido']];
    }

    public function views(Request $request): JsonResponse
    {
        [$n,$actor,,$allowed] = $this->context($request);
        $request->merge(['company' => $n->unit, 'user' => $actor->id]);
        if ($request->isMethod('GET')) {
            $request->merge(['action' => 'list']);
        }
        $values = $request->validate([
            'company' => 'required|string|max:96', 'user' => 'required|string|max:96',
            'action' => 'required|in:list,save,delete',
            'id' => 'required_if:action,delete|uuid',
            'name' => 'required_if:action,save|string|max:50',
            'criteria' => 'required_if:action,save|array:service,status,sort',
            'criteria.service' => 'nullable|string|max:96',
            'criteria.status' => 'required_if:action,save|in:all,unread,waiting,late,pending',
            'criteria.sort' => 'required_if:action,save|in:newest,oldest',
        ]);
        $scope = ['company_key' => $values['company'], 'user_key' => $values['user']];
        $rows = fn () => DB::table('itwan_inbox_views')->where($scope);
        if ($values['action'] === 'delete') {
            abort_unless($rows()->where('id', $values['id'])->delete(), 404);
        }
        if ($values['action'] === 'save') {
            $service = $values['criteria']['service'] ?? '';
            abort_if($service !== '' && ! $allowed->containsStrict($service), 403);
            $values['criteria']['service'] = $service;
            $name = $values['name'];
            abort_if($rows()->count() >= 20 || $rows()->where('name', $name)->exists(), 409);
            DB::table('itwan_inbox_views')->insert($scope + [
                'id' => (string) Str::uuid(), 'name' => $name,
                'criteria' => json_encode($values['criteria'], JSON_THROW_ON_ERROR),
            ]);
        }
        $views = $rows()->orderBy('name')->get(['id', 'name', 'criteria'])->map(function ($row) {
            $row->criteria = json_decode($row->criteria, true, flags: JSON_THROW_ON_ERROR);

            return $row;
        });

        return response()->json(['views' => $views->filter(fn ($v) => empty($v->criteria['service']) || $allowed->containsStrict($v->criteria['service']))->values()]);
    }
}
