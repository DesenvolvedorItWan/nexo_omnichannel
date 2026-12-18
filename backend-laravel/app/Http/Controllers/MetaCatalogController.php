<?php

namespace App\Http\Controllers;

use App\Services\MetaGraph;
use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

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
        $numbers = $n->lines()->where('ativo', 1)->values()->map(function ($l) use ($n) {
            $cfg = $n->config($l);
            $row = $n->table('itwan_meta_catalog')->where(['number' => $l->id, 'config_version' => $l->atualizado_em])->first();

            return ['id' => $l->id, 'name' => $l->nome, 'waba' => $cfg['wabaId'] ?? '', 'phoneId' => $cfg['phoneNumberId'] ?? '',
                'ready' => ! empty($cfg['token']) && ! empty($cfg['wabaId']) && ! empty($cfg['phoneNumberId']), 'signed' => ! empty($cfg['appSecret']),
                'models' => json_decode($row->models ?? '[]', true), 'phone' => json_decode($row->phone ?? 'null', true), 'synced' => $row?->synced];
        });
        $drafts = $n->table('itwan_meta_drafts')->orderByDesc('changed')->get()->map(fn ($d) => [
            'id' => $d->id, 'revision' => (int) $d->revision, 'status' => $d->state, 'waba' => $d->account, 'remote' => $d->remote, 'changed' => $d->changed,
        ] + json_decode($d->body, true));

        return compact('numbers', 'drafts', 'message') + ['unit' => $n->unit];
    }

    private function normalize(Request $r): array
    {
        $data = $r->validate(['name' => 'required|regex:/^[a-z0-9_]{1,128}$/', 'category' => 'required|in:MARKETING,UTILITY', 'body' => 'required|string|max:1024',
            'examples' => 'array|list', 'examples.*' => 'required|string|max:120', 'buttons' => 'array|list|max:3', 'buttons.*' => 'required|string|max:25|distinct']);
        $data += ['buttons' => [], 'examples' => [], 'language' => 'pt_BR'];
        $pattern = '/\{\{([1-9][0-9]*)\}\}/';
        preg_match_all($pattern, $data['body'], $matches);
        abort_if(preg_match('/[{}]/', preg_replace($pattern, '', $data['body'])) || count($matches[1]) !== count($data['examples']), 422);
        foreach ($matches[1] as $i => $v) {
            abort_unless((int) $v === $i + 1, 422);
        }

        return $data;
    }

    private function act(Request $r, Nexo $n): string
    {
        $action = $r->validate(['action' => 'in:create,edit,remove,submit,sync|required'])['action'];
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
        }
        $line = $n->lines()->where('ativo', 1)->firstWhere('id', $r->input('number'));
        abort_unless($line, 409);
        $cfg = $n->config($line);
        $id = $cfg['wabaId'];
        $client = new MetaGraph($cfg['token']);
        $phone = collect($client->numbers($id))->firstWhere('id', $cfg['phoneNumberId']);
        abort_unless($phone, 409);
        $phone += ['display' => $phone['phone'], 'verification' => $phone['verified']];
        $models = $client->templates($id);
        if ($action === 'sync') {
            $n->put('itwan_meta_catalog', ['number' => $line->id], ['models' => json_encode($models), 'phone' => json_encode($phone), 'config_version' => $line->atualizado_em, 'synced' => Nexo::now()]);
            foreach ($n->table('itwan_meta_drafts')->where('account', $id)->get() as $row) {
                $data = json_decode($row->body, true);
                $match = collect($models)->first(fn ($m) => $row->remote ? $m['id'] === $row->remote : ($m['name'] === $data['name'] && $m['language'] === $data['language'] && $m['body'] === $data['body']));
                if ($match) {
                    $n->table('itwan_meta_drafts')->where('id', $row->id)->update(['remote' => $match['id'], 'state' => $match['status'], 'changed' => Nexo::now()]);
                }
            }

            return 'Modelos sincronizados: '.count($models);
        }
        $data = json_decode($d->body, true);
        abort_if(collect($models)->where('name', $data['name'])->where('language', $data['language'])->isNotEmpty(), 409);
        foreach ($n->table('itwan_meta_drafts')->where('account', $id)->whereIn('state', ['SUBMITTING', 'CHECK', 'PENDING'])->get() as $prev) {
            abort_if(json_decode($prev->body, true)['name'] === $data['name'], 409);
        }
        $body = ['type' => 'BODY', 'text' => $data['body']];
        if ($data['examples']) {
            $body['example'] = ['body_text' => [$data['examples']]];
        }
        $components = [$body];
        if ($data['buttons']) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => array_map(fn ($text) => ['type' => 'QUICK_REPLY', 'text' => $text], $data['buttons'])];
        }
        abort_if(! $draft->update($fields + ['state' => 'CHECK', 'account' => $id]), 409);
        $res = $client->call($id.'/message_templates', array_intersect_key($data, array_flip(['name', 'language', 'category'])) + compact('components'));
        abort_if(empty($res['id']), 502);
        $n->table('itwan_meta_drafts')->where('id',$d->id)->update(['remote' => $res['id'], 'state' => $res['status'] ?? 'PENDING']);

        return 'Modelo submetido à Meta.';
    }
}
