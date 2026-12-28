<?php

namespace App\Http\Controllers;

use App\Services\Nexo;
use App\Services\Retention;
use App\Services\SessionBinding;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class PrivacyController
{
    // Policy belongs to the company. Its settings live in the primary unit.
    private function scope(Request $r): array
    {
        $actor = $r->attributes->get('actor');
        abort_unless($actor->dono, 403);
        $n = $r->attributes->get('nexo');
        $company = $n->company();
        $primary = DB::table('nexo_rede_unidades')->where('empresa_id', $company->id)->orderByDesc('principal')->orderBy('id')->value('id');
        abort_unless($primary, 409);
        $key = 'nx_privacy_'.hash('sha256', $company->id);
        $store = new Nexo($primary);

        return [$n, $actor, $company, $store, $key];
    }

    private function authorized(string $id): bool
    {
        return config('nexo.privacy_apply') === true && in_array($id, config('nexo.privacy_operators', []), true);
    }

    private function policyData(Nexo $store, string $key): array
    {
        return $store->settings($key, ['revision' => 0]);
    }

    public function index(Request $r): array
    {
        [$n,$actor,$company,$store,$key] = $this->scope($r);
        $keys = $n->table('settings')->where('key', 'like', 'nx[_]retention[_]audit[_]%')->orderByDesc('key')->limit(20)->pluck('key')->all();
        $events = $n->settingsMany($keys);

        return ['company' => $company->nome, 'unit' => $n->unit, 'unitName' => $r->attributes->get('unit')->nome, 'policy' => $this->policyData($store, $key), 'canApply' => $this->authorized($actor->id), 'events' => array_map(fn ($k) => $events[$k], $keys)];
    }

    public function policy(Request $r): array
    {
        [$n,$actor,$company,$store,$key] = $this->scope($r);
        $v = $r->validate(['revision' => 'required|integer|min:0', 'media' => 'required|integer|between:1,36500', 'messages' => 'required|integer|between:1,36500|gte:media', 'contact' => 'required|integer|between:1,36500|gte:messages']);

        return DB::transaction(function () use ($n, $actor, $company, $store, $key, $v) {
            DB::table('nexo_rede_empresas')->where('id', $company->id)->lockForUpdate()->firstOrFail();
            $before = $this->policyData($store, $key);
            abort_unless((int) $v['revision'] === $before['revision'], 409, 'Política alterada. Atualize a página.');
            $policy = array_map('intval', $v);
            $policy['revision']++;
            $store->save($key, $policy);
            $this->audit($n, $actor->id, 'policy', ['before' => $before, 'after' => $policy]);

            return ['policy' => $policy];
        });
    }

    public function preview(Request $r): array
    {
        [$n,$actor,$company,$store,$key] = $this->scope($r);
        $code = (int) $r->validate(['code' => 'required|integer|min:1|max:9007199254740991'])['code'];
        $policy = $this->policyData($store, $key);
        $plan = DB::transaction(fn () => (new Retention($n))->plan($code, $policy));
        $ticket = null;
        if (! $plan['blocked'] && $this->authorized($actor->id)) {
            $ticket = Crypt::encryptString(json_encode(['id' => Nexo::id('run'), 'actor' => $actor->id, 'unit' => $n->unit, 'company' => $company->id, 'code' => $code, 'digest' => $plan['digest'], 'session' => hash('sha256', $r->session()->getId()), 'expires' => now()->timestamp + 300], JSON_THROW_ON_ERROR));
        }
        unset($plan['digest']);

        return $plan + ['ticket' => $ticket, 'revision' => $policy['revision']];
    }

    public function apply(Request $r): array
    {
        [$n,$actor,$company,$store,$key] = $this->scope($r);
        abort_unless($this->authorized($actor->id), 403);
        $v = $r->validate(['ticket' => 'required|string|max:4096', 'current_password' => 'required|string|max:1024', 'confirm' => 'required|string', 'reason' => 'required|in:retention,request', 'reviewed' => 'required|accepted']);
        try {
            $ticket = json_decode(Crypt::decryptString($v['ticket']), true);
        } catch (DecryptException) {
            abort(409, 'Simulação inválida.');
        }
        abort_unless(is_array($ticket) && ($ticket['unit'] ?? null) === $n->unit && $ticket['company'] === $company->id && $ticket['actor'] === $actor->id && $ticket['session'] === hash('sha256', $r->session()->getId()) && $ticket['expires'] > now()->timestamp, 409, 'Simule novamente nesta conta.');
        abort_unless($v['confirm'] === 'APLICAR '.$ticket['code'], 422, 'Confirme o código do contato.');
        abort_unless(password_verify($v['current_password'], $actor->password_hash), 403, 'Senha incorreta.');

        return DB::transaction(function () use ($n, $actor, $company, $store, $key, $ticket, $v) {
            DB::table('nexo_rede_empresas')->where('id', $company->id)->lockForUpdate()->firstOrFail();
            $current = DB::table('nexo_auth_users')->where(['id' => $actor->id, 'ativo' => 1, 'dono' => 1])->lockForUpdate()->first();
            abort_unless($current && hash_equals(SessionBinding::proof($actor), SessionBinding::proof($current)), 403);
            $policy = $this->policyData($store, $key);
            abort_if($n->table('settings')->where('key', 'like', 'nx[_]retention[_]audit[_]%'.$ticket['id'])->exists(), 409, 'Simulação já utilizada.');
            $plan = (new Retention($n))->plan($ticket['code'], $policy, $ticket['digest']);
            $this->audit($n, $actor->id, 'apply', ['reason' => $v['reason'], 'code' => $ticket['code'], 'revision' => $policy['revision'], 'counts' => $plan['counts'], 'actions' => $plan['actions']], $ticket['id']);

            return ['ok' => true];
        });
    }

    private function audit(Nexo $n, string $actor, string $event, array $details, string $id = ''): void
    {
        $at = Nexo::now();
        $n->save('nx_retention_audit_'.$at.'_'.($id ?: Nexo::id('policy')), ['at' => $at, 'actor' => $actor, 'event' => $event] + $details);
    }
}
