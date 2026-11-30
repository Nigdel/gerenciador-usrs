<?php

namespace App\Http\Resources;

use App\Models\Ingreso;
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
        $ingreso->loadMissing('provisioningOperation');

        return [
            'uuid' => $ingreso->uuid,
            'candidatura_id' => $ingreso->candidatura_id,
            'gestor_user_id' => $ingreso->gestor_user_id,
            'operacion_id' => $ingreso->provisioningOperation?->uuid,
            'glpi_ticket_id' => $ingreso->glpi_ticket_id,
            'estado' => $ingreso->estado->value,
            'estado_ticket' => $ingreso->estado->value,
            'error' => $ingreso->error,
            'documentos' => $ingreso->documentos ?? [],
            'created_at' => $ingreso->created_at?->toISOString(),
            'updated_at' => $ingreso->updated_at?->toISOString(),
        ];
    }
}
