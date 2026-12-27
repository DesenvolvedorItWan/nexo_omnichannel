<?php

namespace App\Services\Flows;

use App\Http\Controllers\InsightsController;
use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\DispatchBlocked;
use App\Services\Channels\Outbound;
use App\Services\Distribution;
use App\Services\Media;
use App\Services\Nexo;
use App\Services\Realtime;
use App\Services\ServiceClock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class Engine
{
    public function __construct(private Nexo $n) {}

    public function start(string $protocol, string $flow, string $message, string $body, ?string $service = null): bool
    {
        return $this->execute($protocol, $message, $body, $flow, $service);
    }

    // Inbox holds the contact and protocol locks. Never leave a superseded timer running.
    public function prioritizeReply(string $protocol, ?string $flow, ?string $fallback): void
    {
        $query = $this->n->table('flow_sessions')->where(['protocol_id' => $protocol, 'is_open' => 1]);
        $session = (clone $query)->lockForUpdate()->first();
        if (! $session) {
            return;
        }
        if ($flow === $session->flow_id) {
            if ($fallback) {
                $query->update(['fallback_service_id' => $fallback]);
            }

            return;
        }
        $query->update(['status' => 'interrupted', 'is_open' => 0, 'wait_until' => null, 'updated_at' => now()->format('Ymd H:i:s')]);
        $this->trace($session, 'campaign_switch');
    }

    public function handleInput(string $protocol, string $message, string $body): bool
    {
        return $this->execute($protocol, $message, $body);
    }

    public function resume(string $protocol): bool
    {
        return $this->execute($protocol, null, null);
    }

    private function execute(string $pid, ?string $message, ?string $body, ?string $flow = null, ?string $service = null): bool
    {
        $n = $this->n;

        return DB::transaction(function () use ($pid, $message, $body, $flow, $service, $n) {
            $cid = $n->table('atendimento_protocolos')->where('id', $pid)->value('contact_id');
            if (! $cid) {
                return false;
            }
            $c = $n->table('contacts')->where('id', $cid)->lockForUpdate()->firstOrFail();
            $p = $n->table('atendimento_protocolos')->where(['id' => $pid, 'contact_id' => $cid])->lockForUpdate()->firstOrFail();
            $sessions = $n->table('flow_sessions')->where(['protocol_id' => $pid, 'is_open' => 1]);
            $s = (clone $sessions)->lockForUpdate()->first();
            if ($p->encerrado_em || ($s && ($c->atendente_id || $c->setor_id))) {
                if ($s) {
                    $sessions->update(['status' => 'interrupted', 'is_open' => 0, 'wait_until' => null, 'updated_at' => now()->format('Ymd H:i:s')]);
                }

                return false;
            }
            $fingerprint = hash('sha256', json_encode([$pid, $message], JSON_THROW_ON_ERROR));
            if ($message !== null && $n->table('flow_inputs')->where('fingerprint', $fingerprint)->exists()) {
                return true;
            }
            if (! $s) {
                if (! $flow) {
                    return false;
                }
                $f = (new FlowStore($n))->active($flow);
                if (! $f) {
                    if ($message !== null) {
                        $n->add('flow_inputs', ['fingerprint' => $fingerprint, 'session_id' => null, 'created_at' => now()->format('Ymd H:i:s')]);
                    }
                    $this->fallback($c, null, $service, 'inactive');

                    return true;
                }
                $s = (object) ['id' => Nexo::id('fs'), 'protocol_id' => $pid, 'flow_id' => $f->id, 'flow_version_id' => $f->current_version_id, 'status' => 'running', 'steps' => 0, 'attempts' => 0, 'current_node_id' => null, 'created_at' => now()->format('Ymd H:i:s'), 'handoff_json' => null, 'last_input_at' => null, 'wait_until' => null];
                $n->table('contacts')->where('id', $cid)->update(['setor_id' => null, 'atendente_id' => null, 'atendente_nome' => null, 'atendente_em' => null]);
            }
            $service = $s->fallback_service_id ?? $service;
            $s->fallback_service_id = $service;
            $due = $s->wait_until !== null && now()->gte($s->wait_until);
            if ($message === null && ! $due) {
                return false;
            }
            if ($message !== null) {
                $n->add('flow_inputs', ['fingerprint' => $fingerprint, 'session_id' => $s->id, 'created_at' => now()->format('Ymd H:i:s')]);
                $s->last_input_at = now()->format('Ymd H:i:s');
            }
            $vars = [];
            try {
                $graph = (new FlowStore($n))->version($s->flow_version_id, $s->flow_id);
                $vars = isset($s->variables_json) ? json_decode(Crypt::decryptString($s->variables_json), true, flags: JSON_THROW_ON_ERROR) : [];
                $sys = Variables::defaults($n, $p, $c);
                $vars = array_replace($sys, $vars, array_intersect_key($sys, array_flip(['dia', 'hora', 'canal', 'protocolo', 'contato_codigo'])));
                $vars['servico'] ??= (string) ($c->setor_id ?? '');
                $vars['tags'] ??= implode(', ', $n->settings('flow_tags_'.$p->id));
                $runner = new Runner($n, $s, $vars, $graph, $p, $message);
                $events = $runner->run($body, $due);
                $vars = array_diff_key($runner->vars, array_flip($runner->ephemeral));
                DB::transaction(function () use ($events, $s, $vars, $p, $c, $service) {
                    foreach ($events as $e) {
                        match ($e['kind']) {
                            'integration' => $this->trace($s, 'integration_'.$e['reason'], $e['node']),
                            'capture','category' => FlowData::persist($this->n, $p, $e),
                            'return' => $this->trace($s, 'function_return'),
                            'visit' => $this->trace($s, 'visit', $e['node']),
                            'message' => $this->send($p, $e),
                            'handoff' => $this->handoff($s, $c, $p, $e, $vars)
                        };
                    }
                    if ($s->status === 'finished') {
                        $this->finish($p, $c, $s->finishConfig ?? []);
                        unset($s->finishConfig);
                    }
                    if ($s->status === 'ended') {
                        $this->queue($c, $service ?? ($p->channel_id ? (new ChannelCatalog($this->n))->find($p->channel_type, $p->channel_id)?->service : null));
                    }
                });
            } catch (\Throwable $error) {
                if ($error instanceof QueryException && in_array((string) $error->getCode(), ['40001', '40P01'], true)) {
                    throw $error;
                }
                $s->status = 'failed';
                $s->current_node_id ??= 'start';
                $s->handoff_json = null;
                $this->fallback($c, $s, $service, match (true) {
                    $s->steps > 500 || ($error instanceof HttpExceptionInterface && in_array($error->getMessage(), ['Ciclo ou limite de passos.', 'Limite de execução.'], true)) => 'step_limit',
                    $error instanceof DispatchBlocked => 'dispatch_blocked',
                    default => 'execution_failed',
                });
            }
            unset($s->finishConfig);
            foreach (['created_at', 'last_input_at', 'wait_until'] as $field) {
                if (! empty($s->$field)) {
                    $s->$field = Carbon::parse($s->$field)->format('Ymd H:i:s');
                }
            }
            $open = in_array($s->status, ['waiting', 'menu', 'collecting', 'uploading'], true);
            $n->put('flow_sessions', ['id' => $s->id], array_replace((array) $s, ['is_open' => $open, 'wait_until' => $open ? $s->wait_until : null, 'variables_json' => Crypt::encryptString(json_encode($vars, JSON_THROW_ON_ERROR)), 'updated_at' => now()->format('Ymd H:i:s')]));
            $this->trace($s, $s->status);
            if ($message === null) {
                (new Distribution($n))->schedule();
                Realtime::changed($n->unit);
            }

            return true;
        }, 3);
    }

    private function send(object $p, array $e): void
    {
        $out = new Outbound($this->n);
        $cfg = $e['config'];
        $text = $e['text'];
        $hsm = isset($cfg['hsm']) && (($cfg['delivery'] ?? '') === 'hsm' || ($cfg['contentType'] ?? '') === 'template' || $cfg['force'] || $text === '' || ! $out->openWindow($p));
        $extra = ['flow_mode' => $cfg['mode'] ?? 'text', 'flow_retained' => (bool) ($cfg['retention'] ?? false)];
        if ($hsm) {
            $out->approvedTemplate($p, $cfg['hsm']);
            $extra['flow_hsm'] = $cfg['hsm'];
            $text = 'HSM · '.$cfg['hsm'];
        } else {
            abort_unless($text !== '' && ($p->channel_type === 'webchat' || $out->openWindow($p)), 422);
        }
        if (isset($cfg['catalog'])) {
            $extra['flow_catalog'] = ['catalog' => $cfg['catalog'], 'sku' => $cfg['sku'], 'footer' => $cfg['footer']];
        }
        if (isset($cfg['asset'])) {
            $bytes = FlowData::bytes($this->n, $cfg['asset'], $p);
            $media = Media::store($this->n, $p->contact_id, $p->id, $bytes, $cfg['name']);
            $out->enqueue($p->contact_id, $p->id, '[Arquivo] '.$cfg['name'], 'ai', null, $media);
            if (! isset($cfg['options'])) {
                return;
            }
        }
        if (isset($cfg['header'])) {
            $path = 'flows/'.hash('sha256', $this->n->unit).'/'.$cfg['header'];
            $bytes = Crypt::decryptString(Storage::disk('local')->get($path));
            $media = Media::store($this->n, $p->contact_id, $p->id, $bytes, 'cabecalho', null, 'image');
            $out->enqueue($p->contact_id, $p->id, '[Imagem]', 'ai', null, $media);
        }
        if ($p->channel_type === 'whatsapp' && ($cfg['display'] ?? '') === 'buttons' && mb_strlen($text) <= 1024) {
            $buttons = [];
            foreach ($cfg['options'] as $i => $option) {
                $d = $cfg['details'][$i] ?? [];
                if ($d['visible'] ?? true) {
                    $buttons[] = ['type' => 'reply', 'reply' => ['id' => 'nexo:'.$option, 'title' => mb_substr(trim($option.' '.($d['description'] ?? '')), 0, 20)]];
                }
            }
            if ($buttons && count($buttons) <= 3 && count(array_unique(array_column(array_column($buttons, 'reply'), 'title'))) === count($buttons)) {
                $extra['flow_buttons'] = $buttons;
            }
        }
        $out->enqueue($p->contact_id, $p->id, $text, 'ai', null, $extra);
    }

    private function handoff(object $s, object $c, object $p, array $e, array $vars): void
    {
        $n = $this->n;
        $dist = new Distribution($n);
        $service = $e['service'];
        $rule = $n->settings('nx_service_'.$service);
        $name = $n->table('wa_setores')->where('id', $service)->value('nome');
        abort_unless($name && ($rule['active'] ?? true), 422);
        $open = $dist->working($rule['shift'] ?? null);
        $agent = null;
        if ($open && $e['agent'] && $n->table('wa_setor_membros')->where(['setor_id' => $service, 'user_id' => $e['agent']])->exists()) {
            $user = DB::table('nexo_auth_users')->where(['id' => $e['agent'], 'ativo' => 1])->lockForUpdate()->first();
            $candidate = clone $c;
            $candidate->setor_id = $service;
            if ($user && $n->grants($user->id)->contains('painel_agente') && $dist->reserve($candidate, $user->id)) {
                $agent = $user;
            }
        }
        if ($open && ! $agent && isset($e['config']['overflow'])) {
            $other = $vars[$e['config']['overflow']] ?? null;
            if ($other && $n->table('wa_setores')->where('id', $other)->exists() && ($n->settings('nx_service_'.$other)['active'] ?? true)) {
                $service = $other;
                $name = $n->table('wa_setores')->where('id', $service)->value('nome');
                $open = $dist->working($n->settings('nx_service_'.$service)['shift'] ?? null);
            }
        }
        if (! $agent && ! empty($e['config']['priority'])) {
            $n->save('priority_'.$p->id, true);
        }
        if (isset($e['config']['survey'])) {
            $n->save('flow_survey_'.$p->id, $e['config']['survey']);
        }
        $text = $open ? ($e['config']['message'] ?? '') : ($e['config']['away'] ?? 'Estamos fora do horário. Sua mensagem ficou na fila.');
        if (! $open) {
            $text .= (new ServiceClock($n))->notice($n->settings('nx_service_'.$service)['shift'] ?? null);
        }
        if ($text !== '') {
            $slot = (new ServiceClock($n))->window($n->settings('nx_service_'.$service)['shift'] ?? null);
            $text = strtr($text, ['{inicio}' => $slot['start'] ?? '—', '{fim}' => $slot['end'] ?? '—', '{servico}' => $name]);
            try {
                $this->send($p, ['text' => Variables::render($text, ['servico' => $name] + $vars), 'config' => []]);
            } catch (HttpExceptionInterface) {
                $this->trace($s, 'notice_blocked');
            }
        }
        $n->table('contacts')->where('id', $c->id)->update(['setor_id' => $service, 'atendente_id' => $agent?->id, 'atendente_nome' => $agent?->name, 'atendente_em' => $agent ? Nexo::now() : null]);
        $s->handoff_json = Crypt::encryptString(json_encode(['node' => $s->current_node_id, 'flow_id' => $s->flow_id, 'version_id' => $s->flow_version_id, 'service' => $service, 'queue' => $agent ? null : $service, 'requested' => $e['agent'], 'agent' => $agent?->id, 'open' => $open, 'variables' => $vars, 'at' => Nexo::now(), 'channel' => $p->channel_id, 'protocol' => $p->id], JSON_THROW_ON_ERROR));
    }

    private function finish(object $p, object $c, array $config): void
    {
        $stamp = Nexo::now();
        $this->n->table('atendimento_protocolos')->where('id', $p->id)->update(['encerrado_em' => $stamp, 'encerrado_por' => 'NEXO', 'resultado' => $config['result'] ?? 'encerrado']);
        if (isset($config['category'])) {
            $this->n->put('painel_estado', ['protocolo' => $p->id], ['categoria' => $config['category']]);
        }
        if ($config) {
            $this->n->save('flow_finish_'.$p->id, $config);
        }
        if (! empty($config['survey']) && ($p->channel_type === 'webchat' || config('nexo.dispatch'))) {
            $result = ['protocol' => $p->id, 'service' => $c->setor_id, 'number' => $c->wa_numero_id, 'invited' => $stamp];
            $result['outbound'] = (new Outbound($this->n))->enqueue($c->id, $p->id, InsightsController::QUESTION, 'bot', null, []);
            $this->n->add('service_results', $result);
        }
        $this->n->table('contacts')->where('id', $c->id)->update(['finalizada_em' => $stamp]);
    }

    public function fallback(object $c, ?object $session, ?string $service, string $reason): void
    {
        $target = $this->queue($c, $service);
        $this->trace($session, $reason);
        Log::warning('nexo.flow.fallback', ['scope' => hash('sha256', $this->n->unit), 'reason' => $reason, 'routed' => $target !== null]);
    }

    public function queue(object $c, ?string $service): ?string
    {
        $n = $this->n;
        $choices = $n->table('wa_setores')->orderBy('id')->pluck('nome', 'id');
        $target = collect([$service, ...$choices->keys()])->first(fn ($id) => $id && $choices->has($id) && ($n->settings('nx_service_'.$id)['active'] ?? true));
        $n->table('contacts')->where('id', $c->id)->update(['setor_id' => $target, 'atendente_id' => null, 'atendente_nome' => null, 'atendente_em' => null]);
        if (! $target) {
            Log::warning('nexo.flow.no_service', ['scope' => hash('sha256', $n->unit)]);
        }

        return $target;
    }

    private function trace(?object $s, string $event, ?string $node = null): void
    {
        $this->n->add('flow_traces', ['id' => Nexo::id('ft'), 'session_id' => $s?->id, 'node_id' => $node ?? $s?->current_node_id, 'event' => $event, 'created_at' => now()->format('Ymd H:i:s')]);
    }
}
