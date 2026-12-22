<?php

namespace App\Http\Controllers;

use App\Services\Channels\InstagramAdapter;
use App\Services\Channels\MetaAdapter;
use App\Services\Channels\WebchatAdapter;
use App\Services\Channels\WhatsAppAdapter;
use App\Services\MetaGraph;
use App\Services\Nexo;
use Illuminate\Http\Request;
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

    public function whatsapp(Request $r)
    {
        return (new WhatsAppAdapter)->receive($this->tenant($r), $r);
    }

    public function instagram(Request $r, string $connector)
    {
        return (new InstagramAdapter)->receive($this->tenant($r), $r, $connector);
    }

    public function chat(Request $r, string $connector)
    {
        return (new WebchatAdapter)->receive($this->tenant($r), $r, $connector);
    }
}
