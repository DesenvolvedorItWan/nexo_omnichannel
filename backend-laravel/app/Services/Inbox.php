<?php

namespace App\Services;

use App\Jobs\InstagramProfile;
use App\Services\Channels\ChannelOrigin;
use App\Services\Channels\InboundMessage;
use App\Services\Channels\MessageStatus;
use App\Services\Channels\Outbound;
use App\Services\Flows\Engine;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Inbox
{
    public function __construct(private readonly Nexo $n) {}

    public function accept(InboundMessage $message): void
    {
        $n = $this->n;
        $channel = $message->channel;
        abort_unless($channel->active() && $channel->scope === $n->unit, 403);
        $type = $channel->label();
        $line = $channel->id;
        $remote = $message->remote;
        $event = $message->externalId;
        $body = $message->body;
        $name = $message->name;
        $downloads = $message->downloads;
        $meta = ['canal' => $type, 'numeroId' => $line, 'waId' => $event, 'state' => MessageStatus::Received->value] + $message->meta;
        $origin = ChannelOrigin::fields($channel, $remote);
        $fields = $origin + ['external_message_id' => $event, 'delivery_status' => MessageStatus::Received->value];
        $identity = hash('sha256', json_encode([$n->unit, $type, $line, $remote]));
        // Preserve pre-migration fingerprints. Webchat event IDs belong to a visitor session.
        $legacy = hash('sha256', $identity.':'.$event);
        $fingerprint = $channel->type === 'webchat' ? $legacy : hash('sha256', json_encode([$n->unit, $channel->type, $line, $event], JSON_THROW_ON_ERROR));
        Cache::lock('incoming:'.$identity, 30)->block(4, function () use ($n, $channel, $origin, $fields, $legacy, $fingerprint, $type, $line, $remote, $event, $body, $name, $meta, $downloads) {
            DB::transaction(function () use ($n, $channel, $origin, $fields, $legacy, $fingerprint, $type, $line, $remote, $event, $body, $name, $meta, $downloads) {
                // Serialize only this event, not adjacent missing keys in SQL Server's index.
                DB::statement("DECLARE @result int;
                    EXEC @result = sys.sp_getapplock @Resource = ?, @LockMode = 'Exclusive',
                        @LockOwner = 'Transaction', @LockTimeout = 4000;
                    IF @result < 0 THROW 51001, 'Inbound lock unavailable', 1;", ['nexo:incoming:'.$fingerprint]);
                if (DB::table('nexo_incoming')->whereIn('fingerprint', [$fingerprint, $legacy])->exists()) {
                    return;
                }
                $now = Nexo::now();
                DB::table('nexo_incoming')->insert(['fingerprint' => $fingerprint, 'scope_id' => $n->unit, 'received_at' => now()->format('Ymd H:i:s')]);
                $wa = $type === 'WhatsApp';
                $settings = ['service' => $channel->service] + $channel->settings;
                $social = $wa ? null : $n->table('nx_social')->where(['connector' => $line, 'remote' => $remote, 'source' => $settings['ref']])->first();
                $c = $wa ? $n->table('contacts')->where(['phone' => $remote, 'wa_numero_id' => $line])->first() : ($social ? $n->table('contacts')->where('id', $social->contact)->first() : null);
                $id = $c?->id ?? Nexo::id('cnt');
                if (! $c) {
                    $parent = $wa ? $n->table('contacts')->where('phone', $remote)->first() : null;
                    $code = $n->add('contacts', ['id' => $id, 'name' => $name ?: ($parent?->name ?? ($wa ? $remote : $type)),
                        'phone' => $wa ? $remote : 'social:'.Str::uuid(), 'cliente_id' => $parent?->cliente_id ?? $parent?->id,
                        'wa_numero_id' => $wa ? $line : null, 'dossier_json' => json_encode(['canal' => $type]), 'created_at' => $now]);
                    if (! $wa && ! $name) {
                        $n->table('contacts')->where('id', $id)->update(['name' => $type.' · '.$code]);
                    }
                }
                if (! $wa) {
                    $n->put('nx_social', ['contact' => $id], ['connector' => $line, 'remote' => $remote, 'source' => $settings['ref'], 'received' => now()->getTimestampMs()]);
                }
                if (! $downloads && ! isset($meta['imageUrl']) && $c?->finalizada_em && preg_match('/^nota\s+([1-5])$/iu', trim($body), $match)) {
                    $closed = $n->table('atendimento_protocolos')->where(['contact_id' => $id, 'encerrado_em' => $c->finalizada_em])->value('id');
                    $survey = $n->table('service_results')->where('protocol', $closed)->where('invited', '>=', now()->utc()->subDay()->format('Y-m-d\TH:i:s.v\Z'))->lockForUpdate()->first();
                    if ($survey) {
                        if ($survey->score === null) {
                            $n->table('service_results')->where('protocol', $closed)->update(['score' => (int) $match[1], 'answered' => $now]);
                            $n->add('messages', $fields + ['id' => Nexo::id('msg'), 'contact_id' => $id, 'protocolo_id' => $closed, 'sender' => 'client', 'body' => $body, 'meta_json' => json_encode(['survey' => true] + $meta, JSON_THROW_ON_ERROR), 'created_at' => $now]);
                        }

                        return;
                    }
                }
                $changed = ['last_message_at' => $now, 'finalizada_em' => null];
                // Lock a concrete parent even when the open protocol does not exist yet.
                $n->table('contacts')->where('id', $id)->lockForUpdate()->firstOrFail();
                $protocol = $n->table('atendimento_protocolos')->where('contact_id', $id)->whereNull('encerrado_em')->first();
                if ($protocol) {
                    $protocol = $n->table('atendimento_protocolos')->where('id', $protocol->id)->whereNull('encerrado_em')->lockForUpdate()->firstOrFail();
                }
                $pid = $protocol?->id ?? 'AT-'.strtoupper(bin2hex(random_bytes(10)));
                if ($protocol) {
                    if (! $protocol->channel_id) {
                        $n->table('atendimento_protocolos')->where('id', $pid)->update($origin);
                    } else {
                        abort_unless($protocol->channel_id === $line && $protocol->channel_type === $channel->type && $protocol->channel_binding === $origin['channel_binding'], 409, 'Origem divergente.');
                    }
                }
                if (! $protocol) {
                    $n->add('atendimento_protocolos', $origin + ['id' => $pid, 'contact_id' => $id, 'aberto_em' => $now]);
                    $changed += ['atendente_id' => null, 'atendente_nome' => null, 'atendente_em' => null];
                }
                $inbound = Nexo::id('msg');
                $private = $protocol && $n->table('flow_sessions')->where(['protocol_id' => $pid, 'is_open' => 1])->whereIn('status', ['collecting', 'uploading'])->exists();
                if ($private) {
                    if (isset($meta['uploadName'])) {
                        $meta['uploadName'] = 'anexo';
                    }
                    foreach ($downloads as $idx => $source) {
                        $downloads[$idx]['name'] = 'anexo';
                    }
                }
                if ($wa) {
                    if (preg_match('/^(sair|parar|cancelar|cancelar inscrição|descadastrar|stop)$/iu', trim($body))) {
                        (new Marketing($n))->record($remote, false, 'Descadastro pelo WhatsApp', 'cliente');
                    }
                    $decision = CampaignOrigin::decide($n, $origin, $meta, $inbound, $remote);
                    $fields += $decision;
                    if (! $protocol) {
                        unset($decision['provider_at']);
                        $n->table('atendimento_protocolos')->where('id', $pid)->update($decision);
                    }
                }
                if ($channel->type === 'webchat' && isset($meta['imageUrl'])) {
                    $meta += Media::save($n, $id, $pid, $meta['imageUrl'], $meta['uploadName'] ?? 'webchat');
                    Media::bind($n, $meta, (object) ($fields + ['id' => $inbound, 'contact_id' => $id, 'protocolo_id' => $pid]), 'webchat');
                    unset($meta['uploadName']);
                    unset($meta['imageUrl']);
                }
                foreach ($downloads as $index => $source) {
                    $meta['parts'][] = ['mediaStatus' => 'pending'];
                    MediaOutbox::stage($fingerprint, $index, $n->unit, $inbound, $origin['channel_binding'], $source);
                }
                $n->add('messages', $fields + ['id' => $inbound, 'contact_id' => $id, 'protocolo_id' => $pid, 'sender' => 'client', 'body' => $private ? '[Resposta protegida]' : $body, 'meta_json' => json_encode($meta), 'created_at' => $now]);
                if ($channel->type === 'webchat') {
                    Realtime::visitorChanged($origin['channel_binding']);
                }
                if ($channel->type === 'instagram' && config('nexo.dispatch') && ! empty($channel->config()['token']) && ! Cache::has('ig-profile:'.$origin['channel_binding'])) {
                    InstagramProfile::dispatch($n->unit, $pid, $origin['channel_binding'])->onQueue('media')->afterCommit();
                }
                if (isset($meta['ad']['source_id'])) {
                    $ref = $meta['ad'];
                    $n->put('nx_meta_sources', ['kind' => 'WhatsApp', 'external' => $event], ['contact' => $id, 'ad' => $ref['source_id'], 'campaign' => $ref['campaign_id'] ?? '', 'origin' => $ref['ctwa_clid'] ?? '', 'title' => Str::limit($ref['headline'] ?? '', 160), 'created' => $now]);
                }
                $text = trim(strtolower(Str::ascii($body)));
                $returnFlow = false;
                if ($protocol && $n->table('painel_estado')->where('protocolo', $pid)->value('pendente')) {
                    $resume = $n->settings('nx_service_'.$c->setor_id)['resume'] ?? 'keep';
                    if ($resume !== 'keep') {
                        $n->table('painel_estado')->where('protocolo', $pid)->update(['pendente' => 0]);
                        if (in_array($resume, ['queue', 'flow']) || ($resume === 'offline' && (! $c->atendente_id || ! (new Distribution($n))->online($c->atendente_id)))) {
                            $changed += ['atendente_id' => null, 'atendente_nome' => null, 'atendente_em' => null];
                            if ($resume === 'flow') {
                                $changed['setor_id'] = null;
                                $returnFlow = true;
                            } else {
                                $n->save('priority_'.$pid, true);
                            }
                        }
                    }
                }
                $engine = new Engine($n);
                $handled = false;
                $flowId = $settings['flow_id'] ?? null;
                $eligible = ! $protocol || ! $c?->setor_id || $returnFlow;
                if ($protocol && ! $returnFlow) {
                    $handled = $engine->handleInput($pid, $inbound, $body);
                }
                if (! $handled && $eligible && ($flowId || (! $channel->service && ! config('nexo.legacy_flow')))) {
                    if (! $protocol || $returnFlow) {
                        $changed['setor_id'] = null;
                    }
                    $n->table('contacts')->where('id', $id)->update($changed);
                    if ($flowId && (! $protocol || $returnFlow)) {
                        $engine->start($pid, $flowId, $inbound, $body, $channel->service);
                    } elseif ($flowId) {
                        $engine->fallback((object) ['id' => $id], null, $channel->service, 'missing_session');
                    } else {
                        $engine->fallback((object) ['id' => $id], null, $channel->service, 'legacy_disabled');
                    }
                    $changed = [];
                } elseif (! $handled && $eligible) {
                    $target = $settings['service'] ?? '';
                    $flow = $n->settings('leal_atendimento');
                    $auto = ! $wa || ($settings['auto'] ?? false);
                    $reply = null;
                    if (! $target) {
                        $stage = $n->settings('nx_stage_'.$id, '');
                        $time = now((new ServiceClock($n))->zone);
                        if ($auto && ($flow['enabled'] ?? false) && ! in_array($text, ['1', '2', '3', '4', 'atendimento', 'atendente', 'humano', 'sair', 'stop'])) {
                            $text = (new Dialogflow)->intent($n, $id, $body, $c?->setor_id ?? '') ?? $text;
                        }
                        $decision = $this->triage($text, $stage, (bool) $auto, $time->dayOfWeek, $time->format('H:i'), $name, $type);
                        $target = $decision['target'];
                        $reply = $decision['reply'];
                        $n->save('nx_stage_'.$id, $decision['stage']);
                    }
                    if ($target && ($n->settings('nx_service_'.$target)['active'] ?? true)) {
                        $changed['setor_id'] = $target;
                        $calendar = new ServiceClock($n);
                        $shift = $n->settings('nx_service_'.$target)['shift'] ?? null;
                        if (! $calendar->working($shift)) {
                            $reply = strtr($flow['away'] ?? 'Estamos fora do expediente. Sua mensagem ficou na fila.', ['{inicio}' => $flow['start'] ?? '08:00', '{fim}' => $flow['end'] ?? '18:00', '{servico}' => $n->table('wa_setores')->where('id', $target)->value('nome') ?? '']).$calendar->notice($shift);
                        }
                    }
                    if ($reply) {
                        $this->outgoing($id, $pid, $reply, 'ai');
                    }
                }
                if ($changed) {
                    $n->table('contacts')->where('id', $id)->update($changed);
                }
                (new Distribution($n))->schedule();
                Realtime::changed($n->unit);
            });
        });
        if ($downloads) {
            MediaOutbox::publish($fingerprint);
        }
    }

    public function triage(string $text, string $stage, bool $auto, int $day, string $clock, string $name, string $channel): array
    {
        $n = $this->n;
        $flow = $n->settings('leal_atendimento');
        $reply = null;
        $target = null;
        $projectName = '';
        $start = $flow['start'] ?? '08:00';
        $end = $flow['end'] ?? '18:00';
        $calendar = new ServiceClock($n);
        $instant = now($calendar->zone);
        $instant->addDays($day - $instant->dayOfWeek)->setTimeFromTimeString($clock);
        $open = $calendar->working(null, $instant);
        $dest = match (true) {
            $stage === 'client' && $text === '2' => 'CX',
            $stage === 'client' && in_array($text, ['1', '3', '4']) => 'Relacionamento',
            $text === '4' => 'client',
            (bool) preg_match('/\b(cx|defeito|vazamento|assistencia|garantia|reclamacao|manutencao)\b/', $text) => 'CX',
            (bool) preg_match('/\b(boleto|contrato|relacionamento|chaves|pagamento|parcela)\b/', $text) => 'Relacionamento',
            in_array($text, ['1', '2']) || (bool) preg_match('/\b(comercial|comprar|venda|preco|financiar|corretor)\b/', $text) => 'Comercial',
            in_array($text, ['3', 'atendimento', 'atendente', 'humano']) || ($stage === 'retry' && ($flow['escalate'] ?? true)) => $flow['direct'] ?? 'Relacionamento',
            default => '',
        };
        $matched = null;
        if (! $dest) {
            foreach ($n->table('estate_projects')->get(['name', 'location', 'phase', 'material']) as $project) {
                if ($project->name && str_contains($text, strtolower(Str::ascii($project->name)))) {
                    $matched = $project;
                    $dest = 'Comercial';
                    break;
                }
            }
        }
        if (! $dest) {
            foreach ($flow['projects'] ?? [] as $project) {
                if ($project && str_contains($text, strtolower(Str::ascii($project)))) {
                    $dest = 'Comercial';
                    $projectName = $project;
                    break;
                }
            }
        }
        if (! $auto || ! ($flow['enabled'] ?? false)) {
            $dest = $flow['direct'] ?? 'Relacionamento';
        }
        if ($dest === 'client' || ! $dest) {
            $welcome = in_array($text, ['oi', 'ola', 'bom dia', 'boa tarde', 'boa noite']);
            $reply = $dest === 'client' ? ($flow['client'] ?? '1 - Boletos e pagamentos • 2 - Reclamações • 3 - Cadastro • 4 - Atendimento') :
                ($welcome ? ($flow['welcome'] ?? "Olá! Seja bem-vindo ao atendimento da Leal Moreira. 😊\n\nComo podemos ajudar você hoje?") : ($flow['fallback'] ?? 'Não entendi. Para falar com uma pessoa, digite atendimento.'));
            $next = $dest ?: ($welcome ? 'welcome' : 'retry');
        } else {
            $target = $n->table('wa_setores')->where('nome', $dest)->value('id');
            $next = 'welcome';
            if ($auto && ($flow['enabled'] ?? false)) {

                $start = $flow['start'] ?? '08:00';
                $end = $flow['end'] ?? '18:00';
                $open = $calendar->working($n->settings('nx_service_'.$target)['shift'] ?? null, $instant);
                $reply = strtr($open ? ($flow['handoff'] ?? 'Vou encaminhar você para {servico}.') : ($flow['away'] ?? 'Nosso atendimento funciona das {inicio} às {fim}.'), ['{servico}' => $dest, '{inicio}' => $start, '{fim}' => $end]);
            }
        }

        $projectName = $matched->name ?? $projectName;
        if ($reply) {
            $vars = ['{nome}' => $name, '{canal}' => $channel, '{dia}' => ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'][$day],
                '{hora}' => $clock, '{inicio}' => $start, '{fim}' => $end, '{servico}' => $dest, '{empreendimento}' => $projectName,
                '{periodo}' => $clock < '12:00' ? 'manhã' : ($clock < '18:00' ? 'tarde' : 'noite'), '{saudacao}' => $clock < '12:00' ? 'Bom dia' : ($clock < '18:00' ? 'Boa tarde' : 'Boa noite')];
            foreach ($flow['globals'] ?? [] as $v) {
                if (! str_contains($v, '=')) {
                    continue;
                }
                [$key,$value] = explode('=', $v, 2);
                $vars += ['{'.trim($key).'}' => trim($value)];
            }
            $reply = strtr($reply, $vars);
            if ($matched && ($flow['projectInfo'] ?? false)) {
                $reply = implode(' · ', array_filter([$matched->name, $matched->location, $matched->phase, $matched->material]))."\n".$reply;
            }
        }

        return ['stage' => $next, 'reply' => $reply, 'service' => $target ? $dest : null, 'target' => $target, 'project' => $projectName, 'open' => $open, 'engine' => 'NEXO'];
    }

    public function outgoing(string $contact, string $protocol, string $body, string $sender, ?string $name = null, array $extra = []): string
    {
        return (new Outbound($this->n))->enqueue($contact, $protocol, $body, $sender, $name, $extra);
    }
}
