<?php

use App\Services\Distribution;
use App\Services\Nexo;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$prefix = $argv[1] ?? 'nxt_agent_'.bin2hex(random_bytes(10)).'_';
if (! preg_match('/^nxt_agent_[a-f0-9]{20}_$/D', $prefix) || ! app()->environment('testing')) {
    exit(2);
}
config(['database.default' => 'sqlsrv', 'database.connections.sqlsrv.database' => 'tempdb', 'database.connections.sqlsrv.url' => null, 'database.connections.sqlsrv.prefix' => $prefix, 'nexo.dispatch' => false, 'nexo.campaigns' => false, 'cache.default' => 'array', 'queue.default' => 'sync']);
DB::purge('sqlsrv');
if (DB::selectOne('SELECT DB_NAME() AS name')->name !== 'tempdb') {
    exit(3);
}
$n = new Nexo('alpha');
if (isset($argv[2])) {
    $id = $argv[2];
    $won = DB::transaction(function () use ($n, $id) {
        $c = $n->table('contacts')->where('id', $id)->first();
        if (! (new Distribution($n))->reserve($c, 'agent')) {
            return false;
        }
        usleep(250000);
        $n->table('contacts')->where('id', $id)->update(['atendente_id' => 'agent']);

        return true;
    });
    echo $won ? 'yes' : 'no';
    exit;
}
$tables = ['rede_unidades' => 'id varchar(50),empresa_id varchar(50),status varchar(20)', 'rede_empresas' => 'id varchar(50),status varchar(20)', 'auth_users' => 'id varchar(50) primary key, ativo int, dono int,platform_operator int default 0,admin_company_id varchar(50)', 'settings' => 'scope_id varchar(50),[key] varchar(120), value nvarchar(max),primary key(scope_id,[key])', 'wa_presenca' => 'scope_id varchar(50),user_id varchar(50),disponivel int,visto_em varchar(50)', 'contacts' => 'scope_id varchar(50),id varchar(50),setor_id varchar(50),atendente_id varchar(50) null', 'atendimento_protocolos' => 'scope_id varchar(50),contact_id varchar(50),encerrado_em varchar(50) null'];
$created = [];
$jobs = [];
try {
    foreach ($tables as $t => $ddl) {
        DB::statement("CREATE TABLE {$prefix}nexo_{$t} ($ddl)");
        $created[] = $t;
    }
    DB::table('nexo_rede_empresas')->insert(['id' => 'alpha', 'status' => 'ativa']);
    DB::table('nexo_rede_unidades')->insert(['id' => 'alpha', 'empresa_id' => 'alpha', 'status' => 'ativa']);
    DB::table('nexo_auth_users')->insert(['admin_company_id' => 'alpha', 'id' => 'agent', 'ativo' => 1, 'dono' => 1]);
    $n->add('wa_presenca', ['user_id' => 'agent', 'disponivel' => 1, 'visto_em' => Nexo::now()]);
    $n->save('atendimento_distribuicao', ['ligada' => true]);
    $n->save('itwan_agent_agent', ['capacity' => 1]);
    $n->save('itwan_work_hours', [['id' => 'full', 'slots' => [['days' => range(0, 6), 'start' => '00:00', 'end' => '24:00']]]]);
    $n->save('nx_default_shift', 'full');
    foreach (['a', 'b'] as $id) {
        $n->table('contacts')->insert(['scope_id' => 'alpha', 'id' => $id, 'setor_id' => 's']);
        $n->table('atendimento_protocolos')->insert(['scope_id' => 'alpha', 'contact_id' => $id]);
        $jobs[] = new Process([PHP_BINARY, __FILE__, $prefix, $id]);
    }
    foreach ($jobs as $p) {
        $p->start();
    }
    foreach ($jobs as $p) {
        if ($p->wait() !== 0) {
            throw new RuntimeException('Worker falhou.');
        }
    }
    if ($n->table('contacts')->where('atendente_id', 'agent')->count() !== 1) {
        throw new RuntimeException('Capacidade incorreta.');
    }
    echo 'OK: 2 processos, 1 vaga ocupada';
} finally {
    foreach ($jobs as $p) {
        if ($p->isRunning()) {
            $p->stop();
        }
    }
    foreach ($created as $t) {
        DB::statement("DROP TABLE {$prefix}nexo_{$t}");
    }
}
