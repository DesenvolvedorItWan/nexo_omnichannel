<?php

namespace App\Services\Flows;

use App\Services\Nexo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class FlowStore
{
    public function __construct(private Nexo $n) {}

    public function active(?string $id): ?object
    {
        if (! $id) {
            return null;
        }

        return $this->n->table('flows')->where(['id' => $id, 'status' => 'published', 'active' => 1])->whereNull('archived_at')->whereNotNull('current_version_id')->first();
    }

    public function binding(mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        abort_unless(is_string($id) && $this->active($id), 422, 'Fluxo não publicado ou inativo nesta unidade.');

        return $id;
    }

    public function version(string $id, string $flow): array
    {
        $v = $this->n->table('flow_versions')->where(['id' => $id, 'flow_id' => $flow, 'status' => 'published'])->firstOrFail();
        abort_unless(hash_equals($v->checksum, hash('sha256', $v->definition_json)), 409);

        return json_decode($v->definition_json, true, flags: JSON_THROW_ON_ERROR);
    }

    public function check(array $graph): void
    {
        $known = ['telefone', 'conta', 'tags', 'categoria', 'entrada', 'nome', 'primeiro_nome', 'dia', 'hora', 'canal', 'protocolo', 'contato_codigo', 'empreendimento', 'servico'];
        array_push($known, ...$this->n->table('flow_global_variables')->where('active', 1)->pluck('name')->all());
        foreach ($graph['nodes'] as $item) {
            if (isset(FlowConnections::TYPES[$item['type']])) {
                $cfg = $item['config'];
                FlowConnections::read($this->n, $cfg['connection'], $item['type']);
                $known[] = $cfg['statusVar'];
                array_push($known, ...array_values(FlowConnections::mapping($cfg['mapping'])));
            }
            if (in_array($item['type'], ['ura', 'set', 'dynamic', 'collect', 'cards', 'internal', 'return'])) {
                $known[] = $item['config']['variable'];
            }
            foreach ($item['config']['assignments'] ?? [] as $pair) {
                $known[] = $pair['variable'];
            }
        }
        foreach ($graph['nodes'] as $node) {
            $fields = $node['config'];
            Advanced::check($this->n, $node['type'], $fields);
            preg_match_all('/\{#([a-zA-Z_]\w*)/', json_encode($fields, JSON_THROW_ON_ERROR), $refs);
            $used = $node['type'] === 'dynamic' ? array_diff($refs[1], ['CONT']) : $refs[1];
            foreach (['inputVar', 'contextVar', 'contactVar', 'summaryVar', 'historyVar', 'subjectVar', 'idempotency', 'timeoutVar', 'fileVar'] as $key) {
                if (isset($fields[$key])) {
                    $used[] = $fields[$key];
                }
            }
            if (($fields['source'] ?? null) === 'variable') {
                $used[] = $fields['sourceVar'];
            }
            if (isset($fields['variable']) && in_array($node['type'], ['decision', 'redirect'])) {
                $used[] = $fields['variable'];
            }
            if (isset($fields['overflow'])) {
                $used[] = $fields['overflow'];
            }
            foreach ($used as $key) {
                abort_unless(in_array($key, $known, true), 422, "Variável inexistente em {$node['id']}: $key");
            }
            if ($node['type'] === 'ura' && isset($fields['header'])) {
                abort_unless(Storage::disk('local')->exists('flows/'.hash('sha256', $this->n->unit).'/'.$fields['header']), 422, 'Reenvie o cabeçalho nesta unidade.');
            }
            $c = $node['config'];
            if ($node['type'] === 'handoff') {
                abort_unless($this->n->table('wa_setores')->where('id', $c['service'])->exists() && ($this->n->settings('nx_service_'.$c['service'])['active'] ?? true), 422, 'Serviço indisponível.');
                if (isset($c['agent']) && ! str_starts_with($c['agent'], '{#')) {
                    abort_unless($this->n->table('wa_setor_membros')->where(['setor_id' => $c['service'], 'user_id' => $c['agent']])->exists(), 422, 'Agente fora do serviço.');
                }
            }
            if ($node['type'] === 'redirect' && isset($c['flow_id'])) {
                $this->binding($c['flow_id']);
            }
            if ($node['type'] === 'hours' && isset($c['shift'])) {
                abort_unless(collect($this->n->settings('itwan_work_hours'))->containsStrict('id', $c['shift']), 422, 'Grupo de horário inexistente.');
            }
        }
    }

    // Walk fixed redirects iteratively. A dynamic target is checked by the runner.
    private function checkRedirects(array $graph, string $id): void
    {
        $todo = [$graph];
        $seen = [];
        while ($todo) {
            $current = array_pop($todo);
            foreach ($current['nodes'] as $node) {
                $target = $node['config']['flow_id'] ?? null;
                if (! $target || isset($seen[$target])) {
                    continue;
                }
                abort_if($target === $id, 422, 'Ciclo entre fluxos com redirecionamento fixo.');
                $seen[$target] = true;
                abort_if(count($seen) > 200, 422, 'Muitos fluxos relacionados.');
                $flow = $this->active($target);
                if ($flow) {
                    $todo[] = $this->version($flow->current_version_id, $target);
                }
            }
        }
    }

    public function save(string $actor, array $data, ?string $id = null, string $action = 'save'): array
    {
        return DB::transaction(function () use ($actor, $data, $id, $action) {
            $n = $this->n;
            $now = now()->format('Ymd H:i:s');
            $flow = $id ? $n->table('flows')->where('id', $id)->whereNull('archived_at')->lockForUpdate()->firstOrFail() : null;
            $latest = $flow ? $n->table('flow_versions')->where('flow_id', $id)->orderByDesc('version')->first() : null;
            if (isset($data['revision'])) {
                abort_unless($latest && (int) $latest->version === (int) $data['revision'], 409, 'Este fluxo mudou em outra aba. Baixe sua cópia e reabra o fluxo.');
            }
            $previous = $latest ? json_decode($latest->definition_json, true, flags: JSON_THROW_ON_ERROR) : [];
            if (isset($data['restore'])) {
                abort_unless($flow && $action === 'save', 422);
                $saved = $n->table('flow_versions')->where(['flow_id' => $id, 'id' => $data['restore']])->firstOrFail();
                $data['definition'] = json_decode($saved->definition_json, true, flags: JSON_THROW_ON_ERROR);
                $previous['nodes'] = $data['definition']['nodes'];
            }
            if ($action === 'duplicate') {
                $data = ['name' => mb_substr($flow->name, 0, 150).' (cópia)', 'description' => $flow->description];
                $id = null;
                $flow = null;
                $latest = null;
            }
            if (! $flow) {
                $id = Nexo::id('flow');
                $n->add('flows', ['id' => $id, 'name' => $data['name'], 'description' => $data['description'] ?? null, 'code' => $data['code'] ?? strtoupper(substr($id, 5, 8)), 'created_by' => $actor, 'created_at' => $now, 'updated_at' => $now]);
            }
            $row = $n->table('flows')->where('id', $id);
            if (in_array($action, ['activate', 'deactivate', 'archive'], true)) {
                abort_if($action === 'activate' && ! $flow->current_version_id, 422);
                $row->update(['active' => $action === 'activate', 'updated_at' => $now] + ($action === 'archive' ? ['archived_at' => $now, 'status' => 'archived'] : []));

                return ['id' => $id, 'action' => $action];
            }
            $publish = $action === 'publish';
            $g = Graph::normalize($data['definition'] ?? ($previous ?: ['nodes' => [['type' => 'start', 'position' => ['x' => 0, 'y' => 0], 'config' => []]], 'edges' => []]), $publish, $previous);
            if ($publish) {
                $this->check($g);
                $this->checkRedirects($g, $id);
            }
            $json = json_encode($g, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $checksum = hash('sha256', $json);
            $version = (int) ($latest->version ?? 0) + 1;
            $vid = Nexo::id('ver');
            $n->add('flow_versions', ['id' => $vid, 'flow_id' => $id, 'version' => $version, 'definition_json' => $json, 'checksum' => $checksum, 'status' => $publish ? 'published' : 'draft', 'published_at' => $publish ? $now : null, 'published_by' => $publish ? $actor : null, 'created_at' => $now]);
            $patch = array_intersect_key($data, array_flip(['name', 'description']));
            if ($publish) {
                $patch += ['current_version_id' => $vid, 'status' => 'published', 'active' => $flow?->current_version_id ? (bool) $flow->active : true];
            }
            $row->update($patch + ['updated_at' => $now]);

            return ['id' => $id, 'version_id' => $vid, 'version' => $version, 'definition' => $g, 'checksum' => $checksum];
        }, 3);
    }
}
