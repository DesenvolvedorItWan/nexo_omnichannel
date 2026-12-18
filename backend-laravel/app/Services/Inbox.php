<?php

namespace App\Services;

use App\Jobs\SendReply;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Inbox
{
    public function __construct(private readonly Nexo $n) {}

    public function accept(string $type, string $line, string $remote, string $event, string $body, string $name = '', array $meta = []): void
    {
        $n = $this->n;
        $identity = hash('sha256', json_encode([$n->unit, $type, $line, $remote]));
        Cache::lock('incoming:'.$identity, 30)->block(4, function () use ($n, $identity, $type, $line, $remote, $event, $body, $name, $meta) {
            DB::transaction(function () use ($n, $identity, $type, $line, $remote, $event, $body, $name, $meta) {
                $fingerprint = hash('sha256', $identity.':'.$event);
                if (DB::table('nexo_incoming')->where('fingerprint', $fingerprint)->exists()) {
                    return;
                }
                $now = Nexo::now();
                DB::table('nexo_incoming')->insert(['fingerprint' => $fingerprint, 'scope_id' => $n->unit, 'received_at' => now()->format('Ymd H:i:s')]);
                $wa = $type === 'WhatsApp';
                $settings = $wa ? $n->settings('nx_channel_'.$line) : collect($n->settings('itwan_connectors'))->firstWhere('id', $line);
                $social = $wa ? null : $n->table('nx_social')->where(['connector' => $line, 'remote' => $remote, 'source' => $settings['ref']])->first();
                $c = $wa ? $n->table('contacts')->where(['phone' => $remote, 'wa_numero_id' => $line])->first() : ($social ? $n->table('contacts')->where('id', $social->contact)->first() : null);
                $id = $c?->id ?? Nexo::id('cnt');
                if (! $c) {
                    $parent = $wa ? $n->table('contacts')->where('phone', $remote)->first() : null;
                    $n->add('contacts', ['id' => $id, 'name' => $name ?: ($parent?->name ?? ($wa ? $remote : $type.' · '.substr($id, -5))),
                        'phone' => $wa ? $remote : 'social:'.Str::uuid(), 'cliente_id' => $parent?->cliente_id ?? $parent?->id,
                        'wa_numero_id' => $wa ? $line : null, 'dossier_json' => json_encode(['canal' => $type]), 'created_at' => $now]);
                }
                if (! $wa) {
                    $n->put('nx_social', ['contact' => $id], ['connector' => $line, 'remote' => $remote, 'source' => $settings['ref'], 'received' => now()->getTimestampMs()]);
                }
                if ($c?->finalizada_em && preg_match('/^nota\s+([1-5])$/iu', trim($body), $match)) {
                    $closed = $n->table('atendimento_protocolos')->where(['contact_id' => $id, 'encerrado_em' => $c->finalizada_em])->value('id');
                    $survey = $n->table('service_results')->where('protocol', $closed)->where('invited', '>=', now()->utc()->subDay()->format('Y-m-d\TH:i:s.v\Z'))->lockForUpdate()->first();
                    if ($survey) {
                        if ($survey->score === null) {
                            $n->table('service_results')->where('protocol', $closed)->update(['score' => (int) $match[1], 'answered' => $now]);
                            $n->add('messages', ['id' => Nexo::id('msg'), 'contact_id' => $id, 'protocolo_id' => $closed, 'sender' => 'client', 'body' => $body, 'meta_json' => '{"survey":true}', 'created_at' => $now]);
                        }

                        return;
                    }
                }
                $changed = ['last_message_at' => $now, 'finalizada_em' => null];
                $protocol = $n->table('atendimento_protocolos')->where('contact_id', $id)->whereNull('encerrado_em')->lockForUpdate()->first();
                $pid = $protocol?->id ?? 'AT-'.strtoupper(bin2hex(random_bytes(10)));
                if (! $protocol) {
                    $n->add('atendimento_protocolos', ['id' => $pid, 'contact_id' => $id, 'aberto_em' => $now]);
                    $changed += ['atendente_id' => null, 'atendente_nome' => null, 'atendente_em' => null];
                }
                $meta += ['canal' => $type, 'numeroId' => $line, 'waId' => $event];
                $inbound = Nexo::id('msg');
                if ($wa) {
                    if (preg_match('/^(sair|parar|cancelar|cancelar inscrição|descadastrar|stop)$/iu', trim($body))) {
                        (new Marketing($n))->record($remote, false, 'Descadastro pelo WhatsApp', 'cliente');
                    }
                    if (! empty($meta['replyTo'])) {
                        $n->table('marketing_receipts')->where(['number' => $line, 'message' => $meta['replyTo'], 'phone' => $remote])
                            ->whereNull('answered')->update(['reply' => $inbound, 'answered' => $now]);
                    }
                }
                $n->add('messages', ['id' => $inbound, 'contact_id' => $id, 'protocolo_id' => $pid, 'sender' => 'client', 'body' => $body, 'meta_json' => json_encode($meta), 'created_at' => $now]);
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
                if (! $protocol || ! $c?->setor_id || $returnFlow) {
                    $target = $settings['service'] ?? '';
                    $flow = $n->settings('leal_atendimento');
                    $auto = ! $wa || $n->table('wa_numeros')->where('id', $line)->value('resposta_automatica');
                    $reply = null;
                    if (! $target) {
                        $stage = $n->settings('nx_stage_'.$id, '');
                        $time = now('America/Belem');
                        if ($auto && ($flow['enabled'] ?? false) && ! in_array($text, ['1', '2', '3', '4', 'atendimento', 'atendente', 'humano', 'sair', 'stop'])) {
                            $text = (new Dialogflow)->intent($n, $id, $body) ?? $text;
                        }
                        $decision = $this->triage($text, $stage, (bool) $auto, $time->dayOfWeek, $time->format('H:i'), $name, $type);
                        $target = $decision['target'];
                        $reply = $decision['reply'];
                        $n->save('nx_stage_'.$id, $decision['stage']);
                    }
                    if ($target && ($n->settings('nx_service_'.$target)['active'] ?? true)) {
                        $changed['setor_id'] = $target;
                    }
                    if ($reply) {
                        $this->outgoing($id, $pid, $reply, 'ai');
                    }
                }
                $n->table('contacts')->where('id', $id)->update($changed);
                (new Distribution($n))->schedule();
                Realtime::changed($n->unit);
            });
        });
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
        $open = in_array($day, $flow['days'] ?? [1, 2, 3, 4, 5]) && $clock >= $start && $clock < $end;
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
                $open = in_array($day, $flow['days'] ?? [1, 2, 3, 4, 5]) && $clock >= $start && $clock < $end;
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
        $n = $this->n;
        $social = $n->table('nx_social')->where('contact', $contact)->first();
        $connector = $social ? collect($n->settings('itwan_connectors'))->firstWhere('id', $social->connector) : null;
        if ($social) {
            abort_unless($connector && ($connector['active'] ?? true) && $connector['ref'] === $social->source, 409);
        }
        $type = $social ? ($connector['type'] === 'webchat' ? 'Webchat' : 'Instagram') : 'WhatsApp';
        $web = $type === 'Webchat';
        $id = Nexo::id('msg');
        $send = config('nexo.dispatch') && ! $web;
        $meta = $extra + ['canal' => $type, 'sent' => $web, 'state' => $web ? 'published' : ($send ? 'queued' : 'disabled')];
        $row = ['id' => $id, 'protocolo_id' => $protocol, 'contact_id' => $contact, 'sender' => $sender,
            'agent_name' => $name, 'body' => $body, 'created_at' => Nexo::now()];
        if ($web) {
            $channel = (new Channels\ChannelCatalog($n))->find('webchat', $social->connector);
            abort_unless($channel, 409);

            return $channel->adapter->send($n, $channel, (object) ['id' => $contact], (object) $row, $meta);
        }
        $n->add('messages', $row + ['meta_json' => json_encode($meta)]);
        if ($send) {
            SendReply::dispatch($n->unit, $id)->onQueue('replies')->afterCommit();
        }

        return $id;
    }
}
