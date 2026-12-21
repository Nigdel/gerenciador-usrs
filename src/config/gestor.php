<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Dominios corporativos permitidos
    |--------------------------------------------------------------------------
    |
    | El email_corporativo de un gestor-user solo puede pertenecer a uno de
    | estos dominios. Por defecto, los dos dominios institucionales del
    | grupo (los mismos que resuelve DominioCorporativo por entidad).
    | Separados por comas en GESTOR_DOMINIOS_CORPORATIVOS.
    |
    */
    'dominios_corporativos_permitidos' => array_values(array_filter(array_map(
        static fn (string $dominio): string => mb_strtolower(trim($dominio)),
        explode(',', (string) env('GESTOR_DOMINIOS_CORPORATIVOS', 'klios.com.br,federalst.com.br')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Fallback al email pessoal na criação de contas
    |--------------------------------------------------------------------------
    |
    | false (default): sem email corporativo determinado, os subsistemas que
    | precisam de um endereço entram em erro com mensagem clara e não usam
    | o email pessoal. true restaura o comportamento herdado da transição.
    |
    */
    'email_fallback_pessoal' => filter_var(env('GESTOR_EMAIL_FALLBACK_PESSOAL', false), FILTER_VALIDATE_BOOLEAN),
];
