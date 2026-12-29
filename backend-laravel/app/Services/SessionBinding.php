<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class SessionBinding
{
    public static function proof(object $user): string
    {
        // Bind the login to the exact credentials verified, never a later database snapshot.
        $state = json_encode(['nexo.session.v1', $user->id, (string) $user->session_version, $user->password_hash, (bool) $user->dono, $user->admin_company_id ?? null, (bool) ($user->platform_operator ?? false)], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $state, config('app.key'));
    }

    public static function revoke(Nexo $unit, string $actor, string $target): void
    {
        DB::transaction(function () use ($unit, $actor, $target) {
            $account = DB::table('nexo_auth_users')->where(['id' => $target, 'dono' => 0])->lockForUpdate()->first();
            abort_unless($account && $unit->grants($account->id)->intersect(['painel_agente', 'painel_supervisor'])->isNotEmpty(), 404);
            DB::table('nexo_auth_users')->where('id', $account->id)->increment('session_version');
            $unit->save(Nexo::id('nx_session_audit'), [
                'event' => 'sessions_revoked', 'actor' => $actor, 'target' => $account->id, 'at' => Nexo::now(),
            ]);
        });
    }
}
