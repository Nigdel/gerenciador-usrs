<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UploadCartorialDocumentoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * El vencimiento puede llegar como `data_vencimento` (el nombre con el
     * que se envía a Adagio) o como `data_vencimiento` (el de la columna
     * local); internamente se valida y se guarda siempre como
     * `data_vencimiento`.
     */
    protected function prepareForValidation(): void
    {
        if ($this->input('data_vencimiento') === null && $this->input('data_vencimento') !== null) {
            $this->merge(['data_vencimiento' => $this->input('data_vencimento')]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'tipo' => [
                'required',
                'integer',
                Rule::in(array_keys((array) config('cartorial_tipos_documento', []))),
            ],
            // `mimes` comprueba el MIME real del archivo, no solo el nombre,
            // igual que en la subida del PDF firmado del termo.
            'archivo' => [
                'required',
                'file',
                'mimes:pdf,jpg,jpeg,png',
                'max:'.(int) config('termos.max_pdf_kb', 10240),
            ],
            'data_vencimiento' => ['nullable', 'date'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'tipo' => 'Tipo de documento',
            'archivo' => 'Arquivo',
            'data_vencimiento' => 'Data de vencimento',
        ];
    }
}
