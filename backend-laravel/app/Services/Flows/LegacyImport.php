<?php

namespace App\Services\Flows;

use App\Services\Nexo;
use Illuminate\Support\Facades\DB;

final class LegacyImport
{
    public function __construct(private Nexo $n) {}

    public function publish(): string
    {
        $n = $this->n;

        return DB::transaction(function () use ($n) {
            $old = $n->table('flows')->where('code', 'legacy-leal')->lockForUpdate()->first();
            if ($old) {
                return $old->id;
            }
            $f = $n->settings('leal_atendimento');
            $services = $n->table('wa_setores')->pluck('id', 'nome');
            $direct = $f['direct'] ?? 'Relacionamento';
            abort_unless($services->has($direct), 422, 'Cadastre o serviço de destino antes de importar.');
            $nodes = $edges = [];
            $add = function ($id, $type, $config = []) use (&$nodes) {
                $nodes[] = compact('id', 'type', 'config') + ['position' => ['x' => count($nodes) * 260, 'y' => 0]];
            };
            $link = function ($source, $source_port, $target) use (&$edges) {
                $edges[] = compact('source', 'source_port', 'target') + ['id' => 'edge_'.count($edges)];
            };
            $convert = function ($v) use ($f) {
                $v = strtr($v, ['{inicio}' => $f['start'] ?? '08:00', '{fim}' => $f['end'] ?? '18:00']);
                foreach ($f['globals'] ?? [] as $g) {
                    if (str_contains($g, '=')) {
                        [$k,$value] = explode('=', $g, 2);
                        $v = str_replace('{'.trim($k).'}', trim($value), $v);
                    }
                }

                return preg_replace('/\{(\w+)\}/u', '{#$1}', $v);
            };
            $add('start_1', 'start');
            $add('ura_1', 'ura', ['text' => $convert($f['welcome'] ?? 'Como podemos ajudar?'), 'options' => ['1', '2', '3', '4', 'atendimento', 'CX', 'Comercial', 'Relacionamento'], 'retries' => 0]);
            $add('ura_2', 'ura', ['text' => $convert($f['client'] ?? '1 - Boletos 2 - Reclamações 3 - Cadastro 4 - Atendimento'), 'options' => ['1', '2', '3', '4'], 'retries' => 0]);
            $add('msg_1', 'message', ['text' => $convert($f['fallback'] ?? 'Não entendi. Vou encaminhar para atendimento.')]);
            $link('start_1', 'next', 'ura_1');
            $link('msg_1', 'next', 'svc_1');
            foreach ([$direct, 'Comercial', 'CX', 'Relacionamento'] as $i => $name) {
                $add('svc_'.($i + 1), 'handoff', ['service' => $services->get($name, $services[$direct]), 'message' => $convert($f['handoff'] ?? 'Vou encaminhar você para {servico}.'), 'away' => $convert($f['away'] ?? 'Atendimento das {inicio} às {fim}.')]);
            }
            foreach ([1 => ['svc_2', 'svc_2', 'svc_1', 'ura_2', 'svc_1', 'svc_3', 'svc_2', 'svc_4'], 2 => ['svc_4', 'svc_3', 'svc_4', 'svc_4']] as $i => $targets) {
                foreach ($targets as $k => $target) {
                    $link('ura_'.$i, 'option_'.($k + 1), $target);
                }
                $link('ura_'.$i, 'invalid', 'msg_1');
                $link('ura_'.$i, 'timeout', 'svc_1');
            }

            return (new FlowStore($n))->save('console', ['code' => 'legacy-leal', 'name' => 'Atendimento Leal Moreira', 'definition' => compact('nodes', 'edges')], null, 'publish')['id'];
        });
    }
}
