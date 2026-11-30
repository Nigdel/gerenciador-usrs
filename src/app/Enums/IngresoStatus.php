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
            self::Pendiente => 'Pendiente',
            self::Procesado => 'Procesado',
            self::TicketPendiente => 'Ticket pendiente',
            self::TicketCreado => 'Ticket creado',
            self::TicketFallido => 'Ticket fallido',
        };
    }
}
