<?php

namespace App\Services;

use App\Contracts\IdentityProviderInterface;
use App\DTO\SubsystemOperationResult;
use App\Enums\GestorUserStatus;
use App\Enums\OperationAccountStatus;
use App\Enums\OperationType;
use App\Exceptions\ProvisioningException;
use App\Models\GestorUser;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use App\Support\DominioCorporativo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Orquesta la creación de un usuario a partir de un JSON de entrada:
 *
 *  1. Consulta Adagio (proveedor de identidad) por CPF.
 *     - Si existe: reutiliza nombre_completo, email_personal y cpf ya cadastrados.
 *     - Si não existe: usa los datos del payload y propone un "usuario"
 *       (login) validado contra Adagio (ver UsernameGeneratorService).
 *  2. Crea/actualiza el GestorUser local.
 *  3. Devuelve los subsistemas donde hay que darlo de alta, ya resueltos.
 *
 * Desde la Fase 3.2 el paso 3 **no se ejecuta aquí**: provisionar() se queda
 * en el camino síncrono (una consulta a Adagio, un INSERT local y la propuesta
 * de login, que además necesita el nombre para salir bien) y devuelve la lista
 * de subsistemas para que el paso 3 se encole, un job por subsistema. El alta
 * en sí vive en crearEnSubsistema(), que es lo que el job llama.
 */
class UserProvisioningService
{
    public function __construct(
        private readonly SubsystemServiceRegistry $registry,
        private readonly UsernameGeneratorService $usernameGenerator,
        private readonly TemporaryPasswordGenerator $passwordGenerator,
        private readonly ProvisioningOperationService $operations,
    ) {}

    /**
     * @param  array  $payload  Formato esperado:
     *                          [
     *                          'cpf' => '123.456.789-09',
     *                          'nombre_completo' => 'Juan Carlos Perez Gomez', // requerido si não existe en Adagio
     *                          'email_personal' => '...', 'telefono_personal' => '...', 'telefono_trabajo' => '...',
     *                          'direccion_particular' => '...', 'empresa' => 'Acme', 'password_general' => '...',
     *                          'subsistemas' => ['adagio', 'glpi', ...], // opcional: si falta, se usan todos los activos
     *                          ]
     * @return array{gestor_user: GestorUser, subsistemas: Collection<int, Subsystem>, datos: array, login_no_verificado: ?string}
     */
    public function provisionar(array $payload): array
    {
        $datosResueltos = $this->resolverDatosDesdeAdagio($payload);

        // El alta por ATS (ingreso del .zip) no trae password_general y
        // subsistemas como EntraId necesitan la contraseña en claro en el
        // payload del job. Se genera una sola vez aquí: queda persistida
        // (hasheada) en el gestor y viaja a todos los subsistemas. Si el
        // payload ya la trae, se respeta.
        if (blank($datosResueltos['password_general'] ?? null)) {
            $datosResueltos['password_general'] = app(TemporaryPasswordGenerator::class)->generar();
        }

        $gestorUser = DB::transaction(fn () => $this->guardarUsuarioLocal($datosResueltos));

        return [
            'gestor_user' => $gestorUser->fresh('subsystemAccounts.subsystem'),
            // Los subsistemas donde hay que dar de alta, ya resueltos. No se
            // da de alta nada aquí: eso lo hace un job por subsistema (Fase
            // 3.2), para que la respuesta al operador no espere a N llamadas
            // salientes.
            'subsistemas' => $this->resolverSubsistemas($payload['subsistemas'] ?? null),
            // Los datos ya resueltos, porque el job los necesita y no puede
            // volver a preguntar a Adagio: hacerlo lo haría pedir un login
            // distinto al que se eligió en su momento.
            'datos' => $datosResueltos,
            // Aviso del generador de login (Fase 2.8): si algún subsistema no
            // pudo responder, el login se eligió sin confirmarlo contra él y el
            // operador debería saberlo antes de dar el alta por buena.
            'login_no_verificado' => $datosResueltos['login_no_verificado'] ?? null,
        ];
    }

    private function resolverDatosDesdeAdagio(array $payload): array
    {
        $cpf = $payload['cpf'] ?? throw new ProvisioningException('O CPF é obrigatório para provisionar um usuário');

        $adagio = $this->registry->resolve(config('subsystems.proveedor_identidad_slug', 'adagio'));

        $encontradoEnAdagio = $adagio instanceof IdentityProviderInterface ? $adagio->findByCpf($cpf) : null;

        if ($encontradoEnAdagio) {
            // El usuario já existe en Adagio: se reutilizan sus datos como fuente de verdad.
            // Ojo: el email del propietario de Adagio es su corporativo, no
            // el pessoal — ya no sobrescribe el email_personal del payload.
            $usuario = $encontradoEnAdagio['usuario'] ?? $this->proponerUsuario($payload)['usuario'];

            return array_merge($payload, [
                'nombre_completo' => $encontradoEnAdagio['nombre_completo'] ?? $payload['nombre_completo'],
                'email_personal' => $payload['email_personal'] ?? null,
                'email_corporativo' => $this->determinarEmailCorporativo($payload, $encontradoEnAdagio, $usuario),
                'cpf' => $encontradoEnAdagio['cpf'] ?? $cpf,
                'usuario' => $usuario,
            ]);
        }

        // Não existe en Adagio: se generan los datos a partir del payload y se propone login.
        if (empty($payload['nombre_completo']) || empty($payload['empresa'])) {
            throw new ProvisioningException('nombre_completo e empresa são obrigatórios quando o CPF não existe no Adagio');
        }

        $propuesta = $this->proponerUsuario($payload);
        $usuario = $payload['usuario'] ?? $propuesta['usuario'];

        return array_merge($payload, [
            'cpf' => $cpf,
            'usuario' => $usuario,
            'email_corporativo' => $this->determinarEmailCorporativo($payload, null, $usuario),
            'login_no_verificado' => $propuesta['mensaje'],
        ]);
    }

    /**
     * Determina el email corporativo con la misma regla que ya aplicaba
     * Adagio al crear la cuenta (usuario@dominio), sin duplicarla: el
     * email del propietario cuando ya existe en Adagio manda; si no, el
     * manual del payload (formulario/API ya validados); si no, se deriva.
     * El dominio derivado solo se acepta si está en la lista permitida.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>|null  $encontradoEnAdagio
     */
    private function determinarEmailCorporativo(array $payload, ?array $encontradoEnAdagio, string $usuario): ?string
    {
        $existente = trim((string) ($encontradoEnAdagio['email_corporativo'] ?? $encontradoEnAdagio['email_personal'] ?? ''));
        if ($existente !== '') {
            return mb_strtolower($existente);
        }

        $manual = trim((string) ($payload['email_corporativo'] ?? ''));
        if ($manual !== '') {
            return mb_strtolower($manual);
        }

        $entidad = data_get($payload, 'subsystem_config.adagio.entidad');
        $dominio = DominioCorporativo::para($payload['empresa'] ?? null, is_string($entidad) ? $entidad : null);

        if ($dominio === null) {
            $identidad = Subsystem::query()
                ->where('slug', config('subsystems.proveedor_identidad_slug', 'adagio'))
                ->first();
            $dominio = trim((string) ($identidad?->api_config['dominio'] ?? '')) ?: null;
        }

        if ($dominio === null || ! in_array($dominio, config('gestor.dominios_corporativos_permitidos', []), true)) {
            return null;
        }

        return mb_strtolower(trim($usuario).'@'.$dominio);
    }

    /**
     * @return array{usuario: string, mensaje: ?string}
     */
    private function proponerUsuario(array $payload): array
    {
        $entidad = data_get($payload, 'subsystem_config.adagio.entidad') ?? null;

        return $this->usernameGenerator->proponerConAviso(
            $payload['nombre_completo'],
            $payload['empresa'],
            $entidad,
        );
    }

    private function guardarUsuarioLocal(array $datos): GestorUser
    {
        $existente = GestorUser::query()->where('cpf', $datos['cpf'])->first();

        if ($existente && $existente->estado !== GestorUserStatus::Activo) {
            throw new ProvisioningException('Não é possível provisionar uma conta para um gestor que não está ativo.');
        }

        // Si la determinación no produjo valor (dominio fuera de la lista),
        // un corporativo ya persistido no se borra en silencio.
        $corporativo = $datos['email_corporativo'] ?? null;
        if (blank($corporativo) && filled($existente?->email_corporativo)) {
            $corporativo = $existente->email_corporativo;
        }

        return GestorUser::updateOrCreate(
            ['cpf' => $datos['cpf']],
            [
                'nombre_completo' => $datos['nombre_completo'],
                'password_general' => $datos['password_general'] ?? str()->random(16),
                'telefono_personal' => $datos['telefono_personal'] ?? null,
                'telefono_trabajo' => $datos['telefono_trabajo'] ?? null,
                'email_personal' => $datos['email_personal'] ?? null,
                'email_corporativo' => $corporativo,
                'direccion_particular' => $datos['direccion_particular'] ?? null,
                'usuario' => $datos['usuario'],
                'empresa' => $datos['empresa'] ?? null,
            ],
        );
    }

    /**
     * @return Collection<int, Subsystem>
     */
    private function resolverSubsistemas(?array $slugs)
    {
        $query = Subsystem::query()->activos();

        // Null (no informado) = todos los activos; una lista vacía explícita
        // significa ninguno, que es lo que pide un ingreso del ATS con el
        // bloque `subsistemas` vacío.
        if ($slugs !== null) {
            $query->whereIn('slug', $slugs);
        }

        return $query->get();
    }

    /**
     * Da de alta al usuario en un subsistema concreto. Es la unidad de trabajo
     * que el job ProcessOperationAccount ejecuta (Fase 3.2).
     *
     * @return array{subsistema: string, exito: bool, mensaje: ?string, cuenta: UserSubsystemAccount}
     */
    public function crearEnSubsistema(GestorUser $gestorUser, Subsystem $subsystem, array $datos, array $subsystemConfig = []): array
    {
        $datosParaSubsistema = $this->mergeSubsystemConfig($datos, $subsystem, $subsystemConfig);

        // El snapshot de la operación manda sobre la fila al despacharse,
        // pero el corporativo puede haberse corregido después: manda el
        // valor actual del gestor por el único punto de acceso. El del
        // snapshot solo cubre operaciones descritas antes de la columna.
        $datosParaSubsistema['email_corporativo'] = $gestorUser->emailParaContas() ?? ($datos['email_corporativo'] ?? null);
        $servicio = $this->registry->resolve($subsystem->slug);
        $resultado = $servicio->createUser($datosParaSubsistema, $subsystem);

        // Lo que el driver haya podido confirmar (equipos, inbox, perfil...)
        // manda; si no devuelve nada, se conserva al menos la configuración
        // extra que el operador eligió para ese subsistema al dar el alta.
        $configuracionAdicional = $resultado->configuracionAdicional;
        if ($configuracionAdicional === []) {
            $extras = $datosParaSubsistema['subsystem_config'] ?? [];

            // mergeSubsystemConfig() guarda la configuración del subsistema ya
            // desempaquetada, pero si el payload ya traía el mapa completo se
            // conserva tal cual. Se aceptan las dos formas.
            if (isset($extras[$subsystem->slug]) && is_array($extras[$subsystem->slug])) {
                $extras = $extras[$subsystem->slug];
            }

            $configuracionAdicional = is_array($extras) ? $extras : [];
        }

        $account = UserSubsystemAccount::updateOrCreate(
            ['gestor_user_id' => $gestorUser->id, 'subsystem_id' => $subsystem->id],
            [
                'credencial_usuario' => $resultado->credencialUsuario ?? $datos['usuario'],
                'external_account_id' => $resultado->externalAccountId,
                'fecha_creacion' => now(),
                'estado' => $resultado->success ? ($resultado->estado ?? 'activo') : 'deshabilitado',
                'meta' => $resultado->meta !== [] ? array_merge($resultado->raw, $resultado->meta) : $resultado->raw,
                'configuracion_adicional' => $configuracionAdicional ?: null,
            ],
        );

        return [
            'subsistema' => $subsystem->slug,
            'exito' => $resultado->success,
            'mensaje' => $resultado->mensaje,
            'cuenta' => $account,
        ];
    }

    private function mergeSubsystemConfig(array $datos, Subsystem $subsystem, array $subsystemConfig): array
    {
        $configuracion = $subsystemConfig[$subsystem->slug] ?? null;

        if (! is_array($configuracion) || $configuracion === []) {
            // El payload de la operación lleva el mapa completo (todos los
            // subsistemas). Si este no eligió nada hay que quitarlo: dejarlo
            // intacto hacía que el driver de Adagio, al no devolver
            // configuración propia, se quedara con la de Chatwoot y la
            // guardara en su cuenta.
            unset($datos['subsystem_config']);

            return $datos;
        }

        // Se conserva la forma con slug para que los drivers lean siempre el
        // mismo contrato (`subsystem_config.{slug}`), venga la configuración
        // del payload completo o ya filtrada.
        $datos['subsystem_config'] = [$subsystem->slug => $configuracion];

        // Adagio lee la entidad en la raíz de los datos (es la que resuelve el
        // contexto_id), no dentro de subsystem_config. Se copia para que la
        // configuración adicional documentada en GET /api/subsistema/{id}
        // funcione igual que la del formulario web.
        if ($subsystem->slug === 'adagio' && isset($configuracion['entidad'])) {
            $datos['entidad'] = $configuracion['entidad'];
        }

        return $datos;
    }

    /**
     * Restablece la contraseña de todas las cuentas del usuario.
     *
     * Genera UNA sola contraseña para todas: es lo que espera el usuario final
     * (el mismo login, la misma clave) y evita tener que volver a decirla tras
     * cada iteración. Se devuelve aquí para que el controlador pueda mostrarla
     * una única vez y no almacenarla.
     *
     * Los resultados salen como arrays y no como DTOs porque quien los consume
     * (controlador y vista) ya trabaja con la forma de provisionar(), que usa
     * 'exito' y 'subsistema'.
     *
     * @return array{contrasena: string, resultados: array<int, array{subsistema: ?string, exito: bool, mensaje: ?string, cuenta: UserSubsystemAccount}>}
     */
    public function resetAllPasswords(GestorUser $gestorUser): array
    {
        $gestorUser->load('subsystemAccounts.subsystem');

        $nuevaContrasena = $this->passwordGenerator->generar();
        $results = [];

        // La contraseña general se actualiza primero y en bloque: si fallara, no
        // se toca ningún subsistema y no queda el usuario con la general cambiada
        // y las cuentas sin cambiar.
        $gestorUser->forceFill(['password_general' => $nuevaContrasena])->save();

        foreach ($gestorUser->subsystemAccounts as $userAccount) {
            try {
                $resultado = $this->resetPassword($gestorUser, $userAccount, $nuevaContrasena);
            } catch (RuntimeException $exception) {
                report($exception);

                $resultado = SubsystemOperationResult::fail($exception->getMessage());
            }

            $results[] = [
                'subsistema' => $userAccount->subsystem?->slug,
                'exito' => $resultado->success,
                'mensaje' => $resultado->mensaje,
                'cuenta' => $userAccount,
            ];
        }

        $this->registrarOperacionDeReset($gestorUser, $results);

        return ['contrasena' => $nuevaContrasena, 'resultados' => $results];
    }

    /**
     * Deja el restablecimiento registrado como una operación ya cerrada
     * (Sprint 2.2).
     *
     * Sigue siendo síncrono a propósito. La contraseña temporal hay que
     * entregársela al operador, y un worker no tiene a quién entregársela: el
     * resultado del restablecimiento vive en un flash que se consume en la
     * siguiente pantalla. Moverlo a la cola obligaría a inventar un canal
     * seguro de entrega antes de poder hacerlo, y ese canal es trabajo de una
     * fase posterior, no de aquí.
     *
     * Lo que sí se hace es registrarlo, que es lo que faltaba: hasta ahora el
     * reset no dejaba ninguna fila y no aparecía en el listado de operaciones.
     * Una restablecimiento de contraseña es justo el tipo de cosa que hace falta
     * poder auditar.
     *
     * El payload va sin contraseña a propósito, y no por descuido: `describir()`
     * escribe el payload cifrado, pero no hay ninguna razón para guardar el
     * secreto un segundo más de lo que ya vive en el flash. La cuenta es lo
     * que se necesita para saber a quién se le cambió y cuándo.
     *
     * @param  array<int, array{subsistema: ?string, exito: bool, mensaje: ?string, cuenta: UserSubsystemAccount}>  $resultados
     */
    private function registrarOperacionDeReset(GestorUser $gestorUser, array $resultados): void
    {
        $operacion = $this->operations->describir(
            OperationType::ResetPassword,
            $gestorUser,
            collect($resultados)->pluck('cuenta')->filter(),
            ['motivo' => 'Redefinição de senha solicitada pelo operador'],
        );

        // El trabajo já está hecho: no se encola nada y las filas nacen
        // 'pendiente' solo porque es lo que hace describir(). Escribirlas con
        // el resultado que acaba de devolver cada driver es lo que convierte
        // un registro decorativo en un registro fiel —y cierra la operación,
        // que si no se quedaría 'pendiente' hasta que la recogiera el
        // expire-stuck del Sprint 1.4, con un resultado obsoleto.
        foreach ($resultados as $resultado) {
            $fila = $operacion->cuentas()
                ->where('user_subsystem_account_id', $resultado['cuenta']?->getKey())
                ->first();

            if ($fila === null) {
                continue;
            }

            $fila->update([
                'estado' => $resultado['exito']
                    ? OperationAccountStatus::Ok
                    : OperationAccountStatus::Error,
                'mensaje' => $resultado['mensaje'],
            ]);
        }

        $this->operations->cerrar($operacion);
    }

    /**
     * Restablece la contraseña de una cuenta concreta.
     *
     * Si no se indica contraseña se genera una, para poder llamarla también desde
     * un futuro botón "una cuenta".
     */
    public function resetPassword(
        GestorUser $gestorUser,
        UserSubsystemAccount $userAccount,
        ?string $nuevaContrasena = null,
    ): SubsystemOperationResult {
        $subsystem = $userAccount->subsystem;

        if ($subsystem === null) {
            return SubsystemOperationResult::fail(
                'A conta não tem um subsistema associado.',
                ['subsystem' => 'desconocido'],
            );
        }

        try {
            $servicio = $this->registry->resolve($subsystem->slug);
        } catch (\Throwable $exception) {
            return SubsystemOperationResult::fail(
                $exception->getMessage(),
                ['subsystem' => $subsystem->slug],
            );
        }

        $resultado = $servicio->resetPassword($userAccount, $nuevaContrasena ?? $this->passwordGenerator->generar());

        if (! $resultado->success) {
            return SubsystemOperationResult::fail(
                $resultado->mensaje ?? 'Não foi possível redefinir a senha.',
                $resultado->raw ?? [],
            );
        }

        return SubsystemOperationResult::ok(
            credencialUsuario: $userAccount->credencial_usuario,
            externalAccountId: $userAccount->external_account_id,
            estado: $userAccount->estado?->value,
            mensaje: 'Senha redefinida.',
            raw: $resultado->raw ?? [],
        );
    }
}
