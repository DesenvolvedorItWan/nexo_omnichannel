<?php

namespace App\Services\Channels;

use App\Services\Nexo;
use App\Services\ServiceClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

final class WebchatSettings
{
    public static function validate(Nexo $n, mixed $input): array
    {
        $rules = [
            'title' => 'required|string|max:56', 'welcome' => 'nullable|string|max:320', 'label' => 'nullable|string|max:40',
            'color' => 'required|regex:/^#[a-fA-F0-9]{6}$/D', 'background' => 'required|regex:/^#[a-fA-F0-9]{6}$/D',
            'font' => 'required|in:system,rounded,serif', 'radius' => 'required|integer|between:0,32',
            'position' => 'required|in:left,right', 'session' => 'required|in:tab,local',
            'shape' => 'required|in:circle,pill,square', 'icon' => 'required|in:chat,headset,home',
            'size' => 'required|integer|between:44,80', 'offset' => 'required|integer|between:8,56',
            'width' => 'required|integer|between:320,480', 'animation' => 'required|boolean',
            'delay' => 'nullable|integer|between:0,300', 'notify' => 'required|boolean',
            'attachments' => 'required|boolean', 'track' => 'required|boolean', 'offline' => 'nullable|string|max:240',
            'shift' => 'nullable|string|max:220', 'banner' => 'nullable|string|max:160', 'privacy' => 'nullable|string|max:200',
            'shortcuts' => 'array|list|max:8', 'shortcuts.*' => 'required|string|max:80|distinct',
            'origins' => 'array|list|max:10', 'origins.*' => 'required|string|url:https|max:250|distinct',
            'fields' => 'array|list|max:8', 'fields.*' => 'array:key,label,required',
            'fields.*.key' => 'required|distinct|in:name,email,phone,project,extra1,extra2,extra3,extra4',
            'fields.*.label' => 'required|string|max:50', 'fields.*.required' => 'required|boolean',
            'pages' => 'array|list|max:30', 'pages.*' => 'array:path,project',
            'pages.*.path' => 'required|string|starts_with:/|max:250|distinct',
            'pages.*.project' => 'required|string|max:90',
        ];
        foreach (['logo', 'avatar'] as $key) {
            $rules[$key] = ['nullable', 'string', 'max:500', 'url:https', function ($attr, $url, $fail) {
                if (parse_url($url, PHP_URL_USER) !== null || strpbrk($url, '?#') !== false) {
                    $fail('Use uma imagem HTTPS pública sem credenciais ou parâmetros.');
                }
            }];
        }
        abort_unless(is_array($input), 422);
        $data = validator($input, $rules)->validate();
        foreach ($data['origins'] ?? [] as $origin) {
            abort_unless(preg_match('~^https://[a-z0-9.-]+(?::[0-9]{1,5})?$~D', $origin), 422, 'Informe origens HTTPS sem caminho ou barra final.');
        }
        if (! empty($data['shift'])) {
            abort_unless(collect($n->settings('itwan_work_hours'))->contains(fn ($g) => $g['id'] === $data['shift'] && ($g['active'] ?? true)), 422, 'Grupo de horário indisponível.');
        }

        return $data;
    }

    public static function published(Nexo $n, Channel $channel): array
    {
        $config = $channel->settings['widget'] ?? [];
        $clock = new ServiceClock($n);
        $config['working'] = $clock->working($config['shift'] ?? null);
        unset($config['shift'],$config['origins']);

        return $config;
    }

    public static function capture(Request $r, array $options, bool $first): array
    {
        abort_if($r->filled('file') && ! ($options['attachments'] ?? true), 422);
        $profile = [];
        foreach ($options['fields'] ?? [] as $field) {
            $key = $field['key'];
            $value = $r->input('profile.'.$key);
            $rules = [$first && $field['required'] ? 'required' : 'nullable', 'string', 'max:120'];
            if ($key === 'email') {
                $rules[] = 'email:rfc';
            }
            if ($key === 'phone') {
                $rules[] = 'regex:/^(?=(?:\D*\d){8,15}\D*$)\+?[0-9 ()-]{8,24}$/D';
            }
            if ($key === 'name') {
                $rules[] = 'max:80';
            }
            validator([$key => $value], [$key => $rules])->validate();
            if ($value !== null && $value !== '') {
                $profile[$key] = ['label' => $field['label'], 'value' => $value];
            }
        }
        $page = $r->validate(['page' => 'nullable|string|max:250|starts_with:/'])['page'] ?? null;
        if ($page && ! strpbrk($page, '?#')) {
            foreach ($options['pages'] ?? [] as $rule) {
                if ($rule['path'] === $page) {
                    $profile['pageProject'] = ['label' => 'Empreendimento da página', 'value' => $rule['project']];
                }
            }
            if ($options['track'] ?? false) {
                $profile['page'] = ['label' => 'Página', 'value' => $r->header('Origin').$page];
                foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $key) {
                    $value = $r->input('utm.'.$key);
                    if (is_string($value) && filled($value)) {
                        $profile[$key] = ['label' => $key, 'value' => mb_substr($value, 0, 100)];
                    }
                }
            }
        }

        return ['name' => $profile['name']['value'] ?? null, 'context' => $profile ? Crypt::encryptString(json_encode(array_values($profile), JSON_THROW_ON_ERROR)) : null];
    }
}
