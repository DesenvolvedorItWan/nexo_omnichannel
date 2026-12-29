<?php

namespace Tests\Feature;

use App\Http\Controllers\DeskController;
use App\Http\Controllers\MetaBusinessController;
use App\Jobs\InstagramProfile;
use App\Jobs\ReceiveMedia;
use App\Jobs\SendReply;
use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\Delivery;
use App\Services\Channels\ReplyOutbox;
use App\Services\Channels\SafePost;
use App\Services\Inbox;
use App\Services\Media;
use App\Services\MediaOutbox;
use App\Services\Nexo;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\TransferStats;
use Illuminate\Foundation\Testing\DatabaseTransactionsManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Tests\TestCase;

final class MessageFlowTest extends TestCase
{
    private const BASE = '/api/admin/company';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        foreach (['alpha', 'beta'] as $unit) {
            DB::table('nexo_rede_empresas')->insert(['id' => $unit, 'nome' => $unit, 'status' => 'ativa']);
            DB::table('nexo_rede_unidades')->insert(['id' => $unit, 'nome' => $unit, 'empresa_id' => $unit, 'status' => 'ativa', 'principal' => 1]);
        }
        DB::table('nexo_auth_users')->insert(['id' => 'owner', 'email' => 'owner@example.org', 'name' => 'Owner', 'admin_company_id' => 'alpha', 'dono' => 1, 'role' => 'admin', 'ativo' => 1, 'password_hash' => 'unused']);
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
    }

    private function payload(string $kind): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/Channels/'.$kind.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function signed(string $url, array $payload, string $secret = 'test-secret')
    {
        return $this->postJson($url, $payload, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($payload), $secret)]);
    }

    private function line(string $phone = '222'): string
    {
        return $this->postJson(self::BASE.'/business', ['action' => 'line', 'active' => true, 'unit' => 'alpha', 'phone' => $phone, 'waba' => '111', 'name' => 'Linha '.$phone, 'token' => 'fake-'.$phone, 'secret' => 'test-secret', 'auto' => false])->assertOk()->json('id');
    }

    private function reply(string $line, bool $offline = false): string
    {
        // Ignore the outer SQL rollback transaction when exercising afterCommit.
        $manager = new DatabaseTransactionsManager(['sqlsrv']);
        $manager->begin('sqlsrv', 1);
        DB::connection()->setTransactionManager($manager);
        $n = new Nexo('alpha');
        $p = $n->table('atendimento_protocolos')->where('channel_id', $line)->firstOrFail();
        config(['nexo.dispatch' => true]);
        Queue::fake();
        if ($offline) {
            Queue::swap(new class($this->app) extends QueueFake
            {
                public function pushOn($queue, $job, $data = '')
                {
                    throw new \RuntimeException('synthetic fixture');
                }
            });
        }
        $id = (new Inbox($n))->outgoing($p->contact_id, $p->id, 'Resposta', 'human', 'Agente');
        if ($offline) {
            Queue::assertNotPushed(SendReply::class);

            return $id;
        }
        Queue::assertPushed(SendReply::class, fn ($job) => $job->channelId === $line && $job->message === $id);

        return $id;
    }

    public function test_reply_outbox_recovers_lost_queue_and_receipt_without_retransmission(): void
    {
        $line = $this->line();
        $this->signed('/api/whatsapp/webhook?u=alpha', $this->payload('whatsapp'))->assertOk();
        $id = $this->reply($line, true);
        $n = new Nexo('alpha');
        $due = function () use ($n) {
            $n->table('reply_outbox')->update(['available' => 0]);
            ReplyOutbox::recover();
        };
        Queue::fake();
        $due();
        ReplyOutbox::recover();
        Queue::assertPushed(SendReply::class, 1);
        $lock = Cache::lock('meta:receipt:'.Delivery::receiptKey($n, $line, 'accepted'), 60);
        $this->assertTrue($lock->get());
        Http::fake(['*' => Http::response(['messages' => [['id' => 'accepted']]])]);
        $job = new SendReply('alpha', $id, $line);
        $job->handle();
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'sent', 'external_message_id' => 'accepted']);
        $this->assertDatabaseCount('nexo_reply_outbox', 1);
        $lock->release();
        $n->put('meta_entrega', ['linha' => $line, 'mensagem' => 'accepted'], ['nivel' => 4, 'estado' => 'Lida']);
        $due();
        $job->handle();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'read']);
        $this->assertDatabaseCount('nexo_reply_outbox', 0);
    }

    public function test_reply_outbox_never_replays_an_uncertain_claim_or_expired_reply(): void
    {
        $line = $this->line();
        $this->signed('/api/whatsapp/webhook?u=alpha', $this->payload('whatsapp'))->assertOk();
        $n = new Nexo('alpha');
        $id = $this->reply($line);
        $late = $this->reply($line);
        (new Delivery($n, 'reply', $id, 'whatsapp', $line))->claim();
        $n->table('send_attempts')->update(['updated_at' => DB::raw('DATEADD(minute,-5,GETUTCDATE())')]);
        $n->table('reply_outbox')->update(['available' => 0, 'expires' => 0]);
        Queue::fake();
        Http::fake();
        ReplyOutbox::recover();
        foreach ([$id, $late] as $item) {
            (new SendReply('alpha', $item, $line))->handle();
        }
        Http::assertNothingSent();
        Queue::assertNotPushed(SendReply::class);
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'failed']);
        $this->assertDatabaseHas('nexo_messages', ['id' => $late, 'delivery_status' => 'blocked']);
        $this->assertDatabaseCount('nexo_reply_outbox', 0);
    }

    public function test_whatsapp_origin_idempotency_and_ordered_receipts(): void
    {
        $this->line('333');
        $line = $this->line();
        $url = '/api/whatsapp/webhook?u=alpha';
        DB::table('nexo_wa_numeros')->where('id', $line)->delete();
        $payload = $this->payload('whatsapp');
        $this->signed($url, $payload, 'bad')->assertForbidden();
        $this->signed($url, $payload)->assertOk();
        $this->signed($url, $payload)->assertOk();
        $this->assertDatabaseCount('nexo_messages', 1);
        $this->assertDatabaseHas('nexo_messages', ['channel_id' => $line, 'external_message_id' => 'wamid.in-01', 'delivery_status' => 'received']);
        $id = $this->reply($line);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out-01']]])]);
        $job = new SendReply('alpha', $id, $line);
        $job->handle();
        $job->handle();
        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/222/messages') && $r['to'] === '5591000000000' && $r->hasHeader('Authorization', 'Bearer fake-222'));
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'sent']);
        $payload = $this->payload('receipt');
        $v = &$payload['entry'][0]['changes'][0]['value'];
        $v['metadata']['phone_number_id'] = '333';
        $this->signed($url, $payload)->assertOk();
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'sent']);
        $v['metadata']['phone_number_id'] = '222';
        foreach (['delivered' => 'delivered', 'read' => 'read', 'sent' => 'read', 'failed' => 'read'] as $status => $expected) {
            $v['statuses'] = [['id' => 'wamid.out-01', 'status' => $status]];
            $this->signed($url, $payload)->assertOk();
            $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => $expected]);
        }
        $this->assertDatabaseHas('nexo_send_attempts', ['local_id' => $id, 'status' => 'read', 'channel_id' => $line, 'external_message_id' => 'wamid.out-01']);
    }

    public function test_job_refuses_wrong_channel_disabled_or_changed_recipient(): void
    {
        $line = $this->line();
        $other = $this->line('333');
        $url = '/api/whatsapp/webhook?u=alpha';
        $this->signed($url, $this->payload('whatsapp'))->assertOk();
        $n = new Nexo('alpha');
        $mismatch = $this->reply($line);
        $wrong = $this->reply($line);
        $changed = $this->reply($line);
        $off = $this->reply($line);
        $disabled = $this->reply($line);
        $n->table('atendimento_protocolos')->update(['channel_id' => $other]);
        (new SendReply('alpha', $mismatch, $line))->handle();
        $n->table('atendimento_protocolos')->update(['channel_id' => $line]);
        (new SendReply('alpha', $wrong, $other))->handle();
        $n->table('contacts')->update(['wa_numero_id' => $other]);
        (new SendReply('alpha', $changed, $line))->handle();
        $n->table('contacts')->update(['wa_numero_id' => $line]);
        config(['nexo.dispatch' => false]);
        (new SendReply('alpha', $off))->handle();
        config(['nexo.dispatch' => true]);
        $n->table('channels')->where('id', $line)->update(['status' => 'disabled']);
        (new SendReply('alpha', $disabled))->handle();
        $this->signed($url, $this->payload('whatsapp'))->assertForbidden();
        foreach ([$mismatch, $wrong, $changed, $off, $disabled] as $id) {
            $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'blocked']);
        }
        Http::assertNothingSent();
    }

    public function test_early_failure_receipt_is_reconciled_and_not_retried(): void
    {
        $line = $this->line();
        $url = '/api/whatsapp/webhook?u=alpha';
        $this->signed($url, $this->payload('whatsapp'))->assertOk();
        $id = $this->reply($line);
        $payload = $this->payload('receipt');
        $status = &$payload['entry'][0]['changes'][0]['value']['statuses'][0];
        $status['status'] = 'failed';
        $status['errors'] = [['code' => 131026, 'title' => 'Not delivered']];
        $this->signed($url, $payload)->assertOk();
        Http::fake(['https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.out-01']]])]);
        $job = new SendReply('alpha', $id, $line);
        $job->handle();
        $this->signed($url, $payload)->assertOk();
        $job->handle();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'failed']);
        $this->assertDatabaseHas('nexo_send_attempts', ['local_id' => $id, 'status' => 'failed']);
    }

    public function test_instagram_account_and_failed_provider(): void
    {
        $line = $this->postJson(self::BASE.'/connectors', ['name' => 'Perfil', 'type' => 'instagram', 'active' => true, 'ref' => '12345', 'token' => 'fake', 'secret' => 'test-secret', 'verify' => 'challenge-key'])->assertOk()->json('id');
        $url = '/nexo/instagram/'.$line.'?u=alpha';
        $this->get($url.'&hub_mode=subscribe&hub_verify_token=wrong')->assertForbidden();
        (new Nexo('alpha'))->save('itwan_connectors', []);
        $payload = $this->payload('instagram');
        $this->signed($url, $payload, 'wrong')->assertForbidden();
        $this->signed($url, $payload)->assertOk();
        $this->signed($url, $payload)->assertOk();
        $this->assertSame(1, (new Nexo('alpha'))->table('messages')->where('sender', 'client')->count());
        Http::fake(['https://graph.instagram.com/*' => Http::sequence()->push(['message_id' => 'ig-out'])->push(['error' => 'private-error'], 500)]);
        $ok = $this->reply($line);
        (new SendReply('alpha', $ok, $line))->handle();
        $this->assertDatabaseHas('nexo_messages', ['id' => $ok, 'external_message_id' => 'ig-out', 'delivery_status' => 'sent']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/12345/messages') && $r['recipient']['id'] === '6789');
        $bad = $this->reply($line);
        (new SendReply('alpha', $bad, $line))->handle();
        $this->assertDatabaseHas('nexo_messages', ['id' => $bad, 'delivery_status' => 'failed']);
        $attempt = (new Nexo('alpha'))->table('send_attempts')->where('local_id', $bad)->first();
        $this->assertNotEmpty($attempt->reason);
        $this->assertStringNotContainsString('private-error', $attempt->reason);
        Http::assertSentCount(2);
    }

    public function test_webchat_is_local_and_scoped_to_session(): void
    {
        $line = $this->postJson(self::BASE.'/connectors', ['type' => 'webchat', 'name' => 'Site', 'active' => true, 'ref' => 'https://example.org'])->assertOk()->json('id');
        $url = '/nexo/chat/'.$line.'?u=alpha';
        $headers = ['Origin' => 'https://example.org'];
        (new Nexo('alpha'))->save('itwan_connectors', []);
        $payload = $this->payload('webchat');
        $this->postJson($url, $payload, ['Origin' => 'https://wrong.example'])->assertForbidden();
        $this->postJson($url, [], $headers)->assertStatus(422)->assertHeader('Access-Control-Allow-Origin', 'https://example.org');
        $this->postJson($url, $payload, $headers)->assertOk()->assertJsonPath('messages.0.kind', 'image')->assertDontSee('data:image');
        $this->assertDatabaseCount('nexo_media', 1);
        $this->assertStringNotContainsString('base64', DB::table('nexo_messages')->where('sender', 'client')->value('meta_json'));
        $this->postJson($url, $payload, $headers)->assertOk();
        $n = new Nexo('alpha');
        $this->assertSame(1, $n->table('messages')->where('sender', 'client')->count());
        $p = $n->table('atendimento_protocolos')->first();
        $id = (new Inbox($n))->outgoing($p->contact_id, $p->id, 'Local', 'human');
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'channel_id' => $line, 'delivery_status' => 'sent']);
        $this->postJson($url, ['session' => $payload['session'], 'cursor' => 1], $headers)->assertOk()->assertJsonFragment(['body' => 'Local']);
        $this->postJson($url, ['session' => str_repeat('b', 64)], $headers)->assertOk()->assertJsonCount(0, 'messages');
        $pdf = 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n%%EOF");
        $extra = Media::save($n, $p->contact_id, $p->id, $pdf, 'proposta.pdf');
        (new Inbox($n))->outgoing($p->contact_id, $p->id, 'Proposta', 'human', 'Agente', $extra);
        $this->postJson($url, ['session' => $payload['session']], $headers)->assertOk()->assertJsonFragment(['kind' => 'document']);
        $payload['file'] = $pdf;
        $payload['event'] = (string) Str::uuid();
        $this->postJson($url, $payload, $headers)->assertOk();
        $this->assertDatabaseCount('nexo_media', 3);
        $payload['file'] = 'data:image/png;base64,'.base64_encode('<svg/>');
        $payload['event'] = (string) Str::uuid();
        $this->postJson($url, $payload, $headers)->assertUnprocessable();
        $legacy = $n->table('messages')->where('id', $id)->first();
        $legacy->id = Nexo::id('msg');
        $legacy->sender = 'client';
        $legacy->meta_json = json_encode(['canal' => 'Webchat', 'imageUrl' => $this->payload('webchat')['file']]);
        $n->add('messages', array_intersect_key((array) $legacy, array_flip(['id', 'contact_id', 'protocolo_id', 'sender', 'meta_json', 'body', 'created_at'])));
        $this->postJson($url, ['session' => $payload['session']], $headers)->assertOk()->assertJsonFragment(['image' => $this->payload('webchat')['file']]);
        $this->artisan('nexo:media-webchat alpha')->assertSuccessful();
        $this->assertDatabaseCount('nexo_media', 3);
        for ($i = 0; $i < 2; $i++) {
            $this->artisan('nexo:media-webchat alpha --apply')->assertSuccessful();
        }
        $this->assertDatabaseCount('nexo_media', 4);
        $this->postJson($url, ['session' => $payload['session']], $headers)->assertOk()->assertDontSee('data:image');
        Http::assertNothingSent();
    }

    public function test_health_materializes_legacy_and_matches_provider_identity(): void
    {
        $n = new Nexo('alpha');
        $n->save('itwan_connectors', [['type' => 'instagram', 'id' => 'legacy', 'name' => 'Perfil', 'ref' => '12345']]);
        config(['nexo.credentials' => ['NEXO_IG_LEGACY_TOKEN' => 'test-only', 'NEXO_IG_LEGACY_SECRET' => 'fixture', 'NEXO_IG_LEGACY_VERIFY' => 'challenge']]);
        Http::fake(['https://graph.instagram.com/*' => Http::sequence()->push(['user_id' => '99999'])->push(['user_id' => '12345'])]);
        $body = ['unit' => 'alpha', 'action' => 'health', 'type' => 'instagram', 'id' => 'legacy'];
        $this->postJson(self::BASE.'/business', $body)->assertOk()->assertJsonPath('ok', false);
        $this->postJson(self::BASE.'/business', $body)->assertOk()->assertJsonPath('ok', true);
        $this->assertDatabaseCount('nexo_channels', 1);
        $row = $this->getJson(self::BASE)->assertOk()->assertDontSee('test-only')->json('channels.0.timestamps');
        $this->assertNotEmpty($row['last_error_at']);
        $this->assertNotEmpty($row['verified_at']);
        $this->assertSame([], (new ChannelCatalog($n))->find('instagram', 'legacy')->stored());
    }

    public function test_meta_inbound_media_has_no_untrusted_download(): void
    {
        $this->line();
        Queue::fake();
        $wa = $this->payload('whatsapp');
        $wa['entry'][0]['changes'][0]['value']['messages'][0] = ['id' => 'photo', 'from' => '5591000000000', 'type' => 'image', 'image' => ['id' => '987', 'caption' => 'Foto']];
        $this->signed('/api/whatsapp/webhook?u=alpha', $wa)->assertOk();
        $id = $this->postJson(self::BASE.'/connectors', ['type' => 'instagram', 'name' => 'Canal', 'active' => true, 'ref' => '12345', 'secret' => 'test-secret'])->assertOk()->json('id');
        $ig = $this->payload('instagram');
        $ig['entry'][0]['messaging'][0]['message'] = ['mid' => 'picture', 'attachments' => [['type' => 'image', 'payload' => ['url' => 'https://example.org/private']]]];
        $this->signed('/nexo/instagram/'.$id.'?u=alpha', $ig)->assertOk();
        $messages = (new Nexo('alpha'))->table('messages')->where('sender', 'client')->pluck('meta_json', 'external_message_id');
        $this->assertSame('987', json_decode($messages['photo'], true)['mediaId']);
        $this->assertSame('image', json_decode($messages['picture'], true)['attachments'][0]['type']);
        $this->assertStringNotContainsString('private', $messages['picture']);
        $png = base64_decode(explode(',', $this->payload('webchat')['file'])[1]);
        Http::fake(['https://graph.facebook.com/v25.0/987*' => fn () => Http::response(['id' => '987', 'url' => 'https://lookaside.fbsbx.com/wa/test']),
            'https://lookaside.fbsbx.com/*' => Http::sequence()->push('', 403)->push($png, 200, ['Content-Type' => 'image/png'])]);
        Queue::assertPushed(ReceiveMedia::class, 2);
        foreach (Queue::pushed(ReceiveMedia::class) as $job) {
            $job->handle();
            $job->handle();
        }
        Http::assertSentCount(4);
        $n = new Nexo('alpha');
        $photo = $n->table('messages')->where('external_message_id', 'photo')->first();
        $item = $n->table('media')->where('message_id', $photo->id)->firstOrFail();
        $this->assertSame($png, Crypt::decryptString($item->payload));
        $this->assertSame(strlen($png), (int) $item->byte_size);
        $this->assertSame('whatsapp', $item->origin);
        $view = Media::present($n, $photo, json_decode($photo->meta_json, true));
        $desk = Media::present($n, $photo, json_decode($photo->meta_json, true), true)['imageUrl'];
        $this->get($desk)->assertOk();
        $this->withSession(['nexo_unit' => 'beta'])->get($desk)->assertForbidden();
        $this->withSession(['nexo_unit' => 'alpha']);
        $link = $view['imageUrl'];
        $this->assertSame($png, $this->get($link)->assertOk()->getContent());
        $this->get(str_replace('/alpha/', '/beta/', $link))->assertForbidden();
        $this->get(Media::link(new Nexo('beta'), $item->id))->assertNotFound();
        $igRow = $n->table('messages')->where('external_message_id', 'picture')->first();
        $this->assertFalse(Media::matches($n, $igRow, $item->id));
        $this->assertSame('blocked', json_decode($igRow->meta_json, true)['parts'][0]['mediaStatus']);
        $this->travel(16)->minutes();
        $this->get($link)->assertForbidden();
    }

    public function test_instagram_multi_attachment_fallback_and_limits(): void
    {
        Queue::fake();
        $id = $this->postJson(self::BASE.'/connectors', ['type' => 'instagram', 'name' => 'Perfil', 'active' => true, 'ref' => '12345', 'secret' => 'test-secret'])->assertOk()->json('id');
        $ig = $this->payload('instagram');
        $items = [];
        foreach (['pdf', 'expired', 'svg', 'large', 'redirect', 'spoof'] as $key) {
            $items[] = ['type' => $key === 'pdf' ? 'file' : 'image', 'payload' => ['url' => 'https://cdn.example.fbcdn.net/'.$key.'?signature=private']];
        }
        $ig['entry'][0]['messaging'][0]['message'] = ['mid' => 'files', 'text' => 'Legenda', 'attachments' => $items];
        $url = '/nexo/instagram/'.$id.'?u=alpha';
        $this->signed($url, $ig)->assertOk();
        $this->signed($url, $ig)->assertOk();
        Queue::assertPushed(ReceiveMedia::class, 6);
        Http::fake(fn ($req) => match (parse_url($req->url(), PHP_URL_PATH)) {
            '/pdf' => Http::response("%PDF-1.4\n%%EOF", 200, ['Content-Type' => 'application/pdf']),
            '/expired' => Http::response('', 403),
            '/svg' => Http::response('<svg onload="alert(1)"/>', 200, ['Content-Type' => 'image/png']),
            '/large' => Http::response(str_repeat('a', 6291457)),
            '/redirect' => Http::response('', 302, ['Location' => 'https://example.org/']),
            '/spoof' => Http::response('<html>oops</html>', 200, ['Content-Type' => 'image/png']),
        });
        foreach (Queue::pushed(ReceiveMedia::class) as $job) {
            $job->handle();
        }
        $n = new Nexo('alpha');
        $row = $n->table('messages')->where('external_message_id', 'files')->first();
        $view = Media::present($n, $row, json_decode($row->meta_json, true));
        $this->assertSame(['ready', 'unavailable', 'blocked', 'blocked', 'unavailable', 'blocked'], array_column($view['files'], 'status'));
        $this->assertSame('Legenda', $row->body);
        $this->assertStringNotContainsString('private', $row->meta_json);
        $this->assertDatabaseCount('nexo_media', 1);
        config(['nexo.limits.media_line' => 1]);
        $this->get($view['fileUrl'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get($view['fileUrl'])->assertStatus(429)->assertHeader('Retry-After');
        Http::assertNotSent(fn ($req) => $req->hasHeader('Authorization'));
    }

    public function test_outbound_media_stays_with_provider(): void
    {
        Queue::fake();
        $wa = $this->line();
        $ig = $this->postJson(self::BASE.'/connectors', ['name' => 'Perfil', 'type' => 'instagram', 'active' => true, 'ref' => '12345', 'token' => 'fake', 'secret' => 'test-secret', 'verify' => 'challenge-key'])->assertOk()->json('id');
        $this->signed('/api/whatsapp/webhook?u=alpha', $this->payload('whatsapp'))->assertOk();
        $this->signed('/nexo/instagram/'.$ig.'?u=alpha', $this->payload('instagram'))->assertOk();
        config(['nexo.dispatch' => true, 'nexo.origin' => 'https://nexo.example.org']);
        Http::fake(['*/222/media' => Http::response(['id' => 'asset']), '*/222/messages' => Http::response(['messages' => [['id' => 'out.wa']]]), '*/12345/messages' => Http::response(['message_id' => 'out.ig'])]);
        $n = new Nexo('alpha');
        foreach ([$wa, $ig] as $line) {
            $p = $n->table('atendimento_protocolos')->where('channel_id', $line)->firstOrFail();
            $extra = Media::save($n, $p->contact_id, $p->id, $this->payload('webchat')['file'], 'foto.png');
            $id = (new Inbox($n))->outgoing($p->contact_id, $p->id, 'Foto', 'human', 'Agente', $extra);
            (new SendReply('alpha', $id, $line))->handle();
            $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'sent']);
            $this->assertDatabaseHas('nexo_media', ['message_id' => $id, 'channel_binding' => $p->channel_binding]);
        }
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/222/messages') && $req['image']['id'] === 'asset');
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/12345/messages') && str_starts_with($req['message']['attachment']['payload']['url'], 'https://nexo.example.org/api/media/alpha/'));
    }

    public function test_channel_lifecycle_and_redaction(): void
    {
        $id = $this->line();
        $n = new Nexo('alpha');
        $api = fn ($action, $params = []) => $this->postJson(self::BASE.'/business', ['unit' => 'alpha', 'type' => 'whatsapp', 'id' => $id, 'action' => $action] + $params);
        $i = 0;
        Http::fake(function ($request) use (&$i) {
            $i++;
            if ($i === 1) {
                throw new ConnectionException('secret-diagnostic');
            }
            if ($i === 2) {
                return Http::response(['error' => ['code' => 190, 'message' => 'secret-diagnostic']], 401);
            }

            return Http::response(['id' => '222']);
        });
        $api('health')->assertOk()->assertJsonPath('result', 'connection')->assertDontSee('secret-diagnostic');
        $api('health')->assertOk()->assertJsonPath('result', 'revoked')->assertDontSee('secret-diagnostic');
        $this->assertFalse((new ChannelCatalog($n))->find('whatsapp', $id)->usable());
        $api('reconnect')->assertStatus(409);
        $n->save('nx_meta_business_secret', ['id' => '111', 'token' => 'secret-diagnostic', 'phones' => [['id' => '222']], 'expires' => now()->utc()->addDay()->format('Y-m-d\TH:i:s')]);
        $api('reconnect')->assertOk()->assertJsonPath('result', 'valid')->assertDontSee('secret-diagnostic');
        $this->assertTrue((new ChannelCatalog($n))->find('whatsapp', $id)->usable());
        $this->travel(2)->days();
        $api('health')->assertOk()->assertJsonPath('result', 'expired');
        $this->travelBack();
        $api('disable')->assertOk();
        $api('archive')->assertStatus(422);
        $api('archive', ['confirm' => true])->assertOk();
        $api('activate')->assertStatus(409);
        $api('restore')->assertOk();
        $this->assertFalse((new ChannelCatalog($n))->find('whatsapp', $id)->active());
        $api('audit')->assertOk()->assertJsonPath('events.0.actor_id', 'owner')->assertDontSee('secret-diagnostic')->assertDontSee('test-secret');
        $this->getJson(self::BASE)->assertOk()->assertDontSee('secret-diagnostic');
    }

    public function test_webchat_archive_keeps_history(): void
    {
        $id = $this->postJson(self::BASE.'/connectors', ['type' => 'webchat', 'name' => 'Site', 'active' => true, 'ref' => 'https://example.org'])->assertOk()->json('id');
        $url = '/nexo/chat/'.$id.'?u=alpha';
        $headers = ['Origin' => 'https://example.org'];
        $this->postJson($url, $this->payload('webchat'), $headers)->assertOk();
        $this->postJson(self::BASE.'/business', ['action' => 'archive', 'confirm' => true, 'type' => 'webchat', 'unit' => 'alpha', 'id' => $id])->assertOk();
        $this->postJson($url, $this->payload('webchat'), $headers)->assertForbidden();
        $this->assertDatabaseCount('nexo_media', 1);
    }

    public function test_post_retries_only_before_transmission(): void
    {
        $count = 0;
        $this->assertSame('ok', SafePost::run(function ($stats) use (&$count) {
            if (++$count === 1) {
                $stats(new TransferStats(new Request('POST', 'https://example.org'), null, null, 7, ['request_size' => 0]));
                throw new ConnectionException('connect');
            }

            return 'ok';
        }));
        $count = 0;
        try {
            SafePost::run(function ($stats) use (&$count) {
                $count++;
                throw new ConnectionException('timeout');
            });
        } catch (ConnectionException) {
        }
        $this->assertSame(1, $count);
    }

    public function test_private_webchat_reverb_ticket_and_protocol_media_isolation(): void
    {
        $n = new Nexo('alpha');
        $n->add('wa_setores', ['id' => 'com', 'nome' => 'Comercial']);
        $n->save('nx_desk_options', ['replies' => ['Geral', '[Comercial|Webchat] Conhecer o decorado', '[CX|*] Outra equipe']]);
        $id = $this->postJson(self::BASE.'/connectors', ['type' => 'webchat', 'service' => 'com', 'name' => 'Site', 'active' => true, 'ref' => 'https://example.org'])->assertOk()->json('id');
        $url = '/nexo/chat/'.$id.'?u=alpha';
        $headers = ['Origin' => 'https://example.org'];
        $payload = $this->payload('webchat');
        $first = $this->postJson($url, $payload, $headers)->assertOk()->assertJsonPath('realtime.enabled', false);
        $file = $first->json('messages.0.file');
        $p = $n->table('atendimento_protocolos')->where('channel_id', $id)->firstOrFail();
        $session = ['session' => $payload['session']];
        $spoof = (array) $n->table('messages')->where('protocolo_id', $p->id)->first();
        $spoof['id'] = 'spoof';
        $spoof['body'] = 'wrong-channel';
        $spoof['channel_id'] = 'another-channel';
        $spoof['channel_type'] = 'instagram';
        $spoof['external_message_id'] = 'another-id';
        $n->add('messages', $spoof);
        $legacy = array_replace($spoof, ['id' => 'legacy-cross', 'channel_id' => null, 'channel_type' => null, 'channel_binding' => null,
            'external_message_id' => null, 'meta_json' => '{"canal":"Instagram","numeroId":"other"}']);
        $n->add('messages', $legacy);
        $n->add('messages', array_replace($legacy, ['id' => 'legacy-cross-line', 'meta_json' => '{"canal":"Webchat","numeroId":"other"}']));
        $panel = $this->getJson('/api/conversas/painel')->assertOk()->assertDontSee('wrong-channel');
        $panel->assertJsonPath('contatos.0.channel_type', 'webchat')->assertJsonPath('contatos.0.naoLidas', 1)
            ->assertJsonPath('contatos.0.lastSender', 'client')->assertJsonCount(2, 'quickReplies')->assertDontSee('Outra equipe');
        $n->add('painel_leitura', ['usuario' => 'owner', 'protocolo' => $p->id, 'ultima' => $first->json('messages.0.id')]);
        $this->getJson('/api/conversas/painel')->assertOk()->assertJsonPath('contatos.0.naoLidas', 0);
        $this->getJson('/api/contacts/'.$p->contact_id.'/messages?history=1')->assertOk()->assertJsonCount(1)->assertDontSee('wrong-channel');
        $this->getJson('/api/admin/agents/archive')->assertOk()->assertJsonPath('rows.0.Canal', 'Webchat')->assertJsonPath('rows.0.Serviço', 'Comercial');
        $this->getJson('/api/admin/agents/archive/'.$p->id)->assertOk()->assertDontSee('wrong-channel')->assertJsonPath('0.files.0.kind', 'image');
        $this->postJson('/api/conversas/views', ['name' => 'Comercial', 'action' => 'save', 'criteria' => ['status' => 'waiting', 'sort' => 'newest', 'service' => 'com', 'channel' => 'Webchat', 'agent' => 'owner', 'campaign' => 'none', 'from' => '2026-01-01', 'to' => '2026-12-31']])->assertOk()->assertJsonPath('views.0.criteria.channel', 'Webchat');
        $this->postJson('/api/conversas/views', ['name' => 'Outro', 'action' => 'save', 'criteria' => ['status' => 'all', 'sort' => 'newest', 'channel' => 'Telegram']])->assertStatus(422);
        config(['nexo.realtime' => true, 'reverb.apps.apps.0.key' => 'fixture', 'reverb.apps.apps.0.secret' => 'test-private-secret', 'reverb.apps.apps.0.app_id' => '42', 'nexo.ws' => 'ws://localhost:8185']);
        $chat = $this->postJson($url, $session, $headers)->assertOk()->assertJsonCount(1, 'messages')->assertDontSee('wrong-channel')->assertDontSee('test-private-secret');
        $channel = $chat->json('realtime.channel');
        $this->assertStringStartsWith('private-chat-', $channel);
        $this->assertStringNotContainsString($payload['session'], $channel);
        $socket = ['socket_id' => '123.456'];
        $ticket = $this->postJson($url, $session + $socket, $headers)->assertOk()->json('auth');
        $this->assertSame('fixture:'.hash_hmac('sha256', '123.456:'.$channel, 'test-private-secret'), $ticket);
        $other = ['session' => str_repeat('b', 64)];
        $this->assertNotSame($ticket, $this->postJson($url, $other + $socket, $headers)->assertOk()->json('auth'));
        $this->postJson($url, $other, $headers)->assertOk()->assertJsonCount(0, 'messages')->assertDontSee($file);
        $this->postJson($url, $session + $socket, ['Origin' => 'https://invalid.example'])->assertForbidden();
        $this->postJson($url, $session + ['cursor' => 1, 'anchor' => $first->json('messages.0.id')], $headers)->assertOk()->assertJsonCount(0, 'messages');
        $this->postJson($url, $session + ['cursor' => 1, 'anchor' => 'stale'], $headers)->assertOk()->assertJsonPath('reset', true)->assertJsonCount(1, 'messages');
    }

    public function test_agent_history_requires_the_same_channel_and_a_permitted_service(): void
    {
        $n = new Nexo('alpha');
        $line = $this->line();
        $this->signed('/api/whatsapp/webhook?u=alpha', $this->payload('whatsapp'))->assertOk();
        $p = $n->table('atendimento_protocolos')->firstOrFail();
        $n->add('wa_setores', ['id' => 'com', 'nome' => 'Comercial']);
        $n->add('wa_setor_membros', ['setor_id' => 'com', 'user_id' => 'ana']);
        $n->table('contacts')->where('id', $p->contact_id)->update(['atendente_id' => 'ana', 'setor_id' => 'com']);
        foreach (['allowed', 'other-service', 'other-line'] as $id) {
            $fields = ['channel_id' => $id === 'other-line' ? 'another' : $line, 'channel_type' => 'whatsapp', 'channel_binding' => $p->channel_binding];
            $n->add('atendimento_protocolos', $fields + ['id' => $id, 'contact_id' => $p->contact_id, 'aberto_em' => Nexo::now(), 'encerrado_em' => Nexo::now()]);
            $n->add('service_results', ['protocol' => $id, 'service' => $id === 'other-service' ? 'cx' : 'com']);
            $n->add('messages', $fields + ['id' => 'msg-'.$id, 'contact_id' => $p->contact_id, 'protocolo_id' => $id, 'sender' => 'client', 'body' => $id, 'created_at' => Nexo::now()]);
        }
        $r = \Illuminate\Http\Request::create('/', 'GET', ['history' => 1]);
        $r->attributes->set('nexo', $n);
        $r->attributes->set('actor', (object) ['id' => 'ana', 'dono' => false]);
        $desk = new DeskController;
        $this->assertEqualsCanonicalizing([$p->id, 'allowed'], $desk->protocols($r, $p->contact_id)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$p->id, 'allowed'], $desk->messages($r, $p->contact_id)->pluck('protocolo_id')->unique()->all());
    }

    public function test_instagram_profile_and_seen_require_same_sender(): void
    {
        Queue::fake();
        config(['nexo.dispatch' => true]);
        $line = $this->postJson(self::BASE.'/connectors', ['type' => 'instagram', 'name' => 'Perfil', 'active' => true, 'ref' => '12345', 'token' => 'fixture', 'secret' => 'test-secret'])->assertOk()->json('id');
        $url = '/nexo/instagram/'.$line.'?u=alpha';
        $data = $this->payload('instagram');
        $this->signed($url, $data)->assertOk();
        Http::fake(['*/6789*' => Http::response(['id' => '6789', 'name' => 'Cliente', 'username' => 'cliente_teste']), '*/12345/messages' => Http::response(['message_id' => 'ig-reply'])]);
        Queue::assertPushed(InstagramProfile::class, 1);
        Queue::pushed(InstagramProfile::class)->first()->handle();
        $this->getJson('/api/conversas/painel')->assertOk()->assertJsonPath('contatos.0.username', 'cliente_teste');
        $id = $this->reply($line);
        (new SendReply('alpha', $id, $line))->handle();
        $event = &$data['entry'][0]['messaging'][0];
        unset($event['message']);
        $event['read'] = ['mid' => 'ig-reply'];
        $event['sender']['id'] = '3456';
        $this->signed($url, $data)->assertOk();
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'sent']);
        $event['sender']['id'] = '6789';
        $this->signed($url, $data)->assertOk();
        $this->signed($url, $data)->assertOk();
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'read']);
        $this->assertDatabaseHas('nexo_send_attempts', ['local_id' => $id, 'status' => 'read']);
    }

    public function test_channel_reconnect_preserves_custom_secrets_and_accepts_explicit_rotation(): void
    {
        config(['nexo.secret' => 'global-secret', 'nexo.verify' => 'global-token']);
        $url = self::BASE.'/business';
        $id = $this->postJson($url, ['action' => 'line', 'active' => true, 'unit' => 'alpha', 'phone' => '222', 'waba' => '111', 'name' => 'Demo', 'token' => 'old', 'secret' => 'custom-secret', 'verify' => 'custom-verify'])->assertOk()->json('id');
        $n = new Nexo('alpha');
        $catalog = new ChannelCatalog($n);
        $n->save('nx_meta_business_secret', ['id' => '111', 'token' => 'replacement', 'phones' => [['id' => '222']]]);
        Http::fake(['*' => Http::response(['id' => '222'])]);
        $body = ['action' => 'reconnect', 'unit' => 'alpha', 'type' => 'whatsapp', 'id' => $id];
        $this->postJson($url, $body)->assertOk()->assertDontSee('custom-secret');
        $ch = $catalog->find('whatsapp', $id);
        $this->assertSame('custom-secret', $ch->stored()['appSecret']);
        $this->assertSame('custom-verify', $ch->stored()['verifyToken']);
        $this->assertSame('replacement', $ch->stored()['token']);
        foreach (['configured', 'enabled', 'connected', 'healthy'] as $flag) {
            $this->assertTrue($ch->jsonSerialize()[$flag], $flag);
        }
        $this->postJson($url, $body + ['secret' => 'rotated', 'verify' => 'new-verify'])->assertOk();
        $this->assertSame('rotated', $catalog->find('whatsapp', $id)->stored()['appSecret']);
        $this->assertSame('new-verify', $catalog->find('whatsapp', $id)->stored()['verifyToken']);
    }

    public function test_chat_cors_on_throttle_and_internal_error(): void
    {
        $id = $this->postJson(self::BASE.'/connectors', ['type' => 'webchat', 'name' => 'Site', 'active' => true, 'ref' => 'https://example.org'])->assertOk()->json('id');
        $url = '/nexo/chat/'.$id.'?u=alpha';
        $h = ['Origin' => 'https://example.org'];
        config(['nexo.limits.chat' => 1]);
        $this->postJson($url, [], $h)->assertStatus(422)->assertHeader('Access-Control-Allow-Origin', $h['Origin']);
        $this->postJson($url, [], $h)->assertStatus(429)->assertHeader('Retry-After')->assertHeader('Access-Control-Allow-Origin', $h['Origin']);
        $this->postJson($url, [], ['Origin' => 'https://else.invalid'])->assertHeaderMissing('Access-Control-Allow-Origin');
        config(['nexo.limits.chat' => 100]);
        DB::connection()->beforeExecuting(function ($sql) {
            if (str_contains($sql, 'nexo_nx_social')) {
                throw new \RuntimeException('private-value');
            }
        });
        $this->postJson($url, $this->payload('webchat'), $h)->assertStatus(500)->assertHeader('Access-Control-Allow-Origin', $h['Origin'])->assertDontSee('private-value');
    }

    public function test_verified_burst_order_retry_and_isolation(): void
    {
        $this->line();
        $this->line('333');
        config(['nexo.limits.hook_line' => 2]);
        $url = '/api/whatsapp/webhook?u=alpha';
        $p = $this->payload('receipt');
        $v = &$p['entry'][0]['changes'][0]['value'];
        $v['metadata']['phone_number_id'] = '222';
        $v['statuses'] = [];
        foreach (range(1, 16) as $i) {
            foreach (['read', 'sent', 'delivered', 'read'] as $state) {
                $v['statuses'][] = ['status' => $state, 'id' => 'burst-'.$i];
            }
        }
        $this->signed($url, $p, 'invalid')->assertForbidden();
        $this->signed($url, $p)->assertOk();
        $this->signed($url, $p)->assertOk();
        $this->signed($url, $p)->assertStatus(429)->assertHeader('Retry-After');
        $this->assertSame(16, DB::table('nexo_meta_entrega')->where('nivel', 4)->count());
        $v['metadata']['phone_number_id'] = '333';
        $v['statuses'] = [['id' => 'late', 'status' => 'delivered']];
        $fail = true;
        DB::connection()->beforeExecuting(function ($sql) use (&$fail) {
            if ($fail && str_contains($sql, 'nexo_meta_entrega')) {
                $fail = false;
                throw new \RuntimeException('internal-secret');
            }
        });
        $this->signed($url, $p)->assertStatus(503)->assertHeader('Retry-After')->assertDontSee('internal-secret');
        $this->signed($url, $p)->assertOk();
        $this->assertSame(17, DB::table('nexo_meta_entrega')->count());
    }

    public function test_early_instagram_read_is_idempotent(): void
    {
        Queue::fake();
        $line = $this->postJson(self::BASE.'/connectors', ['type' => 'instagram', 'name' => 'Perfil', 'active' => true, 'ref' => '12345', 'token' => 'fixture', 'secret' => 'test-secret'])->assertOk()->json('id');
        $url = '/nexo/instagram/'.$line.'?u=alpha';
        $data = $this->payload('instagram');
        $this->signed($url, $data)->assertOk();
        $id = $this->reply($line);
        $event = &$data['entry'][0]['messaging'][0];
        unset($event['message']);
        $event['read'] = ['mid' => 'early'];
        $this->signed($url, $data)->assertOk();
        $this->signed($url, $data)->assertOk();
        Http::fake(['*/12345/messages' => Http::response(['message_id' => 'early'])]);
        (new SendReply('alpha', $id, $line))->handle();
        $this->assertDatabaseHas('nexo_messages', ['id' => $id, 'delivery_status' => 'read']);
        $this->assertDatabaseHas('nexo_send_attempts', ['local_id' => $id, 'status' => 'read']);
        Http::assertSentCount(1);
    }

    public function test_media_outbox_recovers_after_queue_failure(): void
    {
        $this->line();
        $payload = $this->payload('whatsapp');
        $payload['entry'][0]['changes'][0]['value']['messages'][0] = ['id' => 'photo', 'type' => 'image', 'from' => '5591000000000', 'image' => ['id' => '987654321']];
        $url = '/api/whatsapp/webhook?u=alpha';
        $queue = Queue::getFacadeRoot();
        Queue::swap(new class($this->app) extends QueueFake
        {
            public function pushOn($queue, $job, $data = '')
            {
                throw new \RuntimeException('broker-secret');
            }
        });
        try {
            $this->signed($url, $payload)->assertStatus(503)->assertDontSee('broker-secret');
        } finally {
            Queue::swap($queue);
        }
        Queue::fake();
        $this->assertDatabaseCount('nexo_media_outbox', 1);
        $this->assertStringNotContainsString('987654321', DB::table('nexo_media_outbox')->value('payload'));
        DB::table('nexo_media_outbox')->update(['available' => 0]);
        MediaOutbox::recover();
        $this->signed($url, $payload)->assertOk();
        $this->assertDatabaseCount('nexo_messages', 1);
        $this->assertDatabaseCount('nexo_media_outbox', 0);
        Queue::assertPushed(ReceiveMedia::class, 1);
    }

    public function test_contact_and_protocol_codes_across_entry_points(): void
    {
        $n = new Nexo('alpha');
        $n->add('wa_setores', ['id' => 's', 'nome' => 'Comercial']);
        $n->save('itwan_work_hours', [['id' => 'full', 'slots' => [['days' => range(0, 6), 'start' => '00:00', 'end' => '24:00']]]]);
        $n->save('nx_default_shift', 'full');
        $this->postJson('/api/conversas/presenca', ['disponivel' => true])->assertOk();
        $this->line();
        $this->postJson('/api/customers', ['name' => 'Primeiro', 'phone' => '91988881111'])->assertOk()->assertJsonPath('code', '1');
        $this->patchJson('/api/admin/contact-labels/1', ['classification' => 'Cliente'])->assertOk()->assertJsonPath('code', '1');
        $this->postJson('/api/conversas/contato', ['nome' => 'Segundo', 'telefone' => '91988881112', 'setor' => 's'])->assertOk()->assertJsonPath('code', '2')->assertJsonPath('protocolCode', '1');
        $this->signed('/api/whatsapp/webhook?u=alpha', $this->payload('whatsapp'))->assertOk();
        $this->getJson('/api/conversas/painel?code=3&protocolCode=2')->assertOk()->assertJsonCount(1, 'contatos')->assertJsonPath('contatos.0.code', '3');
        $this->getJson('/api/conversas/painel?code=3&protocolCode=1')->assertOk()->assertJsonCount(0, 'contatos');
        $this->getJson('/api/admin/agents/archive?code=2&contactCode=3')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.Protocolo', '2')->assertJsonPath('rows.0.Código', '3');
        $this->getJson('/api/admin/agents/archive/2')->assertOk()->assertJsonPath('0.Mensagem', 'Oi');
        $this->getJson('/api/contacts/3/messages/protocolos')->assertOk()->assertJsonPath('0.code', '2');
        $this->getJson('/api/admin/agents/archive?contacts=1&code=2')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.code', '2');
        $this->getJson('/api/admin/agents/archive?contacts=1&code=9223372036854775808')->assertStatus(422);
        $n->save('nx_meta_business_secret', ['page' => ['id' => '5']]);
        config(['nexo.secret' => 'test-secret', 'nexo.credentials' => [MetaBusinessController::tokenKey($n, 'PAGE') => 'synthetic']]);
        Http::fake(['*' => Http::response(['id' => '6', 'field_data' => [['name' => 'phone_number', 'values' => ['91988881113']]]])]);
        $payload = ['object' => 'page', 'entry' => [['id' => '5', 'changes' => [['field' => 'leadgen', 'value' => ['leadgen_id' => '6', 'page_id' => '5']]]]]];
        $this->signed('/nexo/leadgen?u=alpha', $payload)->assertOk();
        $this->signed('/nexo/leadgen?u=alpha', $payload)->assertOk();
        $this->assertDatabaseHas('nexo_contacts', ['scope_id' => 'alpha', 'phone' => '5591988881113', 'code' => 4]);
        $n->save('itwan_connectors', [['id' => 'cv', 'type' => 'cvcrm', 'service' => 's']]);
        $data = ['connector' => 'cv', 'unit' => 'alpha', 'rows' => [['id' => 'u', 'nome' => 'Quinto', 'telefone' => '91988881114'], ['id' => 'v', 'nome' => 'Sexto', 'telefone' => '91988881115']]];
        $this->postJson(self::BASE.'/import', $data)->assertOk()->assertJsonPath('created', 2)->assertJsonPath('codes.0.code', '5')->assertJsonPath('codes.1.code', '6');
        $data['rows'][0]['code'] = '5';
        $data['rows'][1]['code'] = '5';
        $this->postJson(self::BASE.'/import', $data)->assertOk()->assertJsonPath('updated', 1)->assertJsonPath('conflicts.0', 2);
        $this->assertSame(6, $n->table('contacts')->count());
    }

    public function test_webchat_widget_public_config_and_private_profile(): void
    {
        $n = new Nexo('alpha');
        $n->add('wa_setores', ['id' => 'com', 'nome' => 'Comercial']);
        $widget = ['title' => 'Atendimento', 'position' => 'left', 'session' => 'tab', 'shape' => 'circle', 'icon' => 'chat', 'size' => 56, 'offset' => 16, 'width' => 382, 'radius' => 18, 'color' => '#00694e', 'background' => '#ffffff', 'font' => 'system', 'animation' => true, 'notify' => false, 'track' => true, 'attachments' => false,
            'fields' => [['key' => 'email', 'label' => 'E-mail', 'required' => true]],
            'origins' => ['https://site.example.org'], 'pages' => [['path' => '/predio', 'project' => 'Torre Exemplo']]];
        $data = ['name' => 'Site', 'ref' => 'https://example.org', 'service' => 'com', 'type' => 'webchat', 'active' => true, 'widget' => $widget];
        $path = self::BASE.'/connectors';
        $id = $this->postJson($path, $data)->assertOk()->assertJsonPath('widget.title', 'Atendimento')->json('id');
        $url = '/nexo/chat/'.$id.'?u=alpha';
        $origin = ['Origin' => 'https://site.example.org'];
        $this->postJson($url, ['widget' => true], $origin)->assertOk()->assertJsonPath('config.position', 'left')->assertJsonMissingPath('config.origins')->assertJsonMissingPath('config.shift')->assertDontSee('service');
        $this->postJson($url, ['widget' => true], ['Origin' => 'https://bad.example.org'])->assertForbidden();
        $this->postJson('/nexo/chat/'.$id.'?u=beta', ['widget' => true], $origin)->assertForbidden();
        $data['id'] = $id;
        $data['widget']['color'] = 'red;background:black';
        $this->postJson($path, $data)->assertUnprocessable();
        $data['widget']['color'] = '#333333';
        $this->postJson($path, $data)->assertOk();
        $this->postJson($url, ['widget' => true], $origin)->assertJsonPath('config.color', '#333333');
        $payload = $this->payload('webchat');
        $this->postJson($url, $payload, $origin)->assertUnprocessable();
        unset($payload['file']);
        $this->postJson($url, $payload, $origin)->assertUnprocessable();
        $payload += ['profile' => ['email' => 'user@example.org'], 'page' => '/predio', 'utm' => ['utm_campaign' => 'Visita', 'secret' => 'ignore-me']];
        $this->postJson($url, $payload, $origin)->assertOk()->assertDontSee('user@example.org')->assertDontSee('visitorEncrypted');
        $message = $n->table('messages')->where('sender', 'client')->firstOrFail();
        $this->assertStringNotContainsString('user@example.org', $message->meta_json);
        $this->getJson('/api/contacts/'.$message->contact_id.'/messages?history=1')->assertOk()->assertSee('user@example.org')->assertSee('Torre Exemplo')->assertSee('Visita')->assertDontSee('ignore-me');
        $this->postJson($url, ['session' => $payload['session']], ['Origin' => 'https://example.org'])->assertOk()->assertJsonCount(0, 'messages');
        Http::assertNothingSent();
    }
}
