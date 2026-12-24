<?php

namespace App\Http\Controllers;

use App\Services\Channels\ChannelCatalog;
use App\Services\Flows\Advanced;
use App\Services\Flows\Emulator;
use App\Services\Flows\FlowConnections;
use App\Services\Flows\FlowData;
use App\Services\Flows\FlowStore;
use App\Services\Flows\Graph;
use App\Services\Media;
use App\Services\Nexo;
use App\Services\UploadScanner;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class FlowController
{
    public function connection(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $d = $r->validate(['action' => 'required|in:save,test,activate,disable', 'id' => 'string|max:40', 'name' => 'string|max:80', 'type' => 'string|max:20', 'config' => 'array']);

        return Cache::lock('flow-connection:'.$n->unit, 20)->block(2, fn () => FlowConnections::change($n, $r->attributes->get('actor')->id, $d));
    }

    public function index(Request $r): array
    {
        $n = $r->attributes->get('nexo');

        $bound = (new ChannelCatalog($n))->all()->groupBy(fn ($ch) => $ch->settings['flow_id'] ?? '');
        $sessions = $n->table('flow_sessions')->where('is_open', 1)->groupBy('flow_id')->selectRaw('flow_id, COUNT(*) AS total')->pluck('total', 'flow_id');
        $flows = $n->table('flows')->whereNull('archived_at')->orderBy('name')->get()->map(function ($f) use ($bound, $sessions) {
            $f->channels = $bound->get($f->id, collect())->pluck('name')->values();
            $f->sessions = $sessions->get($f->id, 0);

            return $f;
        });
        $globals = $n->table('flow_global_variables')->orderBy('name')->get()->map(function ($g) {
            $g->code = strtoupper(substr($g->id, 3, 8));
            $g->value = match ($g->type) {
                'text' => Crypt::decryptString($g->value),'flow' => $g->flow_id,'agent' => $g->agent_id
            };

            return $g;
        });

        return compact('flows', 'globals') + ['unit' => $n->unit, 'connections' => FlowConnections::listing($n), 'catalogs' => array_values(array_unique(Advanced::catalogs($n))), 'registry' => Graph::registry(), 'services' => $n->table('wa_setores')->orderBy('nome')->get(['id', 'nome']), 'shifts' => $n->settings('itwan_work_hours'), 'agents' => DB::table('nexo_auth_users')->where('ativo', 1)->whereIn('id', $n->table('wa_setor_membros')->select('user_id'))->get(['id', 'name'])];
    }

    public function asset(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $d = $r->validate(['file' => 'required|string|max:8388608', 'image' => 'boolean']);
        $raw = base64_decode($d['file'], true);
        abort_unless($raw, 422);
        $meta = FlowData::asset($n, $raw, $r->boolean('image'));
        Media::signature($meta['mime'], $raw);
        app(UploadScanner::class)->bytes($raw);
        $key = hash('sha256', $raw);
        abort_unless(Storage::disk('local')->put(Advanced::path($n, $key), Crypt::encryptString($raw)), 500);

        return ['asset' => $key] + $meta;
    }

    public function source(Request $r): array
    {
        $d = $r->validate(['name' => 'required|string|regex:/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', 'options' => 'required|array|list|max:30']);
        $items = Advanced::options(json_encode($d['options'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $r->attributes->get('nexo')->save('flow_source_'.$d['name'], json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return ['count' => count($items)];
    }

    public function header(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $r->validate(['file' => 'required|string|max:1398104']);
        $raw = base64_decode($r->input('file'), true);
        abort_unless($raw && strlen($raw) <= 1048576, 422, 'Envie uma imagem de até 1 MB.');
        $size = @getimagesizefromstring($raw);
        abort_unless($size && $size[0] * $size[1] <= 24000000 && in_array($size['mime'], ['image/png', 'image/jpeg'], true) && $size['mime'] === (new \finfo(FILEINFO_MIME_TYPE))->buffer($raw), 422, 'Imagem inválida.');
        Media::signature($size['mime'], $raw);
        app(UploadScanner::class)->bytes($raw);
        $hash = hash('sha256', $raw);
        abort_unless(Storage::disk('local')->put('flows/'.hash('sha256', $n->unit).'/'.$hash, Crypt::encryptString($raw)), 500);

        return ['header' => $hash];
    }

    public function versions(Request $r, string $id)
    {
        $n = $r->attributes->get('nexo');
        abort_unless($n->table('flows')->where('id', $id)->exists(), 404);

        return $n->table('flow_versions')->where('flow_id', $id)->orderByDesc('version')->paginate(10)->through(function ($row) {
            $row->definition = json_decode($row->definition_json, true);
            unset($row->definition_json);

            return $row;
        });
    }

    public function change(Request $r, ?string $id = null, string $action = 'save'): array
    {
        $n = $r->attributes->get('nexo');
        $data = $r->validate(['name' => ($id ? 'sometimes' : 'required').'|string|max:160', 'description' => 'nullable|string|max:2000', 'revision' => 'integer|min:1', 'restore' => 'string|max:64', 'definition' => 'sometimes|array']);

        return (new FlowStore($n))->save($r->attributes->get('actor')->id, $data, $id, $action);
    }

    public function preview(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $d = $r->validate(['definition' => 'required|array', 'variables' => 'array|max:50', 'variables.*' => 'string|max:1000', 'inputs' => 'array|list|max:30', 'inputs.*' => 'nullable|string|max:4000']);
        $g = Graph::normalize($d['definition']);
        (new FlowStore($n))->check($g);
        if ($r->is('*/validate')) {
            return ['valid' => true, 'definition' => $g];
        }

        return (new Emulator($n, $r))->play($g, $d);
    }

    public function global(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $d = $r->validate(['name' => 'required|string|regex:/^[A-Za-z][A-Za-z_0-9]{0,63}$/', 'type' => 'required|in:text,flow,agent', 'value' => 'required|string|max:4000', 'active' => 'boolean']);
        $value = trim($d['value']);
        if ($d['type'] === 'flow') {
            (new FlowStore($n))->binding($value);
        }
        if ($d['type'] === 'agent') {
            abort_unless($n->table('wa_setor_membros')->where('user_id', $value)->exists(), 422);
        }
        DB::transaction(function () use ($n, $d, $value) {
            $prev = $n->table('flow_global_variables')->where('name', $d['name'])->lockForUpdate()->first();
            $n->put('flow_global_variables', ['name' => $d['name']], ['id' => $prev?->id ?? Nexo::id('gv'), 'created_at' => $prev ? Carbon::parse($prev->created_at)->format('Ymd H:i:s') : now()->format('Ymd H:i:s'), 'updated_at' => now()->format('Ymd H:i:s'), 'active' => $d['active'] ?? true, 'type' => $d['type'], 'value' => $d['type'] === 'text' ? Crypt::encryptString($value) : null, 'flow_id' => $d['type'] === 'flow' ? $value : null, 'agent_id' => $d['type'] === 'agent' ? $value : null]);
        });

        return ['ok' => true];
    }
}
