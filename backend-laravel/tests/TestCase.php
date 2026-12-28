<?php

namespace Tests;

use App\Services\SessionBinding;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    // Create a signed login for the existing authenticated test fixtures.
    public function withSession(array $data)
    {
        if (isset($data['nexo_user']) && ! array_key_exists('nexo_proof', $data)) {
            $user = DB::table('nexo_auth_users')->where('id', $data['nexo_user'])->first();
            if ($user) {
                $data['nexo_proof'] = SessionBinding::proof($user);
            }
        }

        return parent::withSession($data);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'session.driver' => 'array',
            'cache.default' => 'array',
            'queue.default' => 'sync',
            'database.default' => 'sqlsrv',
            'database.connections.sqlsrv.database' => 'tempdb',
            'database.connections.sqlsrv.url' => null,
            'database.connections.sqlsrv.prefix' => 'nxt_'.bin2hex(random_bytes(6)).'_',
            'nexo.realtime' => false, 'nexo.dispatch' => false, 'nexo.campaigns' => false,
        ]);
        DB::purge('sqlsrv');
        if (DB::selectOne('SELECT DB_NAME() as dbn')->dbn !== 'tempdb') {
            throw new \RuntimeException('Banco de testes inválido.');
        }
        DB::beginTransaction();
        $this->beforeApplicationDestroyed(function () {
            DB::rollBack(0);
            DB::disconnect('sqlsrv');
        });
        foreach (glob(database_path('migrations/2026*.php')) as $file) {
            (require $file)->up();
        }
    }
}
