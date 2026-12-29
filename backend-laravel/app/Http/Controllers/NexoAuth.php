<?php

namespace App\Http\Controllers;

use App\Services\Nexo;
use App\Services\PasswordPolicy;
use App\Services\SessionBinding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

final class NexoAuth
{
    private function publicUser($u): ?array
    {
        return ! $u ? null : ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'platform' => (bool) $u->platform_operator, 'role' => $u->role, 'dono' => (bool) $u->dono];
    }

    public function company(Request $r, ?string $id = null): array
    {
        $master = (bool) $r->attributes->get('actor')->platform_operator;
        if ($id !== null && ! $master) {
            abort_unless($r->attributes->get('unit')->empresa_id === $id, 403);
        } else {
            abort_unless($r->attributes->get('actor')->platform_operator, 403);
        }
        $data = $r->validate(['nome' => 'required|string|min:2|max:100', 'segmento' => 'nullable|string|max:100']);
        if ($id && $master) {
            $r->validate(['previous' => 'required|string|max:100']);
            unset($data['segmento']);
        } else {
            $data['segmento'] ??= '';
        }
        $data['atualizado_em'] = Nexo::now();

        return DB::transaction(function () use ($id, $data, $master, $r) {
            $companies = DB::table('nexo_rede_empresas');
            abort_if((clone $companies)->where('nome', $data['nome'])->when($id, fn ($q) => $q->where('id', '<>', $id))->lockForUpdate()->exists(), 409, 'Nome de empresa em uso.');
            if ($id) {
                if ($master) {
                    abort_unless((clone $companies)->where(['id' => $id, 'status' => 'ativa'])->lockForUpdate()->value('nome') === $r->input('previous'), 409, 'Empresa alterada. Atualize a página.');
                }
                abort_unless($companies->where(['id' => $id, 'status' => 'ativa'])->update($data), 404);
            } else {
                $id = Nexo::id('emp');
                $common = ['status' => 'ativa', 'criado_em' => $data['atualizado_em'], 'atualizado_em' => $data['atualizado_em']];
                $companies->insert($data + $common + ['id' => $id, 'cor' => '#00734d']);
                $unit = Nexo::id('uni');
                DB::table('nexo_rede_unidades')->insert($common + ['id' => $unit, 'empresa_id' => $id, 'nome' => 'Principal', 'principal' => 1]);
            }

            return ['id' => $id];
        });
    }

    public function status(Request $r): array
    {
        $u = $r->attributes->get('actor');

        return ['initialized' => DB::table('nexo_auth_users')->exists(), 'authenticated' => (bool) $u, 'user' => $this->publicUser($u), 'security' => ['https' => $r->isSecure()]];
    }

    public function login(Request $r): array
    {
        $data = $r->validate(['email' => 'required|email|max:240', 'password' => 'required|string|max:1024']);
        $email = strtolower(trim($data['email']));
        $key = 'nx-login:'.hash('sha256', $email);
        abort_if(RateLimiter::tooManyAttempts($key, 6), 429);
        $u = DB::table('nexo_auth_users')->where(['email' => $email, 'ativo' => 1])->first();
        $hash = $u?->password_hash ?? '';
        $pass = $data['password'];
        $scrypt = preg_match('/^scrypt\$([0-9a-f]{32})\$([0-9a-f]{128})$/D', $hash, $m);
        $valid = $scrypt ? hash_equals($m[2], bin2hex(sodium_crypto_pwhash_scryptsalsa208sha256(64, $pass, $m[1], 524288, 16777216))) : password_verify($pass, $hash);
        if (! $u || ! $valid) {
            RateLimiter::hit($key, 300);
            abort(401, 'E-mail ou senha incorretos.');
        }
        if ($scrypt) {
            $u->password_hash = Hash::make($pass);
            $updated = DB::table('nexo_auth_users')->where(['id' => $u->id, 'password_hash' => $hash, 'ativo' => 1])->update(['password_hash' => $u->password_hash]);
            abort_unless($updated, 409);
        }
        abort_if($u->dono && ! $u->admin_company_id, 403, 'Solicite à ITWAN o vínculo da empresa.');
        RateLimiter::clear($key);
        $r->session()->invalidate();
        $r->session()->put(['nexo_user' => $u->id, 'nexo_proof' => SessionBinding::proof($u)]);

        return ['ok' => true, 'user' => $this->publicUser($u)];
    }

    public function changePassword(Request $r): array
    {
        $user = $r->attributes->get('actor');
        $data = $r->validate([
            'current_password' => 'required|string|max:1024',
            'password' => 'required|string|max:72|confirmed',
        ], [
            'password.confirmed' => 'A confirmação não corresponde à nova senha.',
            'password.max' => 'A senha excede o limite de 72 bytes.',
        ]);
        abort_unless(password_verify($data['current_password'], $user->password_hash), 422, 'Senha atual incorreta.');
        abort_if(password_verify($data['password'], $user->password_hash), 422, 'Escolha uma senha diferente da atual.');
        PasswordPolicy::check($data['password']);
        $hash = Hash::make($data['password']);
        $n = $r->attributes->get('nexo');
        DB::transaction(function () use ($user, $n, $hash) {
            $account = DB::table('nexo_auth_users')->where(['id' => $user->id, 'ativo' => 1]);
            $current = (clone $account)->lockForUpdate()->first();
            abort_unless($current && hash_equals(SessionBinding::proof($user), SessionBinding::proof($current)), 409, 'Sua sessão mudou. Entre novamente.');
            $account->update(['password_hash' => $hash, 'session_version' => $current->session_version + 1, 'updated_at' => Nexo::now()]);
            $n->save(Nexo::id('nx_session_audit'), ['event' => 'password_changed', 'actor' => $user->id, 'at' => Nexo::now()]);
        });
        $r->session()->invalidate();

        return ['ok' => true];
    }

    public function revokeSessions(Request $r): array
    {
        $data = $r->validate(['id' => 'required|string|max:180', 'confirm' => 'required|accepted']);
        $actor = $r->attributes->get('actor');
        abort_unless($actor->dono, 403);
        SessionBinding::revoke($r->attributes->get('nexo'), $actor->id, $data['id']);

        return ['ok' => true];
    }

    public function logout(Request $r): array
    {
        $r->session()->invalidate();

        return ['ok' => true];
    }

    public function network(Request $r): array
    {
        $units = $r->attributes->get('units');
        $unit = $r->attributes->get('unit');
        $companies = DB::table('nexo_rede_empresas')->whereIn('id', $units->pluck('empresa_id'))->get()
            ->map(fn ($c) => (array) $c + ['unidades' => $units->where('empresa_id', $c->id)->values()->map(fn ($u) => [
                'id' => $u->id, 'empresaId' => $c->id, 'nome' => $u->nome, 'principal' => (bool) $u->principal, 'status' => $u->status, 'cidade' => $u->cidade, 'uf' => $u->uf])]);
        $company = $companies->firstWhere('id', $unit->empresa_id);

        return ['empresas' => $companies, 'dono' => (bool) $r->attributes->get('actor')->dono, 'empresaAtual' => $company, 'unidadeAtual' => $company['unidades']->firstWhere('id', $unit->id)];
    }
}
