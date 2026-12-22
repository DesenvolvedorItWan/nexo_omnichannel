<?php

namespace App\Services\Channels;

enum MessageStatus: string
{
    case Received = 'received';
    case Queued = 'queued';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';
    case Blocked = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::Received => 'Recebida',self::Queued => 'Na fila de envio',self::Sent => 'Enviada',self::Delivered => 'Entregue',
            self::Read => 'Lida',self::Failed => 'Falhou',self::Blocked => 'Bloqueada'
        };
    }

    public static function receipt(int $level): self
    {
        return match ($level) {
            2 => self::Failed,3 => self::Delivered,4 => self::Read,1 => self::Sent, default => throw new \InvalidArgumentException('Confirmação desconhecida.')
        };
    }
}
