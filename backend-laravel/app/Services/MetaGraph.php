<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class MetaGraph
{
    public function __construct(private readonly string $token = '') {}

    public function call(string $path, ?array $payload = null): array
    {
        abort_unless($this->token !== '' || $path === 'oauth/access_token', 409, 'Conecte a conta Meta.');
        $http = Http::acceptJson()->withoutRedirecting()->timeout(15)->connectTimeout(5);
        if ($this->token !== '') {
            $http->withToken($this->token);
        }
        $url = 'https://graph.facebook.com/v25.0/'.$path;
        try {
            $response = $payload === null ? $http->get($url) : $http->post($url, $payload);
        } catch (ConnectionException) {
            abort(502, 'A Meta não confirmou a operação.');
        }
        $data = $response->json();
        if ($data === true && $response->successful()) {
            return ['success' => true];
        }
        abort_if(! $response->successful() || ! is_array($data) || isset($data['error']), 502,
            'Confira a autorização na Meta. Código '.(int) ($data['error']['code'] ?? $response->status()));

        return $data;
    }

    public function pages(string $id, string $resource, string $fields): array
    {
        abort_unless(ctype_digit($id), 422);
        $results = [];
        $seen = [];
        $cursor = '';
        do {
            $page = $this->call("$id/$resource?fields=$fields&limit=100".$cursor);
            abort_unless(is_array($page['data'] ?? null), 502);
            array_push($results, ...$page['data']);
            if (empty($page['paging']['next'])) {
                break;
            }
            $after = $page['paging']['cursors']['after'] ?? '';
            abort_if(! $after || isset($seen[$after]) || count($seen) >= 99, 502);
            $seen[$after] = true;
            $cursor = '&after='.rawurlencode($after);
        } while (true);

        return $results;
    }

    public function numbers(string $id): array
    {
        return array_map(fn ($v) => ['id' => (string) $v['id'], 'name' => $v['verified_name'] ?? '', 'phone' => $v['display_phone_number'] ?? '',
            'status' => $v['status'] ?? null, 'verified' => $v['code_verification_status'] ?? null, 'quality' => $v['quality_rating'] ?? null],
            $this->pages($id, 'phone_numbers', 'id,display_phone_number,verified_name,quality_rating,code_verification_status,status'));
    }

    public function inventory(string $id): array
    {
        $base = $this->call($id.'?fields=id,name');
        abort_if((string) $base['id'] !== $id, 409);
        $base['phones'] = $this->numbers($id);
        $base['at'] = Nexo::now();
        foreach (['limit' => 'whatsapp_business_manager_messaging_limit', 'health' => 'health_status', 'currency' => 'currency', 'review' => 'account_review_status'] as $k => $f) {
            try {
                $base[$k] = $this->call($id.'?fields='.$f)[$f] ?? null;
            } catch (HttpException) {
                $base[$k] = null;
            }
        }

        return $base;
    }

    public function templates(string $id): array
    {
        return array_map(function ($t) {
            $t['simple'] = true;
            $t['body'] = '';
            $t['header'] = '';
            $t['buttons'] = [];
            foreach ($t['components'] ?? [] as $c) {
                if ($c['type'] === 'BODY') {
                    $t['body'] = $c['text'];
                } elseif ($c['type'] === 'HEADER' && in_array($c['format'], ['IMAGE', 'DOCUMENT'])) {
                    $t['header'] = $c['format'];
                } elseif ($c['type'] === 'BUTTONS') {
                    foreach ($c['buttons'] as $button) {
                        if ($button['type'] !== 'QUICK_REPLY') {
                            $t['simple'] = false;
                        }
                        $t['buttons'][] = $button['text'] ?? '';
                    }
                } else {
                    $t['simple'] = false;
                }
            }
            unset($t['components']);

            return $t;
        }, $this->pages($id,'message_templates','id,name,language,status,category,components'));
    }
}
