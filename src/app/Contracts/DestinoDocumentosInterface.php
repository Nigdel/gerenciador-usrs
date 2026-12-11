<?php

namespace App\Contracts;

interface DestinoDocumentosInterface
{
    /**
     * Punto de extensión para enviar documentos a un destino externo (p. ej. cartorial).
     *
     * @param  array<int, array{tipo: string, tipo_id: ?int, tipo_codigo: string, tipo_nome: string, status_classificacao: string, nombre: string, tamano: int, sha256: string, ruta_temporal: string}>  $documentos
     */
    public function enviar(array $documentos, array $contexto = []): void;
}
