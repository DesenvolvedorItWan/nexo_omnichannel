<?php

use App\Http\Controllers\CampaignController;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || ! isset($n,$size,$request,$cat,$phone)) {
    exit(2);
}
foreach (glob(database_path('migrations/2026*.php')) as $file) {
    (require $file)->up();
}
DB::table('nexo_rede_empresas')->insert(['id' => 'corp', 'nome' => 'Demo', 'status' => 'ativa']);
DB::table('nexo_rede_unidades')->insert(['id' => 'uni', 'nome' => 'Lab', 'empresa_id' => 'corp', 'status' => 'ativa', 'principal' => 1]);
$n->add('wa_setores', ['id' => 's', 'nome' => 'Comercial']);
foreach (range(0, 3) as $a) {
    $n->add('wa_setor_membros', ['user_id' => 'agent'.$a, 'setor_id' => 's']);
}
$camp = new CampaignController;
$id = $camp($request(['name' => 'Convite', 'action' => 'createCampaign']))['id'];
$ids = [];
foreach (range(0, $size - 1) as $i) {
    $ids[] = $cid = 'c'.$i;
    $n->add('contacts', ['id' => $cid, 'phone' => $phone($i), 'setor_id' => 's', 'name' => 'Lab']);
    $camp($request(['action' => 'consent', 'service' => 's', 'contact' => $cid, 'phone' => $phone($i), 'allowed' => true, 'source' => 'teste']));
}
$n->add('wa_numeros', ['id' => 'line', 'ativo' => 1, 'nome' => 'Lab', 'provedor' => 'meta', 'atualizado_em' => 'x', 'config_json' => Crypt::encryptString(json_encode(['phoneNumberId' => '10', 'wabaId' => '111', 'appSecret' => 'lab-secret', 'verifyToken' => 'ok', 'token' => 'fake']))]);
$n->add('itwan_meta_catalog', ['number' => 'line', 'config_version' => 'x', 'models' => json_encode([['name' => 'convite', 'simple' => true, 'status' => 'APPROVED', 'language' => 'pt_BR', 'category' => 'MARKETING', 'body' => 'Convite']])]);
$cat->backfill();
$cat->save($cat->social(['id' => 'site', 'name' => 'Site', 'type' => 'webchat', 'ref' => 'https://lab.invalid', 'service' => 's']));
config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
$batch = $camp($request(['action' => 'save', 'service' => 's', 'title' => 'Agenda', 'campaign' => $id, 'body' => 'Convite', 'skipOpen' => false, 'ids' => $ids, 'duplicate' => 'skip', 'number' => 'line', 'model' => 'convite', 'date' => now()->addDay()->toISOString()]))['id'];
$camp($request(['action' => 'approve', 'id' => $batch, 'revision' => 1, 'service' => 's', 'confirm' => true, 'confirmCopies' => $size]));
$n->table('painel_envios')->where('lote', $batch)->update(['data' => '2024-01-01']);
