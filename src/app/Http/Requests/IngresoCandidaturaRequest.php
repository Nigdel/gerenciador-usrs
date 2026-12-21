<?php

namespace App\Http\Requests;

use App\Enums\ApiAbility;
use App\Rules\Cpf;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use ZipArchive;

class IngresoCandidaturaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->tokenCan(ApiAbility::RegistrarIngreso->value) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $this->mergeCandidaturaDesdeZip();
        $this->normalizarCpf();
        $this->normalizarCartorial();
        $this->normalizarSubsistemas();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxKb = (int) ceil(config('ingresos.max_zip_bytes', 100 * 1024 * 1024) / 1024);
        $tieneDocumentos = is_array($this->input('documentos')) && count($this->input('documentos')) > 0;

        return [
            'archivo' => ['required', 'file', 'mimes:zip', 'max:'.$maxKb],
            'candidatura' => ['required', 'array'],
            'candidatura.id' => ['required', 'string', 'max:255'],
            'candidatura.puesto' => ['required', 'string', 'max:255'],
            'candidatura.finalizada_at' => ['nullable', 'string', 'max:64'],
            'candidatura.observaciones' => ['nullable', 'string'],
            'candidato' => ['required', 'array'],
            'candidato.cpf' => ['required', 'string', 'max:20', new Cpf],
            'candidato.nombre_completo' => ['required', 'string', 'max:255'],
            'candidato.email_personal' => ['nullable', 'email', 'max:255'],
            'candidato.telefono_personal' => ['nullable', 'string', 'max:30'],
            'candidato.telefono_trabajo' => ['nullable', 'string', 'max:30'],
            'candidato.direccion_particular' => ['nullable', 'string', 'max:255'],
            'empresa' => ['required', 'array'],
            'empresa.nombre' => ['required', 'string', 'max:255'],
            'empresa.entidad' => ['required', 'string', Rule::in(['klios', 'federal'])],
            'subsistemas' => ['nullable', 'array'],
            'subsistemas.*' => ['array'],
            'subsistemas.*.slug' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'subsistemas.*.nome' => ['nullable', 'string', 'max:255'],
            'documentos' => ['present', 'array'],
            'documentos.*.tipo' => ['required', 'string', 'max:100'],
            'documentos.*.tipo_id' => ['nullable', 'integer'],
            'documentos.*.tipo_codigo' => ['nullable', 'string', 'max:100'],
            'documentos.*.tipo_nome' => ['nullable', 'string', 'max:255'],
            'documentos.*.archivo' => ['required', 'string', 'max:500'],
            'documentos.*.sha256' => ['required', 'string', 'regex:/\A[a-fA-F0-9]{64}\z/'],
            'documentos.*.data_vencimiento' => ['nullable', 'date'],
            'cartorial' => [$tieneDocumentos ? 'required' : 'nullable', 'array'],
            'cartorial.operacao' => [$tieneDocumentos ? 'required' : 'nullable', 'string', 'max:100'],
            'cartorial.contratacao' => [$tieneDocumentos ? 'required' : 'nullable', 'date'],
            'cartorial.nome_condutor' => [$tieneDocumentos ? 'required' : 'nullable', 'string', 'max:255'],
            'cartorial.rg_condutor' => [$tieneDocumentos ? 'required' : 'nullable', 'string', 'max:50'],
            'cartorial.cpf_condutor' => [$tieneDocumentos ? 'required' : 'nullable', 'string', 'max:20'],
            'cartorial.nascimento_condutor' => [$tieneDocumentos ? 'required' : 'nullable', 'date'],
            'cartorial.funcao' => [$tieneDocumentos ? 'required' : 'nullable', 'string', 'max:255'],
            'cartorial.uf' => [$tieneDocumentos ? 'required' : 'nullable'],
            'cartorial.celular' => [$tieneDocumentos ? 'required' : 'nullable', 'string', 'max:30'],
            'cartorial.telefone' => [$tieneDocumentos ? 'required' : 'nullable', 'string', 'max:30'],
            'cartorial.email' => ['nullable', 'email', 'max:255'],
            'cartorial.email_empresarial' => ['nullable', 'email', 'max:255'],
            'cartorial.nome_social' => ['nullable', 'string', 'max:255'],
            'cartorial.vinculo' => ['nullable'],
            'cartorial.cnpj' => ['nullable', 'string', 'max:20'],
            'cartorial.colaborador_situacao_empresa' => ['nullable', 'integer'],
        ];
    }

    public function candidaturaPayload(): array
    {
        return $this->validated();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'subsistemas.array' => 'O campo subsistemas deve ser uma lista.',
            'subsistemas.*.array' => 'Cada subsistema deve ser um objeto com o campo slug.',
            'subsistemas.*.slug.required' => 'Cada subsistema deve informar o slug.',
            'subsistemas.*.slug.string' => 'O slug de cada subsistema deve ser um texto.',
            'subsistemas.*.slug.regex' => 'O slug de cada subsistema deve conter apenas letras minúsculas, números, hífen ou sublinhado.',
            'subsistemas.*.nome.string' => 'O nome de cada subsistema deve ser um texto.',
        ];
    }

    private function mergeCandidaturaDesdeZip(): void
    {
        $archivo = $this->file('archivo');
        if (! $archivo || ! $archivo->isValid()) {
            return;
        }

        $zip = new ZipArchive;
        $abierto = $zip->open($archivo->getRealPath());
        if ($abierto !== true) {
            return;
        }

        try {
            $contenido = $zip->getFromName('candidatura.json');
            if ($contenido === false) {
                return;
            }

            $json = json_decode($contenido, true);
            if (! is_array($json)) {
                return;
            }

            $this->merge($json);
        } finally {
            $zip->close();
        }
    }

    private function normalizarCpf(): void
    {
        $candidato = $this->input('candidato');
        if (! is_array($candidato) || ! is_string($candidato['cpf'] ?? null)) {
            return;
        }

        $candidato['cpf'] = preg_replace('/\D/', '', $candidato['cpf']);
        $this->merge(['candidato' => $candidato]);
    }

    /**
     * `operacao` pode chegar como inteiro (é um id do Adagio). A regra espera
     * texto, então o valor é convertido antes de validar.
     */
    private function normalizarCartorial(): void
    {
        $cartorial = $this->input('cartorial');
        if (! is_array($cartorial)) {
            return;
        }

        if (isset($cartorial['operacao']) && is_int($cartorial['operacao'])) {
            $cartorial['operacao'] = (string) $cartorial['operacao'];
        }

        $this->merge(['cartorial' => $cartorial]);
    }

    /**
     * Normaliza los slugs del bloque `subsistemas` (trim, minúsculas) y
     * elimina duplicados conservando el orden de llegada. Los elementos
     * mal formados no se tocan: los rechaza la validación con 422.
     * `nome` es solo informativo; la decisión se toma por `slug`.
     */
    private function normalizarSubsistemas(): void
    {
        $subsistemas = $this->input('subsistemas');
        if (! is_array($subsistemas)) {
            return;
        }

        $normalizados = [];
        $vistos = [];

        foreach ($subsistemas as $item) {
            if (is_array($item) && is_string($item['slug'] ?? null)) {
                $item['slug'] = mb_strtolower(trim($item['slug']));

                if (isset($vistos[$item['slug']])) {
                    continue;
                }

                $vistos[$item['slug']] = true;
            }

            $normalizados[] = $item;
        }

        $this->merge(['subsistemas' => $normalizados]);
    }
}
