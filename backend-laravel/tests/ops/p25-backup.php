<?php

use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\ReplyOutbox;
use App\Services\Nexo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

ensure25($mode === 'backup' && $created, 'backup');
$target = $db.'R';
ensure25(! config('nexo.dispatch') && ! config('nexo.campaigns'), 'no_egress');
Http::fake();
Queue::fake();
// A provider acknowledgement was saved but the early receipt was not consumed yet.
$n->add('messages', ['id' => 'lab-reply', 'sender' => 'human', 'delivery_status' => 'sent', 'channel_id' => 'line', 'channel_type' => 'whatsapp', 'external_message_id' => 'lab-accept', 'meta_json' => '{}']);
$n->add('send_attempts', ['kind' => 'reply', 'local_id' => 'lab-reply', 'channel_type' => 'whatsapp', 'channel_id' => 'line', 'external_message_id' => 'lab-accept', 'status' => 'sent']);
$n->add('meta_entrega', ['linha' => 'line', 'mensagem' => 'lab-accept', 'nivel' => 4, 'estado' => 'Lida']);
$n->add('reply_outbox', ['message_id' => 'lab-reply', 'available' => 0, 'expires' => time() + 900]);
$separator = $offline ? '/' : '\\';
$backup = "DECLARE @bak nvarchar(512)=CONVERT(nvarchar(400),SERVERPROPERTY('InstanceDefaultBackupPath'))+N'{$separator}$db.bak';";
DB::statement('CREATE TABLE lab25_pad (v char(8000) not null)');
DB::statement("INSERT INTO lab25_pad SELECT TOP(4096) REPLICATE('x',8000) FROM sys.all_objects a CROSS JOIN sys.all_objects b");
$writer = child25('writer', $db, 0);
try {
    $until = time() + 30;
    while (DB::table('lab25')->count() < 5) {
        ensure25($writer->isRunning() && time() < $until, 'writer');
        usleep(20000);
    }
    $before = (int) DB::table('lab25')->max('id');
    $t = hrtime(true);
    query25($master, "$backup BACKUP DATABASE [$db] TO DISK=@bak WITH COPY_ONLY,CHECKSUM");
    $duration = (hrtime(true) - $t) / 1e6;
    $during = DB::table('lab25')->max('id') - $before;
    usleep(250000);
    DB::table('lab25')->insert(['id' => -1]);
    ensure25($writer->wait() === 0, 'writer_exit');
} finally {
    if ($writer->isRunning()) {
        $writer->stop(1);
    }
}
$last = (int) DB::table('lab25')->max('id');
$t = hrtime(true);
query25($master, "$backup RESTORE VERIFYONLY FROM DISK=@bak WITH CHECKSUM");
query25($master, "$backup DECLARE @data nvarchar(512)=CONVERT(nvarchar(400),SERVERPROPERTY('InstanceDefaultDataPath'))+N'$target.mdf', @log nvarchar(512)=CONVERT(nvarchar(400),SERVERPROPERTY('InstanceDefaultLogPath'))+N'{$target}_log.ldf'; RESTORE DATABASE [$target] FROM DISK=@bak WITH CHECKSUM,MOVE '$db' TO @data,MOVE '{$db}_log' TO @log");
$restored = true;
query25($master, "DBCC CHECKDB([$target]) WITH NO_INFOMSGS, ALL_ERRORMSGS");
config(['database.connections.restored' => array_replace($sql, ['database' => $target])]);
DB::setDefaultConnection('restored');
try {
    ensure25(DB::selectOne('SELECT DB_NAME() dbn')->dbn === $target, 'restored_db');
    $seq = (int) DB::table('lab25')->max('id');
    $report['verification'] = ['seq' => $seq, 'rows' => DB::table('lab25')->count(), 'padding' => DB::table('lab25_pad')->count()];
    ensure25($seq > 0 && DB::table('lab25')->count() === $seq && DB::table('lab25_pad')->count() === 4096, 'continuity');
    ensure25((new ChannelCatalog(new Nexo('uni')))->find('whatsapp', 'line')->config()['token'] === 'fake', 'decrypt');
    ensure25($n->table('reply_outbox')->count() === 1, 'restored_outbox');
    ReplyOutbox::recover();
    ReplyOutbox::recover();
    ensure25($n->table('messages')->where('id', 'lab-reply')->value('delivery_status') === 'read'
        && $n->table('send_attempts')->where('local_id', 'lab-reply')->value('status') === 'read'
        && ! $n->table('reply_outbox')->exists(), 'receipt_after_restore');
    ensure25(Http::recorded()->isEmpty() && Queue::pushedJobs() === [], 'no_replay');
    $report['verification']['receipt_recovered_twice_no_replay'] = true;
} finally {
    DB::setDefaultConnection('sqlsrv');
}
$rto = (hrtime(true) - $t) / 1e6;
$rpo = DB::selectOne('SELECT DATEDIFF_BIG(microsecond,a.stamp,b.stamp) delta FROM lab25 a CROSS JOIN lab25 b WHERE a.id=? AND b.id=?', [$seq, $last])->delta / 1000;
$metrics = ['before' => $before, 'writes_during' => $during, 'backup_ms' => round($duration, 2), 'last' => $last, 'restored' => $seq, 'lost' => $last - $seq, 'rpo_ms' => $rpo, 'rto_ms' => round($rto, 2), 'errors' => (int) ($during < 1 || $seq < $before || $seq > $last || $rpo < 0)];
