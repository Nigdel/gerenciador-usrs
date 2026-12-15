<?php

namespace App\Enums;

/**
 * Motivos de suspensión del gestor (solo para /api/usuarios/suspender-gestor).
 *
 * Se persiste como entero en `gestor_users.motivo_suspension_gestor`.
 */
enum MotivoSuspensionGestor: int
{
    case Atestado = 1;

    case Ferias = 2;

    case Afastamento = 3;

    case Desligamento = 4;

    public function etiqueta(): string
    {
        return match ($this) {
            self::Atestado => 'Atestado',
            self::Ferias => 'Férias',
            self::Afastamento => 'Afastamento',
            self::Desligamento => 'Desligamento',
        };
    }
}
