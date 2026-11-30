<?php

namespace App\Services\Ingresos;

use App\Contracts\DestinoDocumentosInterface;

class NullDestinoDocumentos implements DestinoDocumentosInterface
{
    public function enviar(array $documentos, array $contexto = []): void
    {
        // Implementación nula: la fase cartorial se conectará aquí más adelante.
    }
}
