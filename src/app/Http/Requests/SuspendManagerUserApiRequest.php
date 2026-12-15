<?php

namespace App\Http\Requests;

use App\Enums\ApiAbility;
use App\Enums\MotivoSuspensionGestor;
use App\Rules\Cpf;
use Illuminate\Foundation\Http\FormRequest;

class SuspendManagerUserApiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->tokenCan(ApiAbility::Suspender->value) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->cpf)) {
            $this->merge(['cpf' => preg_replace('/\D/', '', $this->cpf)]);
        }
    }

    public function rules(): array
    {
        $fechaFin = [
            'sometimes',
            'nullable',
            'date',
            'after_or_equal:today',
        ];

        if ($this->filled('inicio_suspension')) {
            $fechaFin[] = 'after_or_equal:inicio_suspension';
        }

        return [
            'cpf' => ['required', 'string', 'max:20', new Cpf],
            'motivo_suspension' => ['required', 'integer', 'in:'.implode(',', array_map(fn ($c) => $c->value, MotivoSuspensionGestor::cases()))],
            'inicio_suspension' => ['sometimes', 'date'],
            'fin_suspension' => $fechaFin,
        ];
    }
}
