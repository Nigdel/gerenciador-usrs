<?php

namespace App\Http\Requests;

use App\Enums\MotivoSuspensionGestor;
use Illuminate\Foundation\Http\FormRequest;

class SuspendGestorUserManagerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        $fechaFin = ['sometimes', 'nullable', 'date', 'after_or_equal:today'];

        if ($this->filled('inicio_suspension_gestor')) {
            $fechaFin[] = 'after_or_equal:inicio_suspension_gestor';
        }

        return [
            'motivo_suspension_gestor' => ['required', 'integer', 'in:'.implode(',', array_map(fn ($c) => $c->value, MotivoSuspensionGestor::cases()))],
            'inicio_suspension_gestor' => ['sometimes', 'nullable', 'date'],
            'fin_suspension_gestor' => $fechaFin,
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'motivo_suspension_gestor' => 'motivo da suspensão do gestor',
            'inicio_suspension_gestor' => 'data de início da suspensão',
            'fin_suspension_gestor' => 'data de fim da suspensão',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'fin_suspension_gestor.after_or_equal' => 'A data de fim não pode ser anterior a hoje nem à data de início.',
        ];
    }
}
