<?php

namespace App\Console\Commands;

use App\Services\MatrixLoad;
use App\Services\MatrixPlan;
use App\Services\Nexo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class MatrixImport extends Command
{
    protected $signature = 'nexo:matrix {file} {--mode=dry-run} {--batch=100} {--backup=} {--paused}';

    protected $description = 'Ensaio Matrix em unidade dedicada de homologação';

    public function handle(): int
    {
        $plan = new MatrixPlan;
        try {
            $mode = $this->option('mode');
            $unit = getenv('MATRIX_HML_UNIT');
            $db = getenv('MATRIX_HML_DATABASE');
            MatrixPlan::check(app()->environment('homologacao') && getenv('APP_ENV') === 'homologacao'
                && getenv('APP_KEY') && config('app.key') === getenv('APP_KEY') && ! config('nexo.dispatch') && ! config('nexo.campaigns') && getenv('MATRIX_HML_ONLY') === '1'
                && preg_match('/^hml_[a-z0-9_]{1,70}$/D', (string) $unit) === 1
                && preg_match('/^nexo_hml_[a-z0-9_]{1,70}$/D', (string) $db) === 1);
            if (in_array($mode, ['apply', 'rehearse'], true)) {
                MatrixPlan::check($this->option('paused') && trim((string) $this->option('backup')) !== '');
            }
            $config = ['driver' => 'sqlsrv', 'database' => $db, 'encrypt' => 'yes', 'trust_server_certificate' => 'false', 'charset' => 'utf8'];
            foreach (['host', 'username', 'password'] as $name) {
                $value = getenv('MATRIX_HML_'.strtoupper($name));
                MatrixPlan::check(is_string($value) && $value !== '');
                $config[$name] = $value;
            }
            MatrixPlan::check(preg_match('/^[a-zA-Z0-9.-]+$/D', $config['host']) === 1);
            $path = $this->argument('file');
            MatrixPlan::check(! str_contains($path, '://') && is_file($path) && filesize($path) <= 16777216);
            $raw = file_get_contents($path, false, null, 0, 16777217);
            MatrixPlan::check($raw !== false && strlen($raw) <= 16777216);
            $plan->build(json_decode($raw, true, 32, JSON_THROW_ON_ERROR), $unit);
            config(['database.connections.matrix_hml' => $config]);
            $previous = DB::getDefaultConnection();
            DB::setDefaultConnection('matrix_hml');
            try {
                MatrixPlan::check(DB::selectOne('SELECT DB_NAME() AS dbn')->dbn === $db);
                $report = (new MatrixLoad(new Nexo($unit)))->run($plan, $mode, (int) $this->option('batch'));
            } finally {
                DB::setDefaultConnection($previous);
                DB::purge('matrix_hml');
            }
            $this->line(json_encode($report, JSON_THROW_ON_ERROR));

            return $report['errors'] ? 1 : 0;
        } catch (Throwable $e) {
            $this->line(json_encode(['errors' => 1, 'stage' => $plan->position, 'source' => $plan->source, 'type' => $e::class]));

            return 1;
        }
    }
}
