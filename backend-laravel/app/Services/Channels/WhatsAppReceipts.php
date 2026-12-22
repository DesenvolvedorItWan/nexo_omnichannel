<?php

namespace App\Services\Channels;

use App\Services\Nexo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class WhatsAppReceipts
{
    public function delivery(Nexo $n, string $line, array $e): void
    {
        $id = $e['id'] ?? null;
        $status = ['sent' => [1, 'Enviada'], 'failed' => [2, 'Falhou'], 'delivered' => [3, 'Entregue'], 'read' => [4, 'Lida']][$e['status'] ?? ''] ?? null;
        if (! $status || ! $id) {
            return;
        }
        Cache::lock('meta:receipt:'.Delivery::receiptKey($n, $line, $id), 15)->block(3, function () use ($n, $line, $id, $status, $e) {
            DB::transaction(function () use ($n, $line, $id, $status, $e) {
                $where = ['linha' => $line, 'mensagem' => $id];
                if ($status[0] > (int) $n->table('meta_entrega')->where($where)->value('nivel')) {
                    $n->put('meta_entrega', $where, ['nivel' => $status[0], 'estado' => $status[1], 'motivo' => $e['errors'][0]['title'] ?? null]);
                    Delivery::receipt($n, $line, $id, MessageStatus::receipt($status[0]), $e);
                    $n->table('painel_envios')->where('numero', $line)->whereIn('id', $n->table('meta_tentativa')->select('envio')->where('mensagem', $id))->whereNotIn('status', ['cancelado', 'bloqueado'])->update(['status' => $status[1]]);
                }
                $p = $e['pricing'] ?? null;
                if ($status[0] >= 3 && $p) {
                    $key = ['line' => $line, 'mid' => $id];
                    $price = ['category' => strtolower($p['category'] ?? '')];
                    if (isset($p['billable'])) {
                        $price['billable'] = (int) $p['billable'];
                    } elseif (($p['type'] ?? '') === 'regular' || str_starts_with($p['type'] ?? '', 'free_')) {
                        $price['billable'] = (int) ($p['type'] === 'regular');
                    }
                    $n->put('nx_meta_price', $key, $price);
                }
            });
        });
    }
}
