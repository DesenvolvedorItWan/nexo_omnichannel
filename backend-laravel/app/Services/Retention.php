<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class Retention
{
    private const REMOVED = '[Conteúdo removido por retenção]';

    private const MEDIA = ['parts', 'files', 'media', 'mediaId', 'fileName', 'filename', 'imageUrl', 'videoUrl', 'audioUrl', 'fileUrl', 'mime', 'kind', 'size', 'mediaStatus', 'uploadName'];

    private const PROFILE = ['email', 'doc', 'city', 'notes', 'niche', 'dossier_json', 'recommended_product_id', 'origin_source', 'origin_medium', 'origin_campaign', 'origin_content', 'origin_term', 'origin_gclid', 'origin_ref', 'cep', 'geo_lat', 'geo_lng', 'geo_precisao', 'geo_chave', 'geo_cidade', 'geo_uf', 'transferido_motivo', 'ciclo_motivo', 'perdido_motivo', 'cliente_id', 'stage', 'deal_value', 'vendedor_nome', 'vendedor_id', 'carteira_setor'];

    public function __construct(private readonly Nexo $n) {}

    // Called in a transaction. Rebuild the entire plan under locks before applying.
    public function plan(int $code, array $policy, ?string $expected = null): array
    {
        $n = $this->n;
        $contact = $n->table('contacts')->where('code', $code)->lockForUpdate()->first();
        abort_unless($contact, 404, 'Contato não encontrado nesta unidade.');
        $id = $contact->id;
        $protocols = $n->table('atendimento_protocolos')->where('contact_id', $id);
        $messages = $n->table('messages')->where('contact_id', $id);
        $notes = $n->table('notas_internas')->where('contact_id', $id);
        $media = $n->table('media')->where('contact_id', $id);
        $pids = (clone $protocols)->selectRaw('id COLLATE Latin1_General_100_BIN2');
        $flows = $n->table('flow_sessions')->whereIn('protocol_id', $pids);
        $events = $n->table('atendimento_eventos')->whereIn('protocolo_id', $pids);
        $blocked = [];
        $counts = [];
        $latest = 0;
        $state = hash_init('sha256');
        $record = static function ($value) use ($state) {
            hash_update($state, json_encode($value, JSON_THROW_ON_ERROR)."\n");
        };
        $record([$contact, $policy]);
        $date = static function ($value) use (&$latest, &$blocked) {
            $ts = is_string($value) && preg_match('/^\d{4}-\d\d-\d\d(?:[T ]\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)?)?$/D', $value) ? strtotime($value) : false;
            if ($ts && date_parse($value)['warning_count']) {
                $ts = false;
            }
            if (! $ts || $ts < 1) {
                $blocked['date'] = 'Há datas ausentes ou inválidas.';
            } else {
                $latest = max($latest, $ts);
            }
        };
        $date($contact->created_at);
        foreach ([$contact->last_message_at, $contact->updated_at] as $at) {
            if ($at !== null) {
                $date($at);
            }
        }
        if (str_starts_with((string) $contact->phone, 'retired:')) {
            $blocked['done'] = 'Contato já desidentificado.';
        }
        if (empty($policy['revision'])) {
            $blocked['policy'] = 'Defina os prazos da empresa antes de aplicar.';
        }
        if (! Schema::hasTable('nexo_reply_outbox')) {
            $blocked['schema'] = 'A migração 000021 da fila de respostas está pendente.';
        } elseif ($n->table('reply_outbox')->whereIn('message_id', (clone $messages)->selectRaw('id COLLATE Latin1_General_100_BIN2'))->lockForUpdate()->exists()) {
            $blocked['queue'] = 'Há respostas em fila.';
        }
        $refs = 0;
        $hasContent = false;
        foreach (['protocols' => $protocols, 'messages' => $messages, 'notes' => $notes, 'media' => $media, 'flows' => $flows, 'events' => $events] as $kind => $query) {
            $counts[$kind] = 0;
            $q = (clone $query)->lockForUpdate()->orderBy('id');
            if ($kind === 'media') {
                $q->select(['id', 'protocol', 'message_id', 'byte_size', 'filename', 'mime'])->selectRaw("CONVERT(varchar(64), HASHBYTES('SHA2_256', payload), 2) AS fingerprint");
            }
            foreach ($q->cursor() as $row) {
                $counts[$kind]++;
                $record($row);
                if ($kind === 'protocols') {
                    if (! $row->encerrado_em) {
                        $blocked['open'] = 'Existe atendimento aberto.';
                    } else {
                        $date($row->encerrado_em);
                    }
                }
                if ($kind === 'messages' && ($row->body !== self::REMOVED || $row->meta_json !== '{}')) {
                    $hasContent = true;
                }
                if ($kind === 'notes' && $row->corpo !== self::REMOVED) {
                    $hasContent = true;
                }
                if ($kind === 'flows' && $row->updated_at) {
                    $date($row->updated_at);
                }
                if ($kind === 'flows' && $row->is_open) {
                    $blocked['flow'] = 'Existe fluxo em andamento.';
                }
                if ($kind === 'notes' || $kind === 'messages') {
                    $date($row->created_at);
                }
                if ($kind === 'events') {
                    $date($row->criado_em);
                }
                if ($kind === 'messages') {
                    if ($row->delivery_status === 'queued') {
                        $blocked['queue'] = 'Há respostas em fila.';
                    }
                    $meta = json_decode($row->meta_json ?? '{}', true);
                    if (! is_array($meta)) {
                        $blocked['invalid'] = 'Há mensagens com metadados inválidos.';
                    } elseif (array_intersect(self::MEDIA, array_keys($meta))) {
                        $refs++;
                        foreach ($meta['parts'] ?? [$meta] as $part) {
                            if (in_array($part['mediaStatus'] ?? '', ['pending', 'downloading', 'queued'], true)) {
                                $blocked['pending'] = 'Há anexos em processamento.';
                            }
                        }
                    }
                }
            }
        }
        if (! $counts['protocols'] && ($counts['media'] || $counts['messages'] || $counts['notes'])) {
            $blocked['orphan'] = 'Histórico sem protocolo para revisão.';
        }
        if ((clone $media)->where(fn ($q) => $q->whereNull('protocol')->orWhereNotIn('protocol', $pids))->exists()) {
            $blocked['orphan'] = 'Anexo sem protocolo correspondente.';
        }
        foreach ([$messages, $notes] as $linked) {
            if ((clone $linked)->where(fn ($q) => $q->whereNull('protocolo_id')->orWhereNotIn('protocolo_id', $pids))->exists()) {
                $blocked['orphan'] = 'Há mensagens ou notas sem protocolo correspondente.';
            }
        }
        $age = (int) floor((now()->timestamp - $latest) / 86400);
        $actions = [];
        foreach (['media', 'messages', 'contact'] as $kind) {
            if (isset($policy[$kind]) && $age >= $policy[$kind]) {
                $actions[] = $kind;
            }
        }
        if (! $actions) {
            $blocked['age'] = 'Nenhum prazo vencido.';
        }
        if (in_array('contact', $actions, true)) {
            foreach (['marketing_targets' => 'contact', 'marketing_receipts' => 'contact', 'recipient_data' => 'contact', 'painel_envios' => 'contato', 'estate_properties' => 'owner', 'itwan_external_links' => 'contact'] as $table => $field) {
                if ($n->table($table)->where($field, $id)->lockForUpdate()->exists()) {
                    $blocked['links'] = 'Revise vínculos com campanhas, envios, imóveis ou sistemas externos antes de desidentificar.';
                }
            }
            if ($n->table('contacts')->where('cliente_id', $id)->lockForUpdate()->exists() || $contact->cliente_id) {
                $blocked['group'] = 'Revise o vínculo entre cadastros do cliente.';
            }
            foreach (['nx_social', 'nx_meta_sources', 'estate_clients', 'estate_interests'] as $table) {
                $rows = $n->table($table)->where('contact', $id)->lockForUpdate()->get()->sortBy(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR))->values();
                $counts[$table] = $rows->count();
                $record($rows);
            }
        }
        $counts['mediaReferences'] = $refs;
        if (! in_array('messages', $actions, true) && ! $refs && ! $counts['media']) {
            $blocked['empty'] = 'Sem anexos elegíveis.';
        }
        if ($actions === ['media', 'messages'] && ! $hasContent && ! $refs && ! $counts['media'] && ! $counts['events'] && ! $counts['flows']) {
            $blocked['empty'] = 'Não há conteúdo pendente de remoção.';
        }
        $record([$actions, $counts, $blocked]);
        $plan = ['code' => $code, 'counts' => $counts, 'days' => $latest ? max(0, $age) : null, 'actions' => $actions, 'blocked' => array_values($blocked), 'digest' => hash_final($state)];
        if ($expected === null) {
            return $plan;
        }
        abort_unless(config('nexo.privacy_apply') === true && DB::transactionLevel() > 0 && hash_equals($expected, $plan['digest']), 409, 'Dados alterados. Simule novamente.');
        abort_if($blocked, 409, 'Operação bloqueada. Simule novamente.');
        $media->delete();
        if (in_array('messages', $actions, true)) {
            $messages->update(['body' => self::REMOVED, 'meta_json' => '{}']);
            $notes->update(['corpo' => self::REMOVED]);
            $events->update(['detalhes_json' => '{}']);
            $flows->update(['variables_json' => Crypt::encryptString('{}'), 'handoff_json' => null]);
            $protocols->update(['resultado' => null]);
        } else {
            $messages->select(['id', 'meta_json'])->chunkById(25, function ($rows) use ($n) {
                foreach ($rows as $row) {
                    $meta = json_decode($row->meta_json ?? '{}', true);
                    if (! array_intersect(self::MEDIA, array_keys($meta))) {
                        continue;
                    }
                    $n->table('messages')->where('id', $row->id)->update(['meta_json' => json_encode((object) array_diff_key($meta, array_flip(self::MEDIA)), JSON_THROW_ON_ERROR)]);
                }
            }, 'id');
        }
        if (in_array('contact', $actions, true)) {
            foreach (['nx_social', 'nx_meta_sources', 'estate_clients', 'estate_interests'] as $table) {
                $n->table($table)->where('contact', $id)->delete();
            }
            $n->table('contacts')->where('id', $id)->update(['name' => 'Contato anonimizado', 'phone' => Nexo::id('retired:')] + array_fill_keys(self::PROFILE, null));
        }

        return $plan;
    }
}
