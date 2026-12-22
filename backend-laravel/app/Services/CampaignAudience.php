<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class CampaignAudience
{
    public function __construct(private Nexo $n, private string $service, private string $actor) {}

    public static function bulk(Nexo $n, string $table, array $rows): void
    {
        foreach (array_chunk($rows, 100) as $part) {
            $n->table($table)->insert(array_map(fn ($row) => ['scope_id' => $n->unit] + $row, $part));
        }
    }

    public function event(string $origin, array $details, ?string $campaign = null, ?string $token = null): string
    {
        $id = $token ? 'imp_'.hash('sha256', $token) : Nexo::id('imp');
        $this->n->add('audience_events', ['id' => $id, 'service' => $this->service, 'actor' => $this->actor, 'origin' => $origin, 'campaign' => $campaign, 'details' => Crypt::encryptString(json_encode($details, JSON_THROW_ON_ERROR)), 'created_at' => now()->format('Ymd H:i:s')]);

        return $id;
    }

    public function merge(Request $r): array
    {
        $r->validate(['primary' => 'required|string', 'alias' => 'required|string|different:primary', 'confirm' => 'accepted']);
        $primary = BusinessCode::resolve($this->n, 'contacts', $r->primary);
        $alias = BusinessCode::resolve($this->n, 'contacts', $r->alias);
        abort_if($primary === $alias, 422);
        $rows = $this->n->table('contacts')->whereIn('id', [$primary, $alias])->whereNull('cliente_id')->whereRaw('COALESCE(carteira_setor,setor_id)=?', [$this->service])->lockForUpdate()->get()->keyBy('id');
        $a = $rows->get($primary);
        $b = $rows->get($alias);
        abort_unless($a && $b && AudienceFile::phone($a->phone) && $a->phone === $b->phone && $a->wa_numero_id === $b->wa_numero_id, 409, 'Confira telefone, serviço e linha dos contatos.');
        $this->n->table('contacts')->where('id', $b->id)->orWhere(function ($q) use ($b) {
            $q->where('scope_id', $this->n->unit)->where('cliente_id', $b->id);
        })->update(['cliente_id' => $a->id]);
        $this->event('unificar', ['primary' => $a->id, 'alias' => $b->id]);

        return ['message' => 'Vínculo registrado. Protocolos e mensagens originais preservados.'];
    }

    public function preview(Request $r): array
    {
        $r->validate(['originType' => 'required|in:manual,file,connector', 'campaign' => 'required|string', 'duplicate' => 'required|in:keep,skip,reject']);
        $origin = $r->originType;
        abort_unless($this->n->table('nx_campaigns')->where('id', $r->campaign)->exists(), 404);
        if ($origin === 'manual') {
            $rows = AudienceFile::manual($r->validate(['text' => 'required|string'])['text']);
        } elseif ($origin === 'file') {
            $rows = AudienceFile::parse($r->validate(['sheet' => 'required|file|max:4883'])['sheet']);
        } else {
            $r->validate(['pages' => 'required|array|max:100', 'connector' => 'required|string']);
            $rows = [];
            $origin = $r->connector;
            foreach ($r->pages as $ref => $ids) {
                abort_unless(is_array($ids) && count($ids) <= 50 && preg_match('/^[a-f0-9]{48}$/D', $ref), 422);
                $cache = Cache::get('source:'.$ref);
                abort_unless($cache && $cache[0] === $this->n->unit && $cache[1] === $this->actor && $cache[2]['id'] === $origin && ($cache[2]['service'] ?? '') === $this->service, 409, 'Seleção expirada ou fora do serviço. Atualize a integração.');
                foreach ($cache[3] as $v) {
                    if (in_array($v['id'], $ids, true)) {
                        $rows[] = ['telefone' => $v['telefone'], 'nome' => $v['nome'], 'empreendimento' => (string) $v['empreendimento'], '_external' => $v['id']];
                    }
                }
            }
        }
        abort_if(! $rows || count($rows) > config('nexo.audience_limit'), 422, 'Lista vazia ou acima do limite.');
        $token = bin2hex(random_bytes(24));
        $input = [$this->n->unit, $this->service, $this->actor, $r->campaign, $r->number, $origin, $r->duplicate, $rows];
        Cache::put('aud:'.$token, Crypt::encryptString(json_encode($input, JSON_THROW_ON_ERROR)), 1200);

        return ['token' => $token] + $this->resolve($input, false, false, $r);
    }

    public function accept(Request $r): array
    {
        $r->validate(['token' => 'required|string|size:48', 'confirm' => 'accepted', 'declare' => 'required|boolean']);
        abort_if($this->n->table('audience_events')->where('id', 'imp_'.hash('sha256', $r->token))->exists(), 409, 'Esta seleção já foi confirmada.');
        $cached = Cache::get('aud:'.$r->token);
        abort_unless($cached, 409, 'Prévia expirada. Confira a lista novamente.');
        $input = json_decode(Crypt::decryptString($cached), true);
        abort_unless(array_slice($input, 0, 5) === [$this->n->unit, $this->service, $this->actor, $r->campaign, $r->number], 403);
        if ($r->boolean('declare')) {
            $r->validate(['basis' => 'required|string|min:5|max:120', 'reference' => 'required|string|min:3|max:160']);
        }
        $result = $this->resolve($input, true, $r->boolean('declare'), $r);
        DB::afterCommit(fn () => Cache::forget('aud:'.$r->token));

        return $result;
    }

    private function resolve(array $input, bool $apply, bool $declare, Request $r): array
    {
        [$unit,$service,$actor,$campaign,$line,$origin,$duplicate,$rows] = $input;
        $n = $this->n;
        $lookup = collect($rows);
        $requestPhones = $lookup->pluck('telefone')->filter()->map(fn ($v) => preg_replace('/\D/', '', $v))->unique();
        $requestCodes = $lookup->pluck('codigo')->filter(fn ($v) => is_string($v) && preg_match('/^[1-9][0-9]{0,17}$/D', $v))->unique();
        $pool = collect();
        $base = $n->table('contacts')->whereNull('cliente_id')->select(['id', 'code', 'phone', 'name', 'setor_id', 'carteira_setor', 'wa_numero_id']);
        foreach ($requestCodes->chunk(800) as $block) {
            $pool = $pool->concat((clone $base)->whereIn('code', $block)->get());
        }
        foreach ($requestPhones->concat($pool->pluck('phone'))->unique()->chunk(800) as $block) {
            $pool = $pool->concat((clone $base)->whereIn('phone', $block)->get());
        }
        $pool = $pool->unique('id');
        $codes = $pool->keyBy('code');
        $byPhone = $pool->groupBy(fn ($p) => $p->phone);
        if ($apply) {
            $n->table('marketing_choices')->lockForUpdate()->orderByDesc('id')->first();
        }
        $history = collect();
        foreach ($requestPhones->concat($pool->pluck('phone'))->map(fn ($v) => Marketing::phone($v))->unique()->chunk(800) as $block) {
            $history = $history->concat($n->table('marketing_choices')->whereIn('phone', $block)->orderBy('id')->get());
        }
        $choices = $history->where('allowed', 0)->keyBy('phone')->union($history->keyBy('phone'));
        $last = $n->table('marketing_choices')->max('id') ?? 0;
        $links = collect();
        foreach ($lookup->pluck('_external')->filter()->unique()->chunk(800) as $block) {
            $links = $links->union($n->table('itwan_external_links')->where('connector', $origin)->whereIn('external_id', $block)->pluck('contact', 'external_id'));
        }
        $errors = $accepted = $seen = $new = $optins = $bindings = $columns = $names = $copies = $sample = [];
        $stats = ['total' => count($rows), 'existing' => 0, 'new' => 0, 'invalid' => 0, 'duplicates' => 0, 'without' => 0, 'blocked' => 0, 'valid' => 0];
        foreach ($rows as $i => $row) {
            $idx = $row['_line'] ?? ($i + 1);
            $phone = AudienceFile::phone($row['telefone'] ?? '');
            $code = $row['codigo'] ?? '';
            $person = $code !== '' ? $codes->get($code) : $byPhone->get($phone)?->first();
            $reason = $row['_error'] ?? null;
            if ($code !== '' && (! $person || $code !== (string) $person->code || (! empty($row['telefone']) && $person->phone !== $phone))) {
                $reason = 'Código ou telefone divergente.';
            }
            if ($person && ($row['telefone'] ?? '') === '') {
                $phone = AudienceFile::phone($person->phone);
            }
            if (! $phone) {
                $reason ??= 'Telefone ou DDI inválido.';
            } elseif ($byPhone->get($phone)?->count() > 1 || ($person && (($person->carteira_setor ?? $person->setor_id) !== $service || ($line && $person->wa_numero_id && $person->wa_numero_id !== $line)))) {
                $reason = 'Conflito de cadastro, serviço ou linha.';
            }
            if (isset($row['_external']) && strlen($row['_external']) > 100) {
                $reason = 'Código externo inválido.';
            }
            if (isset($row['_external']) && $links->has($row['_external']) && $links->get($row['_external']) !== $person?->id) {
                $reason = 'Vínculo externo divergente.';
            }
            $name = trim($row['nome'] ?? '');
            if (mb_strlen($name) > 180) {
                $reason = 'Nome acima de 180 caracteres.';
            }
            if ($reason) {
                $errors[] = ['line' => $idx, 'reason' => $reason];
                $stats['invalid']++;

                continue;
            }
            $key = Marketing::phone($phone);
            $fields = array_filter($row, fn ($k) => ! str_starts_with($k, '_'), ARRAY_FILTER_USE_KEY);
            if (isset($seen[$key])) {
                $stats['duplicates']++;
                $id = $seen[$key];
                $keep = $origin !== 'manual' && $duplicate === 'keep';
                if ($keep && $id && $columns[$id] !== $fields) {
                    abort(422, "Linha $idx duplicada com informações divergentes.");
                }
                if ($keep && $id) {
                    $copies[$id]++;
                    abort_if($copies[$id] > 20, 422, "Linha $idx excede 20 repetições.");
                }
                $errors[] = ['line' => $idx, 'reason' => $keep && $id ? 'Repetição mantida' : 'Duplicado'];

                continue;
            }
            $seen[$key] = '';
            $stats['valid']++;
            $stats[$person ? 'existing' : 'new']++;
            $allowed = $choices->get($key)?->allowed;
            $state = $allowed === null ? 'Sem consentimento' : ((int) $allowed === 1 ? 'Autorizado' : 'Descadastrado');
            if (count($sample) < 30) {
                $sample[] = ['line' => $idx, 'phone' => $phone, 'name' => $name ?: $person?->name, 'state' => $state, 'fields' => $fields];
            }
            if ($allowed !== null && (int) $allowed === 0) {
                $stats['blocked']++;
                $errors[] = ['line' => $idx, 'reason' => 'Descadastrado'];

                continue;
            }
            if ($allowed === null) {
                $stats['without']++;
                if (! $declare) {
                    $errors[] = ['line' => $idx, 'reason' => 'Sem consentimento'];

                    continue;
                }
            }
            $id = $person?->id ?? Nexo::id('cnt');
            $seen[$key] = $id;
            $columns[$id] = $fields;
            $copies[$id] = 1;
            if (! $apply) {
                continue;
            }
            if (! $person) {
                $new[] = ['id' => $id, 'name' => $name ?: $phone, 'phone' => $phone, 'setor_id' => $service, 'carteira_setor' => $service, 'origin_source' => $origin, 'created_at' => Nexo::now()];
            } elseif ($name !== '') {
                $names[$id] = $name;
            }
            if (isset($row['_external']) && ! $links->has($row['_external'])) {
                $links->put($row['_external'], $id);
                $bindings[] = ['connector' => $origin, 'external_id' => $row['_external'], 'contact' => $id, 'service' => $service, 'project' => $row['empreendimento'], 'updated' => Nexo::now()];
            }
            if ($allowed === null) {
                $optins[] = ['id' => ++$last, 'phone' => $key, 'allowed' => 1, 'source' => $r->basis, 'actor' => $actor, 'changed' => Nexo::now()];
            }
            $accepted[] = $id;
        }
        $stats['imported'] = count($accepted);
        if (! $apply) {
            return compact('stats', 'sample', 'errors');
        }
        abort_if($duplicate === 'reject' && $stats['duplicates'] && $origin !== 'manual', 422, 'Remova os duplicados ou mude a política.');
        abort_unless($accepted, 422, 'Nenhum destinatário elegível. Confira as autorizações.');
        $import = $this->event($origin, ['stats' => $stats, 'basis' => $r->basis, 'reference' => $r->reference, 'contacts' => $accepted, 'line' => $line], $campaign, $r->token);
        BusinessCode::contacts($n, $new);
        self::bulk($n, 'marketing_choices', array_map(fn ($v) => $v + ['import_id' => $import], $optins));
        self::bulk($n, 'itwan_external_links', $bindings);
        $people = (new Marketing($n))->audience($service, null, $accepted)->values();

        return compact('stats', 'people', 'columns', 'copies', 'names', 'import');
    }
}
