<?php

namespace App\Enums;

enum CartorialDocumentoEstado: string
{
    case Pendiente = 'pendiente';
    case Enviado = 'enviado';
    case Error = 'error';

    /**
     * Rótulo en portugués para la interfaz: los valores internos son los
     * del histórico de envíos y no se muestran tal cual.
     */
    public function etiqueta(): string
    {
        return match ($this) {
            self::Pendiente => 'Pendente',
            self::Enviado => 'Enviado',
            self::Error => 'Erro',
        };
    }
}
