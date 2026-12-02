<?php

namespace App\Enums;

enum CartorialDocumentoEstado: string
{
    case Pendiente = 'pendiente';
    case Enviado = 'enviado';
    case Error = 'error';
}
