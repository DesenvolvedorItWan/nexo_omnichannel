<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class DeskOptionsController
{
    public function __invoke(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $defaults = ['categories' => ['Comercial', 'CX', 'Relacionamento'], 'classes' => ['Informação', 'Solicitação', 'Reclamação'],
            'contactClasses' => ['Lead', 'Cliente', 'Perdido'], 'replies' => []];

        return Cache::lock('desk-options:'.$n->unit, 10)->block(3, function () use ($n, $r, $defaults) {
            $flow = $n->settings('nx_desk_options');
            if ($r->isMethod('POST')) {
                $rules = [];
                foreach (['categories', 'classes', 'contactClasses', 'replies'] as $key) {
                    $rules[$key] = 'array|max:200'.(in_array($key, ['categories', 'classes']) ? '|min:1' : '');
                    $rules[$key.'.*'] = 'required|string|distinct|max:1000';
                }
                $flow = $r->validate($rules) + $flow;
                $n->save('nx_desk_options', $flow);
            }

            return array_intersect_key($flow, $defaults) + $defaults;
        });
    }
}
