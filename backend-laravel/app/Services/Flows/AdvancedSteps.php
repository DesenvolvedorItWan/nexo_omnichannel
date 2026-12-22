<?php

namespace App\Services\Flows;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

trait AdvancedSteps
{
    private function seconds(): int
    {
        $v = isset($this->cfg['timeoutVar']) ? ($this->vars[$this->cfg['timeoutVar']] ?? null) : $this->cfg['timeout'];
        abort_unless(is_scalar($v) && ctype_digit((string) $v) && $v >= 1 && $v <= 604800, 422, 'Espera inválida.');

        return (int) $v;
    }

    private function emit(string $text, array $config = []): void
    {
        $this->events[] = ['kind' => 'message', 'text' => $text, 'config' => $config];
    }

    private function uploadId(string $message): ?string
    {
        if (! $this->protocol) {
            return null;
        }

        return $this->n->table('media')->where(['message_id' => $message, 'protocol' => $this->protocol->id, 'contact_id' => $this->protocol->contact_id, 'channel_binding' => $this->protocol->channel_binding])->value('id');
    }

    private function ask(?string $input, bool $due): ?string
    {
        $c = $this->cfg;
        $s = $this->state;
        if (! in_array($s->status, ['collecting', 'uploading'], true)) {
            if (trim((string) ($c['text'] ?? '')) !== '') {
                $this->emit(Variables::render($c['text'], $this->vars), ['mode' => $c['mode'], 'collect' => true]);
            }
            try {
                $this->pause('collecting', $this->seconds());
            } catch (HttpExceptionInterface) {
                return 'error';
            }

            return null;
        }
        $this->vars['entrada'] = '[protegido]';
        $file = $c['validation'] === 'file';
        if ($due && $s->status === 'collecting') {
            return 'timeout';
        }
        if ($file) {
            $ref = $this->vars['_upload'] ?? $this->message;
            $value = $ref ? $this->uploadId($ref) : null;
            if (! $value && $ref && $this->protocol) {
                $meta = json_decode($this->n->table('messages')->where(['id' => $ref, 'protocolo_id' => $this->protocol->id, 'sender' => 'client'])->value('meta_json') ?? '{}', true);
                if (in_array('pending', array_column($meta['parts'] ?? [], 'mediaStatus'), true)) {
                    $deadline = $this->vars['_deadline'] ?? Carbon::parse($s->wait_until)->timestamp;
                    if ($deadline <= now()->timestamp) {
                        return 'timeout';
                    }
                    $this->vars['_upload'] = $ref;
                    $this->vars['_deadline'] = $deadline;
                    $this->pause('uploading', min(30, $deadline - now()->timestamp));

                    return null;
                }
            }
            unset($this->vars['_upload'],$this->vars['_deadline']);
        } else {
            $value = FlowData::validate($c['validation'], (string) $input, $c['pattern'] ?? '');
        }
        if ($value === null) {
            return 'error';
        }
        $this->vars[$c['variable']] = $file ? $value : ('••••'.($c['mask'] === 'last2' && mb_strlen($value) > 3 ? mb_substr($value, -2) : ''));
        if ($this->protocol) {
            $this->events[] = ['kind' => 'capture', 'field' => $c['field'] ?? null, 'variable' => $c['variable'], 'value' => $value];
        }

        return 'next';
    }

    private function dyn(?string $input, bool $due): ?string
    {
        $c = $this->cfg;
        if ($this->state->status === 'menu') {
            $rows = $this->vars['_choices'] ?? [];
            unset($this->vars['_choices']);
            if ($due) {
                return 'timeout';
            }
            $i = trim((string) $input);
            if (preg_match('/^[1-9]\d?$/D', $i) && isset($rows[(int) $i - 1])) {
                $this->vars[$c['variable']] = $rows[(int) $i - 1];

                return 'next';
            }
            if (isset($c['default'])) {
                $this->vars[$c['variable']] = Variables::render($c['default'], ['CONT' => count($rows) + 1] + $this->vars);

                return 'default';
            }

            return 'error';
        }
        $raw = match ($c['source']) {
            'list' => $c['items'],'api' => $this->n->settings('flow_source_'.$c['sourceVar'], ''),'variable' => $this->vars[$c['sourceVar']] ?? ''
        };
        try {
            if (! is_string($raw)) {
                return 'error';
            }
            $rows = Advanced::options($raw, $c['extras'] ?? '');
            $this->pause('menu', $this->seconds());
        } catch (HttpExceptionInterface) {
            return 'error';
        }
        $this->vars['_choices'] = array_column($rows, 'value');
        $lines = [Variables::render($c['text'], $this->vars)];
        $details = [];
        foreach ($rows as $i => $row) {
            $local = ['CONT' => (string) ($i + 1)] + $this->vars;
            $desc = trim($row['label'].' '.$row['description'].' '.Variables::render($c['description'] ?? '', $local));
            $lines[] = Variables::render($c['label'], $local).' · '.$desc;
            $details[] = ['description' => $desc];
        }
        $this->emit(implode("\n", $lines), ['options' => array_map('strval', range(1, count($rows))), 'details' => $details]);

        return null;
    }

    private function cond(): string
    {
        $expr = new Expression($this->vars);
        foreach ($this->cfg['rules'] as $i => $rule) {
            if ($expr->matches($rule)) {
                return 'rule_'.($i + 1);
            }
        }

        return 'else';
    }

    private function cat(): string
    {
        $parse = fn ($s) => array_values(array_unique(array_filter(array_map('trim', explode(',', $s)), 'strlen')));
        $old = $parse($this->vars['tags'] ?? '');
        $tags = array_values(array_diff(array_unique(array_merge($old, $parse($this->cfg['add'] ?? ''))), $parse($this->cfg['remove'] ?? '')));
        $this->vars['tags'] = implode(', ', $tags);
        $this->vars['categoria'] = $this->cfg['category'];
        $this->events[] = ['kind' => 'category', 'node' => $this->state->current_node_id, 'category' => $this->cfg['category'], 'tags' => $tags, 'added' => count(array_diff($tags, $old)), 'removed' => count(array_diff($old, $tags))];

        return 'next';
    }

    private function file(): string
    {
        $c = $this->cfg;
        $key = $c['asset'] ?? $this->vars[$c['fileVar']] ?? null;
        if (! is_string($key) || $key === '') {
            return 'error';
        }
        try {
            $type = FlowData::asset($this->n, FlowData::bytes($this->n, $key, $this->protocol));
        } catch (HttpExceptionInterface|DecryptException) {
            return 'error';
        }
        if (($this->protocol?->channel_type ?? $this->emulator?->channel() ?? 'webchat') === 'instagram' && ($type['kind'] === 'document' || ! str_starts_with(config('nexo.origin'), 'https://'))) {
            $this->emit($c['fallback'] ?? 'Arquivo indisponível neste canal.');

            return 'unsupported';
        }
        $this->emit('[Arquivo] '.$c['name'], ['asset' => $key, 'name' => $c['name']]);

        return 'next';
    }

    private function cards(?string $input, bool $due): ?string
    {
        $c = $this->cfg;
        $page = (int) ($this->vars['_page'] ?? 0);
        unset($this->vars['_page']);
        if ($this->state->status === 'menu') {
            if ($due) {
                return 'timeout';
            }
            $reply = mb_strtolower(trim((string) $input));
            if ($reply === 'mais' && isset($c['cards'][$page + 1])) {
                $page++;
            } elseif ($reply === 'voltar' && $page > 0) {
                $page--;
            } else {
                foreach ($c['cards'][$page]['buttons'] ?? [] as $i => $b) {
                    if ($b['type'] === 'reply' && $reply === (string) ($i + 1)) {
                        $this->vars[$c['variable']] = $b['value'];

                        return 'next';
                    }
                }
                if ($reply !== 'fim') {
                    return 'error';
                }
                $this->vars[$c['variable']] = 'fim';

                return 'next';
            }
        }
        $this->vars['_page'] = $page;
        $card = $c['cards'][$page];
        $lines = [$c['text'], ($page + 1).'/'.count($c['cards']).' · '.$card['text'], $card['url'] ?? ''];
        $opts = [];
        $details = [];
        foreach ($card['buttons'] ?? [] as $i => $button) {
            if ($button['type'] === 'url') {
                $lines[] = $button['text'].' · '.$button['value'];
            } else {
                $lines[] = ($i + 1).' · '.$button['text'];
                $opts[] = (string) ($i + 1);
                $details[] = ['description' => $button['text']];
            }
        }
        $lines[] = $c['footer'] ?? '';
        $lines[] = implode(' · ', array_filter([$page ? 'voltar' : '', isset($c['cards'][$page + 1]) ? 'mais' : '', 'fim']));
        $cfg = ['display' => 'buttons', 'options' => $opts, 'details' => $details];
        if (isset($card['image'])) {
            if (($this->protocol?->channel_type ?? $this->emulator?->channel()) !== 'instagram' || str_starts_with(config('nexo.origin'), 'https://')) {
                $cfg += ['asset' => $card['image'], 'name' => 'cartao'];
            } else {
                $lines[] = 'Imagem indisponível neste canal.';
            }
        }
        $this->emit(Variables::render(implode("\n", array_filter($lines, 'strlen')), $this->vars), $cfg);
        try {
            $this->pause('menu', $this->seconds());
        } catch (HttpExceptionInterface) {
            unset($this->vars['_page']);

            return 'error';
        }

        return null;
    }

    private function shop(): string
    {
        $c = $this->cfg;
        if (($this->emulator && $this->emulator->channel() !== 'whatsapp') || $this->protocol && ($this->protocol->channel_type !== 'whatsapp' || (Advanced::catalogs($this->n)[$this->protocol->channel_id] ?? null) !== $c['catalog'])) {
            $this->emit($c['fallback'] ?? 'Catálogo indisponível neste canal.');

            return 'unsupported';
        }
        $body = Variables::render($c['text'], $this->vars);
        $footer = Variables::render($c['footer'] ?? '', $this->vars);
        if ($body === '' || mb_strlen($body) > 1024 || mb_strlen($footer) > 60) {
            return 'unsupported';
        }
        $this->emit($body, ['catalog' => $c['catalog'], 'footer' => $footer, 'sku' => $c['sku'] ?? '']);

        return 'next';
    }

    private function fn(): string
    {
        $c = $this->cfg;
        $v = FlowData::pure($c['action'], Variables::render($c['argument'] ?? '', $this->vars), Variables::render($c['second'] ?? '', $this->vars), $this->vars);
        if ($v === null) {
            return 'error';
        }
        $this->vars[$c['variable']] = $v;

        return 'next';
    }

    private function ret(): string
    {
        $c = $this->cfg;
        $value = FlowData::pure($c['resultType'], Variables::render($c['value'], $this->vars), '', $this->vars);
        if ($value === null) {
            return 'error';
        }
        $this->vars[$c['variable']] = $value;
        $this->events[] = ['kind' => 'return', 'variable' => $c['variable'], 'type' => $c['resultType']];

        return 'next';
    }

    private function grp(): string
    {
        return 'next';
    }

    private function done(): null
    {
        $result = $this->cfg['result'] ?? 'encerrado';
        if (isset($this->cfg['resultVar'])) {
            $this->vars[$this->cfg['resultVar']] = $result;
        }
        $this->state->status = $this->cfg['closing'] === 'finish' ? 'finished' : 'ended';
        if ($this->state->status === 'finished') {
            $this->state->finishConfig = ['result' => $result];
        }

        return null;
    }
}
