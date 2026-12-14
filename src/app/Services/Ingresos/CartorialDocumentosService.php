<?php

namespace App\Services\Ingresos;

use App\Enums\CartorialDocumentoEstado;
use App\Jobs\EnviarDocumentoCartorialJob;
use App\Models\CartorialDocumento;
use App\Models\UserSubsystemAccount;

/**
 * Puente entre el manifiesto del zip y el envío de documentos al Cartorial.
 *
 * El manifiesto que devuelve IngresoCandidaturaService no es el mismo formato
 * que viaja en la operación ni el que consume el job: aquí se traduce y se
 * centraliza el encolado para que el alta y el reenvío manual compartan la
 * misma lógica (y la misma deduplicación).
 */
class CartorialDocumentosService
{
    /**
     * Reduce el manifiesto a lo que se guarda en la operación: tipo, archivo
     * almacenado y vencimiento. Los documentos sin `tipo_id` quedan fuera
     * porque todavía no se sabe en qué tipo del Cartorial encajan.
     *
     * @param  array<int, array<string, mixed>>  $documentos
     * @return array<int, array{tipo: int, archivo_path: string, data_vencimiento: ?string}>
     */
    public function desdeManifiesto(array $documentos): array
    {
        $resultado = [];

        foreach ($documentos as $documento) {
            $tipo = $documento['tipo_id'] ?? null;
            $archivoPath = $documento['archivo_path'] ?? null;

            if (! is_int($tipo) || ! is_string($archivoPath) || $archivoPath === '') {
                continue;
            }

            $resultado[] = [
                'tipo' => $tipo,
                'archivo_path' => $archivoPath,
                'data_vencimiento' => $documento['data_vencimiento'] ?? null,
            ];
        }

        return $resultado;
    }

    /**
     * Crea (o reutiliza) un registro por documento y encola su envío.
     *
     * Reenviar es seguro: la clave es cuenta + tipo + archivo, así que un
     * reintento no duplica filas ni vuelve a enviar lo que ya está `enviado`.
     * Los documentos en `error` vuelven a `pendiente` para que el job los
     * reintente; los `pendiente` se dejan como están salvo que se fuerce.
     *
     * @param  array<int, array{tipo?: mixed, archivo_path?: mixed, data_vencimiento?: mixed}>  $documentos
     * @return array{creados: int, encolados: int, omitidos: int}
     */
    public function encolar(UserSubsystemAccount $cuenta, array $documentos, bool $forzar = false): array
    {
        $creados = 0;
        $encolados = 0;
        $omitidos = 0;

        foreach ($documentos as $documento) {
            $tipo = $documento['tipo'] ?? null;
            $archivoPath = $documento['archivo_path'] ?? null;

            if (! is_int($tipo) || ! is_string($archivoPath) || $archivoPath === '') {
                $omitidos++;

                continue;
            }

            $registro = CartorialDocumento::query()->firstOrCreate(
                [
                    'user_subsystem_account_id' => $cuenta->id,
                    'tipo' => $tipo,
                    'archivo_path' => $archivoPath,
                ],
                [
                    'data_vencimiento' => $documento['data_vencimiento'] ?? null,
                    'estado' => CartorialDocumentoEstado::Pendiente,
                    'intentos' => 0,
                ],
            );

            if ($registro->wasRecentlyCreated) {
                $creados++;
            } elseif ($registro->estado === CartorialDocumentoEstado::Enviado) {
                $omitidos++;

                continue;
            } elseif ($registro->estado === CartorialDocumentoEstado::Pendiente && ! $forzar) {
                // Ya está en la cola: volver a encolarlo solo agregaría ruido.
                $omitidos++;

                continue;
            } else {
                $registro->forceFill(['estado' => CartorialDocumentoEstado::Pendiente])->save();
            }

            EnviarDocumentoCartorialJob::dispatch($registro->id);
            $encolados++;
        }

        return [
            'creados' => $creados,
            'encolados' => $encolados,
            'omitidos' => $omitidos,
        ];
    }
}
