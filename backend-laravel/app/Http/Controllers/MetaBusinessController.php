<?php

namespace App\Http\Controllers;

use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\WebchatSettings;
use App\Services\Flows\FlowStore;
use App\Services\MetaGraph;
use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class MetaBusinessController
{
    private const ACCOUNT = 'nx_meta_business_secret';

    private function missing(): array
    {
        $keys = ['app' => 'NEXO_META_APP_ID', 'signup' => 'NEXO_META_CONFIG_ID', 'secret' => 'NEXO_META_APP_SECRET', 'verify' => 'NEXO_META_VERIFY_TOKEN', 'origin' => 'NEXO_PUBLIC_URL'];

        return array_values(array_filter($keys, fn ($k) => ! config("nexo.$k"), ARRAY_FILTER_USE_KEY));
    }

    public function signup()
    {
        abort_if($this->missing() || ! ctype_digit(config('nexo.app')) || ! ctype_digit(config('nexo.signup')), 409);

        return response()->view('signup')->withHeaders([
            'Cross-Origin-Opener-Policy' => 'same-origin-allow-popups',
            'Content-Security-Policy' => "default-src 'none'; script-src 'self' https://connect.facebook.net; frame-src https://*.facebook.com; connect-src https://*.facebook.com https://connect.facebook.net; img-src https://*.facebook.com data:; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }

    public static function tokenKey(Nexo $n, string $kind): string
    {
        return 'NEXO_META_'.$kind.'_'.strtoupper(preg_replace('/[^a-z0-9]/i', '_', $n->unit));
    }

    public function platform(Request $r, string $unitId): array
    {
        $n = new Nexo($unitId);
        $n->company();
        $r->attributes->set('nexo', $n);
        if ($r->isMethod('get')) {
            $account = $n->settings(self::ACCOUNT);

            return ['account' => (object) Arr::only($account, ['id', 'name', 'subscribed', 'at']), 'missing' => $this->missing(), 'webhook' => config('nexo.origin').'/api/whatsapp/webhook?u='.rawurlencode($unitId)];
        }
        abort_unless(in_array($r->input('action'), ['start', 'connect', 'sync', 'subscribe'], true), 403);
        if (in_array($r->input('action'), ['sync', 'subscribe'], true)) {
            $id = $n->settings(self::ACCOUNT)['id'] ?? null;
            abort_unless($id && $r->input('waba') === $id, 422);
        }

        return $this->act($r);
    }

    public function snapshot(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $a = $n->settings(self::ACCOUNT);
        $a = Arr::only($a, ['id', 'name', 'phones', 'limit', 'currency', 'review', 'at', 'subscribed', 'health', 'page', 'billing', 'rateCurrency', 'rates']);
        if (isset($a['page'])) {
            $a['page'] = Arr::only($a['page'], ['id', 'name']);
        }
        if (isset($a['phones'])) {
            $a['phones'] = array_map(fn ($phone) => Arr::only($phone, ['id', 'phone', 'name', 'status', 'verified', 'quality']), $a['phones']);
        }
        $lines = (new ChannelCatalog($n))->all('whatsapp')->map(fn ($channel) => $channel->jsonSerialize());
        $base = config('nexo.origin');
        $suffix = '?u='.rawurlencode($n->unit);
        $out = ['unit' => $n->unit, 'missing' => $this->missing(), 'account' => (object) $a, 'lines' => $lines, 'webhook' => $base.'/api/whatsapp/webhook'.$suffix, 'leadUrl' => $base.'/nexo/leadgen'.$suffix];
        foreach (['page', 'ads'] as $k) {
            $key = self::tokenKey($n, strtoupper($k));
            $out[$k.'Key'] = $key;
            $out[$k.'Ready'] = ! empty(config('nexo.credentials')[$key]);
        }
        $sources = $n->table('nx_meta_sources')->orderByDesc('created')->limit(200)->get();
        $contacts = $n->table('contacts')->whereIn('id', $sources->pluck('contact'))->pluck('name', 'id');
        $out['sources'] = $sources->map(fn ($s) => (array) $s + ['name' => $contacts[$s->contact] ?? null]);
        $out['usage'] = empty($a['id']) ? [] : $this->usage($n, $lines->where('wa', $a['id'])->pluck('id')->all());

        return $out;
    }

    private function usage(Nexo $n, array $ids): array
    {
        $batches = $n->table('marketing_batches')->get()->keyBy('id');
        $campaigns = $n->table('nx_campaigns')->pluck('name', 'id');
        $totals = [];
        $rows = DB::table('nexo_painel_envios as e')->where('e.scope_id', $n->unit)
            ->leftJoin('nexo_meta_tentativa as t', fn ($j) => $j->on('e.scope_id', '=', 't.scope_id')->on('e.id', '=', 't.envio'))
            ->leftJoin('nexo_nx_meta_price as p', fn ($j) => $j->on('e.scope_id', '=', 'p.scope_id')->on('e.numero', '=', 'p.line')->on('p.mid', '=', 't.mensagem'))
            ->whereIn('e.numero', $ids)->where('e.status', '<>', 'cancelado')->select('e.numero', 'e.lote', 'e.status', 'p.category', 'p.billable')->cursor();
        foreach ($rows as $row) {
            $batch = $batches[$row->lote] ?? null;
            if (! $batch) {
                continue;
            }
            $id = json_decode($batch->draft, true)['campaign'] ?? '';
            $key = json_encode([$id ?: $row->lote, $row->numero, $row->category]);
            $totals[$key] ??= ['campaign' => $campaigns[$id] ?? $batch->title, 'line' => $row->numero, 'category' => $row->category, 'total' => 0, 'delivered' => 0, 'billed' => 0, 'unknown' => 0];
            $totals[$key]['total']++;
            if (in_array($row->status, ['Entregue', 'Lida'])) {
                $totals[$key]['delivered']++;
                $totals[$key]['billed'] += (int) $row->billable;
                $totals[$key]['unknown'] += (int) is_null($row->billable);
            }
        }

        return array_values($totals);
    }

    public function act(Request $r)
    {
        $n = $r->attributes->get('nexo');
        abort_unless($r->input('unit') === $n->unit, 409);

        return Cache::lock('meta:'.$n->unit, 240)->block(3, fn () => $this->perform($n, $r));
    }

    private function perform(Nexo $n, Request $r): array
    {
        $action = $r->input('action');
        if (in_array($action, ['start', 'connect', 'subscribe'], true)) {
            abort_unless($r->attributes->get('actor')->platform_operator, 403);
        }
        $a = $n->settings(self::ACCOUNT);
        $id = (string) $r->input('waba');
        $uid = $r->attributes->get('actor')->id;
        if (in_array($action, ['health', 'activate', 'disable', 'archive', 'restore', 'reconnect', 'audit'], true)) {
            $data = $r->validate(['type' => 'required|in:whatsapp,instagram,webchat', 'id' => 'required|string|max:220']);
            $catalog = new ChannelCatalog($n);
            $channel = $catalog->find($data['type'], $data['id']);
            abort_unless($channel, 404);

            $where = ['type' => $channel->type, 'id' => $channel->id];
            $archived = ! empty($channel->timestamps['archived_at']);
            if ($action === 'audit') {
                return ['events' => $n->table('channel_audit')->where(['type' => $channel->type, 'channel_id' => $channel->id])->orderByDesc('id')->limit(30)->get(['action', 'actor_id', 'occurred_at'])];
            }
            abort_if($archived !== ($action === 'restore'), 409);
            if ($action === 'health') {
                $result = $catalog->health($channel);
                $catalog->audit($channel, $uid, 'health.'.$result['result']);

                return $result;
            }
            if ($action === 'reconnect') {
                $cfg = $channel->stored();
                abort_unless($channel->type === 'whatsapp' && ! empty($a['token']) && ($a['id'] ?? null) === ($cfg['wabaId'] ?? '') && collect($a['phones'] ?? [])->containsStrict('id', $cfg['phoneNumberId']), 409, 'Conecte a mesma conta e linha no Meta Business.');
                abort_if(! empty($a['expires']) && strtotime($a['expires'].' UTC') <= time(), 409, 'Renove a autorização no Meta Business.');
                $r->merge(['line' => $channel->id, 'token' => $a['token'], 'name' => $channel->name]);
                DB::transaction(function () use ($n, $r, $a, $where) {
                    $this->line($n, $r, $a);
                    $n->table('channels')->where($where)->update(['token_expires_at' => $a['expires'] ?? null]);
                });

                return $catalog->health($catalog->find($channel->type, $channel->id));
            }
            if ($action === 'archive') {
                abort_unless($r->input('confirm') === true, 422, 'Confirme a remoção.');
            }
            if ($action === 'activate') {
                abort_unless($channel->usable() && $channel->adapter->ready($channel), 409, 'Configure e teste as credenciais.');
            }

            return DB::transaction(function () use ($n, $channel, $where, $action, $catalog, $uid) {
                $catalog->save($channel, true);
                $active = $action === 'activate';
                $n->table('channels')->where($where)->update(['status' => $active ? 'active' : 'disabled', 'archived_at' => $action === 'archive' ? DB::raw('GETUTCDATE()') : null, 'updated_at' => DB::raw('GETUTCDATE()')]);
                if ($channel->type === 'whatsapp') {
                    $n->table('wa_numeros')->where('id', $channel->id)->update(['ativo' => (int) $active]);
                } else {
                    $n->save('itwan_connectors', collect($n->settings('itwan_connectors'))->map(fn ($row) => $row['id'] === $channel->id && $row['type'] === $channel->type ? array_replace($row, ['active' => $active]) : $row)->values()->all());
                }
                $catalog->audit($channel, $uid, $action);

                return ['message' => 'Estado do canal atualizado. Histórico preservado.'];
            });
        }
        if ($action === 'start') {
            abort_if($this->missing(), 409);
            $state = bin2hex(random_bytes(24));
            Cache::put('signup:'.$state, [$n->unit, $uid], 600);

            return compact('state');
        }
        if (in_array($action, ['connect', 'sync'], true)) {
            abort_unless(ctype_digit($id), 422);
            if ($action === 'connect') {
                $r->validate(['state' => 'required|string|size:48', 'code' => 'required|string|max:4096']);
                abort_unless(Cache::pull('signup:'.$r->input('state')) === [$n->unit, $uid], 403);
                $t = (new MetaGraph)->call('oauth/access_token', ['client_id' => config('nexo.app'), 'client_secret' => config('nexo.secret'), 'code' => $r->input('code')]);
                $token = $t['access_token'] ?? '';
            } else {
                $token = ($a['id'] ?? null) === $id ? $a['token'] : '';
                foreach ((new ChannelCatalog($n))->lines() as $line) {
                    $cfg = $n->config($line);
                    if (! $token && ($cfg['wabaId'] ?? null) === $id) {
                        $token = $cfg['token'] ?? '';
                    }
                }
            }
            $account = (new MetaGraph($token))->inventory($id);
            if ($action === 'connect') {
                $account['expires'] = ! empty($t['expires_in']) ? now()->utc()->addSeconds((int) $t['expires_in'])->format('Y-m-d\TH:i:s') : null;
            }
            $n->save(self::ACCOUNT, $account + ['token' => $token] + (($a['id'] ?? null) === $id ? $a : array_intersect_key($a, ['page' => true])));

            return ['message' => 'Inventário atualizado. Escolha os números a importar.'];
        }
        if (in_array($action, ['line', 'import'])) {
            return $this->line($n, $r, $a);
        }
        if ($action === 'page') {
            $r->validate(['page' => 'required|string|regex:/^\d+$/', 'confirm' => 'accepted']);
            $client = new MetaGraph(config('nexo.credentials')[self::tokenKey($n, 'PAGE')] ?? '');
            $me = $client->call('me?fields=id,name');
            abort_unless($me['id'] === $r->input('page') && config('nexo.secret') && config('nexo.verify'), 403);
            abort_unless($client->call($me['id'].'/subscribed_apps', ['subscribed_fields' => ['leadgen']])['success'] ?? false, 502);
            $a['page'] = $me;
        } elseif ($action === 'resolve') {
            $client = new MetaGraph(config('nexo.credentials')[self::tokenKey($n, 'ADS')] ?? '');
            $ads = $n->table('nx_meta_sources')->where('campaign', '')->where('ad', '<>', '')->distinct()->limit(10)->pluck('ad');
            foreach ($ads as $ad) {
                if (! ctype_digit($ad)) {
                    continue;
                }
                $record = $client->call($ad.'?fields=id,name,campaign{id,name}');
                if (($record['id'] ?? null) === $ad && ! empty($record['campaign']['name'])) {
                    $n->table('nx_meta_sources')->where(['campaign' => '', 'ad' => $ad])->update(['campaign' => $record['campaign']['name']]);
                }
            }

            return ['message' => 'Origens consultadas.'];
        } else {
            abort_unless(ctype_digit($id) && $id === ($a['id'] ?? null), 409);
            $client = new MetaGraph($a['token']);
            if ($action === 'rates') {
                $r->validate(['rates' => 'array:marketing,utility,authentication', 'rates.*' => 'nullable|numeric|min:0|max:9999', 'currency' => 'required|regex:/^[A-Z]{3}$/']);
                $a['rates'] = array_filter($r->input('rates'), fn ($v) => $v !== null);
                $a['rateCurrency'] = $r->input('currency');
            } elseif ($action === 'cost') {
                $end = time();
                $start = $end - 2592000;
                $result = $client->call("$id/pricing_analytics?start=$start&end=$end&granularity=DAILY&metric_types=%5B%22COST%22%5D");
                $points = collect($result['data'] ?? [])->flatMap(fn ($x) => $x['data_points'] ?? [$x]);
                abort_unless($points->isNotEmpty() && $points->every(fn ($p) => is_numeric($p['cost'] ?? null)), 502);
                $a['billing'] = ['total' => $points->sum('cost'), 'at' => Nexo::now()];
            } elseif ($action === 'subscribe') {
                abort_unless($r->boolean('confirm') && ! $this->missing() && (new ChannelCatalog($n))->lines()->contains(function ($l) use ($n, $id) {
                    $c = $n->config($l);

                    return $l->ativo && ($c['wabaId'] ?? null) === $id && ($c['appSecret'] ?? null) === config('nexo.secret') && ($c['verifyToken'] ?? null) === config('nexo.verify');
                }), 409);
                $res = $client->call($id.'/subscribed_apps', ['override_callback_uri' => config('nexo.origin').'/api/whatsapp/webhook?u='.rawurlencode($n->unit), 'verify_token' => config('nexo.verify')]);
                abort_unless($res['success'] ?? false, 502);
                $a['subscribed'] = Nexo::now();
            } else {
                $r->validate(['confirm' => 'accepted', 'phone' => 'required|string|regex:/^\d+$/', 'action' => 'in:sms,voice,verify,register', 'pin' => 'nullable|required_if:action,verify,register|digits:6']);
                $phone = $r->input('phone');
                abort_unless(collect($a['phones'])->firstWhere('id', $phone), 403);
                [$path,$payload] = match ($action) {
                    'verify' => ['verify_code', ['code' => $r->input('pin')]],
                    'register' => ['register', ['messaging_product' => 'whatsapp', 'pin' => $r->input('pin')]],
                    default => ['request_code', ['code_method' => strtoupper($action), 'language' => 'pt_BR']]
                };
                abort_unless($client->call("$phone/$path", $payload)['success'] ?? false, 502);

                return ['message' => 'Operação confirmada. Atualize o inventário.'];
            }
        }
        $n->save(self::ACCOUNT, $a);

        return ['message' => 'Configuração atualizada.'];
    }

    private function line(Nexo $n, Request $r, array $a): array
    {
        $catalog = new ChannelCatalog($n);
        $lines = $catalog->all('whatsapp');
        $r->validate(['line' => 'nullable|string|max:220', 'service' => 'nullable|string|max:220']);
        $old = $r->filled('line') ? $lines->first(fn ($line) => $line->id === $r->input('line')) : null;
        abort_if($r->filled('line') && ! $old, 404);
        $previous = $old ? $n->lines()->firstWhere('id', $old->id) : null;
        $cfg = $old?->stored() ?? [];
        $import = $r->input('action') === 'import';
        $phone = $cfg['phoneNumberId'] ?? $r->input('phone');
        $waba = $cfg['wabaId'] ?? $r->input('waba');
        abort_unless(is_string($phone) && ctype_digit($phone) && is_string($waba) && ctype_digit($waba), 422);
        foreach ($lines as $l) {
            abort_if($l->id !== $old?->id && ($l->config()['phoneNumberId'] ?? null) === $phone, 409, 'Número já cadastrado.');
        }
        $cfg['phoneNumberId'] = $phone;
        $cfg['wabaId'] = $waba;
        $item = null;
        if ($import) {
            $item = collect($a['phones'] ?? [])->firstWhere('id', $phone);
            abort_unless(! $old && $r->boolean('confirm') && $item && $a['id'] === $waba, 409);
            $cfg += ['token' => $a['token'], 'appSecret' => config('nexo.secret'), 'verifyToken' => config('nexo.verify')];
            $name = $item['name'] ?: $item['phone'];
        } else {
            $r->validate(['name' => 'required|string|min:2|max:60', 'token' => 'nullable|string|max:4096', 'verify' => 'nullable|string|max:300', 'secret' => 'nullable|string|max:300']);
            $name = $r->input('name');
            foreach (['token' => 'token', 'secret' => 'appSecret', 'verify' => 'verifyToken'] as $k => $v) {
                if ($r->filled($k)) {
                    $cfg[$v] = $r->input($k);
                }
            }
            $cfg += ['appSecret' => config('nexo.secret'), 'verifyToken' => config('nexo.verify')];
        }
        abort_if(empty($cfg['token']), 422, 'Informe o token.');
        $service = $r->exists('service') ? ($r->input('service') ?? '') : ($old?->service ?? '');
        abort_if($service && ! $n->table('wa_setores')->where('id', $service)->exists(), 422);
        $id = $old?->id ?? Nexo::id('wan');
        DB::transaction(function () use ($n, $r, $id, $old, $cfg, $import, $name, $service, $item, $catalog, $previous, $a) {
            $n->put('wa_numeros', compact('id'), [
                'nome' => $name, 'provedor' => 'meta', 'cor' => '#008966', 'config_json' => Crypt::encryptString(json_encode($cfg, JSON_THROW_ON_ERROR)),
                'telefone' => $item['phone'] ?? $old?->settings['phone'], 'padrao' => $previous?->padrao ?? 0,
                'resposta_automatica' => (int) $r->boolean('auto', $old?->settings['auto'] ?? false), 'assinar' => (int) $r->boolean('sign', $old?->settings['sign'] ?? false),
                'ativo' => (int) (! $import && $r->boolean('active', $old?->active() ?? false)), 'criado_em' => $previous?->criado_em ?? Nexo::now(), 'atualizado_em' => Nexo::now(),
            ]);
            abort_if($r->has('destination') && ! in_array($r->input('destination'), ['flow', 'service'], true), 422, 'Escolha fluxo ou serviço.');
            abort_if($r->input('destination') === 'flow' && ! $r->filled('flow_id'), 422, 'Escolha um fluxo ativo.');
            $n->save('nx_channel_'.$id, ['flow_id' => $r->exists('flow_id') ? (new FlowStore($n))->binding($r->input('flow_id')) : ($old?->settings['flow_id'] ?? null), 'service' => $service, 'survey' => $r->boolean('survey', $old?->settings['survey'] ?? false)]);
            $channel = $catalog->whatsapp($n->table('wa_numeros')->where('id', $id)->first());
            $catalog->save($channel);
            $this->changed($n, $channel, $r, $old, $import ? ($a['expires'] ?? null) : null);
        });

        return ['id' => $id, 'message' => $import ? 'Número importado inativo.' : 'Canal salvo.'];
    }

    private function changed(Nexo $n, $channel, Request $r, $old, ?string $expires = null): void
    {
        $catalog = new ChannelCatalog($n);
        $action = $old ? 'update' : 'create';
        if ($old && $old->name !== $channel->name) {
            $action .= '.name';
        }
        if ($old && $old->service !== $channel->service) {
            $action .= '.service';
        }
        if ($old && Arr::except($old->settings, ['version']) !== Arr::except($channel->settings, ['version'])) {
            $action .= '.settings';
        }
        if ($r->input('action') === 'reconnect') {
            $action = 'reconnect';
        }
        if ($r->filled('token') || $r->filled('secret') || $r->filled('verify')) {
            $action .= '.credentials';
        }
        if ($old && $old->active() !== $channel->active()) {
            $action .= $channel->active() ? '.activate' : '.disable';
        }
        if ($r->filled('expiresAt') && $channel->type !== 'webchat' && $r->input('action') !== 'reconnect') {
            $r->validate(['expiresAt' => 'date_format:Y-m-d\TH:i:s\Z']);
            $expires = substr($r->input('expiresAt'), 0, 19);
            $action .= '.expiry';
        }
        if ($expires) {
            $n->table('channels')->where(['type' => $channel->type, 'id' => $channel->id])->update(['token_expires_at' => $expires]);
        }
        $catalog->audit($channel, $r->attributes->get('actor')->id, $action);
    }

    public function company(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $d = $n->table('wa_setores')->get(['id', 'nome']);
        $channels = (new ChannelCatalog($n))->all()->map(fn ($channel) => $channel->jsonSerialize());
        $integrations = collect($n->settings('itwan_connectors'))->whereIn('type', ['cvcrm', 'sienge'])->values()->map(function ($item) use ($n) {
            $item = Arr::only($item, ['id', 'type', 'name', 'ref', 'service', 'active', 'survey']);
            $prefix = 'ITWAN_'.strtoupper($item['type']).'_'.strtoupper($item['id']).'_';
            $keys = array_map(fn ($k) => $prefix.$k, $item['type'] === 'sienge' ? ['TENANT', 'USER', 'PASSWORD'] : ['TENANT', 'EMAIL', 'TOKEN']);
            $tenant = SourcesController::tenant($item);
            $credentials = SourcesController::credentials($n->unit, $item);
            $service = ($item['service'] ?? '') ?: $n->table('wa_setores')->where('nome', $item['type'] === 'cvcrm' ? 'Comercial' : 'Relacionamento')->value('id');
            $destination = $service && $n->table('wa_setores')->where('id', $service)->exists();
            $ready = ($item['active'] ?? true) && $destination && $tenant !== '' && collect($keys)->every(fn ($k) => ! empty($credentials[$k])) && $credentials[$keys[0]] === $tenant;

            return $item + ['api' => compact('keys', 'ready', 'tenant') + ['label' => $ready ? 'Configurada para consulta' : (! $destination ? 'Confira o serviço de destino' : 'Confira ativação, endereço e credenciais')]];
        });

        return ['company' => $n->company(), 'unit' => ['id' => $n->unit, 'nome' => $r->attributes->get('unit')->nome],
            'flows' => $n->table('flows')->where(['active' => true, 'status' => 'published'])->whereNull('archived_at')->whereNotNull('current_version_id')->orderBy('name')->get(['id', 'name']),
            'destinations' => $d, 'services' => $d->pluck('nome'), 'channels' => $channels, 'integrations' => $integrations,
            'webchatShifts' => collect($n->settings('itwan_work_hours'))->filter(fn ($g) => $g['active'] ?? true)->map(fn ($g) => ['id' => $g['id'], 'name' => $g['name']])->values(),
            'connectors' => $integrations->concat($channels->whereIn('type', ['instagram', 'webchat'])),
            'numbers' => $channels->where('type', 'whatsapp')->values()->map(fn ($x) => ['id' => $x['id'], 'name' => $x['name'], 'type' => 'meta'])];
    }

    public function connector(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $r->validate(['id' => 'nullable|string|max:220', 'token' => 'nullable|string|max:4096', 'secret' => 'nullable|string|max:300', 'verify' => 'nullable|string|max:300']);
        $data = $r->validate(['type' => 'required|in:webchat,instagram,sienge,cvcrm', 'name' => 'required|string|max:120', 'ref' => 'nullable|string|max:300', 'active' => 'boolean', 'survey' => 'boolean', 'service' => 'nullable|string|max:220']);
        $ref = $data['ref'] ?? '';
        if ($data['type'] === 'instagram') {
            abort_unless(preg_match('/^\d{4,40}$/', $ref), 422);
        } elseif ($ref !== '' || $data['type'] === 'webchat') {
            abort_unless(filter_var($ref, FILTER_VALIDATE_URL) && parse_url($ref, PHP_URL_SCHEME) === 'https' && ! array_intersect(['user', 'pass', 'query', 'fragment'], array_keys(parse_url($ref))), 422);
            if ($data['type'] === 'webchat') {
                $data['ref'] = 'https://'.strtolower(parse_url($ref, PHP_URL_HOST)).(($port = parse_url($ref, PHP_URL_PORT)) && $port !== 443 ? ':'.$port : '').'/';
            }
        }
        if (! empty($data['service'])) {
            abort_unless($n->table('wa_setores')->where('id', $data['service'])->exists(), 422);
        }

        return Cache::lock('meta:'.$n->unit, 240)->block(3, fn () => DB::transaction(function () use ($n, $r, $data) {
            $list = collect($n->settings('itwan_connectors'));
            $id = $r->input('id') ?: Nexo::id('conn');
            $catalog = new ChannelCatalog($n);
            $social = in_array($data['type'], ['instagram', 'webchat'], true);
            $old = $social && $r->filled('id') ? $catalog->find($data['type'], $id) : null;
            $previous = $list->first(fn ($row) => $row['id'] === $id);
            if ($r->filled('id')) {
                abort_if($previous && $previous['type'] !== $data['type'], 409);
                abort_unless($social ? $old : $previous, 409);
            }
            $others = $list->reject(fn ($x) => $x['id'] === $id);
            abort_if($others->where('type', $data['type'])->where('ref', $data['ref'] ?? '')->isNotEmpty(), 409);
            $item = compact('id') + $data;
            $item['active'] = $r->boolean('active', $old?->active() ?? ($previous['active'] ?? (bool) $previous));
            $item['survey'] = $r->boolean('survey', $old?->settings['survey'] ?? ($previous['survey'] ?? false));
            if ($data['type'] === 'webchat') {
                $item['widget'] = $r->exists('widget') ? WebchatSettings::validate($n, $r->input('widget')) : ($old?->settings['widget'] ?? []);
            }
            if ($social) {
                abort_if($r->has('destination') && ! in_array($r->input('destination'), ['flow', 'service'], true), 422, 'Escolha fluxo ou serviço.');
                abort_if($r->input('destination') === 'flow' && ! $r->filled('flow_id'), 422, 'Escolha um fluxo ativo.');
                $item['flow_id'] = $r->exists('flow_id') ? (new FlowStore($n))->binding($r->input('flow_id')) : ($old?->settings['flow_id'] ?? null);
                $item += ['service' => $old?->service ?? ''];
                $config = $old?->stored() ?? [];
                if ($data['type'] === 'instagram') {
                    foreach (['token' => 'token', 'secret' => 'appSecret', 'verify' => 'verifyToken'] as $input => $key) {
                        if ($r->filled($input)) {
                            $config[$key] = $r->input($input);
                        }
                    }
                }
                $channel = $catalog->social($item, $config);
                $catalog->save($channel);
                $this->changed($n, $channel, $r, $old);
            }
            $n->save('itwan_connectors', $others->push($item)->values()->all());

            return $social ? $channel->jsonSerialize() : $item;
        }));
    }
}
