<?php

namespace App\Http\Controllers;

use App\Services\Nexo;
use App\Services\PasswordPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

final class PlatformController
{
    public function index(): array
    {
        $companies = DB::table('nexo_rede_empresas')->where('status', 'ativa')->orderBy('nome')->get(['id', 'nome']);
        $units = DB::table('nexo_rede_unidades')->whereIn('empresa_id', $companies->pluck('id'))->where('status', 'ativa')->get(['id', 'empresa_id', 'nome']);
        $users = DB::table('nexo_auth_users')->where(['platform_operator' => 0, 'dono' => 1])
            ->where(fn ($q) => $q->whereNull('admin_company_id')->orWhereIn('admin_company_id', $companies->pluck('id')))
            ->orderBy('name')->get(['id', 'name', 'email', 'ativo', 'admin_company_id', 'session_version']);
        foreach ($users as $user) {
            $user->ativo = (bool) $user->ativo;
        }

        return compact('companies', 'units', 'users');
    }

    public function create(Request $request): array
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'required|email|max:240', 'password' => 'required|string|max:72', 'company' => 'required|string|max:180', 'profile' => 'prohibited', 'services' => 'prohibited', 'unit' => 'prohibited']);
        PasswordPolicy::check($data['password']);
        $hash = Hash::make($data['password']);
        $id = DB::transaction(function () use ($data, $hash) {
            abort_unless(DB::table('nexo_rede_empresas')->where(['id' => $data['company'], 'status' => 'ativa'])->lockForUpdate()->exists(), 422);
            $email = strtolower(trim($data['email']));
            abort_if(DB::table('nexo_auth_users')->where('email', $email)->lockForUpdate()->exists(), 409, 'E-mail já cadastrado.');
            $id = Nexo::id('usr');
            $now = Nexo::now();
            DB::table('nexo_auth_users')->insert(['id' => $id, 'name' => $data['name'], 'email' => $email, 'password_hash' => $hash, 'role' => 'admin', 'ativo' => 1, 'dono' => 1, 'admin_company_id' => $data['company'], 'created_at' => $now, 'updated_at' => $now]);

            return $id;
        }, 3);
        Log::info('platform.admin.created', ['actor' => $request->attributes->get('actor')->id, 'target' => $id, 'company' => $data['company']]);

        return ['id' => $id];
    }

    public function access(Request $request, string $id): array
    {
        $data = $request->validate(['active' => 'required|boolean', 'version' => 'required|integer|min:0', 'company' => 'sometimes|required|string|max:180', 'email' => 'sometimes|required|email|max:240', 'password' => 'sometimes|required|string|max:72']);
        $hash = null;
        if (isset($data['password'])) {
            PasswordPolicy::check($data['password']);
            $hash = Hash::make($data['password']);
        }
        DB::transaction(function () use ($data, $id, $hash) {
            $query = DB::table('nexo_auth_users')->where(['id' => $id, 'platform_operator' => 0, 'dono' => 1]);
            $user = $query->lockForUpdate()->first();
            abort_unless($user, 404);
            abort_unless((int) $user->session_version === (int) $data['version'], 409, 'Acesso alterado. Atualize o painel.');
            $values = ['ativo' => (int) $data['active'], 'session_version' => $user->session_version + 1, 'updated_at' => Nexo::now()];
            if (isset($data['company'])) {
                abort_unless($user->dono && ! $user->admin_company_id && DB::table('nexo_rede_empresas')->where(['id' => $data['company'], 'status' => 'ativa'])->exists(), 422);
                $values['admin_company_id'] = $data['company'];
            }
            if ($hash) {
                $values['password_hash'] = $hash;
            }
            if (isset($data['email'])) {
                $values['email'] = strtolower(trim($data['email']));
                abort_if(DB::table('nexo_auth_users')->where('email', $values['email'])->where('id', '<>', $id)->lockForUpdate()->exists(), 409, 'E-mail já cadastrado.');
            }
            $query->update($values);
        });
        Log::info('platform.user.access', ['actor' => $request->attributes->get('actor')->id, 'target' => $id, 'active' => $data['active'], 'company' => $data['company'] ?? null]);

        return ['ok' => true];
    }
}
