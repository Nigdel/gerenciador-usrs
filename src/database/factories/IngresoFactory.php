<?php

namespace Database\Factories;

use App\Enums\IngresoStatus;
use App\Models\GestorUser;
use App\Models\Ingreso;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Ingreso>
 */
class IngresoFactory extends Factory
{
    protected $model = Ingreso::class;

    public function definition(): array
    {
        return [
            'candidatura_id' => 'ATS-'.fake()->unique()->numerify('####'),
            'gestor_user_id' => GestorUser::factory(),
            'provisioning_operation_id' => null,
            'glpi_ticket_id' => null,
            'estado' => IngresoStatus::TicketPendiente,
            'error' => null,
            'documentos' => [
                [
                    'tipo' => 'contrato',
                    'nombre' => 'contrato.pdf',
                    'tamano' => 12345,
                    'sha256' => fake()->sha256(),
                ],
            ],
        ];
    }

    public function ticketCreado(string $ticketId = '100'): static
    {
        return $this->state(fn () => [
            'estado' => IngresoStatus::TicketCreado,
            'glpi_ticket_id' => $ticketId,
        ]);
    }
}
