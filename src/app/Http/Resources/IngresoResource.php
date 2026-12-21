<?php

namespace App\Http\Resources;

use App\Enums\OperationAccountStatus;
use App\Models\Ingreso;
use App\Models\ProvisioningOperationAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Ingreso */
class IngresoResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Ingreso $ingreso */
        $ingreso = $this->resource;
        $ingreso->loadMissing(['provisioningOperation', 'provisioningOperation.cuentas', 'gestorUser']);

        return [
            'uuid' => $ingreso->uuid,
            'candidatura_id' => $ingreso->candidatura_id,
            'gestor_user_id' => $ingreso->gestor_user_id,
            'operacion_id' => $ingreso->provisioningOperation?->uuid,
            'glpi_ticket_id' => $ingreso->glpi_ticket_id,
            'email_corporativo' => $ingreso->gestorUser?->email_corporativo,
            'estado' => $ingreso->estado->value,
            'estado_ticket' => $ingreso->estado->value,
            'error' => $ingreso->error,
            'documentos' => $ingreso->documentos ?? [],
            'subsistemas' => $this->subsistemas($ingreso),
            'created_at' => $ingreso->created_at?->toISOString(),
            'updated_at' => $ingreso->updated_at?->toISOString(),
        ];
    }

    /**
     * Estado por subsistema pedido. Con bloque del ATS se respeta su orden
     * y el estado sale de la fila de la operación; los ignorados conservan
     * el mensaje guardado. Sin bloque (ingresos heredados) el bloque se
     * deriva de las filas de la operación, como hasta ahora.
     *
     * @return array<int, array{slug: string, estado: string, mensagem: ?string}>
     */
    private function subsistemas(Ingreso $ingreso): array
    {
        $cuentas = $ingreso->provisioningOperation?->cuentas ?? collect();
        $porSlug = [];

        foreach ($cuentas as $cuenta) {
            $porSlug[(string) $cuenta->subsistema] = $cuenta;
        }

        if (! is_array($ingreso->subsistemas)) {
            return $cuentas->map(fn (ProvisioningOperationAccount $cuenta): array => [
                'slug' => (string) $cuenta->subsistema,
                'estado' => $this->estadoTraducido($cuenta->estado),
                'mensagem' => $cuenta->mensaje,
            ])->all();
        }

        $resultado = [];

        foreach ($ingreso->subsistemas as $entrada) {
            $slug = (string) ($entrada['slug'] ?? '');

            if (($entrada['estado'] ?? null) === 'ignorado') {
                $resultado[] = [
                    'slug' => $slug,
                    'estado' => 'ignorado',
                    'mensagem' => (string) ($entrada['mensagem'] ?? 'Subsistema ignorado.'),
                ];

                continue;
            }

            $fila = $porSlug[$slug] ?? null;

            $resultado[] = [
                'slug' => $slug,
                'estado' => $fila instanceof ProvisioningOperationAccount
                    ? $this->estadoTraducido($fila->estado)
                    : 'ignorado',
                'mensagem' => $fila instanceof ProvisioningOperationAccount
                    ? $fila->mensaje
                    : 'Subsistema inativo ou indisponível e ignorado.',
            ];
        }

        return $resultado;
    }

    private function estadoTraducido(OperationAccountStatus $estado): string
    {
        return match ($estado) {
            OperationAccountStatus::Pendiente => 'pendiente',
            OperationAccountStatus::Ok => 'concluído',
            OperationAccountStatus::Error => 'erro',
        };
    }
}
