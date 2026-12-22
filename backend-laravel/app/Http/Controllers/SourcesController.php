<?php

namespace App\Http\Controllers;

use App\Services\BusinessCode;
use App\Services\Marketing;
use App\Services\Nexo;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class SourcesController
{
    public function source(Nexo $n, string $id): array
    {
        $c = collect($n->settings('itwan_connectors'))->firstWhere('id', $id);
        abort_unless($c && in_array($c['type'], ['cvcrm', 'sienge']) && ($c['active'] ?? true), 404);

        if (! empty($c['service'])) {
            abort_unless($n->table('wa_setores')->where('id', $c['service'])->exists(), 409, 'Serviço indisponível.');
        }

        return ['scope' => $n->unit] + $c;
    }

    public static function tenant(array $c): string
    {
        $url = strtolower(rtrim($c['ref'] ?? '', '/'));
        $pattern = $c['type'] === 'cvcrm' ? '~^https://([a-z0-9-]+)\.cvcrm\.com\.br(?:/api/v1(?:/cvdw(?:/leads)?)?)?$~D' : '~^https://([a-z0-9-]+)\.sienge\.com\.br$~D';
        if (preg_match($pattern, $url, $m)) {
            return $m[1];
        }
        if ($c['type'] === 'sienge' && preg_match('~^https://api\.sienge\.com\.br/([a-z0-9-]+)/public/api/v1(?:/customers)?$~D', $url, $m)) {
            return $m[1];
        }

        return '';
    }

    public static function credentials(string $unit, array $c): array
    {
        $all = config('nexo.credentials', []);
        $scopes = $all['units'] ?? null;
        if ($scopes !== null) {
            $account = $scopes[$unit] ?? [];

            return $account['services'][$c['service'] ?? ''] ?? $account['default'] ?? [];
        }

        return app()->isProduction() ? [] : $all;
    }

    private function get(array $c, string $path, array $params = []): array
    {
        $tenant = self::tenant($c);
        $keys = self::credentials($c['scope'], $c);
        $prefix = 'ITWAN_'.strtoupper($c['type'].'_'.$c['id']).'_';
        $cv = $c['type'] === 'cvcrm';
        $login = $keys[$prefix.($cv ? 'EMAIL' : 'USER')] ?? '';
        $secret = $keys[$prefix.($cv ? 'TOKEN' : 'PASSWORD')] ?? '';
        abort_unless($tenant && $login && $secret && $tenant === ($keys[$prefix.'TENANT'] ?? null), 409, 'Confira o endereço e as credenciais desta integração.');
        $http = Http::acceptJson()->timeout(15)->connectTimeout(5)->withoutRedirecting();
        if ($cv) {
            $http->withHeaders(['email' => $login, 'token' => $secret]);
        } else {
            $http->withBasicAuth($login, $secret);
        }
        $url = $cv ? "https://$tenant.cvcrm.com.br/api/v1/cvdw/" : "https://api.sienge.com.br/$tenant/public/api/v1/";
        for ($try = 0; $try < 2; $try++) {
            try {
                $res = (clone $http)->get($url.$path, $params);
                if (! in_array($res->status(), [502, 503, 504], true) || $try === 1) {
                    break;
                }
            } catch (ConnectionException) {
                if ($try === 1) {
                    abort(502, 'Sem resposta do sistema externo.');
                }
            }
            usleep(150000);
        }
        if ($res->status() === 204) {
            return [];
        }
        abort_unless($res->successful() && is_array($res->json()), 502, 'Falha na consulta externa. HTTP '.$res->status());

        return $res->json();
    }

    private function phone($raw): string
    {
        if (! is_scalar($raw) || ! preg_match('/^[+0-9 .()-]+$/D', (string) $raw)) {
            return '';
        }
        $p = preg_replace('/\D/', '', (string) $raw);
        if (in_array(strlen($p), [10, 11])) {
            $p = '55'.$p;
        }

        return preg_match('/^\d{12,15}$/D', $p) ? $p : '';
    }

    public function preview(Request $r): array
    {
        $r->validate(['connector' => 'nullable|string', 'demo' => 'nullable|in:cvcrm,sienge', 'page' => 'required|integer|min:1|max:100000']);
        if ($r->filled('demo')) {
            return ['rows' => [['id' => '101', 'nome' => 'Contato de exemplo', 'telefone' => '5591900000001', 'empreendimento' => 'Torre de exemplo']], 'demo' => true, 'skipped' => [], 'more' => false, 'page' => 1];
        }
        $c = $this->source($r->attributes->get('nexo'), (string) $r->input('connector'));
        if ($r->boolean('forCampaign') && empty($c['service'])) {
            $c['service'] = $r->attributes->get('nexo')->table('wa_setores')->where('nome', $c['type'] === 'cvcrm' ? 'Comercial' : 'Relacionamento')->value('id');
        }
        $cv = $c['type'] === 'cvcrm';
        $page = $r->integer('page');
        $data = $cv ? $this->get($c, 'leads', ['pagina' => $page, 'registros_por_pagina' => 50]) : $this->get($c, 'customers', ['limit' => 50, 'offset' => 50 * ($page - 1)]);
        $list = $data ? ($data[$cv ? 'dados' : 'results'] ?? null) : [];
        abort_unless(is_array($list) && count($list) <= 50, 502, 'Formato da resposta inesperado.');
        $rows = [];
        $skipped = [];
        $invalidPhones = 0;
        foreach ($list as $i => $v) {
            $id = (string) ($v[$cv ? 'idlead' : 'id'] ?? '');
            $nome = trim($v[$cv ? 'nome' : 'name'] ?? '');
            $telefone = $cv ? $this->phone($v['telefone'] ?? '') : collect($v['phones'] ?? [])->sortByDesc('main')->map(fn ($p) => $this->phone($p['number'] ?? ''))->filter()->first();
            if (! $id || ! $nome || ! $telefone || ($cv && in_array(strtoupper((string) ($v['ativo'] ?? 'S')), ['N', 'FALSE', '0', '']))) {
                if (! $telefone) {
                    $invalidPhones++;
                }
                $skipped[] = $i + 1;

                continue;
            }
            $rows[] = compact('id', 'nome', 'telefone') + ['empreendimento' => $v['empreendimento_ultimo'] ?? $v['empreendimento_primeiro'] ?? '',
                'idempreendimento' => $v['idempreendimento_ultimo'] ?? $v['idempreendimento_primeiro'] ?? ''];
        }
        $more = $cv ? ($data['total_de_paginas'] ?? ($page + (count($list) === 50))) > $page : ($data['resultSetMetadata']['count'] ?? (count($list) === 50 ? PHP_INT_MAX : 0)) > 50 * $page;
        $ref = bin2hex(random_bytes(24));
        Cache::put('source:'.$ref, [$r->attributes->get('nexo')->unit, $r->attributes->get('actor')->id, $c, $rows], 600);

        return compact('rows', 'skipped', 'page', 'more', 'ref', 'invalidPhones');
    }

    public function import(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $r->validate(['connector' => 'required|string', 'rows' => 'required|array|max:500', 'rows.*.nome' => 'required|string|max:180', 'rows.*.id' => 'required',
            'rows.*.telefone' => 'required', 'rows.*.empreendimento' => 'nullable|string|max:240', 'ref' => 'nullable|string']);
        $c = $this->source($n, $r->input('connector'));
        $rows = $r->input('rows');
        if ($r->filled('ref')) {
            $saved = Cache::get('source:'.$r->input('ref'));
            abort_unless($saved && $saved[0] === $n->unit && $saved[1] === $r->attributes->get('actor')->id && $saved[2] === $c, 409, 'Atualize a prévia.');
            $rows = $saved[3];
        }
        $cv = $c['type'] === 'cvcrm';
        $service = ($c['service'] ?? '') ?: $n->table('wa_setores')->where('nome', $cv ? 'Comercial' : 'Relacionamento')->value('id');
        abort_unless($service, 409, 'Cadastre o serviço de destino.');

        return DB::transaction(function () use ($n, $c, $service, $rows, $cv) {
            DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            $people = $n->table('contacts')->whereNull('cliente_id')->get(['id', 'code', 'phone'])->groupBy(fn ($p) => Marketing::phone($p->phone));
            $created = $updated = 0;
            $conflicts = $codes = [];
            foreach (array_values($rows) as $i => $row) {
                $phone = $this->phone($row['telefone']);
                abort_unless($phone && is_scalar($row['id']) && strlen((string) $row['id']) <= 100, 422, 'Revise a linha '.($i + 1));
                $key = ['connector' => $c['id'], 'external_id' => (string) $row['id']];
                $previous = $n->table('itwan_external_links')->where($key)->value('contact');
                $number = Marketing::phone($phone);
                $matches = $people->get($number, collect());
                $found = $matches->first()?->id;
                $code = $matches->first()?->code;
                if ($matches->count() > 1 || $found !== $previous || (isset($row['code']) && BusinessCode::parse($row['code']) !== (int) $code)) {
                    $conflicts[] = $i + 1;

                    continue;
                }
                $id = $found ?: Nexo::id('cnt');
                $project = $row['empreendimento'] ?? '';
                $now = Nexo::now();
                if (! $found) {
                    $code = $n->add('contacts', ['id' => $id, 'name' => $row['nome'], 'phone' => $phone, 'created_at' => $now, 'setor_id' => $service, 'carteira_setor' => $service,
                        'dossier_json' => json_encode(['origem' => $c['type'], 'empreendimento' => $project])]);
                    $people->put($number, collect([(object) ['id' => $id, 'code' => $code]]));
                    $created++;
                } else {
                    $q = $n->table('contacts')->where('id', $id);
                    $d = json_decode($q->lockForUpdate()->value('dossier_json') ?? '{}', true, flags: JSON_THROW_ON_ERROR);
                    $d['empreendimento'] = $project;
                    $q->update(['dossier_json' => json_encode($d), 'updated_at' => $now]);
                    $updated++;
                }
                if ($cv && ($project || ! empty($row['idempreendimento']))) {
                    $projects = $n->table('estate_projects')->where(! empty($row['idempreendimento']) ? ['cv' => (string) $row['idempreendimento']] : ['name' => $project])->pluck('id');
                    if ($projects->count() === 1) {
                        $link = ['contact' => $id, 'project' => $projects->first()];
                        if (! $n->table('estate_interests')->where($link)->exists()) {
                            $n->add('estate_interests', $link);
                        }
                    }
                }
                $codes[] = ['row' => $i + 1, 'code' => (string) $code];
                $n->put('itwan_external_links', $key, ['contact' => $id, 'service' => $service, 'project' => $project, 'updated' => $now]);
            }

            return compact('created', 'updated', 'conflicts', 'codes');
        });
    }

    public function sales(Request $r, string $id): array
    {
        $id = BusinessCode::resolve($r->attributes->get('nexo'), 'contacts', $id);
        (new DeskController)->protocols($r, $id);
        $n = $r->attributes->get('nexo');
        $contact = $n->table('contacts')->where('id', $id)->firstOrFail();
        $sources = collect($n->settings('itwan_connectors'))->where('type', 'sienge')->pluck('id');
        $links = $n->table('itwan_external_links')->where('contact', $contact->cliente_id ?: $id)->whereIn('connector', $sources)->get();
        abort_unless($links->count() === 1, 409, 'É necessário um vínculo único com o Sienge.');
        $link = $links->first();
        $c = $this->source($n, $link->connector);
        abort_if(! empty($c['service']) && ($link->service !== $c['service'] || ($contact->carteira_setor ?: $contact->setor_id) !== $c['service']), 403);
        $external = (string) $link->external_id;
        abort_unless(ctype_digit($external), 409);
        $customer = $this->get($c, 'customers/'.$external);
        abort_unless((string) ($customer['id'] ?? '') === $external && collect($customer['phones'] ?? [])->contains(fn ($p) => Marketing::phone($this->phone($p['number'] ?? '')) === Marketing::phone($contact->phone)), 409, 'Confirme o vínculo e o telefone no Sienge.');
        $data = $this->get($c, 'sales-contracts', ['customerId' => $external, 'limit' => 100, 'offset' => 0]);
        abort_unless(is_array($data['results'] ?? null), 502);
        $contracts = [];
        foreach ($data['results'] as $row) {
            $parties = collect($row['customers'] ?? [])->concat($row['salesContractCustomers'] ?? []);
            if ((string) ($row['customerId'] ?? '') !== $external && ! $parties->contains(fn ($p) => (string) ($p['customerId'] ?? $p['id'] ?? '') === $external)) {
                continue;
            }
            $contracts[] = ['number' => $row['number'] ?? $row['contractNumber'] ?? $row['id'] ?? '', 'date' => $row['contractDate'] ?? '', 'status' => $row['status'] ?? ''];
        }

        return ['name' => $customer['name'] ?? '', 'contracts' => $contracts, 'partial' => count($contracts) < count($data['results']) || ($data['resultSetMetadata']['count'] ?? 0) > 100];
    }
}
