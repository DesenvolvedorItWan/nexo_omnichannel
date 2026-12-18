<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

final class LealController
{
    public function __invoke(Request $r): array
    {
        $n = $r->attributes->get('nexo');
        $defaults = ['enabled' => false, 'escalate' => true, 'projectInfo' => false, 'start' => '08:00', 'end' => '18:00', 'days' => [1, 2, 3, 4, 5],
            'welcome' => "Olá! Seja bem-vindo ao atendimento da Leal Moreira. 😊\n\nComo podemos ajudar você hoje?",
            'client' => '1 - Boletos e pagamentos • 2 - Reclamações • 3 - Cadastro • 4 - Atendimento',
            'away' => 'O atendimento humano funciona das {inicio} às {fim}. Sua mensagem ficou registrada.',
            'direct' => 'Relacionamento', 'handoff' => 'Vou encaminhar você para {servico}.',
            'fallback' => 'Não entendi. Pode escrever de outra forma? Para falar com uma pessoa, digite atendimento.',
            'categories' => ['Comercial', 'CX', 'Relacionamento'], 'classes' => ['Informação', 'Solicitação', 'Reclamação'],
            'contactClasses' => ['Lead', 'Cliente', 'Perdido'], 'replies' => [], 'projects' => [], 'globals' => []];

        return Cache::lock('leal:'.$n->unit, 10)->block(3, function () use ($n, $r, $defaults) {
            $flow = $n->settings('leal_atendimento');
            if ($r->isMethod('POST')) {
                $rules = ['start' => 'required_with:end|date_format:H:i', 'end' => 'required_with:start|date_format:H:i|after:start',
                    'days' => 'array|min:1|max:7', 'days.*' => 'integer|distinct|between:0,6', 'direct' => 'in:Comercial,CX,Relacionamento',
                    'enabled' => 'boolean', 'projectInfo' => 'boolean', 'escalate' => 'boolean'];
                foreach (['client', 'welcome', 'away', 'handoff', 'fallback'] as $key) {
                    $rules[$key] = 'sometimes|required|string|max:3000';
                }
                foreach (['categories', 'classes', 'contactClasses', 'replies', 'projects', 'globals'] as $key) {
                    $rules[$key] = 'array|max:200'.(in_array($key, ['categories', 'classes']) ? '|min:1' : '');
                    $rules[$key.'.*'] = 'required|string|distinct|max:1000';
                }
                $flow = $r->validate($rules) + $flow;
                $n->save('leal_atendimento', $flow);
            }

            return array_intersect_key($flow, $defaults) + $defaults;
        });
    }
}
