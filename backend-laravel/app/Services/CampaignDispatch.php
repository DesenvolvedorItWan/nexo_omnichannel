<?php

namespace App\Services;

use App\Jobs\SendCampaign;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PDOException;

final class CampaignDispatch
{
    const ACTIVE = ['agendado', 'enfileirado', 'processando'];

    const LEASE = 86400;

    const PROCESS = 180;

    // Only for SQL work that has not crossed the provider boundary.
    public static function beforeSend(callable $work): mixed
    {
        for ($i = 0; ; $i++) {
            try {
                return DB::transaction($work);
            } catch (PDOException $e) {
                if (DB::transactionLevel() !== 0 || $i >= 3 || ! ((string) $e->getCode() === '40001' || ($e->errorInfo[0] ?? null) === '40001' || (int) ($e->errorInfo[1] ?? 0) === 1205)) {
                    throw $e;
                }
                Log::warning('nexo.campaign.sql_retry', ['retry' => $i + 1]);
                usleep((50000 << $i) + random_int(0, 25000));
            }
        }
    }

    public static function pump(): int
    {
        if (! config('nexo.dispatch') || ! config('nexo.campaigns')) {
            return 0;
        }
        $limit = (int) config('nexo.campaign_queue_limit', 200);
        if ($limit < 1) {
            return 0;
        }
        $space = min(250, $limit - Queue::size('campaigns'));
        if ($space < 1) {
            return 0;
        }
        $rows = DB::table('nexo_painel_envios as e')
            ->join('nexo_marketing_batches as b', fn ($j) => $j->on('b.scope_id', '=', 'e.scope_id')->on('b.id', '=', 'e.lote'))
            ->where('b.state', 'agendada')->whereNotNull('b.approved_by')->where('e.status', 'agendado')
            ->whereNotExists(fn ($a) => $a->selectRaw('1')->from('nexo_send_attempts as t')->whereColumn('t.scope_id', 'e.scope_id')->whereColumn('t.local_id', 'e.id')->where('t.kind', 'template'))
            ->whereNotExists(fn ($a) => $a->selectRaw('1')->from('nexo_meta_tentativa as m')->whereColumn('m.scope_id', 'e.scope_id')->whereColumn('m.envio', 'e.id'))
            ->whereNotExists(fn ($a) => $a->selectRaw('1')->from('nexo_campaign_sends as s')->whereColumn('s.scope_id', 'e.scope_id')->whereColumn('s.send_id', 'e.id'))
            ->where('e.id', 'like', 'hsm[_]%')
            ->where('e.data', '<=', Nexo::now())->where(fn ($q) => $q->whereNull('e.lease_until')->orWhere('e.lease_until', '<=', now()->timestamp))
            ->orderBy('e.data')->orderBy('e.scope_id')->orderBy('e.id')->limit($space)->get(['e.id', 'e.scope_id', 'e.lote']);
        $count = 0;
        foreach ($rows as $row) {
            $n = new Nexo($row->scope_id);
            $token = (string) Str::uuid();
            $item = $n->table('painel_envios')->where('id', $row->id);
            // Short reservation covers a lost enqueue, long lease covers a live backlog.
            $reserved = self::beforeSend(function () use ($n, $row, $item, $token) {
                $batch = $n->table('marketing_batches')->where('id', $row->lote)->sharedLock()->first();
                if ($batch?->state !== 'agendada' || ! $batch->approved_by) {
                    return false;
                }

                return (clone $item)->where('lote', $row->lote)->where('status', 'agendado')->where('data', '<=', Nexo::now())
                    ->where(fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', now()->timestamp))
                    ->update(['status' => 'enfileirado', 'queue_token' => $token, 'lease_until' => now()->timestamp + 120]);
            });
            if (! $reserved) {
                continue;
            }
            try {
                SendCampaign::dispatch($n->unit, $row->id, $token)->onQueue('campaigns');
            } catch (\Throwable $error) {
                // Even if the broker accepted the job, the old token cannot claim again.
                $released = self::beforeSend(fn () => (clone $item)->where(['status' => 'enfileirado', 'queue_token' => $token])
                    ->update(['status' => 'agendado', 'queue_token' => null, 'lease_until' => null]));
                Log::error('nexo.campaign.enqueue_failed', ['released' => $released, 'exception' => $error::class]);
                break;
            }
            $item->where(['status' => 'enfileirado', 'queue_token' => $token])->update(['lease_until' => now()->timestamp + self::LEASE]);
            $count++;
        }

        return $count;
    }

    public static function state(Nexo $n, string $id, string $state, ?int $until = null): void
    {
        $n->table('painel_envios')->where('id', $id)->update(['status' => $state, 'queue_token' => null, 'lease_until' => $until]);
    }

    // Called under the item lock, after the attempt has been persisted.
    public static function settle(Nexo $n, object $item, ?object $attempt): void
    {
        $external = $attempt?->external_message_id;
        $status = $attempt?->status;
        $marker = $n->table('meta_tentativa')->where('envio', $item->id)->first();
        $state = 'revisar';
        if ($attempt && $attempt->channel_id === $item->numero && $attempt->channel_type === 'whatsapp') {
            if ($external && (! $marker?->mensagem || $marker->mensagem === $external)) {
                // A receipt may have arrived before the provider returned its ID.
                $level = (int) $n->table('meta_entrega')->where(['linha' => $item->numero, 'mensagem' => $external])->lockForUpdate()->value('nivel');
                if ($level > (['sent' => 1, 'failed' => 2, 'delivered' => 3, 'read' => 4][$status] ?? 4) && $level <= 4) {
                    $status = Channels\MessageStatus::receipt($level)->value;
                    $n->table('send_attempts')->where(['kind' => 'template', 'local_id' => $item->id])->update(['status' => $status, 'reason' => $status === 'failed' ? 'Falha de entrega informada pela Meta.' : null, 'updated_at' => DB::raw('GETUTCDATE()')]);
                }
                $state = match ($status) {
                    'sent' => 'Enviada','delivered' => 'Entregue','read' => 'Lida','failed' => 'Falhou',default => 'revisar'
                };
                if ($state !== 'revisar') {
                    if (! $marker) {
                        $n->add('meta_tentativa', ['envio' => $item->id, 'inicio' => now()->getTimestampMs(), 'despachado' => 1, 'mensagem' => $external]);
                    } else {
                        $n->table('meta_tentativa')->where('envio', $item->id)->update(['mensagem' => $external]);
                    }
                    $receipt = $n->table('marketing_receipts')->where('message', $external)->first();
                    if (! $receipt) {
                        $phone = $n->table('marketing_targets')->where(['batch' => $item->lote, 'contact' => $item->contato])->value('phone');
                        if ($phone) {
                            $n->add('marketing_receipts', ['message' => $external, 'batch' => $item->lote, 'contact' => $item->contato, 'number' => $item->numero, 'phone' => $phone]);
                        } else {
                            $state = 'revisar';
                        }
                    } elseif ($receipt->batch !== $item->lote || $receipt->contact !== $item->contato || $receipt->number !== $item->numero) {
                        $state = 'revisar';
                    }
                }
            } elseif ($status === 'blocked' && ! $marker?->mensagem && ! $external) {
                $state = 'bloqueado';
            }
        }
        if ($status === 'queued') {
            $n->table('send_attempts')->where(['kind' => 'template', 'local_id' => $item->id, 'status' => 'queued'])->update(['status' => 'failed', 'reason' => 'Resultado incerto. Conferir no provedor.', 'updated_at' => DB::raw('GETUTCDATE()')]);
        }
        self::state($n, $item->id, $state);
    }

    public static function repair(Nexo $n, string $id, bool $interrupted = false, ?string $token = null): bool
    {
        return self::beforeSend(function () use ($n, $id, $interrupted, $token) {
            $query = $n->table('painel_envios')->where('id', $id);
            $batchId = (clone $query)->value('lote');
            $batch = $n->table('marketing_batches')->where('id', $batchId)->sharedLock()->first();
            $item = $query->lockForUpdate()->first();
            if (! $item || $item->lote !== $batchId || ! str_starts_with($id, 'hsm_') || ! in_array($item->status, self::ACTIVE, true)) {
                return false;
            }
            if ($interrupted && $item->queue_token !== $token) {
                return false;
            }
            $attempt = $n->table('send_attempts')->where(['kind' => 'template', 'local_id' => $id])->first();
            $now = now()->timestamp;
            $invalidLease = $item->lease_until > $now + match ($item->status) {
                'processando' => self::PROCESS,
                'agendado' => 60,
                default => self::LEASE,
            };
            $expired = ($item->lease_until ?? 0) <= $now || $invalidLease;
            if ($item->status === 'processando' && ! $interrupted && ! $expired && (! $attempt || $attempt->status === 'queued')) {
                return false;
            }
            if ($attempt || $item->status === 'processando' || $n->table('meta_tentativa')->where('envio', $id)->exists() || $n->table('campaign_sends')->where('send_id', $id)->exists()) {
                self::settle($n, $item, $attempt);
            } elseif ($interrupted) {
                self::state($n, $id, 'revisar');
            } elseif (! $batch || ! in_array($batch->state, ['agendada', 'pausada'], true) || ! $batch->approved_by) {
                self::state($n, $id, $batch?->state === 'cancelada' ? 'cancelado' : 'revisar');
            } elseif ($item->status === 'agendado' && $invalidLease) {
                self::state($n, $id, 'agendado');
            } elseif ($item->status === 'enfileirado' && ($expired || ! $item->queue_token || $batch->state === 'pausada')) {
                self::state($n, $id, 'agendado');
            } else {
                return false;
            }

            return true;
        });
    }

    public static function reconcile(): int
    {
        $count = 0;
        $query = DB::table('nexo_painel_envios as e')->where('e.id', 'like', 'hsm[_]%')->whereIn('e.status', self::ACTIVE)
            ->where(function ($q) {
                $q->where(fn ($a) => $a->whereIn('e.status', ['processando', 'enfileirado'])->where(fn ($b) => $b->whereNull('e.lease_until')->orWhere('e.lease_until', '<=', now()->timestamp)))
                    ->orWhere('e.lease_until', '>', now()->timestamp + self::LEASE)
                    ->orWhere(fn ($a) => $a->where('e.status', 'processando')->where('e.lease_until', '>', now()->timestamp + self::PROCESS))
                    ->orWhere(fn ($a) => $a->where('e.status', 'agendado')->where('e.lease_until', '>', now()->timestamp + 60))
                    ->orWhere(fn ($a) => $a->where('e.status', 'enfileirado')->whereNull('e.queue_token'))
                    ->orWhereNotExists(fn ($a) => $a->selectRaw('1')->from('nexo_marketing_batches as b')->whereColumn('b.scope_id', 'e.scope_id')->whereColumn('b.id', 'e.lote')->whereIn('b.state', ['agendada', 'pausada'])->whereNotNull('b.approved_by'))
                    ->orWhereExists(fn ($a) => $a->selectRaw('1')->from('nexo_send_attempts as t')->whereColumn('t.scope_id', 'e.scope_id')->whereColumn('t.local_id', 'e.id')->where('t.kind', 'template')->where(fn ($b) => $b->where('e.status', '<>', 'processando')->orWhere('t.status', '<>', 'queued')));
                foreach (['meta_tentativa' => 'envio', 'campaign_sends' => 'send_id'] as $table => $col) {
                    $q->orWhere(fn ($a) => $a->where('e.status', '<>', 'processando')->whereExists(fn ($b) => $b->selectRaw('1')->from('nexo_'.$table.' as r')->whereColumn('r.scope_id', 'e.scope_id')->whereColumn('r.'.$col, 'e.id')));
                }
            })->orderBy('e.scope_id')->orderBy('e.id');
        $checked = $pages = $errors = 0;
        $last = null;
        do {
            $page = clone $query;
            if ($last) {
                $page->where(fn ($q) => $q->where('e.scope_id', '>', $last->scope_id)
                    ->orWhere(fn ($q) => $q->where('e.scope_id', $last->scope_id)->where('e.id', '>', $last->id)));
            }
            // SQL Server may choose this scan as a deadlock victim while a worker settles.
            // Retry only the read. Repairs and provider calls are outside this transaction.
            $rows = self::beforeSend(fn () => (clone $page)->limit(100)->get(['e.scope_id', 'e.id']));
            $last = $rows->last();
            $checked += $rows->count();
            $pages += (int) $rows->isNotEmpty();
            foreach ($rows as $row) {
                try {
                    $count += (int) self::repair(new Nexo($row->scope_id), $row->id);
                } catch (\Throwable $e) {
                    $errors++;
                    Log::error('nexo.campaign.repair_failed', ['exception' => $e::class, 'trace' => hash('sha256', $row->scope_id.':'.$row->id)]);
                }
            }
        } while ($rows->count() === 100);
        Log::info('nexo.campaign.reconciled', ['checked' => $checked, 'pages' => $pages, 'corrected' => $count, 'errors' => $errors]);
        if ($errors) {
            throw new \RuntimeException('Falha ao reconciliar envios: '.$errors);
        }

        return $count;
    }
}
