<?php

namespace Tests\Feature;

use App\Services\MatrixLoad;
use App\Services\MatrixPlan;
use App\Services\Nexo;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class MatrixImportTest extends TestCase
{
    private MatrixPlan $plan;

    private MemoryMatrix $target;

    private array $input;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'nexo.scanner' => null, 'database.connections' => [], 'nexo.dispatch' => false, 'nexo.campaigns' => false]);
        Http::preventStrayRequests();
        $this->input = json_decode(file_get_contents(base_path('tests/Fixtures/matrix-demo.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->plan = new MatrixPlan;
        $this->plan->build($this->input, 'hml_demo');
        $this->target = new MemoryMatrix(new Nexo('hml_demo'));
    }

    public function test_mapped_columns_exist_in_schema_and_migrations(): void
    {
        $schema = json_decode(file_get_contents(database_path('nexo-schema.json')), true, flags: JSON_THROW_ON_ERROR)['crm'];
        $extensions = [];
        foreach (['nexo_media', 'media_binding', 'channel_messages'] as $suffix) {
            $extensions[$suffix] = file_get_contents(glob(database_path('migrations/*_'.$suffix.'.php'))[0]);
        }
        foreach ($this->plan->rows as $table => $rows) {
            $this->assertNotEmpty($rows);
            foreach (array_unique(array_merge(...array_map('array_keys', array_values($rows)))) as $field) {
                if (isset($schema[$table]['fields'][$field])) {
                    $this->addToAssertionCount(1);

                    continue;
                }
                $migration = $table === 'media' ? $extensions['nexo_media'].$extensions['media_binding'] : $extensions['channel_messages'];
                $this->assertStringContainsString("('".$field."'", $migration);
            }
        }
    }

    public function test_dry_run_and_blocked_artisan(): void
    {
        $report = $this->target->run($this->plan, 'dry-run', 2);
        $this->assertSame(3, $report['tables']['contacts']['missing']);
        $this->assertSame([], $this->target->data);
        $this->assertSame([], $this->target->batches);
        $this->artisan('nexo:matrix', ['file' => 'missing', '--mode' => 'apply'])->assertExitCode(1);
        Http::assertNothingSent();
    }

    public function test_repeat_batches_and_reconciliation(): void
    {
        $a = $this->target->run($this->plan, 'apply', 2);
        $this->assertSame(0, $a['errors']);
        $this->assertSame([2, 1], $this->target->batches['contacts']);
        $before = $this->target->data;
        $this->assertSame('DRAFT', $before['itwan_meta_drafts'][0]['state']);
        $this->assertStringNotContainsString('%PDF', $before['media'][0]['payload']);
        $this->assertSame($before['messages'][0]['id'], $before['media'][0]['message_id']);
        $this->assertSame($before['atendimento_protocolos'][0]['id'], $before['messages'][0]['protocolo_id']);
        $again = $this->target->run($this->plan, 'apply', 1);
        $this->assertSame(3, $again['tables']['contacts']['ignored']);
        $this->assertSame($before, $this->target->data);
        $this->target->data['messages'][0]['body'] = 'alterado';
        array_pop($this->target->data['contacts']);
        $this->target->data['wa_setores'][] = ['id' => 'outro'];
        $report = $this->target->run($this->plan, 'reconcile', 1);
        $this->assertSame(3, $report['errors']);
        $this->assertSame(1, $report['tables']['messages']['changed']);
        $this->assertSame(1, $report['tables']['contacts']['missing']);
        $this->assertSame(1, $report['tables']['wa_setores']['extra']);
        $this->assertSame(3, $this->target->run($this->plan, 'apply', 1)['errors']);
        $this->assertSame('alterado', $this->target->data['messages'][0]['body']);
    }

    public function test_rehearsal_and_failed_batch_rollback(): void
    {
        $report = $this->target->run($this->plan, 'rehearse', 1);
        $this->assertSame(3, $report['tables']['contacts']['inserted']);
        $this->assertSame(0, $report['after_rollback']['contacts']['destination']);
        $this->assertSame([], $this->target->data);
        $this->target->fail = true;
        try {
            $this->target->run($this->plan, 'apply', 1);
            $this->fail();
        } catch (RuntimeException $e) {
            $this->assertSame('batch', $e->getMessage());
        }
        $this->assertSame([], $this->target->data);
    }

    public function test_invalid_references_scope_checksum_and_unknown_secrets(): void
    {
        foreach (['scope', 'checksum', 'orphan', 'secret', 'duplicate'] as $case) {
            $d = $this->input;
            match ($case) {
                'scope' => $d['scope'] = 'other',
                'checksum' => $d['media'][0]['sha256'] = 'bad',
                'orphan' => $d['messages'][0]['protocol'] = 'absent',
                'secret' => $d['integrations'][0]['token'] = 'fake',
                'duplicate' => $d['contacts'][] = $d['contacts'][0]
            };
            try {
                (new MatrixPlan)->build($d, 'hml_demo');
                $this->fail();
            } catch (RuntimeException $e) {
                $this->assertStringStartsWith('matrix.', $e->getMessage());
            }
        }
    }
}

final class MemoryMatrix extends MatrixLoad
{
    public array $data = [];

    public array $batches = [];

    public bool $fail = false;

    protected function checkAccess(array $permissions): void
    {
        MatrixPlan::check($permissions === ['hml_agent' => 'hml_role']);
    }

    protected function read(string $table): iterable
    {
        return $this->data[$table] ?? [];
    }

    protected function append(string $table, array $batch): void
    {
        $this->batches[$table][] = count($batch);
        if ($this->fail && $table === 'messages') {
            throw new RuntimeException('batch');
        }
        foreach ($batch as $row) {
            $this->data[$table][] = $row;
        }
    }

    protected function transaction(callable $work, bool $undo): array
    {
        $before = $this->data;
        try {
            $result = $work();
        } finally {
            if ($undo || ! isset($result)) {
                $this->data = $before;
            }
        }

        return $result;
    }
}
