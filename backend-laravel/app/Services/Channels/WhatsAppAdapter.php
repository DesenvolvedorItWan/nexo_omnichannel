<?php

namespace App\Services\Channels;

use App\Services\Flows\Advanced;
use App\Services\Inbox;
use App\Services\Media;
use App\Services\MetaGraph;
use App\Services\Nexo;
use Illuminate\Http\Request;

final class WhatsAppAdapter extends MetaAdapter
{
    public function capabilities(): array
    {
        return ['text', 'media', 'buttons', 'lists', 'templates', 'delivery_receipts', 'read_receipts'];
    }

    public function ready(Channel $channel): bool
    {
        $cfg = $channel->config();

        return parent::ready($channel) && ctype_digit((string) ($cfg['phoneNumberId'] ?? '')) && ctype_digit((string) ($cfg['wabaId'] ?? ''));
    }

    public function normalize(Channel $channel, array $payload): iterable
    {
        foreach ($payload['messages'] ?? [] as $msg) {
            if (empty($msg['id']) || ! ctype_digit($msg['from'] ?? '')) {
                continue;
            }
            $name = collect($payload['contacts'] ?? [])->firstWhere('wa_id', $msg['from'])['profile']['name'] ?? '';
            $content = $msg[$msg['type'] ?? ''] ?? [];
            $text = $msg['text']['body'] ?? $msg['button']['text'] ?? $msg['interactive']['button_reply']['title']
                ?? $msg['interactive']['list_reply']['title'] ?? $content['caption'] ?? '[Anexo]';
            $kind = $msg['type'] ?? '';
            $downloads = in_array($kind, ['image', 'video', 'audio', 'document', 'sticker'], true) ? [['kind' => $kind === 'sticker' ? 'image' : $kind, 'id' => $content['id'] ?? '', 'name' => $content['filename'] ?? 'anexo', 'hash' => $content['sha256'] ?? null]] : [];
            $button = $msg['interactive']['button_reply']['id'] ?? '';
            if (is_string($button) && str_starts_with($button, 'nexo:')) {
                $text = substr($button, 5);
            }
            yield new InboundMessage($channel, $msg['from'], $msg['id'], $text, $name, ['providerAt' => $msg['timestamp'] ?? null, 'contextTemplate' => $msg['context']['template_name'] ?? null, 'replyTo' => $msg['context']['id'] ?? null,
                'ad' => $msg['referral'] ?? null, 'mediaType' => $msg['type'] ?? null, 'mediaId' => $downloads[0]['id'] ?? null], $downloads);
        }
    }

    public function send(Nexo $n, OutboundMessage $message): string
    {
        $channel = $message->channel;
        abort_unless($n->unit === $channel->scope && $channel->type === 'whatsapp' && $channel->active() && config('nexo.dispatch') && ctype_digit($message->recipient), 409);
        $cfg = $channel->config();
        abort_unless(! empty($cfg['token']) && ctype_digit((string) ($cfg['phoneNumberId'] ?? '')), 409);
        if (isset($message->meta['flow_catalog'])) {
            $cat = $message->meta['flow_catalog'];
            if ((Advanced::catalogs($n)[$channel->id] ?? null) !== $cat['catalog']) {
                throw new DispatchBlocked('Catálogo indisponível.');
            }
            $interactive = ['type' => 'catalog_message', 'body' => ['text' => $message->body], 'action' => ['name' => 'catalog_message']];
            if ($cat['footer'] !== '') {
                $interactive['footer'] = ['text' => $cat['footer']];
            }
            if ($cat['sku'] !== '') {
                $interactive['action']['parameters'] = ['thumbnail_product_retailer_id' => $cat['sku']];
            }
            $content = ['type' => 'interactive', 'interactive' => $interactive];
        } elseif (isset($message->meta['flow_buttons'])) {
            $content = ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => $message->body], 'action' => ['buttons' => $message->meta['flow_buttons']]]];
        } elseif ($message->template) {
            $content = ['type' => 'template', 'template' => $message->template];
        } else {
            $text = (($channel->settings['sign'] ?? false) && $message->agent ? "*{$message->agent}:*\n" : '').$message->body;
            $content = isset($message->meta['media']) ? Media::whatsapp($n, $cfg, $message->meta) : ['type' => 'text', 'text' => ['body' => $text]];
        }
        $res = (new MetaGraph($cfg['token']))->call($cfg['phoneNumberId'].'/messages',
            ['messaging_product' => 'whatsapp', 'to' => $message->recipient] + $content, singlePost: ! empty($message->template));

        return $res['messages'][0]['id'] ?? '';
    }

    public function receive(Nexo $n, Request $r, ?string $connector = null)
    {
        $catalog = new ChannelCatalog($n);
        $lines = $catalog->all('whatsapp')->filter(fn ($c) => $c->active())->keyBy(fn ($c) => $c->config()['phoneNumberId'] ?? '');
        if ($r->isMethod('GET')) {
            foreach ($lines as $channel) {
                $verify = $channel->config()['verifyToken'] ?? null;
                if ($verify && $verify === $r->query('hub_verify_token')) {
                    $catalog->verify($channel, $r);
                    $catalog->record($channel, 'verified_at');

                    return response((string) $r->query('hub_challenge'))->header('Content-Type', 'text/plain');
                }
            }
            abort(403);
        }
        abort_unless($r->input('object') === 'whatsapp_business_account', 400);
        $verified = [];
        foreach ($r->input('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $v = $change['value'] ?? [];
                $pair = $lines[$v['metadata']['phone_number_id'] ?? ''] ?? null;
                if (! $pair) {
                    continue;
                }
                $catalog->verify($pair, $r);
                abort_unless((string) ($entry['id'] ?? '') === $pair->config()['wabaId'], 403);
                $verified[] = [$pair, $v];
            }
        }
        abort_unless($verified, 403);
        foreach (collect($verified)->pluck(0)->unique('id') as $line) {
            $catalog->limitVerified($line);
        }
        foreach ($verified as [$channel,$value]) {
            $catalog->record($channel, 'last_webhook_at');
            foreach ($value['statuses'] ?? [] as $receipt) {
                (new WhatsAppReceipts)->delivery($n, $channel->id, $receipt);
            }
            foreach ($this->normalize($channel, $value) as $incoming) {
                (new Inbox($n))->accept($incoming);
            }
        }

        return ['ok' => true];
    }
}
