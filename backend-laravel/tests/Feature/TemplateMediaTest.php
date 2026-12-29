<?php

namespace Tests\Feature;

use App\Jobs\SendCampaign;
use App\Services\Marketing;
use App\Services\MetaGraph;
use App\Services\Nexo;
use App\Services\TemplateMedia;
use App\Services\TemplateRules;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

final class TemplateMediaTest extends TestCase
{
    private Nexo $n;

    const URL = '/api/admin/company/meta';

    const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=';

    const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\nstartxref\n0\n%%EOF\n";

    const CFG = ['phoneNumberId' => '222', 'wabaId' => '111', 'token' => 'fake', 'appSecret' => 'fake'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['nexo.app' => '123', 'nexo.dispatch' => false, 'nexo.template_test' => false, 'nexo.template_links' => false]);
        foreach (['alpha', 'beta'] as $unit) {
            DB::table('nexo_rede_empresas')->insert(['id' => $unit, 'nome' => $unit, 'status' => 'ativa']);
            DB::table('nexo_rede_unidades')->insert(['id' => $unit, 'nome' => $unit, 'empresa_id' => $unit, 'status' => 'ativa', 'principal' => 1]);
        }
        DB::table('nexo_auth_users')->insert(['id' => 'owner', 'email' => 'owner@example.org', 'name' => 'Owner', 'admin_company_id' => 'alpha', 'dono' => 1, 'role' => 'admin', 'ativo' => 1, 'password_hash' => 'unused']);
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
        $this->n = new Nexo('alpha');
        $this->n->add('wa_numeros', ['id' => 'line', 'ativo' => 1, 'nome' => 'Teste', 'provedor' => 'meta', 'atualizado_em' => 'x', 'config_json' => Crypt::encryptString(json_encode(self::CFG))]);
    }

    private function upload(string $name, string $bytes, string $kind)
    {
        return $this->post(self::URL.'/media', ['unit' => 'alpha', 'kind' => $kind, 'file' => UploadedFile::fake()->createWithContent($name, $bytes)], ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data', 'Origin' => rtrim(config('app.url'), '/')]);
    }

    public function test_preview_decrypts_only_images_in_current_unit_without_dispatch(): void
    {
        Http::fake();
        $token = $this->upload('foto.png', base64_decode(self::PNG), 'IMAGE')->assertOk()->json('token');
        $url = self::URL.'/media/preview';
        $headers = ['Origin' => rtrim(config('app.url'), '/')];
        $payload = ['unit' => 'alpha', 'kind' => 'IMAGE', 'token' => $token];
        $this->postJson($url, $payload, $headers)->assertOk()->assertJsonPath('image', 'data:image/png;base64,'.self::PNG);
        $binary = $this->postJson($url, $payload, $headers + ['Accept' => 'image/png, image/jpeg, application/json'])->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame(base64_decode(self::PNG), $binary->streamedContent());
        $this->withSession(['nexo_unit' => 'beta']);
        $this->postJson($url, $payload, $headers)->assertForbidden();
        DB::table('nexo_auth_users')->insert(['id' => 'other-admin', 'email' => 'beta@example.org', 'admin_company_id' => 'beta', 'ativo' => 1, 'dono' => 1, 'password_hash' => 'unused', 'role' => 'admin', 'name' => 'Beta']);
        $this->withSession(['nexo_user' => 'other-admin', 'nexo_unit' => 'beta']);
        $this->postJson($url, $payload, $headers)->assertStatus(409);
        $payload['unit'] = 'beta';
        $this->postJson($url, $payload, $headers)->assertStatus(422);
        Http::assertNothingSent();
    }

    private function remote(string $format = 'DOCUMENT', string $status = 'APPROVED'): array
    {
        return ['name' => 'convite', 'language' => 'pt_BR', 'id' => '99', 'category' => 'MARKETING', 'status' => $status, 'components' => [['type' => 'HEADER', 'format' => $format], ['type' => 'BODY', 'text' => 'Olá {{1}}!'], ['type' => 'FOOTER', 'text' => 'Equipe']]];
    }

    public function test_validation_limits_magic_isolation_permissions(): void
    {
        Http::fake();
        $png = base64_decode(self::PNG);
        $token = $this->upload('foto.png', $png, 'IMAGE')->assertOk()->json('token');
        $this->assertSame('owner', $this->n->table('template_media')->value('owner'));
        $this->assertStringNotContainsString('PNG', $this->n->table('template_parts')->value('payload'));
        foreach ([['foto.jpg', $png, 'IMAGE'], ['file.pdf', $png, 'DOCUMENT'], ['bad.pdf', "%PDF-1.4\n/JavaScript\nstartxref\n0\n%%EOF", 'DOCUMENT'], ['voice.mp3', 'audio', 'AUDIO'], ['video.mp4', 'fake', 'VIDEO'], ['bad.png', '<svg/>', 'IMAGE']] as $case) {
            $this->upload(...$case)->assertUnprocessable();
        }
        foreach (TemplateMedia::LIMIT as $kind => $limit) {
            $f = tmpfile();
            ftruncate($f, $limit + 1);
            try {
                TemplateMedia::inspect(stream_get_meta_data($f)['uri'], 'a.png', $kind);
                $this->fail();
            } catch (HttpExceptionInterface $e) {
                $this->assertSame(422, $e->getStatusCode());
            } finally {
                fclose($f);
            }
        }
        try {
            TemplateMedia::get(new Nexo('beta'), $token, 'IMAGE');
            $this->fail();
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $this->postJson(self::URL, ['unit' => 'alpha', 'action' => 'test', 'confirm' => true])->assertForbidden();
        DB::table('nexo_auth_users')->where('id', 'owner')->update(['dono' => 0]);
        $this->upload('foto.png', $png, 'IMAGE')->assertUnauthorized();
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
        $this->upload('foto.png', $png, 'IMAGE')->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_submit_sample_sync_and_rejection(): void
    {
        config(['nexo.template_admin' => true]);
        $submitted = false;
        Http::fake(function ($r) use (&$submitted) {
            if (str_contains($r->url(), '/phone_numbers')) {
                return Http::response(['data' => [['id' => '222']]]);
            }
            if (str_contains($r->url(), '/uploads?')) {
                return Http::response(['id' => 'upload:session']);
            }
            if (str_ends_with($r->url(), '/upload:session')) {
                $this->assertTrue($r->hasHeader('file_offset', '0'));
                $this->assertSame(self::PDF, $r->body());

                return Http::response(['h' => 'sample-handle']);
            }
            if ($r->method() === 'GET') {
                return Http::response(['data' => $submitted ? [$this->remote('DOCUMENT', 'REJECTED') + ['rejected_reason' => 'INVALID_FORMAT']] : []]);
            }
            $this->assertSame(['sample-handle'], $r['components'][0]['example']['header_handle']);
            $this->assertSame([['Ana']], $r['components'][1]['example']['body_text']);
            $this->assertSame('FOOTER', $r['components'][2]['type']);
            $submitted = true;

            return Http::response(['id' => '99', 'status' => 'PENDING']);
        });
        $token = $this->upload('guia.pdf', self::PDF, 'DOCUMENT')->assertOk()->json('token');
        $base = ['unit' => 'alpha', 'number' => 'line'];
        $draft = $this->postJson(self::URL, $base + ['action' => 'create', 'header' => 'DOCUMENT', 'media' => $token, 'category' => 'MARKETING', 'body' => 'Olá {{1}}!', 'name' => 'convite', 'examples' => ['Ana'], 'footer' => 'Equipe'])->assertOk()->json('drafts.0');
        $this->postJson(self::URL, $base + ['action' => 'submit', 'confirm' => true, 'id' => $draft['id'], 'revision' => 1])->assertOk()->assertJsonPath('drafts.0.status', 'PENDING');
        $this->postJson(self::URL, $base + ['action' => 'sync'])->assertOk()->assertJsonPath('drafts.0.status', 'REJECTED')->assertJsonPath('drafts.0.rejected_reason', 'INVALID_FORMAT');
    }

    public function test_delivery_id_cache_filename_renewal_and_signed_link(): void
    {
        config(['nexo.dispatch' => true, 'nexo.origin' => 'https://nexo.example.org', 'nexo.template_links' => true]);
        Http::fake(['*/222/media' => Http::sequence()->push(['id' => '444'])->push(['id' => '555'])->push([], 503)]);
        $id = $this->upload('guia.pdf', self::PDF, 'DOCUMENT')->assertOk()->json('token');
        $asset = TemplateMedia::get($this->n, $id, 'DOCUMENT');
        $header = TemplateMedia::parameter($this->n, $asset, self::CFG);
        $payload = TemplateRules::payload(TemplateRules::remote($this->remote()), ['Ana'], $header);
        $this->assertSame(['id' => '444', 'filename' => 'guia.pdf'], $payload['components'][0]['parameters'][0]['document']);
        $this->assertSame('Ana', $payload['components'][1]['parameters'][0]['text']);
        $this->assertSame($header, TemplateMedia::parameter($this->n, $asset, self::CFG));
        Http::assertSentCount(1);
        $this->travel(25)->hours();
        $this->assertSame('555', TemplateMedia::parameter($this->n, $asset, self::CFG)['parameters'][0]['document']['id']);
        $this->travel(25)->hours();
        $url = TemplateMedia::parameter($this->n, $asset, self::CFG)['parameters'][0]['document']['link'];
        $this->assertStringStartsWith('https://nexo.example.org/', $url);
        $this->assertSame(self::PDF, $this->get($url)->assertOk()->streamedContent());
        $this->travel(16)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_remote_header_formats_and_campaign_guard(): void
    {
        Http::fake(['*' => Http::response(['data' => array_map(fn ($f, $id) => ['id' => (string) $id, 'name' => 'convite_'.strtolower($f)] + $this->remote($f), ['IMAGE', 'VIDEO', 'DOCUMENT', 'AUDIO'], range(1, 4))])]);
        $models = (new MetaGraph('fake'))->templates('111');
        $this->assertSame([true, true, true, false], array_column($models, 'simple'));
        $id = $this->upload('guia.pdf', self::PDF, 'DOCUMENT')->assertOk()->json('token');
        $d = ['number' => 'line', 'model' => 'convite', 'header' => 'DOCUMENT', 'media' => $id, 'body' => 'Olá {{1}}!', 'footer' => 'Equipe', 'values' => ['Ana']];
        foreach (['APPROVED', 'PAUSED', 'REJECTED', 'DISABLED'] as $state) {
            $this->n->put('itwan_meta_catalog', ['number' => 'line'], ['config_version' => 'x', 'models' => json_encode([TemplateRules::remote($this->remote('DOCUMENT', $state))])]);
            try {
                $m = (new Marketing($this->n))->template($d);
                $this->assertSame('APPROVED', $state);
                $this->assertSame($id, $m['asset']->id);
            } catch (HttpExceptionInterface $e) {
                $this->assertNotSame('APPROVED', $state);
                $this->assertSame(409, $e->getStatusCode());
            }
        }
        $this->n->table('template_parts')->where('token', $id)->update(['payload' => Crypt::encryptString('tampered')]);
        $this->expectException(HttpException::class);
        TemplateRules::approved($this->n, $models[2], $d);
    }

    public function test_real_mp4_inspection(): void
    {
        Http::fake();
        $file = file_get_contents(__DIR__.'/../Fixtures/hsm.mp4');
        $res = $this->upload('video.mp4', $file, 'VIDEO');
        if (! (new ExecutableFinder)->find('ffprobe')) {
            $res->assertUnprocessable()->assertSee('ffprobe');

            return;
        }
        $res->assertOk()->assertJsonPath('kind', 'VIDEO');
        Http::assertNothingSent();
    }

    public function test_legacy_draft_without_hsm_cannot_schedule(): void
    {
        Http::fake();
        config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
        $this->n->add('wa_setores', ['id' => 's', 'nome' => 'Comercial']);
        $this->n->add('contacts', ['id' => 'c', 'phone' => '12025550123', 'setor_id' => 's', 'name' => 'Teste']);
        $call = fn ($data) => $this->postJson('/api/admin/company/campaigns', $data + ['unit' => 'alpha', 'service' => 's']);
        $id = $call(['action' => 'createCampaign', 'name' => 'Teste'])->assertOk()->json('id');
        $call(['action' => 'consent', 'contact' => 'c', 'phone' => '12025550123', 'allowed' => true, 'source' => 'teste'])->assertOk();
        $batch = $call(['action' => 'save', 'campaign' => $id, 'title' => 'Legado', 'body' => 'Texto', 'ids' => ['c'], 'number' => 'line', 'duplicate' => 'skip', 'skipOpen' => false, 'date' => now()->addDay()->toISOString()])->assertOk()->json('id');
        $call(['action' => 'approve', 'id' => $batch, 'revision' => 1, 'confirm' => true, 'confirmCopies' => 1])->assertUnprocessable()->assertSee('HSM');
        $this->assertSame('rascunho', $this->n->table('marketing_batches')->where('id', $batch)->value('state'));
        $this->assertSame(0, $this->n->table('painel_envios')->count());
        Http::assertNothingSent();
    }

    public function test_campaign_approval_and_job_use_current_header_and_status(): void
    {
        Http::fake(['*/222/media' => Http::response(['id' => '987']), '*/222/messages' => Http::response(['messages' => [['id' => 'wamid.demo']]])]);
        config(['nexo.dispatch' => true, 'nexo.campaigns' => true]);
        $n = $this->n;
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Comercial']);
        $n->add('contacts', ['id' => 'c', 'phone' => '5591999999999', 'setor_id' => 's', 'name' => 'Ana']);
        $call = fn ($a) => $this->postJson('/api/admin/company/campaigns', $a + ['unit' => 'alpha', 'service' => 's']);
        $id = $call(['name' => 'Teste', 'action' => 'createCampaign'])->assertOk()->json('id');
        $call(['action' => 'consent', 'contact' => 'c', 'phone' => '5591999999999', 'allowed' => true, 'source' => 'teste'])->assertOk();
        $token = $this->upload('guia.pdf', self::PDF, 'DOCUMENT')->assertOk()->json('token');
        $set = function ($state) use ($n) {
            $n->put('itwan_meta_catalog', ['number' => 'line'], ['config_version' => 'x', 'models' => json_encode([TemplateRules::remote($this->remote('DOCUMENT', $state))])]);
        };
        $set('APPROVED');
        $batch = $call(['action' => 'save', 'title' => 'Campanha', 'campaign' => $id, 'body' => 'Olá {{1}}!', 'values' => ['{nome}'], 'header' => 'DOCUMENT', 'footer' => 'Equipe', 'media' => $token, 'skipOpen' => false, 'ids' => ['c'], 'copies' => ['c' => 3], 'duplicate' => 'keep', 'number' => 'line', 'model' => 'convite', 'date' => now()->addDay()->toISOString()])->assertOk()->json('id');
        $approval = ['action' => 'approve', 'id' => $batch, 'revision' => 1, 'confirm' => true, 'confirmCopies' => 3];
        $set('REJECTED');
        $call($approval)->assertConflict();
        $this->assertSame(0, $n->table('painel_envios')->count());
        $set('APPROVED');
        $call($approval)->assertOk();
        $n->table('painel_envios')->update(['data' => '2024-01-01']);
        $ids = $n->table('painel_envios')->pluck('id');
        (new SendCampaign('alpha', $ids[0]))->handle();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/messages') && $r['template']['components'][0]['parameters'][0]['document'] === ['id' => '987', 'filename' => 'guia.pdf'] && $r['template']['components'][1]['parameters'][0]['text'] === 'Ana');
        $set('PAUSED');
        (new SendCampaign('alpha', $ids[1]))->handle();
        $this->assertSame(2, $n->table('painel_envios')->where('status', 'bloqueado')->count());
        Http::assertSentCount(2);
    }

    public function test_other_origins_cannot_upload(): void
    {
        Http::fake();
        $this->post(self::URL.'/media', ['unit' => 'alpha', 'kind' => 'IMAGE', 'file' => UploadedFile::fake()->createWithContent('foto.png', base64_decode(self::PNG))], ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data', 'Origin' => 'https://untrusted.example'])->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_submission_timeout_is_not_replayed_and_sync_deduplicates(): void
    {
        $base = ['unit' => 'alpha', 'number' => 'line'];
        $calls = 0;
        Http::fake(function ($request) use (&$calls) {
            if (str_contains($request->url(), '/phone_numbers')) {
                return Http::response(['data' => [['id' => '222']]]);
            }
            if ($request->method() === 'POST') {
                $calls++;
                throw new ConnectionException('timeout');
            }
            $model = $this->remote();
            $model['components'] = [['type' => 'BODY', 'text' => 'Olá {{1}}!']];

            return Http::response(['data' => $calls ? [$model, $model] : []]);
        });
        config(['nexo.template_admin' => false]);
        $this->postJson(self::URL, $base + ['action' => 'sync'])->assertForbidden();
        Http::assertNothingSent();
        config(['nexo.template_admin' => true]);
        $draft = $this->postJson(self::URL, $base + ['action' => 'create', 'name' => 'convite', 'category' => 'MARKETING', 'body' => 'Olá {{1}}!', 'examples' => ['Ana']])->assertOk()->json('drafts.0');
        $submit = $base + ['action' => 'submit', 'confirm' => true, 'id' => $draft['id'], 'revision' => 1];
        $this->postJson(self::URL, $submit)->assertStatus(502);
        $this->assertSame('CHECK', $this->n->table('itwan_meta_drafts')->value('state'));
        $this->postJson(self::URL, $submit)->assertConflict();
        $this->postJson(self::URL, $base + ['action' => 'sync'])->assertOk()->assertJsonPath('drafts.0.status', 'APPROVED');
        $this->assertCount(1, json_decode($this->n->table('itwan_meta_catalog')->value('models'), true));
        $this->assertSame(1, $calls);
    }

    public function test_sync_does_not_replace_snapshot_on_error(): void
    {
        config(['nexo.template_admin' => true]);
        $this->n->add('itwan_meta_catalog', ['number' => 'line', 'models' => '[]', 'synced' => 'baseline']);
        $m = $this->remote();
        Http::fakeSequence()->push(['error' => ['code' => 190]], 401)->push([], 503)
            ->push(['data' => [['id' => '222']]])->push(['data' => [$m, array_replace($m, ['status' => 'REJECTED'])]]);
        foreach (range(1, 3) as $i) {
            $this->postJson(self::URL, ['unit' => 'alpha', 'action' => 'sync', 'number' => 'line'])->assertStatus(502);
            $this->assertSame('baseline', $this->n->table('itwan_meta_catalog')->value('synced'));
        }
        Http::assertSentCount(4);
    }
}
