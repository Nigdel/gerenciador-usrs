<?php

namespace App\Http\Requests;

use App\Models\GestorUser;
use App\Rules\Cpf;
use App\Rules\DominioCorporativoPermitido;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GestorUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * El CPF se guarda siempre en dígitos, sin puntos ni guiones.
     *
     * Es la clave de búsqueda contra Adagio y una unique local, así que el
     * formato tiene que ser uno solo: si se guardara '123.456.789-09' la
     * búsqueda por 12345678909 no lo encontraría y el unique no detectaría que
     * esa misma persona ya está dada de alta con otro formato.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->cpf)) {
            $this->merge(['cpf' => preg_replace('/\D/', '', $this->cpf)]);
        }

        if (is_string($this->email_corporativo)) {
            $this->merge(['email_corporativo' => mb_strtolower(trim($this->email_corporativo))]);
        }
    }

    public function rules(): array
    {
        $gestorUser = $this->route('gestorUser');
        $gestorUserId = $gestorUser instanceof GestorUser ? $gestorUser->id : $gestorUser;

        return [
            'nombre_completo' => ['required', 'string', 'max:255'],
            'cpf' => [
                'required',
                'string',
                'max:20',
                new Cpf,
                Rule::unique('gestor_users', 'cpf')->ignore($gestorUserId),
            ],
            'password_general' => [$gestorUserId ? 'nullable' : 'required', 'string', 'min:8'],
            'telefono_personal' => ['nullable', 'string', 'max:30'],
            'telefono_trabajo' => ['nullable', 'string', 'max:30'],
            'email_personal' => ['nullable', 'email', 'max:255'],
            'email_corporativo' => [
                'nullable', 'email', 'max:255', new DominioCorporativoPermitido,
                Rule::unique('gestor_users', 'email_corporativo')->ignore($gestorUserId),
            ],
            'direccion_particular' => ['nullable', 'string', 'max:255'],
            // La columna es UNIQUE en base de datos pero no estaba validada: editar a un
            // usuario duplicado reventaba con un QueryException en vez de volver al
            // formulario con un error. ignore() deja que guarde su propio login.
            'usuario' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('gestor_users', 'usuario')->ignore($gestorUserId),
            ],
            'empresa' => ['required', 'string', 'max:255'],
            'subsistemas' => [$gestorUserId ? 'nullable' : 'required', 'array', 'min:1'],
            'subsistemas.*' => [
                'string',
                Rule::exists('subsystems', 'slug')->where(fn ($query) => $query->where('activo', true)),
            ],
            'subsystem_config' => ['nullable', 'array'],
            'subsystem_config.chatwoot.teams' => ['nullable', 'array'],
            'subsystem_config.chatwoot.teams.*' => ['integer', 'min:1'],
        ];
    }

    public function attributes(): array
    {
        return [
            'nombre_completo' => 'nome completo',
            'cpf' => 'CPF',
            'password_general' => 'senha padrão',
            'telefono_personal' => 'telefone pessoal',
            'telefono_trabajo' => 'telefone corporativo',
            'email_personal' => 'e-mail pessoal',
            'email_corporativo' => 'e-mail corporativo',
            'direccion_particular' => 'endereço particular',
            'usuario' => 'usuário',
            'empresa' => 'empresa',
            'subsistemas' => 'subsistemas',
            'subsistemas.*' => 'subsistema',
            'subsystem_config.chatwoot.teams' => 'equipes do Chatwoot',
            'subsystem_config.chatwoot.teams.*' => 'equipe do Chatwoot',
        ];
    }
}
