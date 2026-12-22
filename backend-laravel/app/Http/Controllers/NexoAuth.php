<?php

namespace App\Http\Controllers;

use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

final class NexoAuth
{
    private function publicUser($u): ?array
    {
        return ! $u ? null : ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->role, 'dono' => (bool) $u->dono];
    }

    public function company(Request $r, ?string $id = null): array
    {
        $data = $r->validate(['nome' => 'required|string|min:2|max:100', 'segmento' => 'nullable|string|max:100']);
        $data['segmento'] ??= '';
        $data['atualizado_em'] = Nexo::now();

        return DB::transaction(function () use ($id, $data) {
            $companies = DB::table('nexo_rede_empresas');
            abort_if((clone $companies)->where('nome', $data['nome'])->when($id, fn ($q) => $q->where('id', '<>', $id))->lockForUpdate()->exists(), 409, 'Nome de empresa em uso.');
            if ($id) {
                abort_unless($companies->where(['id' => $id, 'status' => 'ativa'])->update($data), 404);
            } else {
                $id = Nexo::id('emp');
                $common = ['status' => 'ativa', 'criado_em' => $data['atualizado_em'], 'atualizado_em' => $data['atualizado_em']];
                $companies->insert($data + $common + ['id' => $id, 'cor' => '#00734d']);
                $unit = Nexo::id('uni');
                DB::table('nexo_rede_unidades')->insert($common + ['id' => $unit, 'empresa_id' => $id, 'nome' => 'Principal', 'principal' => 1]);
                $n = new Nexo($unit);
                foreach (['Comercial', 'CX', 'Relacionamento'] as $i => $name) {
                    $n->add('wa_setores', ['id' => Nexo::id('set'), 'nome' => $name, 'ordem' => $i + 1, 'criado_em' => $common['criado_em'], 'cor' => '#00734d']);
                }
            }

            return ['id' => $id];
        });
    }

    public function status(Request $r): array
    {
        $u = $r->attributes->get('actor');

        return ['microsoft' => EntraController::enabled(), 'initialized' => DB::table('nexo_auth_users')->exists(), 'authenticated' => (bool) $u, 'user' => $this->publicUser($u), 'security' => ['https' => $r->isSecure()]];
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
            $updated = DB::table('nexo_auth_users')->where(['id' => $u->id, 'password_hash' => $hash, 'ativo' => 1])->update(['password_hash' => Hash::make($pass)]);
            abort_unless($updated, 409);
        }
        RateLimiter::clear($key);
        $r->session()->invalidate();
        $r->session()->put('nexo_user', $u->id);

        return ['ok' => true, 'user' => $this->publicUser($u)];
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
