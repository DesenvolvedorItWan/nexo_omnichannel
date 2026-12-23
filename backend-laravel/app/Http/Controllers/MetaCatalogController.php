<?php

namespace App\Http\Controllers;

use App\Services\Channels\ChannelCatalog;
use App\Services\MetaGraph;
use App\Services\Nexo;
use App\Services\TemplateMedia;
use App\Services\TemplateRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class MetaCatalogController
{
    public function __invoke(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $message = '';
        if ($r->isMethod('post')) {
            abort_unless($r->input('unit') === $n->unit, 409);
            $message = Cache::lock('meta:'.$n->unit, 240)->block(3, fn () => $this->act($r, $n));
        }
        $numbers = (new ChannelCatalog($n))->lines()->where('ativo', 1)->values()->map(function ($l) use ($n) {
            $cfg = $n->config($l);
            $row = $n->table('itwan_meta_catalog')->where(['number' => $l->id, 'config_version' => $l->atualizado_em])->first();

            return ['id' => $l->id, 'name' => $l->nome, 'waba' => $cfg['wabaId'] ?? '', 'phoneId' => $cfg['phoneNumberId'] ?? '',
                'ready' => ! empty($cfg['token']) && ! empty($cfg['wabaId']) && ! empty($cfg['phoneNumberId']), 'signed' => ! empty($cfg['appSecret']),
                'models' => json_decode($row->models ?? '[]', true), 'phone' => json_decode($row->phone ?? 'null', true), 'synced' => $row?->synced];
        });
        $drafts = $n->table('itwan_meta_drafts')->orderByDesc('changed')->get()->map(fn ($d) => [
            'id' => $d->id, 'revision' => (int) $d->revision, 'status' => $d->state, 'waba' => $d->account, 'remote' => $d->remote, 'changed' => $d->changed,
        ] + json_decode($d->body, true));

        return compact('numbers', 'drafts', 'message') + ['unit' => $n->unit, 'testing' => config('nexo.template_test') && config('nexo.dispatch') && config('nexo.template_recipient') && config('nexo.template_line')];
    }

    public function upload(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $r->validate(['file' => 'required|file|max:97657', 'kind' => 'required|in:IMAGE,VIDEO,DOCUMENT']);
        abort_unless($r->input('unit') === $n->unit, 409);

        return TemplateMedia::store($n, $r->file('file'), $r->input('kind'), $r->attributes->get('actor')->id);
    }

    public function preview(Request $r)
    {
        $n = $r->attributes->get('nexo');
        abort_unless($r->input('unit') === $n->unit, 409);
        $data = $r->validate(['token' => 'required|string|max:64', 'kind' => 'required|in:IMAGE,VIDEO,DOCUMENT']);
        $asset = TemplateMedia::get($n, $data['token'], $data['kind']);
        $preview = ['filename' => $asset->filename];
        if ($asset->kind === 'IMAGE') {
            $stream = TemplateMedia::stream($n, $asset);
            if (in_array($asset->mime, $r->getAcceptableContentTypes(), true)) {
                return response()->stream(function () use ($stream) {
                    try {
                        fpassthru($stream);
                    } finally {
                        fclose($stream);
                    }
                }, 200, ['Content-Type' => $asset->mime, 'Cache-Control' => 'private, no-store', 'Vary' => 'Accept', 'Content-Length' => (string) $asset->bytes, 'X-Content-Type-Options' => 'nosniff']);
            }
            try {
                $preview['image'] = 'data:'.$asset->mime.';base64,'.base64_encode(stream_get_contents($stream));
            } finally {
                fclose($stream);
            }
        }

        return response()->json($preview)->header('Cache-Control', 'private, no-store')->header('Vary', 'Accept');
    }

    public function download(string $unit, string $token, string $kind)
    {
        abort_unless(config('nexo.template_links') && config('nexo.dispatch'), 404);
        $n = new Nexo($unit);
        $row = TemplateMedia::get($n, $token, $kind);
        $stream = TemplateMedia::stream($n, $row);

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, 200, ['Content-Type' => $row->mime, 'Content-Length' => $row->bytes, 'Content-Disposition' => 'attachment', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private,no-store']);
    }

    private function normalize(Request $r): array
    {
        $data = TemplateRules::normalize($r->all());
        $n = $r->attributes->get('nexo');
        if (! empty($data['number'])) {
            abort_unless((new ChannelCatalog($n))->lines()->where('ativo', 1)->contains('id', $data['number']), 422, 'Número não disponível nesta unidade.');
        }
        if ($data['header'] !== 'NONE') {
            TemplateMedia::get($n, $data['media'], $data['header']);
        }

        return $data;
    }

    private function testSend(Nexo $n, Request $r): string
    {
        $to = config('nexo.template_recipient');
        abort_unless(config('nexo.dispatch') && config('nexo.template_test') && $r->boolean('confirm') && preg_match('/^[1-9]\d{7,14}$/D', $to), 403);
        $draft = $n->table('itwan_meta_drafts')->where(['id' => $r->input('id'), 'state' => 'APPROVED'])->first();
        abort_unless($draft, 409);
        $d = json_decode($draft->body, true);
        $line = (new ChannelCatalog($n))->lines()->where('ativo', 1)->firstWhere('id', $r->input('number'));
        abort_unless($line && ($d['number'] ?? null) === $line->id, 409);
        $cfg = $n->config($line);
        abort_unless($cfg['phoneNumberId'] === config('nexo.template_line') && $draft->account === $cfg['wabaId'], 403);
        $client = new MetaGraph($cfg['token']);
        $m = collect($client->templates($cfg['wabaId']))->firstWhere('id', $draft->remote);
        abort_unless($m && $m['category'] === $d['category'], 409);
        $asset = TemplateRules::approved($n, $m, $d + ['model' => $d['name'], 'values' => $d['examples']]);
        $template = TemplateRules::payload($m, $d['examples'], $asset ? TemplateMedia::parameter($n, $asset, $cfg) : null);
        $res = $client->call($cfg['phoneNumberId'].'/messages', ['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => $template], singlePost: true);
        abort_unless(isset($res['messages'][0]['id']), 502);

        return 'Teste aceito pela Meta.';
    }

    private function act(Request $r, Nexo $n): string
    {
        $action = $r->validate(['action' => 'in:create,edit,remove,submit,sync,test|required'])['action'];
        if (in_array($action, ['sync', 'submit'], true)) {
            abort_unless(config('nexo.template_admin'), 403, 'Sincronização e submissão de HSM desabilitadas.');
        }
        if ($action === 'test') {
            return $this->testSend($n, $r);
        }
        $fields = ['changed' => Nexo::now(), 'author' => $r->attributes->get('actor')->id];
        if ($action === 'create') {
            $n->add('itwan_meta_drafts', $fields + ['id' => Nexo::id('draft'), 'state' => 'DRAFT', 'revision' => 1, 'body' => json_encode($this->normalize($r))]);

            return 'Rascunho salvo.';
        }
        if ($action !== 'sync') {
            $draft = $n->table('itwan_meta_drafts')->where(['id' => $r->input('id'), 'state' => 'DRAFT', 'revision' => $r->integer('revision')]);
            $d = $draft->first();
            abort_unless($d, 409);
            if ($action === 'remove') {
                $draft->delete();

                return 'Rascunho removido.';
            }
            if ($action === 'edit') {
                $draft->update($fields + ['revision' => $d->revision + 1, 'body' => json_encode($this->normalize($r))]);

                return 'Rascunho atualizado.';
            }
            abort_unless($r->boolean('confirm'), 422);
            $data = TemplateRules::normalize(json_decode($d->body, true));
            abort_if(! empty($data['number']) && $data['number'] !== $r->input('number'), 409, 'Selecione a linha do rascunho.');
            $asset = $data['header'] === 'NONE' ? null : TemplateMedia::get($n, $data['media'], $data['header']);
        }
        $line = (new ChannelCatalog($n))->lines()->where('ativo', 1)->firstWhere('id', $r->input('number'));
        abort_unless($line, 409);
        $cfg = $n->config($line);
        abort_unless(ctype_digit((string) ($cfg['wabaId'] ?? '')) && ctype_digit((string) ($cfg['phoneNumberId'] ?? '')) && filled($cfg['token'] ?? null), 409, 'Reconecte a linha Meta.');
        $id = $cfg['wabaId'];
        $client = new MetaGraph($cfg['token']);
        $phone = collect($client->numbers($id))->firstWhere('id', $cfg['phoneNumberId']);
        abort_unless($phone, 409);
        $phone += ['display' => $phone['phone'], 'verification' => $phone['verified']];
        $models = $client->templates($id);
        if ($action === 'sync') {
            DB::transaction(function () use ($n, $line, $models, $phone, $id) {
                $n->put('itwan_meta_catalog', ['number' => $line->id], ['models' => json_encode($models), 'phone' => json_encode($phone), 'config_version' => $line->atualizado_em, 'synced' => Nexo::now()]);
                foreach ($n->table('itwan_meta_drafts')->where('account', $id)->get() as $row) {
                    $data = json_decode($row->body, true);
                    $matches = collect($models)->filter(fn ($m) => $row->remote ? $m['id'] === $row->remote :
                        ($m['simple'] && $m['name'] === $data['name'] && $m['language'] === $data['language'] && $m['body'] === $data['body']
                        && ($m['header'] ?: 'NONE') === ($data['header'] ?? 'NONE') && $m['footer'] === ($data['footer'] ?? '')
                        && $m['buttons'] === ($data['buttons'] ?? []) && ($m['category'] ?? null) === $data['category']));
                    abort_if($matches->count() > 1, 502, 'Mais de um modelo corresponde ao rascunho.');
                    $match = $matches->first();
                    if ($match) {
                        $n->table('itwan_meta_drafts')->where('id', $row->id)->update(['body' => json_encode(array_replace($data, ['rejected_reason' => $match['rejected_reason'] ?? null])), 'remote' => $match['id'], 'state' => $match['status'], 'changed' => Nexo::now()]);
                    }
                }

            });

            return 'Modelos sincronizados: '.count($models);
        }
        $data = json_decode($d->body, true);
        abort_if(collect($models)->where('name', $data['name'])->where('language', $data['language'])->isNotEmpty(), 409);
        foreach ($n->table('itwan_meta_drafts')->where('account', $id)->whereIn('state', ['SUBMITTING', 'CHECK', 'PENDING'])->get() as $prev) {
            abort_if(json_decode($prev->body, true)['name'] === $data['name'], 409);
        }
        $components = TemplateRules::components($data, $asset ? TemplateMedia::sample($n, $asset, $cfg['token']) : null);
        abort_if(! $draft->update($fields + ['state' => 'CHECK', 'account' => $id]), 409);
        $res = $client->call($id.'/message_templates', array_intersect_key($data, array_flip(['name', 'language', 'category'])) + compact('components'), singlePost: true);
        abort_unless(is_string($res['id'] ?? null) && ctype_digit($res['id']) && in_array($res['status'] ?? 'PENDING', ['PENDING', 'APPROVED', 'REJECTED'], true), 502, 'Resposta não confirmada. Sincronize os modelos antes de continuar.');
        $n->table('itwan_meta_drafts')->where('id', $d->id)->update(['remote' => $res['id'], 'state' => $res['status'] ?? 'PENDING']);

        return 'Modelo submetido à Meta.';
    }
}
