<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * El dominio de un email corporativo tiene que estar en la lista
 * permitida (config/gestor.php). Vacío o sin texto no es asunto de esta
 * regla: lo cubren nullable/email.
 */
class DominioCorporativoPermitido implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $dominio = mb_strtolower(trim(substr(strrchr($value, '@') ?: '', 1)));

        if (! in_array($dominio, config('gestor.dominios_corporativos_permitidos', []), true)) {
            $fail('O domínio do e-mail corporativo não é permitido.');
        }
    }
}
