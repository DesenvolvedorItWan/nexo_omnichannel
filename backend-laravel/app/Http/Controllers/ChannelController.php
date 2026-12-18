<?php

namespace App\Http\Controllers;

use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\MetaAdapter;
use App\Services\Inbox;
use App\Services\Media;
use App\Services\MetaGraph;
use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class ChannelController
{
    private function tenant(Request $r): Nexo
    {
        $id = $r->query('u');
        abort_unless(is_string($id) && preg_match('/^[\w-]{1,96}$/', $id), 404);
        $n = new Nexo($id);
        $n->company();

        return $n;
    }

    private function challenge(Request $r)
    {
        return response((string) $r->query('hub_challenge'))->header('Content-Type', 'text/plain');
    }

    public function whatsapp(Request $r)
    {
        $n = $this->tenant($r);
        $catalog = new ChannelCatalog($n);
        $lines = $catalog->all('whatsapp')->filter(fn ($c) => $c->active())->keyBy(fn ($c) => $c->config()['phoneNumberId'] ?? '');
        if ($r->isMethod('GET')) {
            foreach ($lines as $channel) {
                $verify = $channel->config()['verifyToken'] ?? null;
                if ($verify && $verify === $r->query('hub_verify_token')) {
                    $channel->adapter->verifyWebhook($channel, $r);
                    $catalog->record($channel, 'verified_at');

                    return $this->challenge($r);
                }
            }
            abort(403);
        }
        abort_unless($r->input('object') === 'whatsapp_business_account', 400);
        $matched = false;
        foreach ($r->input('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $v = $change['value'] ?? [];
                $pair = $lines[$v['metadata']['phone_number_id'] ?? ''] ?? null;
                if (! $pair) {
                    continue;
                }
                $line = $pair->id;
                $pair->adapter->verifyWebhook($pair, $r);
                abort_unless((string) ($entry['id'] ?? '') === $pair->config()['wabaId'], 403);
                $catalog->record($pair, 'last_webhook_at');
                $matched = true;
                foreach ($v['statuses'] ?? [] as $e) {
                    $this->delivery($n, $line, $e);
                }
                foreach ($pair->adapter->normalize($pair, $v) as $args) {
                    (new Inbox($n))->accept('WhatsApp', $line, ...$args);
                }
            }
        }
        abort_unless($matched, 403);

        return ['ok' => true];
    }

    private function delivery(Nexo $n, string $line, array $e): void
    {
        $id = $e['id'] ?? null;
        $status = ['sent' => [1, 'Enviada'], 'failed' => [2, 'Falhou'], 'delivered' => [3, 'Entregue'], 'read' => [4, 'Lida']][$e['status'] ?? ''] ?? null;
        if (! $status || ! $id) {
            return;
        }
        Cache::lock('meta:receipt:'.hash('sha256', $n->unit.$id), 15)->block(3, function () use ($n, $line, $id, $status, $e) {
            DB::transaction(function () use ($n, $line, $id, $status, $e) {
                $where = ['linha' => $line, 'mensagem' => $id];
                if ($status[0] > (int) $n->table('meta_entrega')->where($where)->value('nivel')) {
                    $n->put('meta_entrega', $where, ['nivel' => $status[0], 'estado' => $status[1], 'motivo' => $e['errors'][0]['title'] ?? null]);
                    $n->table('painel_envios')->where('numero', $line)->whereIn('id', $n->table('meta_tentativa')->select('envio')->where('mensagem', $id))->whereNotIn('status', ['cancelado', 'bloqueado'])->update(['status' => $status[1]]);
                }
                $p = $e['pricing'] ?? null;
                if ($status[0] >= 3 && $p) {
                    $key = ['line' => $line, 'mid' => $id];
                    $price = ['category' => strtolower($p['category'] ?? '')];
                    if (isset($p['billable'])) {
                        $price['billable'] = (int) $p['billable'];
                    } elseif (($p['type'] ?? '') === 'regular' || str_starts_with($p['type'] ?? '', 'free_')) {
                        $price['billable'] = (int) ($p['type'] === 'regular');
                    }
                    $n->put('nx_meta_price', $key, $price);
                }
            });
        });
    }

    public function lead(Request $r)
    {
        if ($r->isMethod('GET')) {
            MetaAdapter::verifyChallenge($r, config('nexo.verify'));

            return $this->challenge($r);
        }
        MetaAdapter::signature($r, config('nexo.secret'));
        $n = $this->tenant($r);
        $page = $n->settings('nx_meta_business_secret')['page']['id'] ?? null;
        abort_unless($page && $r->input('object') === 'page', 403);
        $graph = new MetaGraph(config('nexo.credentials')[MetaBusinessController::tokenKey($n, 'PAGE')] ?? '');
        foreach ($r->input('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $v = $change['value'];
                $id = $v['leadgen_id'] ?? '';
                if ($change['field'] !== 'leadgen' || (string) $entry['id'] !== $page || (string) $v['page_id'] !== $page || ! ctype_digit($id)) {
                    continue;
                }
                $key = ['external' => $id, 'kind' => 'Lead Ads'];
                if ($n->table('nx_meta_sources')->where($key)->exists()) {
                    continue;
                }
                try {
                    $lead = $graph->call($id.'?fields=id,field_data,ad_id,ad_name,campaign_id,campaign_name');
                } catch (HttpException) {
                    $lead = $graph->call($id.'?fields=id,field_data');
                }
                abort_unless($lead['id'] === $id, 502);
                $values = collect($lead['field_data'])->mapWithKeys(fn ($f) => [$f['name'] => $f['values'][0] ?? '']);
                $phone = preg_replace('/\D/', '', $values['phone_number'] ?? $values['phone'] ?? '');
                if (in_array(strlen($phone), [10, 11])) {
                    $phone = '55'.$phone;
                }
                $name = $values['full_name'] ?? trim(($values['first_name'] ?? '').' '.($values['last_name'] ?? ''));
                DB::transaction(function () use ($n, $phone, $lead, $name, $key, $v) {
                    if ($n->table('nx_meta_sources')->where($key)->lockForUpdate()->exists()) {
                        return;
                    }
                    $service = $n->table('wa_setores')->where('nome', 'Comercial')->value('id');
                    abort_unless($service, 409);
                    $contact = null;
                    if (preg_match('/^\d{10,15}$/', $phone)) {
                        $contact = $n->table('contacts')->where('phone', $phone)->lockForUpdate()->value('id');
                        if (! $contact) {
                            $contact = Nexo::id('cnt');
                            $n->add('contacts', ['id' => $contact, 'name' => $name ?: 'Lead Meta', 'phone' => $phone, 'setor_id' => $service, 'carteira_setor' => $service, 'created_at' => Nexo::now(), 'dossier_json' => json_encode(['origem' => 'Facebook Lead Ads', 'formulario' => $v['form_id'] ?? null])]);
                        }
                    }
                    $n->put('nx_meta_sources', $key, ['contact' => $contact, 'origin' => $v['form_id'] ?? '', 'ad' => $lead['ad_id'] ?? $v['ad_id'] ?? '', 'campaign' => $lead['campaign_name'] ?? $lead['campaign_id'] ?? '', 'title' => $lead['ad_name'] ?? $name, 'created' => Nexo::now()]);
                }, 3);
            }
        }

        return ['ok' => true];
    }

    public function instagram(Request $r, string $connector)
    {
        $n = $this->tenant($r);
        $catalog = new ChannelCatalog($n);
        $channel = $catalog->find('instagram', $connector);
        abort_unless($channel && $channel->active(), 404);
        $channel->adapter->verifyWebhook($channel, $r);
        if ($r->isMethod('GET')) {
            $catalog->record($channel, 'verified_at');

            return $this->challenge($r);
        }
        abort_unless($r->input('object') === 'instagram', 400);
        foreach ($channel->adapter->normalize($channel, $r->all()) as $args) {
            (new Inbox($n))->accept('Instagram', $connector, ...$args);
        }
        $catalog->record($channel, 'last_webhook_at');

        return ['ok' => true];
    }

    public function chat(Request $r, string $connector)
    {
        $n = $this->tenant($r);
        $catalog = new ChannelCatalog($n);
        $channel = $catalog->find('webchat', $connector);
        abort_unless($channel, 403);
        $channel->adapter->verifyWebhook($channel, $r);
        $headers = ['Access-Control-Allow-Origin' => $r->header('Origin'), 'Access-Control-Allow-Headers' => 'Content-Type', 'Access-Control-Allow-Methods' => 'POST, OPTIONS', 'Vary' => 'Origin', 'Cache-Control' => 'no-store'];
        if ($r->isMethod('OPTIONS')) {
            return response('', 204, $headers);
        }
        $v = $r->validate(['session' => 'required|string|regex:/^[a-f0-9]{64}$/', 'event' => 'nullable|uuid', 'name' => 'nullable|string|max:80', 'cursor' => 'nullable|integer|min:0', 'text' => 'nullable|string|max:3000', 'file' => 'nullable|string|max:4250000']);
        $remote = hash('sha256', $v['session']);
        foreach ($channel->adapter->normalize($channel, $v) as $args) {
            (new Inbox($n))->accept('Webchat', $connector, ...$args);
            $catalog->record($channel, 'last_webhook_at');
        }
        $contact = $n->table('nx_social')->where(['remote' => $remote, 'connector' => $connector, 'source' => $channel->settings['ref']])->value('contact');
        $cursor = (int) ($v['cursor'] ?? 0);
        $messages = $contact ? $n->table('messages')->where('contact_id', $contact)->whereIn('sender', ['human', 'client', 'ai'])
            ->orderBy('created_at')->orderBy('id')->offset($cursor)->limit(20)->get()->map(function ($row, $i) use ($cursor, $n) {
                $meta = json_decode($row->meta_json, true);

                return ['file' => isset($meta['media']) ? Media::link($n, $meta['media']) : null, 'kind' => $meta['kind'] ?? null, 'seq' => $cursor + $i + 1, 'sender' => $row->sender, 'body' => $row->body, 'image' => str_starts_with($meta['imageUrl'] ?? '', 'data:image/') ? $meta['imageUrl'] : null];
            }) : [];

        return response()->json(compact('messages'), 200, $headers);
    }
}
