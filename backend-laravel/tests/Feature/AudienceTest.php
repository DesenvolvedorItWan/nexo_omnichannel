<?php

namespace Tests\Feature;

use App\Http\Controllers\CampaignController;
use App\Http\Controllers\InsightsController;
use App\Jobs\SendCampaign;
use App\Services\AudienceFile;
use App\Services\CampaignDispatch;
use App\Services\Channels\ChannelCatalog;
use App\Services\Marketing;
use App\Services\Nexo;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class AudienceTest extends TestCase
{
    private Nexo $n;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        DB::table('nexo_rede_empresas')->insert(['id' => 'corp', 'nome' => 'Demo', 'status' => 'ativa']);
        DB::table('nexo_rede_unidades')->insert(['id' => 'uni', 'nome' => 'Sede', 'empresa_id' => 'corp', 'status' => 'ativa', 'principal' => 1]);
        $n = $this->n = new Nexo('uni');
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Comercial']);
        $n->add('nx_campaigns', ['id' => 'camp', 'name' => 'Convite']);
    }

    private function callCampaign(array $args, string $method = 'POST', array $files = []): array
    {
        $r = Request::create('/api/admin/company/campaigns', $method, $args + ['unit' => 'uni', 'service' => 's', 'campaign' => 'camp', 'duplicate' => 'skip', 'number' => 'line'], [], $files);
        $r->attributes->add(['nexo' => $this->n, 'actor' => (object) ['id' => 'admin', 'dono' => 1]]);

        return (new CampaignController)($r);
    }

    public function test_manual_and_opt_out(): void
    {
        Http::fake();
        (new Marketing($this->n))->record('5591988888888', false, 'SAIR', 'cliente');
        $preview = $this->callCampaign(['action' => 'previewAudience', 'originType' => 'manual', 'text' => "+5591988888888;5591988888888\n+999000000000 5591988888887;555"]);
        $this->assertSame([2, 1, 1, 1], array_values(array_intersect_key($preview['stats'], array_flip(['invalid', 'duplicates', 'without', 'blocked']))));
        $this->assertSame(0, $this->n->table('contacts')->count());
        $action = ['action' => 'acceptAudience', 'confirm' => true, 'token' => $preview['token']];
        try {
            $this->callCampaign($action + ['declare' => false]);
            $this->fail();
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $accepted = $this->callCampaign($action + ['declare' => true, 'basis' => 'Termo assinado', 'reference' => 'ref-1']);
        $this->assertCount(1, $accepted['people']);
        $this->assertSame(1, $this->n->table('marketing_choices')->where('allowed', 0)->count());
        $this->assertSame(1, $this->n->table('audience_events')->count());
        Http::assertNothingSent();
    }

    public function test_manual_1400_and_explicit_limit(): void
    {
        Http::fake();
        $numbers = array_map(fn ($i) => '559198'.(8000000 + $i), range(1, 1400));
        config(['nexo.audience_limit' => 1400]);
        $preview = $this->callCampaign(['action' => 'previewAudience', 'originType' => 'manual', 'text' => implode('; ', $numbers)]);
        $this->assertSame(1400, $preview['stats']['without']);
        $accepted = $this->callCampaign(['action' => 'acceptAudience', 'confirm' => true, 'token' => $preview['token'], 'declare' => true, 'basis' => 'Formulário assinado', 'reference' => 'evento']);
        $this->assertCount(1400, $accepted['people']);
        $this->assertSame(1400, $this->n->table('marketing_choices')->where('import_id', $accepted['import'])->count());
        $this->expectException(HttpException::class);
        AudienceFile::manual(implode(';', $numbers).';5591988000000');
    }

    public function test_csv_bulk_and_dispatch(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'mock-response']]])]);
        $n = $this->n;
        $csv = "\xef\xbb\xbftelefone;nome;mesa\n";
        for ($i = 0; $i < 1400; $i++) {
            $csv .= '559198'.(8000000 + $i).";Nome $i;Lugar $i\n";
        }
        $csv .= "123;invalido;10\n";
        $preview = $this->callCampaign(['action' => 'previewAudience', 'originType' => 'file'], 'POST', ['sheet' => UploadedFile::fake()->createWithContent('lista.csv', $csv)]);
        $this->assertSame(1, $preview['stats']['invalid']);
        $data = $this->callCampaign(['action' => 'acceptAudience', 'confirm' => true, 'token' => $preview['token'], 'declare' => true, 'basis' => 'Formulário', 'reference' => 'Evento']);
        $this->assertCount(1400, $data['people']);
        $n->add('wa_numeros', ['id' => 'line', 'ativo' => 1, 'nome' => 'Teste', 'provedor' => 'meta', 'atualizado_em' => 'x', 'config_json' => Crypt::encryptString(json_encode(['phoneNumberId' => '10', 'wabaId' => '111', 'appSecret' => 'fake', 'token' => 'fake']))]);
        $n->add('itwan_meta_catalog', ['number' => 'line', 'config_version' => 'x', 'synced' => Nexo::now(), 'models' => json_encode([['name' => 'convite', 'simple' => true, 'status' => 'APPROVED', 'language' => 'pt_BR', 'category' => 'MARKETING', 'body' => 'Mesa {{1}}!']])]);
        $id = $this->callCampaign(['action' => 'save', 'title' => 'Agenda', 'body' => 'Mesa {{1}}!', 'skipOpen' => true, 'ids' => $data['people']->pluck('id')->all(), 'import' => $data['import'], 'columns' => $data['columns'], 'mapping' => ['mesa'], 'values' => ['[mesa]'], 'model' => 'convite', 'date' => now()->addDay()->toISOString()])['id'];
        $this->assertStringNotContainsString('Lugar', $n->table('marketing_batches')->value('draft'));
        $this->assertSame($id, $n->table('audience_events')->value('batch'));
        $this->assertCount(100, $this->callCampaign(['form' => 1], 'GET')['people']);
        $batch = $this->callCampaign(['batch' => $id], 'GET')['batches'][0];
        $this->assertCount(1400, $batch['draft']['columns']);
        config(['nexo.dispatch' => true, 'nexo.campaigns' => true, 'nexo.campaign_queue_limit' => 1500]);
        $this->callCampaign(['action' => 'approve', 'id' => $id, 'revision' => 1, 'confirm' => true, 'confirmCopies' => 1400]);
        $this->assertSame(1400, $n->table('marketing_targets')->count());
        $this->assertSame(1400, $n->table('painel_envios')->update(['data' => '2020-01-01']));
        for ($i = 0; $i < 6; $i++) {
            CampaignDispatch::pump();
        }
        Queue::assertPushed(SendCampaign::class, 1400);
        Http::assertNothingSent();
        (new ChannelCatalog($n))->backfill();
        $job = Queue::pushed(SendCampaign::class)->first();
        $contact = $n->table('painel_envios')->where('id', $job->send)->value('contato');
        $job->handle();
        Http::assertSent(fn ($r) => data_get($r->data(), 'template.components.0.parameters.0.text') === $data['columns'][$contact]['mesa']);
    }

    public function test_xlsx(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('ext-zip');
        }
        $file = tempnam(sys_get_temp_dir(), 'aud').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($file);
        $writer->addRow(Row::fromValues(['telefone', 'nome']));
        $writer->addRow(Row::fromValues(['5591988888888', 'Ana']));
        $writer->close();
        try {
            $upload = new UploadedFile($file, 'data.xlsx', null, null, true);
            $this->assertSame('Ana', AudienceFile::parse($upload)[0]['nome']);
            $zip = new \ZipArchive;
            $zip->open($file);
            $zip->addFromString('xl/test.xml', '<c><f>1+1</f></c>');
            $zip->close();
            $this->expectException(HttpException::class);
            AudienceFile::parse($upload);
        } finally {
            unlink($file);
        }
    }

    #[TestWith(['cvcrm'])]
    #[TestWith(['sienge'])]
    public function test_connector_pages(string $type): void
    {
        $n = $this->n;
        $cv = $type === 'cvcrm';
        $n->save('itwan_connectors', [['id' => 'a', 'type' => $type, 'active' => true, 'service' => 's', 'ref' => 'https://example.'.$type.'.com.br']]);
        $prefix = 'ITWAN_'.strtoupper($type).'_A_';
        config(['nexo.credentials' => [$prefix.'TENANT' => 'example', $prefix.($cv ? 'EMAIL' : 'USER') => 'test', $prefix.($cv ? 'TOKEN' : 'PASSWORD') => 'fake']]);
        Http::fake(function ($req) use ($cv) {
            $offset = $cv ? ($req['pagina'] - 1) * 50 : $req['offset'];
            $rows = [];
            for ($i = $offset; $i < $offset + 50; $i++) {
                $p = '559198'.(8000000 + $i);
                $rows[] = $cv ? ['idlead' => $i + 1, 'nome' => 'Ana', 'telefone' => $p] : ['id' => $i + 1, 'name' => 'Ana', 'phones' => [['number' => $p]]];
            }

            return Http::response($cv ? ['dados' => $rows, 'total_de_paginas' => 28] : ['results' => $rows, 'resultSetMetadata' => ['count' => 1400]]);
        });
        $pages = [];
        for ($i = 1; $i <= 28; $i++) {
            $v = $this->callCampaign(['action' => 'sourcePage', 'connector' => 'a', 'page' => $i]);
            $pages[$v['ref']] = array_column($v['rows'], 'id');
        }
        $preview = $this->callCampaign(['action' => 'previewAudience', 'originType' => 'connector', 'connector' => 'a', 'pages' => $pages]);
        $this->assertSame(1400, $preview['stats']['without']);
        $accepted = $this->callCampaign(['action' => 'acceptAudience', 'confirm' => true, 'token' => $preview['token'], 'declare' => true, 'basis' => 'Formulário assinado', 'reference' => 'evento']);
        $this->assertCount(1400, $accepted['people']);
        $this->assertSame(1400, $n->table('itwan_external_links')->count());
        Http::assertSentCount(28);
    }

    public function test_history_merge_and_csat(): void
    {
        $n = $this->n;
        foreach (['p', 'a'] as $id) {
            $n->add('contacts', ['id' => $id, 'name' => 'Ana', 'phone' => '5591988888888', 'setor_id' => 's']);
        }
        $n->add('atendimento_protocolos', ['id' => 'ticket', 'contact_id' => 'a', 'aberto_em' => '2026-11-01T12:00:00.000Z', 'encerrado_em' => '2026-11-01T12:30:00.000Z']);
        $n->add('service_results', ['protocol' => 'ticket', 'service' => 's', 'score' => 5, 'invited' => '2026-11-01']);
        foreach (['m1', 'm2'] as $id) {
            $n->add('messages', ['id' => $id, 'contact_id' => 'a', 'protocolo_id' => 'ticket', 'sender' => 'human', 'created_at' => '2026-11-01T12:10:00.000Z']);
        }
        $this->callCampaign(['action' => 'mergeAudience', 'primary' => 'p', 'alias' => 'a', 'confirm' => true]);
        $this->assertSame(2, $n->table('messages')->where('protocolo_id', 'ticket')->count());
        $this->assertSame('p', $n->table('contacts')->where('id', 'a')->value('cliente_id'));
        $this->assertSame('unificar', $n->table('audience_events')->value('origin'));
        $r = Request::create('/', 'GET', ['from' => '2026-11-01', 'to' => '2026-11-02']);
        $r->attributes->add(['nexo' => $n, 'actor' => (object) ['dono' => true]]);
        $row = (new InsightsController)($r)['rows'][0];
        $this->assertSame(1, $row['closed']);
        $this->assertSame(1, $row['satisfied']);
    }

    public function test_authenticated_sheet_route_and_service_permissions(): void
    {
        Http::fake();
        DB::table('nexo_auth_users')->insert(['id' => 'owner', 'email' => 'owner@example.org', 'name' => 'Owner', 'admin_company_id' => 'corp', 'dono' => 1, 'role' => 'admin', 'ativo' => 1, 'password_hash' => 'unused']);
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'uni']);
        $payload = ['unit' => 'uni', 'campaign' => 'camp', 'service' => 's', 'originType' => 'file', 'action' => 'previewAudience', 'duplicate' => 'skip', 'sheet' => UploadedFile::fake()->createWithContent('lista.csv', "telefone;nome\n5591988888888;Ana")];
        $this->post('/api/admin/company/campaigns', $payload, ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data', 'Origin' => rtrim(config('app.url'), '/')])->assertOk()->assertJsonPath('stats.without', 1);
        $r = Request::create('/', 'POST', $payload);
        $r->attributes->add(['nexo' => $this->n, 'actor' => (object) ['dono' => 0, 'id' => 'agent']]);
        try {
            (new CampaignController)($r);
            $this->fail();
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame(0, $this->n->table('marketing_choices')->count());
    }

    public function test_withdrawal_before_approval_and_account_boundary(): void
    {
        Http::fake();
        $n = $this->n;
        $this->assertSame('14155552671', AudienceFile::phone('+1 415 555 2671'));
        $this->assertNull(AudienceFile::phone('555'));
        $n->add('contacts', ['id' => 'p', 'phone' => '5591988888888', 'name' => 'Ana', 'setor_id' => 's']);
        $m = new Marketing($n);
        $m->record('5591988888888', true, 'Registro confirmado', 'admin');
        $preview = $this->callCampaign(['action' => 'previewAudience', 'originType' => 'manual', 'text' => '5591988888888']);
        $this->assertSame(1, $preview['stats']['existing']);
        $id = $this->callCampaign(['action' => 'save', 'ids' => ['p'], 'skipOpen' => false, 'body' => 'Convite', 'title' => 'Evento', 'model' => 'convite', 'date' => now()->addDay()->toISOString()])['id'];
        $n->add('wa_numeros', ['id' => 'line', 'ativo' => 1, 'nome' => 'Teste', 'provedor' => 'meta', 'atualizado_em' => 'x', 'config_json' => Crypt::encryptString(json_encode(['phoneNumberId' => '10', 'wabaId' => '111', 'appSecret' => 'fake', 'token' => 'fake']))]);
        $n->add('itwan_meta_catalog', ['number' => 'line', 'config_version' => 'x', 'models' => json_encode([['name' => 'convite', 'simple' => true, 'status' => 'APPROVED', 'language' => 'pt_BR', 'category' => 'MARKETING', 'body' => 'Convite']])]);
        $m->record('5591988888888', false, 'SAIR', 'cliente');
        config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
        foreach ([['action' => 'approve', 'id' => $id, 'revision' => 1, 'confirm' => true, 'confirmCopies' => 1], ['action' => 'acceptAudience', 'token' => $preview['token'], 'declare' => true, 'confirm' => true, 'basis' => 'Evento', 'reference' => 'ref'], ['action' => 'previewAudience', 'originType' => 'manual', 'text' => '5591988888888', 'unit' => 'foreign']] as $args) {
            try {
                $this->callCampaign($args);
                $this->fail();
            } catch (HttpExceptionInterface $e) {
                $this->assertContains($e->getStatusCode(), [422, 409]);
            }
        }
        $this->assertSame(0, $n->table('painel_envios')->count());
        Http::assertNothingSent();
    }
}
