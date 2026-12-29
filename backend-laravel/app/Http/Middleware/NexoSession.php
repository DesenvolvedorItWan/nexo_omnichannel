<?php

namespace App\Http\Middleware;

use App\Services\Distribution;
use App\Services\Nexo;
use App\Services\Realtime;
use App\Services\SessionBinding;
use Closure;
use Illuminate\Support\Facades\DB;

final class NexoSession
{
    public function handle($req, Closure $next, string $role = 'public')
    {
        if (! $req->isMethodSafe()) {
            $origin = $req->headers->get('Origin');
            if (app()->isProduction()) {
                abort_unless($origin === rtrim(config('app.url'), '/'), 403);
            }
            $mediaUpload = $req->is('api/admin/company/meta/media') && $req->isMethod('POST') && $origin && $req->hasFile('file') && str_starts_with($req->header('Content-Type', ''), 'multipart/form-data');
            $audienceUpload = $req->is('api/admin/company/campaigns', 'api/conversas/campanhas') && $req->isMethod('POST') && $origin && $req->input('action') === 'previewAudience' && $req->input('originType') === 'file' && $req->hasFile('sheet') && str_starts_with($req->header('Content-Type', ''), 'multipart/form-data');
            abort_unless(($mediaUpload || $audienceUpload || $req->isJson() || ($req->isMethod('DELETE') && $origin)) && (! $origin || $origin === $req->getSchemeAndHttpHost()) &&
                           in_array($req->headers->get('Sec-Fetch-Site', 'same-origin'), ['same-origin', 'none']), 403);
        }
        $id = $req->session()->get('nexo_user');
        $user = $id ? DB::table('nexo_auth_users')->where(['id' => $id, 'ativo' => 1])->first() : null;
        $proof = $req->session()->get('nexo_proof');
        if ($id && (! $user || ! is_string($proof) || ! hash_equals(SessionBinding::proof($user), $proof))) {
            $req->session()->invalidate();
            $user = null;
        }
        $req->attributes->set('actor', $user);
        if ($role !== 'public') {
            if (! $user) {
                return response()->json(['message' => 'Sessão encerrada. Entre novamente.'], 401, ['X-Nexo-Session' => 'ended', 'Cache-Control' => 'no-store']);
            }
            if ($role === 'platform') {
                abort_unless($user->platform_operator && ! $user->dono, 403);

                return $next($req)->header('Cache-Control', 'no-store');
            }
            abort_if($user->platform_operator, 403);
            if ($role === 'admin') {
                abort_unless($user->dono, 403);
            }
            $units = DB::table('nexo_rede_unidades')->where('status', 'ativa')->whereIn('empresa_id', DB::table('nexo_rede_empresas')->where('status', 'ativa')->select('id'))
                ->when($user->dono, fn ($query) => $query->where('empresa_id', $user->admin_company_id ?? ''))
                ->orderByDesc('principal')->orderBy('id')->get()
                ->filter(fn ($u) => $user->dono ? $user->admin_company_id !== null && $u->empresa_id === $user->admin_company_id : (new Nexo($u->id))->grants($id)->intersect(['painel_supervisor', 'painel_agente'])->isNotEmpty());
            $code = $req->header('x-nexo-unidade') ?: $req->session()->get('nexo_unit', $units->first()?->id);
            $unit = $units->first(fn ($candidate) => $candidate->id === $code);
            abort_unless($unit, 403);
            abort_if($req->has('unit') && $req->input('unit') !== $unit->id, 409);
            $tenant = new Nexo($unit->id);
            $tenant->company();
            if (! $user->dono) {
                abort_unless((new Distribution($tenant))->policy($id)['enabled'], 403);
            }
            $req->attributes->add(['nexo' => $tenant, 'units' => $units, 'unit' => $unit]);
        }
        $response = $next($req);
        if ($response->isSuccessful() && $req->isMethod('POST') && isset($tenant)
            && $req->is('api/conversas/*', 'api/contacts/*') && ! $req->is('*/leitura', '*/bilhete')) {
            Realtime::changed($tenant->unit);
        }
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
