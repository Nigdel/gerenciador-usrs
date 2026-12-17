<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Empresas del grupo y su entidad para Adagio.
 *
 * Son seis sociedades, pero para todos los efectos —en particular
 * Adagio— son solo dos entidades: klios y federal. Suporte Soluções
 * Técnicas pertenece a klios.
 *
 * Este catálogo es la fuente del nombre completo y el CNPJ de cada
 * sociedad: se usa para resolver la entidad desde el nombre que trae un
 * documento (el nombre de la empresa en el ingreso, por ejemplo) y para
 * recuperar el nombre completo desde un CNPJ (con o sin puntuación) al
 * generar los termos.
 */
final class EmpresasGrupo
{
    /**
     * @var list<array{nombre: string, cnpj: string, entidad: string, estado: string}>
     */
    private const CATALOGO = [
        ['nombre' => 'FEDERAL RIO VERDE TRANSPORTES E GESTÃO LOG LTDA', 'cnpj' => '47.427.320/0001-96', 'entidad' => 'federal', 'estado' => 'Ativa'],
        ['nombre' => 'FEDERAL SAFETY GESTAO DE RISCOS EM TRANSPORTES LTDA', 'cnpj' => '47.087.034/0001-29', 'entidad' => 'federal', 'estado' => 'Ativa'],
        ['nombre' => 'FEDERAL SOLUÇÕES TÉCNICAS LTDA', 'cnpj' => '12.492.733/0001-70', 'entidad' => 'federal', 'estado' => 'Ativa'],
        ['nombre' => 'KLIOS TRATAMENTO DE DADOS E GESTAO EM TRANSPORTES LTDA', 'cnpj' => '02.608.213/0001-26', 'entidad' => 'klios', 'estado' => 'Ativa'],
        ['nombre' => 'KLIOS TRATAMENTO DE DADOS E SERVIÇOS EM TRANSPORTES LTDA', 'cnpj' => '39.440.170/0001-22', 'entidad' => 'klios', 'estado' => 'Ativa'],
        ['nombre' => 'SUPORTE SOLUÇÕES TÉCNICAS LTDA', 'cnpj' => '58.514.326/0001-17', 'entidad' => 'klios', 'estado' => 'Ativa'],
    ];

    /**
     * Todas las sociedades del grupo, con su CNPJ y su entidad.
     *
     * @return list<array{nombre: string, cnpj: string, entidad: string, estado: string}>
     */
    public static function todas(): array
    {
        return self::CATALOGO;
    }

    /**
     * La entidad (klios|federal) de una empresa por su nombre completo.
     *
     * La comparación es exacta salvo por mayúsculas, acentos y espacios;
     * si el nombre no está en el catálogo, se resuelve por el prefijo
     * (KLIOS → klios, FEDERAL → federal, SUPORTE → klios). Null si el
     * nombre no corresponde a ninguna empresa del grupo.
     */
    public static function entidadPorNombre(string $nombre): ?string
    {
        $normalizado = self::normalizarNombre($nombre);

        if ($normalizado === '') {
            return null;
        }

        foreach (self::CATALOGO as $empresa) {
            if (self::normalizarNombre($empresa['nombre']) === $normalizado) {
                return $empresa['entidad'];
            }
        }

        return match (true) {
            Str::startsWith($normalizado, 'KLIOS') => 'klios',
            Str::startsWith($normalizado, 'FEDERAL') => 'federal',
            Str::startsWith($normalizado, 'SUPORTE') => 'klios',
            default => null,
        };
    }

    /**
     * El nombre completo de la empresa para un CNPJ.
     *
     * Acepta el CNPJ con o sin puntuación (solo se comparan los dígitos).
     * Null si el CNPJ no corresponde a ninguna empresa del grupo.
     */
    public static function nombrePorCnpj(string $cnpj): ?string
    {
        return self::porCnpj($cnpj)['nombre'] ?? null;
    }

    /**
     * La ficha completa de la empresa para un CNPJ (nombre, CNPJ formateado,
     * entidad y estado), con o sin puntuación en la entrada.
     *
     * @return ?array{nombre: string, cnpj: string, entidad: string, estado: string}
     */
    public static function porCnpj(string $cnpj): ?array
    {
        $digitos = preg_replace('/\D/', '', $cnpj) ?? '';

        if ($digitos === '') {
            return null;
        }

        foreach (self::CATALOGO as $empresa) {
            if ((preg_replace('/\D/', '', $empresa['cnpj']) ?? '') === $digitos) {
                return $empresa;
            }
        }

        return null;
    }

    private static function normalizarNombre(string $nombre): string
    {
        $sinEspaciosExtra = preg_replace('/\s+/', ' ', trim($nombre)) ?? trim($nombre);

        return Str::upper(Str::ascii($sinEspaciosExtra));
    }
}
