<?php

namespace App\Http\Controllers;

use App\Jobs\SendUtility;
use App\Services\AgentPresence;
use App\Services\BusinessCode;
use App\Services\CampaignOrigin;
use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\ChannelOrigin;
use App\Services\Channels\MessageScope;
use App\Services\Channels\MessageStatus;
use App\Services\DeskPages;
use App\Services\Distribution;
use App\Services\Inbox;
use App\Services\Media;
use App\Services\Nexo;
use App\Services\ServiceClock;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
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
        if (! $actor->dono && ! empty($policy['services'])) {
            $allowed = $allowed->intersect($policy['services'])->values();
        }
        $policy['onDuty'] = $policy['shift'] || $allowed->isEmpty() ? $distribution->working($policy['shift']) : $allowed->contains(fn ($id) => $distribution->onDuty($actor->id, $id));
        $policy['timezone'] = (new ServiceClock($n))->zone;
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
        if (! empty($rules['accounts'])) {
            abort_unless(in_array($c->wa_numero_id, $rules['accounts'], true), 403);
        }
        if ($profile === 'agente') {
            abort_unless($actor->id === $c->atendente_id || (! $owner && ! $c->atendente_id), 403);
        }
    }

    public function attachment(Request $r, string $unit, string $id)
    {
        $ctx = $this->context($r);
        $n = $ctx[0];
        abort_unless($unit === $n->unit, 403);
        $row = $n->table('media')->where('id', $id)->firstOrFail();
        $contact = $n->table('contacts')->where('id', $row->contact_id)->first();
        $this->permitted($ctx, $contact);
        abort_unless($this->protocolsFor($ctx, $row->contact_id)->where('id', $row->protocol)->exists(), 403);

        return Media::download($unit, $id);
    }

    public function panel(Request $r)
    {
        [$n,$actor,$profile,$allowed,$rules] = $this->context($r);
        $uid = $actor->id;
        $members = $n->table('wa_setor_membros')->whereIn('setor_id', $allowed)->get();
        $presence = new AgentPresence($n);
        $state = $presence->beat($uid);
        $users = $members->pluck('user_id')->unique()->values();
        $settings = $n->settingsMany([
            ...$allowed->map(fn ($id) => 'nx_service_'.$id),
            ...$users->map(fn ($id) => 'itwan_agent_'.$id),
            ...$users->map(fn ($id) => 'nx_block_'.$id),
        ]);
        $services = $n->table('wa_setores')->whereIn('id', $allowed)->get()->map(fn ($s) => [
            'id' => $s->id, 'nome' => $s->nome, 'membros' => $members->where('setor_id', $s->id)->pluck('user_id')] + ($settings['nx_service_'.$s->id] ?? []));
        $online = $n->table('wa_presenca')->whereIn('user_id', $users)->get()->keyBy('user_id');
        $grants = $n->teamGrants($users->all());
        $team = DB::table('nexo_auth_users')->where('ativo', 1)->whereIn('id', $users)->get(['id', 'name'])->map(fn ($u) => [
            'id' => $u->id, 'nome' => $settings['itwan_agent_'.$u->id]['alias'] ?? $u->name,
            'online' => AgentPresence::snapshot($online->get($u->id), $settings['nx_block_'.$u->id] ?? [])['status'] === 'online',
            'perfil' => $grants->get($u->id)?->contains('painel_supervisor') ? 'supervisor' : 'agente']);
        $lines = (new ChannelCatalog($n))->lines()->keyBy('id');

        $connectors = (new ChannelCatalog($n))->all()->reject(fn ($ch) => $ch->type === 'whatsapp')->map(fn ($ch) => $ch->jsonSerialize())->keyBy('id');
        // DeskPages already joins the open protocol. Recheck it when materializing the page.
        $query = $n->table('contacts');
        if ($r->filled('code') || $r->filled('contactCode')) {
            $query->where('code', BusinessCode::parse($r->input('contactCode', $r->input('code'))));
        }
        if ($r->filled('protocolCode')) {
            $query->whereIn('id', $n->table('atendimento_protocolos')->whereNull('encerrado_em')
                ->where('code', BusinessCode::parse($r->input('protocolCode')))->select('contact_id'));
        }
        if (! $actor->dono) {
            $query->whereIn('setor_id', $allowed);
            if ($rules['accounts'] ?? false) {
                $query->whereIn('wa_numero_id', $rules['accounts']);
                $lines = $lines->only($rules['accounts']);
            }
            if ($profile === 'agente') {
                $query->where(fn ($q) => $q->whereNull('atendente_id')->orWhere('atendente_id', $uid));
            }
        }
        [$paging,$pageRows] = DeskPages::page($r, $n, $query, $uid);
        $ids = $pageRows->pluck('id');
        if ($r->filled('focus')) {
            $ids->push($r->input('focus'));
        }
        [$contacts, $open, $states, $social] = DeskPages::snapshot($n, $query, $ids);
        $labels = CampaignOrigin::labels($n, $open);
        $clock = new ServiceClock($n);
        // Materialize only the authorized page, including the permission-checked focus.
        $summaries = $contacts->isEmpty() ? collect() : MessageScope::pageSummaries($n, $contacts->pluck('id')->all(), $uid);
        $typing = $contacts->isEmpty() ? [] : Cache::many($contacts->map(fn ($c) => 'typing:'.$n->unit.':'.$c->active_protocol)->all());
        $contacts = $contacts->map(function ($c) use ($n, $open, $states, $lines, $social, $connectors, $labels, $summaries, $clock, $profile, $uid, $settings, $typing) {
            $p = $open[$c->id];
            $state = $states[$p->id] ?? null;
            $last = $summaries[$p->id] ?? null;
            $incoming = $last?->incoming;
            $unread = (int) ($last?->unread ?? 0);
            $con = $p->channel_type === 'whatsapp' ? null : ($connectors[$p->channel_id ?? $social[$c->id]->connector ?? ''] ?? null);
            $line = $con ? null : ($lines[$p->channel_id ?? $c->wa_numero_id] ?? null);
            $ig = $p->channel_type === 'instagram' ? Cache::get('ig-profile:'.$p->channel_binding, []) : [];
            if (! empty($ig['name']) && str_starts_with((string) $c->name, 'Instagram · ')) {
                $c->name = $ig['name'];
            }
            $channel = match ($p->channel_type) {
                'whatsapp' => 'WhatsApp','instagram' => 'Instagram','webchat' => 'Webchat',default => $con ? ucfirst($con['type']) : 'WhatsApp'
            };
            $rule = $settings['nx_service_'.$c->setor_id] ?? [];
            $sla = $last?->replied ? null : $clock->sla($rule, $p->aberto_em);

            return array_intersect_key((array) $c, array_flip(['id', 'name', 'phone', 'wa_numero_id', 'setor_id', 'atendente_id', 'atendente_nome', 'atendente_em', 'last_message_at', 'finalizada_em'])) + [
                'channel_id' => $p->channel_id, 'channel_type' => $p->channel_type, 'username' => $ig['username'] ?? null,
                'campaign' => $labels[$p->origin_send_id]['campaign'] ?? null, 'campaign_id' => $p->origin_send_id ? ($labels[$p->origin_send_id]['campaignId'] ?? null) : null,
                'lastSender' => $last?->sender, 'naoLidas' => $unread, 'respondeu' => (int) ($sla === null),
                'sla' => $sla, 'digitando' => isset($typing['typing:'.$n->unit.':'.$p->id]), 'code' => (string) $c->code, 'protocolCode' => (string) $p->code, 'protocolo' => $p->id, 'aberto_em' => $p->aberto_em, 'pendente' => (int) ($state->pendente ?? 0), 'categoria' => $state->categoria ?? '',
                'classificacao' => $state->classificacao ?? '', 'canal' => $channel, 'linha' => $con['name'] ?? $line?->nome ?? '',
                'provedor' => $con['type'] ?? $line?->provedor ?? '', 'ultimo' => ($profile === 'agente' && $c->atendente_id !== $uid) ? '' : ($last?->preview ?? ''), 'respondidas' => (int) ($last?->sender === 'human'),
                'janela' => $incoming ? gmdate('c', strtotime($incoming) + 86400) : null];
        });
        $today = now($clock->zone)->startOfDay()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $first = $n->table('messages')->where('sender', 'human')->whereColumn('protocolo_id', 'p.id')->selectRaw('MIN(created_at)');
        $records = DB::table('nexo_atendimento_protocolos as p')->where('p.scope_id', $n->unit)
            ->join('nexo_service_results as r', fn ($j) => $j->on('p.id', '=', 'r.protocol')->on('p.scope_id', '=', 'r.scope_id'))
            ->select(['r.service', 'p.aberto_em', 'p.encerrado_em'])->selectSub($first, 'first_at')->when(! $actor->dono && ! empty($rules['accounts']), fn ($q) => $q->whereIn('r.number', $rules['accounts']))->whereIn('r.service', $allowed)->where('p.encerrado_em', '>=', $today)
            ->get()->groupBy('service');
        $metrics = $services->map(function ($s) use ($records, $clock) {
            $rows = $records->get($s['id'], collect());
            $answer = $rows->whereNotNull('first_at');

            return ['setor_id' => $s['id'], 'encerrados' => $rows->count(),
                'tma' => $rows->isEmpty() ? null : round($rows->avg(fn ($p) => max(0, strtotime($p->encerrado_em) - strtotime($p->aberto_em)))),
                'primeira' => $answer->isEmpty() ? null : round($answer->avg(fn ($p) => $clock->seconds((array) $s, $p->aberto_em, $p->first_at)))];
        });
        $cfg = $n->settings('nx_desk_options');
        $replies = [];
        foreach ($cfg['replies'] ?? [] as $text) {
            if (preg_match('/^\[([^|\]]+)\|([^\]]+)\]\s*(.+)$/u', $text, $match)) {
                $service = trim($match[1]);
                $channel = mb_strtolower(trim($match[2]));
                if (! in_array($channel, ['*', 'whatsapp', 'instagram', 'webchat'], true)) {
                    continue;
                }
                foreach ($services as $s) {
                    if ($service === '*' || mb_strtolower($service) === mb_strtolower($s['nome'])) {
                        $replies[] = ['service' => $s['id'], 'channel' => $channel, 'text' => $match[3]];
                    }
                }
            } elseif (! preg_match('/^\[[^\]]*\|/', $text)) {
                $replies[] = ['text' => $text, 'service' => '*', 'channel' => '*'];
            }
        }

        return ['paging' => $paging, 'eu' => $uid, 'perfil' => $profile, 'limite' => $rules['inbound'] ?? 10, 'disponivel' => $state['status'] === 'online', 'presence' => $state, 'pauseTypes' => $presence->types(),
            'contatos' => $contacts, 'setores' => $services, 'equipe' => $team, 'envios' => $n->table('painel_envios')->where('autor', $uid)->when(! $actor->dono && ! empty($rules['accounts']), fn ($q) => $q->whereIn('numero', $rules['accounts']))->whereIn('setor', $allowed)->orderByDesc('data')->limit(200)->get(['id', 'lote', 'modelo', 'status', 'data'])->map(fn ($e) => (array) $e + ['total' => 1]),
            'utilities' => $lines->where('ativo', 1)->mapWithKeys(fn ($l) => [$l->id => SendUtility::models($n, $l)]), 'rules' => ['hsm' => (bool) ($rules['hsm'] ?? false)] + $rules, 'quickReplies' => $replies, 'replies' => collect($replies)->where('service', '*')->pluck('text'),
            'classes' => $cfg['classes'] ?? ['Informação', 'Solicitação', 'Reclamação'], 'categories' => $cfg['categories'] ?? ['Comercial', 'CX', 'Relacionamento'],
            'contactClasses' => $cfg['contactClasses'] ?? ['Lead', 'Cliente', 'Perdido'], 'indicadores' => $metrics];
    }

    public function utility(Request $r)
    {
        $ctx = $this->context($r);
        [$n,$actor,,,$rules] = $ctx;
        abort_unless(($rules['hsm'] ?? false) && (new AgentPresence($n))->state($actor->id)['status'] !== 'suspended', 403);
        abort_unless(config('nexo.dispatch'), 409, 'Envios externos desativados neste ambiente.');
        $v = $r->validate(['ids' => 'required|array|size:1', 'ids.0' => 'required|string', 'modelo' => 'required|string|max:150', 'data' => 'required|date|after:now', 'setor' => 'required|string']);

        return DB::transaction(function () use ($ctx, $n, $actor, $v) {
            $c = $n->table('contacts')->where('id', BusinessCode::resolve($n, 'contacts', $v['ids'][0]))->lockForUpdate()->first();
            $this->permitted($ctx, $c);
            abort_unless($actor->id === $c->atendente_id && $c->setor_id === $v['setor'] && ! $c->finalizada_em, 409);
            $line = (new ChannelCatalog($n))->lines()->where('ativo', 1)->firstWhere('id', $c->wa_numero_id);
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
        [$n,$actor,,$allowed,$rules] = $this->context($r);
        abort_unless(str_starts_with($id, 'utility_'), 403);
        abort_unless($n->table('painel_envios')->where(['id' => $id, 'autor' => $actor->id, 'status' => 'agendado'])->whereIn('setor', $allowed)->when(! $actor->dono && ! empty($rules['accounts']), fn ($q) => $q->whereIn('numero', $rules['accounts']))->update(['status' => 'cancelado']), 409);
        $n->table('settings')->where('key', 'utility_phone_'.$id)->delete();

        return ['ok' => true];
    }

    public function customer(Request $r, ?string $id = null)
    {
        $n = $r->attributes->get('nexo');
        if ($id !== null) {
            $id = BusinessCode::resolve($n, 'contacts', $id);
        }
        $label = $r->input($id ? 'classification' : 'classificacao');
        $classes = $n->settings('nx_desk_options')['contactClasses'] ?? ['Lead', 'Cliente', 'Perdido'];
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

            return ['id' => $id, 'code' => (string) $n->table('contacts')->where('id', $id)->value('code')];
        });
    }

    private function protocolsFor($ctx, string $id)
    {
        [$n,$actor,,$allowed] = $ctx;
        $q = $n->table('atendimento_protocolos')->where('contact_id', $id);
        if (! $actor->dono) {
            $current = (clone $q)->whereNull('encerrado_em')->first();
            abort_unless($current, 409);
            $q->where(function ($rows) use ($n, $allowed, $current) {
                $rows->where('id', $current->id);
                if ($current->channel_binding) {
                    $rows->orWhere(fn ($past) => $past->where('channel_binding', $current->channel_binding)
                        ->where('channel_type', $current->channel_type)->where('channel_id', $current->channel_id)
                        ->whereNotNull('encerrado_em')->whereIn('id', $n->table('service_results')->whereIn('service', $allowed)->select('protocol')));
                }
            });
        }

        return $q;
    }

    public function protocols(Request $r, string $id)
    {
        $ctx = $this->context($r);
        $id = BusinessCode::resolve($ctx[0], 'contacts', $id);
        [$n,$actor,,$allowed] = $ctx;
        $this->permitted($ctx, $n->table('contacts')->where('id', $id)->first());
        $q = $this->protocolsFor($ctx, $id);
        $protocols = $q->orderByDesc('aberto_em')->get(['id', 'code', 'aberto_em', 'encerrado_em', 'resultado', 'origin_send_id', 'channel_type']);
        $labels = CampaignOrigin::labels($n, $protocols);

        return $protocols->map(function ($row) use ($labels) {
            $row->code = (string) $row->code;
            $row->canal = $row->channel_type === 'whatsapp' ? 'WhatsApp' : ucfirst($row->channel_type ?? '');
            $row->campaign = $labels[$row->origin_send_id]['campaign'] ?? null;
            unset($row->origin_send_id);

            return $row;
        });
    }

    public function file(Request $r, string $id)
    {
        $id = BusinessCode::resolve($r->attributes->get('nexo'), 'contacts', $id);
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
        $lines = (new ChannelCatalog($n))->lines()->where('ativo', 1);
        abort_unless($rules['start'] ?? true, 403);
        if ($rules['accounts']) {
            $lines = $lines->whereIn('id', $rules['accounts']);
        }
        $line = ! empty($rules['account']) ? $lines->firstWhere('id', $rules['account']) : ($lines->count() === 1 ? $lines->first() : null);
        abort_unless($line, 409, 'Vincule uma linha oficial ativa ao agente para iniciar uma conversa.');

        return DB::transaction(function () use ($n, $actor, $phone, $line, $v, $service, $rules) {
            DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            abort_if($n->table('contacts')->where(['phone' => $phone, 'wa_numero_id' => $line->id])->exists(), 409, 'Contato já cadastrado nesta linha.');
            abort_unless((new Distribution($n))->reserve((object) ['id' => '', 'setor_id' => $service, 'wa_numero_id' => $line->id, 'vendedor_id' => null], $actor->id, false, true), 409, 'Confira disponibilidade, expediente e capacidade para iniciar conversas.');
            $active = $n->table('contacts')->where('atendente_id', $actor->id)->whereNull('finalizada_em')->count();
            abort_if($active >= ($rules['outbound'] ?? 5), 409, 'Limite de atendimentos atingido.');
            $id = Nexo::id('cnt');
            $now = Nexo::now();
            $code = $n->add('contacts', ['id' => $id, 'phone' => $phone, 'name' => $v['nome'], 'setor_id' => $service, 'atendente_id' => $actor->id,
                'atendente_nome' => $actor->name, 'atendente_em' => $now, 'created_at' => $now, 'wa_numero_id' => $line->id, 'dossier_json' => '{}']);
            $channel = (new ChannelCatalog($n))->find('whatsapp', $line->id);
            abort_unless($channel && $channel->active(), 409);
            $protocolCode = $n->add('atendimento_protocolos', ChannelOrigin::fields($channel, $phone) + ['id' => 'AT-'.strtoupper(bin2hex(random_bytes(10))), 'contact_id' => $id, 'aberto_em' => $now]);

            return ['id' => $id, 'code' => (string) $code, 'protocolCode' => (string) $protocolCode];
        });
    }

    public function messages(Request $r, string $id)
    {
        $ctx = $this->context($r);
        $id = BusinessCode::resolve($ctx[0], 'contacts', $id);
        [$n,$actor] = $ctx;
        $c = $n->table('contacts')->where('id', $id)->first();
        $this->permitted($ctx, $c);
        $p = $n->table('atendimento_protocolos')->where('contact_id', $id)->whereNull('encerrado_em')->first();
        abort_if(! $actor->dono && ! $p, 409);
        $q = MessageScope::history($n, $id)->addSelect('p.code as protocol_code');
        if ($r->boolean('history')) {
            $q->whereIn('m.protocolo_id', $this->protocolsFor($ctx, $id)->select('id'));
        } elseif (! $actor->dono) {
            $q->where('m.protocolo_id', $p->id);
        }
        $messages = $q->orderBy('m.created_at')->orderBy('m.id')->get();
        $origins = CampaignOrigin::labels($n, $messages);
        $rows = $messages->map(function ($m) use ($n, $origins, $p, $c) {
            $meta = json_decode($m->meta_json ?? '{}', true);
            if (! empty($meta['visitorEncrypted']) && $m->channel_type === 'webchat') {
                try {
                    $meta['visitor'] = json_decode(Crypt::decryptString($meta['visitorEncrypted']), true);
                } catch (DecryptException) {
                    $meta['visitor'] = [];
                }
            }
            $meta = Media::present($n, $m, $meta ?? [], true);
            $status = MessageStatus::tryFrom($m->delivery_status ?? '');

            return ['contactCode' => (string) $c->code, 'protocolCode' => (string) $m->protocol_code, 'openingOrigin' => $p && $m->protocolo_id === $p->id && $p->origin_send_id !== null && $m->origin_send_id === $p->origin_send_id, 'campaignOrigin' => $origins[$m->origin_send_id] ?? null, 'attribution' => $m->attribution, 'channel_type' => $m->channel_type, 'status' => $m->delivery_status, 'channel_id' => $m->channel_id,
                'entrega' => $m->sender === 'client' ? null : $status?->label(), 'falha' => $meta['reason'] ?? null,
                'id' => $m->id, 'body' => $m->body, 'agent_name' => $m->agent_name, 'sender' => $m->sender, 'created_at' => $m->created_at, 'protocolo_id' => $m->protocolo_id,
                'meta' => array_intersect_key($meta ?? [], array_flip(['visitor', 'files', 'sent', 'reason', 'state', 'imageUrl', 'audioUrl', 'videoUrl', 'fileUrl', 'fileName', 'canal']))];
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
        $id = BusinessCode::resolve($ctx[0], 'contacts', $id);
        [$n,$actor,$profile,$allowed,$rules] = $ctx;

        return DB::transaction(function () use ($r, $ctx, $n, $actor, $allowed, $rules, $id, $action) {
            if ($action === 'atendimento') {
                DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            }
            $c = $n->table('contacts')->where('id', $id)->lockForUpdate()->first();
            $op = $action === 'atendimento' ? $r->input('acao') : $action;
            $this->permitted($ctx, $c, $op !== 'assumir');
            $p = $n->table('atendimento_protocolos')->where('contact_id', $id)->whereNull('encerrado_em')->lockForUpdate()->first();
            abort_unless($p && ($p->id === $r->input('protocolo') || (string) $p->code === (string) $r->input('protocolo') || $actor->dono && ! $r->filled('protocolo')), 409, 'Atualize o atendimento.');
            $now = Nexo::now();
            if ($c->setor_id && in_array($op, ['attachment', 'send', 'setor', 'finalizar'], true)) {
                (new ServiceClock($n))->observe($p, $c->setor_id, $n->settings('nx_service_'.$c->setor_id));
            }
            $fields = [];
            $query = $n->table('contacts')->where('id', $id);
            if (in_array($op, ['attachment', 'send'], true)) {
                $extra = [];
                if ($op === 'attachment') {
                    $r->validate(['dataUrl' => 'required|string|max:8500000', 'filename' => 'required|string|max:255']);
                    abort_unless(pathinfo($r->input('filename'), PATHINFO_EXTENSION) !== '', 422, 'Informe a extensão do arquivo.');
                    $extra = Media::save($n, $id, $p->id, $r->input('dataUrl'), $r->input('filename'));
                } else {
                    $r->validate(['text' => 'required|string|max:4000']);
                }
                $message = (new Inbox($n))->outgoing($id, $p->id, $extra['fileName'] ?? $r->input('text'), 'human', $actor->name, $extra);
                $query->update(['last_message_at' => $now]);

                return ['ok' => true, 'queued' => $p->channel_type !== 'webchat', 'id' => $message];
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
                    $r->validate(['observacao' => 'required|string|max:4000']);
                }
                $n->table('atendimento_protocolos')->where('id', $p->id)->update(['encerrado_em' => $now, 'encerrado_por' => $actor->id, 'resultado' => $r->input('classificacao')]);
                $fields = ['finalizada_em' => $now];
                if ($c->atendente_id) {
                    $n->save('previous_'.$c->id, $c->atendente_id);
                }
                $result = ['protocol' => $p->id, 'service' => $c->setor_id, 'number' => $c->wa_numero_id];
                $closing = $n->settings('atendimento_encerramento');
                $serviceRule = $n->settings('nx_service_'.$c->setor_id);
                $farewell = trim(($serviceRule['closing'] ?? '') ?: ($closing['texto'] ?? ''));
                $deliverable = $p->channel_id && ($p->channel_type === 'webchat' || config('nexo.dispatch'));
                if ($deliverable && ($closing['ligada'] ?? false) && $farewell !== '') {
                    (new Inbox($n))->outgoing($id, $p->id, $farewell, 'bot');
                }
                if (($serviceRule['survey'] ?? true) && $n->settings('nexo_survey', false) && $n->settings('flow_survey_'.$p->id, true)) {
                    if ($p->channel_id && ($p->channel_type === 'webchat' || config('nexo.dispatch'))) {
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
                if ($target !== $c->atendente_id) {
                    abort_unless((new Distribution($n))->onDuty($target, $c->setor_id), 409, 'Fora do expediente.');
                }
                abort_unless((new Distribution($n))->reserve($c, $target, false), 409, 'Agente indisponível ou sem capacidade.');
                if (! $user->dono) {
                    $router = new Distribution($n);
                    abort_unless($n->grants($target)->contains('painel_agente')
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
                if (in_array($op, ['liberar', 'setor', 'transferir', 'assumir'], true)) {
                    $n->put('painel_estado', ['protocolo' => $p->id], ['pendente' => 0]);
                    $n->table('settings')->where('key', 'priority_'.$p->id)->delete();
                }
                if (in_array($op, ['assumir', 'transferir', 'setor', 'finalizar', 'liberar'], true)) {
                    $n->table('flow_sessions')->where(['protocol_id' => $p->id, 'is_open' => 1])->update(['status' => 'interrupted', 'is_open' => 0, 'wait_until' => null, 'updated_at' => now()->format('Ymd H:i:s')]);
                }
                $query->update($fields);
            }
            if (in_array($op, ['finalizar', 'setor', 'liberar']) || ($op === 'estado' && $r->has('pendente') && ! $r->boolean('pendente'))) {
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

        return (new AgentPresence($n))->change($r, $actor);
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
            $id = BusinessCode::resolve($n, 'atendimento_protocolos', $id);
            $protocol = $n->table('atendimento_protocolos')->where('id', $id)->firstOrFail();
            $messages = MessageScope::history($n, $protocol->contact_id)->where('m.protocolo_id', $id)->get();
            $labels = CampaignOrigin::labels($n, $messages);
            $messages = $messages->map(function ($m) use ($n, $labels) {
                $meta = Media::present($n, $m, json_decode($m->meta_json ?? '{}', true) ?? [], true);

                return ['Data' => $m->created_at, 'Autor' => $m->agent_name ?: $m->sender, 'Mensagem' => $m->body, 'Origem' => $m->sender,
                    'Entrega' => $m->sender === 'client' ? '' : (MessageStatus::tryFrom($m->delivery_status ?? '')?->label() ?? ''),
                    'Anexo' => $meta['fileName'] ?? '', 'files' => $meta['files'] ?? [], 'imageUrl' => $meta['imageUrl'] ?? null,
                    'Campanha' => $labels[$m->origin_send_id]['campaign'] ?? '', 'Falha' => $meta['reason'] ?? null];
            });
            foreach ($n->table('atendimento_eventos')->where('protocolo_id', $id)->get() as $e) {
                $messages->push(['Data' => $e->criado_em, 'Autor' => $e->autor_nome, 'Mensagem' => $e->tipo, 'Origem' => 'evento', 'Anexo' => '']);
            }

            return $messages->sortBy('Data')->values();
        }
        $base = $n->table('contacts')->when($r->filled('contactCode') || ($r->boolean('contacts') && $r->filled('code')), fn ($q) => $q->where('code', BusinessCode::parse($r->query('contactCode', $r->query('code')))));
        [$paging,$pageRows] = DeskPages::page($r, $n, $base);
        $contacts = $base->whereIn('id', $pageRows->pluck('id'))->orderBy('code')->get()->keyBy('id');
        $rows = [];
        $name = $n->company()->nome;
        $info = fn ($c) => ['contact' => $c->id, 'code' => (string) $c->code, 'Código' => (string) $c->code, 'Contato' => $c->name, 'Telefone' => str_starts_with($c->phone, 'social:') ? '' : $c->phone,
            'Conta' => $name, 'Última interação' => $c->last_message_at, 'Classificação' => json_decode($c->dossier_json ?? '{}', true)['classificacao'] ?? ''];
        if ($r->boolean('contacts')) {
            $rows = $contacts->map($info)->values();
        } else {
            $ids = $pageRows->pluck('protocol');
            $states = $n->table('painel_estado')->whereIn('protocolo', $ids)->get()->keyBy('protocolo');
            $protocols = $n->table('atendimento_protocolos')->whereIn('id', $ids)->orderByDesc('aberto_em')->orderByDesc('code')->get();
            $origins = CampaignOrigin::labels($n, $protocols);
            $services = $n->table('wa_setores')->pluck('nome', 'id');
            $finished = $n->table('service_results')->whereIn('protocol', $ids)->pluck('service', 'protocol');
            $agents = DB::table('nexo_auth_users')->whereIn('id', $protocols->pluck('encerrado_por')->filter())->pluck('name', 'id');
            foreach ($protocols as $p) {
                $c = $contacts[$p->contact_id] ?? null;
                if (! $c) {
                    continue;
                }
                $meta = $p->channel_type ? [] : json_decode(MessageScope::history($n, $c->id)->where('m.protocolo_id', $p->id)->orderBy('m.created_at')->value('m.meta_json') ?? '{}', true);
                $rows[] = ['ref' => $p->id, 'protocolCode' => (string) $p->code, 'Protocolo' => (string) $p->code, 'Canal' => match ($p->channel_type) {
                    'whatsapp' => 'WhatsApp','instagram' => 'Instagram','webchat' => 'Webchat',default => null
                } ?? $meta['canal'] ?? json_decode($c->dossier_json ?? '{}', true)['canal'] ?? 'WhatsApp',
                    'Serviço' => $services[$p->encerrado_em ? ($finished[$p->id] ?? '') : $c->setor_id] ?? '',
                    'Campanha' => $origins[$p->origin_send_id]['campaign'] ?? '',
                    'Status' => $p->encerrado_em ? 'Fechado' : (! empty($states[$p->id]->pendente) ? 'Pendente' : ($c->atendente_id ? 'Em atendimento' : ($c->setor_id ? 'Na fila' : 'Aberto'))),
                    'Entrada' => $p->aberto_em, 'Término' => $p->encerrado_em, 'Categoria' => $states[$p->id]->categoria ?? '', 'Classificação' => $states[$p->id]->classificacao ?? '',
                    'Resultado' => $p->resultado, 'Responsável' => $p->encerrado_em ? ($agents[$p->encerrado_por] ?? '') : ($c->atendente_nome ?? '')] + $info($c);
            }
        }

        return ['paging' => $paging, 'rows' => $rows, 'classes' => $n->settings('nx_desk_options')['contactClasses'] ?? ['Lead', 'Cliente', 'Perdido']];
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
            'criteria' => 'required_if:action,save|array:service,status,sort,channel,agent,from,to,campaign',
            'criteria.channel' => 'nullable|in:WhatsApp,Instagram,Webchat',
            'criteria.agent' => 'nullable|string|max:220',
            'criteria.campaign' => 'nullable|string|max:250',
            'criteria.from' => 'nullable|date_format:Y-m-d',
            'criteria.to' => 'nullable|date_format:Y-m-d',
            'criteria.service' => 'nullable|string|max:96',
            'criteria.status' => 'required_if:action,save|in:all,unread,waiting,late,pending,assigned,queue',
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
