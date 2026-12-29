<?php

namespace Tests\Feature;

use App\Services\Channels\ChannelCatalog;
use App\Services\Channels\OutboundMessage;
use App\Services\Inbox;
use App\Services\Nexo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

final class ChannelsTest extends TestCase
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

    public function test_instagram_secrets_webhook_and_scope(): void
    {
        $url = self::BASE.'/connectors';
        $data = ['type' => 'instagram', 'name' => 'Perfil', 'ref' => '12345', 'active' => true, 'survey' => false];
        $secret = ['token' => 'ig-access-fixture', 'secret' => 'ig-secret-fixture', 'verify' => 'ig-verify-fixture'];
        $response = $this->postJson($url, $data + $secret)->assertOk()->assertJsonPath('ready', true);
        $id = $response->json('id');
        $n = new Nexo('alpha');
        $row = $n->table('channels')->first();
        $this->assertSame($secret['token'], json_decode(Crypt::decryptString($row->config), true)['token']);
        $listing = $this->getJson(self::BASE)->assertOk()->assertJsonCount(1, 'channels')->assertJsonCount(0, 'integrations');
        foreach ($secret as $value) {
            $response->assertDontSee($value);
            $listing->assertDontSee($value);
            $this->assertStringNotContainsString($value, json_encode([$row, $n->settings('itwan_connectors')]));
        }
        $edit = ['id' => $id, 'name' => 'Editado', 'token' => '', 'verify' => '', 'secret' => 'rotated-key'] + $data;
        $this->postJson($url, $edit)->assertOk()->assertDontSee('rotated-key')->assertJsonPath('ready', true);
        $channel = (new ChannelCatalog($n))->find('instagram', $id);
        $this->assertSame($secret['token'], $channel->config()['token']);
        $this->assertSame('rotated-key', $channel->config()['appSecret']);
        $this->assertSame('Editado', $channel->name);
        $other = ['x-nexo-unidade' => 'beta'];
        DB::table('nexo_auth_users')->insert(['id' => 'other-admin', 'email' => 'beta@example.org', 'admin_company_id' => 'beta', 'ativo' => 1, 'dono' => 1, 'password_hash' => 'unused', 'role' => 'admin', 'name' => 'Beta']);
        $this->withSession(['nexo_user' => 'other-admin', 'nexo_unit' => 'beta']);
        $this->getJson(self::BASE, $other)->assertOk()->assertJsonCount(0, 'channels');
        $this->postJson($url, $edit, $other)->assertConflict();
        $this->withSession(['nexo_user' => 'owner', 'nexo_unit' => 'alpha']);
        $this->postJson($url, ['unit' => 'beta'] + $edit)->assertConflict();
        $this->assertDatabaseCount('nexo_channels', 1);
        $hook = '/nexo/instagram/'.$id.'?u=alpha';
        $this->get($hook.'&hub_mode=subscribe&hub_challenge=abc&hub_verify_token=ig-verify-fixture')->assertOk()->assertSee('abc');
        $payload = ['object' => 'instagram', 'entry' => [['id' => '12345', 'messaging' => [
            ['recipient' => ['id' => '12345'], 'sender' => ['id' => '98765'], 'message' => ['mid' => 'fixture', 'text' => 'oi']],
        ]]]];
        $this->postJson($hook, $payload)->assertForbidden();
        $this->postJson($hook, $payload, ['X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', json_encode($payload), 'rotated-key')])->assertOk();
        $this->assertNotNull($n->table('channels')->value('last_webhook_at'));
        $this->assertDatabaseCount('nexo_messages', 1);
    }

    public function test_backfill_fallback_and_rollback(): void
    {
        $n = new Nexo('alpha');
        $n->save('itwan_connectors', [
            ['id' => 'ig', 'type' => 'instagram', 'name' => 'Antigo', 'ref' => '12345'],
            ['id' => 'web', 'type' => 'webchat', 'name' => 'Site', 'ref' => 'https://example.org/', 'active' => false],
            ['id' => 'erp', 'type' => 'sienge', 'name' => 'ERP', 'ref' => ''],
            ['id' => 'crm', 'type' => 'cvcrm', 'name' => 'CRM', 'ref' => ''],
            ['id' => 'bot', 'type' => 'dialogflow', 'name' => 'Bot'],
        ]);
        config(['nexo.credentials' => ['NEXO_IG_IG_TOKEN' => 'fallback-token', 'NEXO_IG_IG_SECRET' => 'fallback-secret', 'NEXO_IG_IG_VERIFY' => 'fallback-verify']]);
        $catalog = new ChannelCatalog($n);
        $this->assertCount(2, $catalog->all());
        $this->getJson(self::BASE)->assertOk()->assertJsonCount(2, 'integrations')->assertDontSee('fallback-token');
        $this->assertSame(2, $catalog->backfill());
        $this->assertFalse($catalog->find('webchat', 'web')->active());
        $this->assertSame('fallback-token', $catalog->find('instagram', 'ig')->config()['token']);
        $this->postJson(self::BASE.'/connectors', ['id' => 'ig', 'type' => 'instagram', 'name' => 'Novo', 'ref' => '12345', 'token' => 'panel-key'])->assertOk();
        $before = $n->table('channels')->where('id', 'ig')->value('config');
        $this->artisan('nexo:channels-backfill', ['--unit' => 'alpha'])->assertSuccessful();
        $this->assertSame(0, $catalog->backfill());
        $this->assertSame($before, $n->table('channels')->where('id', 'ig')->value('config'));
        $this->assertSame('panel-key', $catalog->find('instagram', 'ig')->config()['token']);
        $this->assertDatabaseCount('nexo_channels', 2);
        $migration = require database_path('migrations/2026_12_18_000006_nexo_channels.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('nexo_channels'));
        $this->assertCount(5, $n->settings('itwan_connectors'));
        $migration->up();
        $this->assertSame(2, $catalog->backfill());
    }

    public function test_webchat_origin_and_whatsapp_dual_write(): void
    {
        $web = $this->postJson(self::BASE.'/connectors', ['type' => 'webchat', 'name' => 'Site', 'active' => true, 'ref' => 'https://example.org/test'])->assertOk()->json('id');
        $url = '/nexo/chat/'.$web.'?u=alpha';
        $body = ['session' => str_repeat('a', 64)];
        $this->postJson($url, $body, ['Origin' => 'https://elsewhere.org'])->assertForbidden();
        $this->postJson($url, $body, ['Origin' => 'https://example.org'])->assertOk();
        $wa = self::BASE.'/business';
        $line = ['unit' => 'alpha', 'action' => 'line', 'active' => true, 'name' => 'Oficial', 'phone' => '2020', 'waba' => '1234', 'token' => 'wa-fixture', 'secret' => 'wa-secret', 'verify' => 'wa-verify'];
        $id = $this->postJson($wa, $line)->assertOk()->json('id');
        $this->postJson($wa, ['unit' => 'alpha', 'action' => 'line', 'line' => $id, 'name' => 'Editado', 'active' => false])->assertOk();
        $n = new Nexo('alpha');
        $this->assertSame('Editado', $n->lines()->first()->nome);
        $this->assertSame('disabled', $n->table('channels')->where('id', $id)->value('status'));
        $this->getJson($wa)->assertDontSee('wa-fixture')->assertDontSee('wa-secret')->assertDontSee('wa-verify');
        $n->table('channels')->where('id', $id)->delete();
        $this->getJson($wa)->assertJsonPath('lines.0.name', 'Editado');
        $this->assertSame(1, (new ChannelCatalog($n))->backfill());
        $this->assertSame('wa-fixture', (new ChannelCatalog($n))->find('whatsapp', $id)->stored()['token']);
        Http::assertNothingSent();
    }

    public function test_same_id_in_two_units_does_not_share_panel_credentials(): void
    {
        foreach (['alpha', 'beta'] as $scope) {
            $n = new Nexo($scope);
            $n->save('itwan_connectors', [['type' => 'instagram', 'name' => $scope, 'ref' => '12345', 'id' => 'same']]);
            (new ChannelCatalog($n))->backfill();
        }
        $this->postJson(self::BASE.'/connectors', ['id' => 'same', 'type' => 'instagram', 'ref' => '12345',
            'name' => 'Alterado', 'secret' => 'only-alpha', 'token' => 'alpha-key'])->assertOk();
        $other = (new ChannelCatalog(new Nexo('beta')))->find('instagram', 'same');
        $this->assertNull((new ChannelCatalog(new Nexo('alpha')))->find('instagram', 'SAME'));
        $this->assertSame([], $other->stored());
        $this->assertSame('beta', $other->name);
        $this->assertDatabaseCount('nexo_channels', 2);
    }

    public function test_adapter_sends_with_mock_providers_and_local_polling(): void
    {
        $n = new Nexo('alpha');
        $catalog = new ChannelCatalog($n);
        $url = self::BASE.'/connectors';
        $ig = $this->postJson($url, ['type' => 'instagram', 'name' => 'Instagram', 'active' => true, 'ref' => '12345', 'token' => 'local-ig'])->assertOk()->json('id');
        $web = $this->postJson($url, ['type' => 'webchat', 'name' => 'Site', 'active' => true, 'ref' => 'https://example.org'])->assertOk()->json('id');
        $wa = $this->postJson(self::BASE.'/business', ['action' => 'line', 'active' => true, 'unit' => 'alpha', 'phone' => '222', 'waba' => '111',
            'token' => 'local-wa', 'name' => 'Oficial', 'sign' => true])->assertOk()->json('id');
        $payload = ['session' => str_repeat('b', 64), 'event' => (string) Str::uuid(), 'text' => 'teste'];
        $origin = ['Origin' => 'https://example.org'];
        $chat = '/nexo/chat/'.$web.'?u=alpha';
        $this->postJson($chat, $payload, $origin)->assertOk();
        $contact = $n->table('nx_social')->where('connector', $web)->value('contact');
        $protocol = $n->table('messages')->where('contact_id', $contact)->value('protocolo_id');
        (new Inbox($n))->outgoing($contact, $protocol, 'Resposta local', 'human', 'Teste');
        $this->postJson($chat, ['session' => $payload['session']], $origin)->assertOk()->assertJsonFragment(['body' => 'Resposta local']);
        Http::assertNothingSent();
        config(['nexo.dispatch' => true]);
        Http::fake([
            'https://graph.instagram.com/*' => Http::response(['message_id' => 'ig-mid']),
            'https://graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wa-mid']]]),
        ]);
        $n->add('nx_social', ['connector' => $ig, 'contact' => 'client', 'remote' => '6789', 'source' => '12345']);
        $contact = (object) ['id' => 'client', 'wa_numero_id' => $wa, 'phone' => '5591000000000'];
        $msg = (object) ['body' => 'Oi', 'agent_name' => 'Ana'];
        foreach (['instagram' => [$ig, 'ig-mid'], 'whatsapp' => [$wa, 'wa-mid']] as $type => [$id,$expected]) {
            $channel = $catalog->find($type, $id);
            $this->assertSame($expected, $channel->adapter->send($n, new OutboundMessage($channel, $type === 'instagram' ? '6789' : $contact->phone, $msg->body, $msg->agent_name)));
        }
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer local-ig') && $r['recipient']['id'] === '6789');
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer local-wa') && $r['text']['body'] === "*Ana:*\nOi");
        Http::assertSentCount(2);
    }
}
