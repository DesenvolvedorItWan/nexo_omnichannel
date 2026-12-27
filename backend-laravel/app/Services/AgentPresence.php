<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AgentPresence
{
    public function __construct(private Nexo $n) {}

    public function types(): array
    {
        return $this->n->settings('nx_break_types', ['Intervalo', 'Almoço', 'Treinamento']);
    }

    private function lock(string $id): void
    {
        DB::table('nexo_auth_users')->where('id', $id)->lockForUpdate()->firstOrFail();
    }

    public function state(string $id): array
    {
        $p = $this->n->table('wa_presenca')->where('user_id', $id)->first();

        return self::snapshot($p, $this->n->settings('nx_block_'.$id));
    }

    public static function snapshot(?object $p, array $block): array
    {
        $live = $p && strtotime($p->visto_em) > now()->timestamp - 90;
        if (($block['until'] ?? 0) > now()->timestamp) {
            return $block + ['live' => $live];
        }

        return ['status' => ! $live ? 'offline' : ($p->disponivel ? 'online' : 'unavailable'), 'live' => $live];
    }

    public function beat(string $id): array
    {
        return DB::transaction(function () use ($id) {
            $this->lock($id);
            $this->n->table('wa_presenca')->where('user_id', $id)->update(['visto_em' => Nexo::now()]);
            $old = $this->n->settings('nx_block_'.$id);
            if ($old && $old['until'] <= now()->timestamp) {
                $this->n->save('nx_block_'.$id, []);
                $this->record($id, 'system', 'expired', $old);
                (new Distribution($this->n))->schedule();
            }

            return $this->state($id);
        }, 3);
    }

    private function record(string $id, string $actor, string $action, array $data): void
    {
        $this->n->save(Nexo::id('nx_presence_log'), compact('id', 'actor', 'action', 'data') + ['at' => Nexo::now()]);
    }

    public function change(Request $r, object $actor): array
    {
        $v = $r->validate(['action' => 'sometimes|in:pause,resume,suspend,release,types', 'disponivel' => 'required_without:action|boolean', 'target' => 'required_if:action,suspend,release|string|max:180', 'reason' => 'required_if:action,pause,suspend|string|max:250', 'minutes' => 'required_if:action,pause,suspend|integer|min:1|max:10080', 'type' => 'required_if:action,pause|string|max:60', 'types' => 'required_if:action,types|array|list|min:1|max:30', 'types.*' => 'required|string|distinct:ignore_case|max:60']);
        $action = $v['action'] ?? 'availability';
        $manager = in_array($action, ['suspend', 'release']);
        $id = $manager ? $v['target'] : $actor->id;
        $n = $this->n;

        return DB::transaction(function () use ($actor, $id, $n, $manager, $action, $v) {
            DB::table('nexo_rede_unidades')->where('id', $n->unit)->lockForUpdate()->firstOrFail();
            if ($action === 'types') {
                abort_unless($actor->dono, 403);
                $n->save('nx_break_types', $v['types']);
                $this->record($id, $actor->id, $action, $v);

                return ['ok' => true];
            }
            if ($manager) {
                abort_unless($id !== $actor->id && $n->grants($id)->contains('painel_agente') && ! $n->grants($id)->contains('painel_supervisor'), 403);
                if (! $actor->dono) {
                    $d = new Distribution($n);
                    $mine = $d->policy($actor->id);
                    $their = $d->policy($id);
                    $services = fn ($uid) => $n->table('wa_setor_membros')->where('user_id', $uid)->pluck('setor_id');
                    $scope = $services($actor->id);
                    if (! empty($mine['services'])) {
                        $scope = $scope->intersect($mine['services']);
                    }
                    $target = $services($id);
                    abort_unless($n->grants($actor->id)->contains('painel_supervisor') && $target->isNotEmpty() && $target->diff($scope)->isEmpty() && (! $mine['accounts'] || ($their['accounts'] && ! array_diff($their['accounts'], $mine['accounts']))) && (empty($their['supervisor']) || $their['supervisor'] === $actor->id), 403);
                }
            }
            $this->lock($id);
            $old = $this->state($id);
            if (! $manager) {
                abort_if($old['status'] === 'suspended', 403, 'Suspensão ativa. Procure a supervisão.');
            }
            $block = [];
            if (in_array($action, ['pause', 'suspend'])) {
                if (! $manager) {
                    abort_unless(in_array($v['type'], $this->types(), true) && $old['status'] === 'online', 409, 'Entre online e escolha um tipo de pausa válido.');
                }
                $block = ['status' => $manager ? 'suspended' : 'paused', 'author' => $actor->id, 'reason' => $v['reason'], 'type' => $v['type'] ?? null, 'until' => now()->addMinutes((int) $v['minutes'])->timestamp];
            } elseif ($manager) {
                abort_unless($old['status'] === 'suspended', 409);
            }
            if (! $manager) {
                $n->put('wa_presenca', ['user_id' => $id], ['visto_em' => Nexo::now(), 'disponivel' => (int) ($action === 'availability' ? $v['disponivel'] : true)]);
            }
            $n->save('nx_block_'.$id, $block);
            $this->record($id, $actor->id, $action, ['before' => $old, 'after' => $this->state($id)]);
            if ($this->state($id)['status'] === 'online') {
                (new Distribution($n))->schedule();
            }

            return ['ok' => true, 'presence' => $this->state($id)];
        }, 3);
    }
}
