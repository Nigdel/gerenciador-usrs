<?php

namespace App\Enums;

enum IngresoStatus: string
{
    case Pendiente = 'pendiente';
    case Procesado = 'procesado';
    case TicketPendiente = 'ticket_pendiente';
    case TicketCreado = 'ticket_creado';
    case TicketFallido = 'ticket_fallido';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendente',
            self::Procesado => 'Processado',
            self::TicketPendiente => 'Ticket pendente',
            self::TicketCreado => 'Ticket criado',
            self::TicketFallido => 'Ticket com falha',
        };
    }
}
