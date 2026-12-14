<?php

namespace App\Services;

use App\Contracts\UsernameAvailabilityInterface;
use App\Exceptions\ProvisioningException;
use App\Models\GestorUser;
use App\Models\Subsystem;
use App\Support\DominioCorporativo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Propone el login/usuario para un usuario nuevo (que não existe en Adagio
 * por CPF), siguiendo la convención nombre.segundoApellido@empresa.com.br y,
 * si está ocupado, nombre.primerApellido@empresa.com.br.
 *
 * La comprobación de disponibilidad (Fase 2.8) consulta **todos** los subsistemas
 * activos que sepan hacerla, no solo el proveedor de identidad: el login es en
 * todos ellos la clave con la que se crea la cuenta (sAMAccountName, UPN,
 * dirección del buzón, name en GLPI, userName en Slack SCIM), así que un login
 * libre en Adagio puede estar ocupado en el buzón de correo y el alta fallaría
 * más tarde, con un error mucho más difícil de entender que este.
 */
class UsernameGeneratorService
{
    /**
     * Cuántos sufijos numéricos se prueban antes de rendirse. Es una salvaguarda
     * contra el bucle infinito, no un límite de diseño: 99 homónimos con el
     * mismo nombre y apellido ya es un caso patológico. La versión anterior
     * además devolvía el último candidato **sin comprobarlo**, de modo que
     * agotados los intentos proponía un login que ya sabíamos ocupado.
     */
    private const MAX_INTENTOS = 100;

    public function __construct(
        private readonly SubsystemServiceRegistry $registry,
    ) {}

    /**
     * @return string Login propuesto, ej: "juan.perez" (sin el dominio de email).
     *
     * @throws ProvisioningException Si no se encuentra ningún login libre tras todos
     *                               los intentos. El alta no se hace a ciegas.
     */
    public function proponer(string $nombreCompleto, string $empresa, ?string $entidad = null): string
    {
        return $this->proponerConAviso($nombreCompleto, $empresa, $entidad)['usuario'];
    }

    /**
     * Propone una dirección de email completa para un usuario nuevo, usando el
     * mismo login validado contra Adagio que devuelve proponerConAviso():
     * nombre.segundoApellido@empresa.com.br y, si está ocupado,
     * nombre.primerApellido@empresa.com.br.
     *
     * No es una simple concatenación: el login ya viene comprobado contra los
     * subsistemas activos que sepan decir si está libre (Adagio incluido), así
     * que el email propuesto es el que el alta intentaría crear de verdad.
     *
     * @return array{email: string, usuario: string, dominio: string, no_verificados: array<int, string>, mensaje: ?string}
     */
    public function proponerEmail(string $nombreCompleto, string $empresa, ?string $entidad = null): array
    {
        $propuesta = $this->proponerConAviso($nombreCompleto, $empresa, $entidad);
        $dominio = $this->resolverDominio($empresa, $entidad);

        return [
            'email' => $propuesta['usuario'].'@'.$dominio,
            'usuario' => $propuesta['usuario'],
            'dominio' => $dominio,
            'no_verificados' => $propuesta['no_verificados'],
            'mensaje' => $propuesta['mensaje'],
        ];
    }

    /**
     * Dominio corporativo derivado del nombre de la empresa. Federal usa el
     * dominio institucional "federalst.com.br"; el resto se normaliza a
     * slug.com.br.
     */
    public function resolverDominio(string $empresa, ?string $entidad = null): string
    {
        return DominioCorporativo::para($empresa, $entidad) ?? 'empresa.com.br';
    }

    /**
     * Igual que proponer(), pero devuelve también qué subsistemas no se pudieron
     * consultar.
     *
     * El llamante (el alta) lo usa para avisar al operador: si el login se eligió
     * sin poder confirmarlo contra algún subsistema, conviene que lo sepa antes
     * de crear la cuenta y no al recibir el error de duplicado.
     *
     * @return array{usuario: string, no_verificados: array<int, string>, mensaje: ?string}
     */
    public function proponerConAviso(string $nombreCompleto, string $empresa, ?string $entidad = null): array
    {
        [$nombre, $apellido1, $apellido2] = $this->descomponerNombre($nombreCompleto);

        $consultas = $this->consultasDeDisponibilidad($empresa, $entidad);

        // Los candidatos se prueban **una sola vez cada uno**: al evaluar el
        // ganador ya se sabe qué subsistemas respondieron y cuáles no, así que
        // no hace falta una segunda pasada de red solo para montar el aviso.
        foreach ($this->candidatos($nombre, $apellido1, $apellido2) as $candidato) {
            // La lista se reinicia en cada candidato a propósito: si Adagio no
            // respondió al probar "juan.perez" pero sí responde al probar
            // "juan.gomez2", el login elegido **sí** está verificado en Adagio
            // y el aviso no debe mencionarlo. Acumular entre candidatos daría
            // un aviso con subsistemas que en realidad respondieron bien.
            $noVerificados = [];

            if ($this->estaLibre($candidato, $consultas, $noVerificados)) {
                return $this->resultado($candidato, $noVerificados);
            }
        }

        throw new ProvisioningException(sprintf(
            'Não foi encontrado nenhum login livre para "%s" após %d tentativas. Verifique os homônimos existentes ou informe o usuário manualmente.',
            $nombreCompleto,
            self::MAX_INTENTOS,
        ));
    }

    /**
     * Todos los candidatos por orden de preferencia: primero nombre.segundoApellido
     * y, si existe, nombre.primerApellido; después los sufijos numéricos a partir
     * del último nombre válido.
     *
     * @return array<int, string>
     */
    private function candidatos(string $nombre, string $apellido1, ?string $apellido2): array
    {
        $porNombre = [];

        if ($apellido2) {
            $porNombre[] = $this->normalizar($nombre).'.'.$this->normalizar($apellido2);
        }

        $porNombre[] = $this->normalizar($nombre).'.'.$this->normalizar($apellido1);

        $candidatos = $porNombre;

        // El sufijo numérico cuelga del último candidato por apellido: si ambos
        // apellidos están ocupados, se sigue probando sobre nombre.primerApellido.
        $base = end($porNombre);

        for ($sufijo = 2; $sufijo < self::MAX_INTENTOS + 1; $sufijo++) {
            $candidatos[] = $base.$sufijo;
        }

        return $candidatos;
    }

    /**
     * Prepara una consulta de disponibilidad por cada subsistema activo que sepa
     * hacerla, dejando fuera los que no la implementen.
     *
     * @return array<int, array{subsistema: Subsystem, servicio: UsernameAvailabilityInterface}>
     */
    private function consultasDeDisponibilidad(string $empresa, ?string $entidad = null): array
    {
        $consultas = [];

        foreach (Subsystem::query()->activos()->orderBy('id')->get() as $subsystem) {
            try {
                $servicio = $this->registry->resolve($subsystem->slug);
            } catch (Throwable $exception) {
                // Un slug sin driver não é possível consultar. No es un error del
                // alta: simplemente no aporta información.
                Log::info('[gestor:username] sem driver registrado, a verificação é omitida', [
                    'subsistema' => $subsystem->slug,
                ]);

                continue;
            }

            if ($servicio instanceof UsernameAvailabilityInterface) {
                $consultas[] = [
                    'subsistema' => $subsystem,
                    'servicio' => $servicio,
                    'empresa' => $empresa,
                    'entidad' => $entidad,
                ];
            }
        }

        return $consultas;
    }

    /**
     * @param  array<int, array{subsistema: Subsystem, servicio: UsernameAvailabilityInterface, empresa: string}>  $consultas
     * @param  array<int, string>  $noVerificados  Se va llenando con los slugs que no
     *                                             respondieron, para el aviso final.
     */
    private function estaLibre(string $login, array $consultas, array &$noVerificados = []): bool
    {
        // Lo local primero: es una consulta a la base de datos frente a las
        // peticiones HTTP a los subsistemas, y gestor_users.usuario es UNIQUE.
        if (GestorUser::where('usuario', $login)->exists()) {
            return false;
        }

        foreach ($consultas as $consulta) {
            try {
                $enUso = $consulta['servicio']->loginEnUso(
                    $login,
                    $consulta['empresa'],
                    $consulta['subsistema'],
                    $consulta['entidad'] ?? null,
                );
            } catch (Throwable $exception) {
                // Un driver que lanza no es motivo para abortar el alta: se
                // trata igual que un subsistema caído.
                report($exception);

                $noVerificados[] = $consulta['subsistema']->slug;

                continue;
            }

            if ($enUso === null) {
                $noVerificados[] = $consulta['subsistema']->slug;

                continue;
            }

            if ($enUso) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, string>  $noVerificados
     * @return array{usuario: string, no_verificados: array<int, string>, mensaje: ?string}
     */
    private function resultado(string $candidato, array $noVerificados): array
    {
        $noVerificados = array_values(array_unique($noVerificados));

        return [
            'usuario' => $candidato,
            'no_verificados' => $noVerificados,
            'mensaje' => $this->mensajeDeAviso($noVerificados),
        ];
    }

    /**
     * @param  array<int, string>  $noVerificados
     */
    private function mensajeDeAviso(array $noVerificados): ?string
    {
        if ($noVerificados === []) {
            return null;
        }

        return 'Não foi possível verificar a disponibilidade do login em: '.implode(', ', $noVerificados)
            .'. Propõe-se mesmo assim, mas convém confirmar antes de criar a conta.';
    }

    /**
     * @return array{0: string, 1: string, 2: ?string} [nombre, primer_apellido, segundo_apellido|null]
     */
    private function descomponerNombre(string $nombreCompleto): array
    {
        $partes = array_values(array_filter(explode(' ', trim($nombreCompleto))));

        if (count($partes) < 2) {
            throw new ProvisioningException('O nome completo deve incluir ao menos nome e um sobrenome');
        }

        if (count($partes) === 2) {
            return [$partes[0], $partes[1], null];
        }

        // Las preposiciones de apellidos compuestos no son apellidos por sí solas:
        // "Oliva de Souza" debe generar Souza y Oliva, no Souza y de.
        $segundoApellido = array_pop($partes);
        do {
            $primerApellido = array_pop($partes);
        } while ($primerApellido !== null && in_array(
            Str::lower($primerApellido),
            ['de', 'da', 'do', 'das', 'dos'],
            true,
        ) && count($partes) > 1);

        if ($primerApellido === null || in_array(
            Str::lower($primerApellido),
            ['de', 'da', 'do', 'das', 'dos'],
            true,
        )) {
            $primerApellido = $segundoApellido;
        }

        $nombre = $partes[0];

        return [$nombre, $primerApellido, $segundoApellido];
    }

    private function normalizar(string $texto): string
    {
        return Str::of($texto)->lower()->ascii()->replace(' ', '')->toString();
    }
}
