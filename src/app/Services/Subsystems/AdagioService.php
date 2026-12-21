<?php

namespace App\Services\Subsystems;

use App\Contracts\IdentityProviderInterface;
use App\Contracts\SubsystemConnectionInterface;
use App\Contracts\UsernameAvailabilityInterface;
use App\DTO\SubsystemOperationResult;
use App\Enums\MotivoSuspensionGestor;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use App\Services\Subsystems\Concerns\UsesKliosApi;
use App\Support\DominioCorporativo;
use Carbon\Carbon;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Adagio (Klios) — proveedor de identidad del Gestor.
 *
 * Réplica fiel de la integración real en Python (AdagioService/BaseService):
 *  - Autenticación por sesión JWT: POST {base_url}/kliosAnalise/login con
 *    email/password como multipart/form-data (no JSON), devuelve `token` +
 *    `UserId`. El token se cachea y se reintenta el login una sola vez si
 *    una request responde 401/403.
 *  - Todas las llamadas de escritura van como multipart/form-data (igual
 *    que `requests.request(..., files=...)` en Python), no como JSON.
 *  - Búsqueda de propietario interno: GET /proprietarios/internos con
 *    `documento` (CPF limpio, solo dígitos) o `email` como query param.
 *  - Creación: POST /proprietarios/internos con contexto_id, nome,
 *    documento, email. Adagio genera la contraseña automáticamente
 *    (no se envía password_general); viene en la respuesta.
 *  - `contexto_id` se resuelve a partir de una "entidad" (klios=64,
 *    federal=72) — ver ENTIDAD_CONTEXTO. Debe llegar en $userData['entidad']
 *    (o, si no, en $subsystem->api_config['entidad_default']).
 *
 * Pendiente de confirmar contigo: los endpoints reales de suspender /
 * reactivar / deshabilitar / consultar estado — el código Python
 * compartido solo cubre login + creación. Los de abajo son un patrón
 * provisional sobre /proprietarios/internos/{id}
 */
class AdagioService extends BaseSubsystemService implements IdentityProviderInterface, SubsystemConnectionInterface, UsernameAvailabilityInterface
{
    use UsesKliosApi;

    private const ENTIDAD_CONTEXTO = [
        'klios' => '64',
        'federal' => '72',
    ];

    /**
     * Grupo del cartorial según la entidad del alta (`cartorial.grupo_id`).
     *
     * @var array<string, int>
     */
    private const GRUPO_POR_ENTIDAD = [
        'klios' => 1818,
        'federal' => 88,
    ];

    /**
     * Códigos que espera Adagio para `cartorial.vinculo`.
     *
     * Las claves están normalizadas (sin acentos y en mayúsculas) para poder
     * resolver tanto "CLT" como "Prestador de Serviço".
     *
     * @var array<string, int>
     */
    private const VINCULOS = [
        'FROTA' => 1,
        'AGREGADO' => 2,
        'CLT' => 3,
        'PESSOA JURIDICA' => 4,
        'PRESTADOR DE SERVICO' => 5,
        'AUTONOMO' => 6,
        'TERCEIRO' => 7,
        'AJUDANTE' => 8,
        'OPERADOR LOGISTICO' => 9,
        'OUTROS' => 10,
        'ESTAGIARIO' => 11,
        'JOVEM APRENDIZ' => 12,
        'COLABORADOR(A)' => 13,
        'MOTORISTA PX' => 14,
        'AJUDANTE DE AGREGADO' => 16,
        'KLIOS CV' => 18,
        'COOPERADO' => 19,
    ];

    /**
     * Códigos que espera Adagio para `cartorial.uf`.
     *
     * @var array<string, int>
     */
    private const UFS = [
        'AC' => 1,
        'AL' => 2,
        'AP' => 3,
        'AM' => 4,
        'BA' => 5,
        'CE' => 6,
        'DF' => 7,
        'ES' => 8,
        'GO' => 9,
        'MA' => 10,
        'MT' => 11,
        'MS' => 12,
        'MG' => 13,
        'PA' => 14,
        'PB' => 15,
        'PR' => 16,
        'PE' => 17,
        'PI' => 18,
        'RJ' => 19,
        'RN' => 20,
        'RS' => 21,
        'RO' => 22,
        'RR' => 23,
        'SC' => 24,
        'SP' => 25,
        'SE' => 26,
        'TO' => 27,
    ];

    public function testConnection(Subsystem $subsystem): SubsystemOperationResult
    {
        Cache::forget($this->kliosTokenCacheKey($subsystem));

        try {
            $this->kliosToken($subsystem);
        } catch (RuntimeException $exception) {
            return SubsystemOperationResult::fail($exception->getMessage());
        }

        return SubsystemOperationResult::ok(mensaje: 'Autenticação contra o Adagio bem-sucedida');
    }

    public function findByCpf(string $cpf): ?array
    {
        $subsystem = $this->resolveSubsystem();
        $documento = $this->limpiarDocumento($cpf);

        $response = $this->request($subsystem, 'GET', 'proprietarios/internos', query: ['documento' => $documento]);

        return $this->mapearPropietario($response, $cpf);
    }

    public function findByEmail(string $email): ?array
    {
        $subsystem = $this->resolveSubsystem();

        $response = $this->request($subsystem, 'GET', 'proprietarios/internos', query: ['email' => trim(strtolower($email))]);

        return $this->mapearPropietario($response, $email);
    }

    /**
     * El propietario tal como lo devuelve Adagio para un documento, sin mapear.
     *
     * A diferencia de findByCpf() —que devuelve los datos de contacto ya
     * traducidos—, aquí va el registro crudo, con su bloque `cartorial`: es
     * lo que necesita la ficha del cartorial del gestor. Devuelve null si
     * Adagio no tiene propietario para ese documento; ante un fallo de
     * comunicación o un HTTP que no sea 404, la excepción se propaga para
     * que el llamador decida cómo avisar.
     *
     * El timeout es corto a propósito (5 s): esta consulta alimenta una
     * página y no puede dejarla esperando al timeout general de la API. La
     * respuesta se cachea unos minutos por documento (los fallos no).
     *
     * @return ?array<string, mixed>
     */
    public function obtenerPropietarioPorDocumento(string $documento, ?Subsystem $subsystem = null): ?array
    {
        $subsystem ??= $this->resolveSubsystem();
        $documento = $this->limpiarDocumento($documento);

        if ($documento === '') {
            return null;
        }

        // La respuesta se cachea unos minutos por documento: es la consulta
        // externa lenta de la ficha del cartorial y se repite en cada
        // visita. Un fallo no queda cacheado (la excepción se propaga sin
        // guardar), así que la siguiente llamada lo reintenta.
        return Cache::remember("adagio:propietario:{$subsystem->id}:{$documento}", now()->addMinutes(5), function () use ($subsystem, $documento): ?array {
            $response = $this->request($subsystem, 'GET', 'proprietarios/internos', query: ['documento' => $documento], timeout: 5);

            if ($response->status() === 404) {
                return null;
            }

            if ($response->failed()) {
                throw new RuntimeException("[Adagio] Falha ao consultar proprietário por documento (HTTP {$response->status()})");
            }

            $usuario = $this->extraerUsuario($response);

            return empty($usuario['id']) && empty($usuario['email']) ? null : $usuario;
        });
    }

    /**
     * Rótulo en portugués de un código de `cartorial.vinculo` de Adagio.
     *
     * Null si el código no está en el catálogo del alta (VINCULOS): el
     * llamador decide si muestra el código tal cual.
     */
    public function rotuloVinculo(int|string $codigo): ?string
    {
        if (! is_numeric($codigo)) {
            return null;
        }

        return array_flip(self::VINCULOS)[(int) $codigo] ?? null;
    }

    /**
     * Sigla de la UF para un código de `cartorial.uf` de Adagio.
     *
     * Null si el código no está en el catálogo del alta (UFS).
     */
    public function rotuloUf(int|string $codigo): ?string
    {
        if (! is_numeric($codigo)) {
            if (is_string($codigo) && preg_match('/^[A-Za-z]{2}$/', trim($codigo))) {
                return Str::upper(trim($codigo));
            }

            return null;
        }

        return array_flip(self::UFS)[(int) $codigo] ?? null;
    }

    public function existsByEmail(string $email): bool
    {
        $subsystem = $this->resolveSubsystem();

        $response = $this->request($subsystem, 'GET', 'proprietarios/internos', query: ['email' => trim(strtolower($email))]);

        if ($response->failed()) {
            return false;
        }

        $usuario = $this->extraerUsuario($response);

        return ! empty($usuario['id']) || ! empty($usuario['email']);
    }

    /**
     * En Adagio el email ES la credencial (no hay un campo "login" aparte), así
     * que comprobar el login es comprobar el email con el dominio de la empresa
     * del usuario. `api_config.dominio` solo se usa si el usuario no trae empresa.
     *
     * A diferencia de existsByEmail() —que es una búsqueda de usuario y por eso
     * devuelve false si falla—, aquí un fallo se devuelve como **null**
     * ("não foi possível comprobar"). Ver UsernameAvailabilityInterface: leer un 500
     * como "login libre" haría proponer al generador un login ya ocupado.
     */
    public function loginEnUso(string $login, ?string $empresa, Subsystem $subsystem, ?string $entidad = null): ?bool
    {
        $dominio = $this->dominio($subsystem, $empresa, $entidad);

        if (blank($dominio)) {
            // Sin dominio no hay forma de armar el email que Adagio usa como
            // credencial. No se inventa: se declara no comprobable.
            return null;
        }

        $email = Str::of($login)->lower()->ascii()->replace(' ', '')->toString().'@'.$dominio;

        try {
            $response = $this->request($subsystem, 'GET', 'proprietarios/internos', query: ['email' => $email]);
            // Throwable y no RuntimeException: la caída de red de Adagio llega
            // como HttpClient\ConnectionException, que hereda de
            // HttpClientException y no de RuntimeException, así que con
            // RuntimeException se escapaba hacia el controlador en vez de
            // devolverse el null de «no comprobable» que promete el contrato.
        } catch (\Throwable $exception) {
            $this->log('Não foi possível verificar a disponibilidade do login no Adagio', [
                'login' => $login,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        // Un 404 significa "no hay propietario con ese email", no un fallo de
        // Adagio: tratarlo como no comprobable haría que NINGÚN login llegara
        // nunca a proponerse y el generador agotaría los 100 intentos.
        if ($response->status() === 404) {
            return false;
        }

        if ($response->failed()) {
            return null;
        }

        $usuario = $this->extraerUsuario($response);

        return ! empty($usuario['id']) || ! empty($usuario['email']);
    }

    public function createUser(array $userData, Subsystem $subsystem): SubsystemOperationResult
    {
        $documento = $this->limpiarDocumento($userData['cpf'] ?? '');
        $crearCartorial = (bool) ($userData['crear_cartorial'] ?? false);

        // Idempotente: si já existe un propietario con ese documento, se reutiliza.
        $respuestaExistente = $this->request($subsystem, 'GET', 'proprietarios/internos', query: ['documento' => $documento]);
        $existente = $this->mapearPropietarioRaw($respuestaExistente);

        if (! empty($existente['id'])) {
            $idCartorialDado = $this->extraerIdCartorialDado($existente);
            $mensaje = 'Usuário já existia no Adagio; a conta foi reutilizada';
            $meta = [];
            $configuracionAdicional = [];

            if ($idCartorialDado !== null) {
                $configuracionAdicional['id_cartorial_dado'] = $idCartorialDado;
                $configuracionAdicional['tem_cartorial'] = true;
            } elseif ($crearCartorial) {
                // Decisión confirmada: si el usuario ya existe en Adagio sin cartorial,
                // no se intenta crear automáticamente; el proceso queda manual.
                $mensaje .= '. O usuário já existia no Adagio sem cartorial; a criação do cartorial é omitida e deve ser feita manualmente.';
            }

            return SubsystemOperationResult::ok(
                credencialUsuario: $existente['email'] ?? $userData['usuario'],
                externalAccountId: (string) $existente['id'],
                estado: 'activo',
                mensaje: $mensaje,
                raw: $existente,
                configuracionAdicional: $configuracionAdicional,
                meta: $meta,
            );
        }

        $dominio = $this->dominio($subsystem, $userData['empresa'] ?? null, $userData['entidad'] ?? null);
        $email = filled($userData['email_corporativo'] ?? null)
            ? mb_strtolower(trim((string) $userData['email_corporativo']))
            : ($dominio ? $userData['usuario'].'@'.$dominio : ($userData['email_personal'] ?? null));

        if (! $email) {
            return SubsystemOperationResult::fail(
                'Não foi possível determinar o e-mail a criar no Adagio: informe a empresa do usuário, configure api_config.dominio do subsistema ou o email_personal do usuário',
            );
        }

        $cartorial = null;

        if ($crearCartorial) {
            $cartorial = $this->normalizarCartorial($userData['cartorial'] ?? []);

            // El email del alta es el corporativo y viaja tanto en la raíz
            // como en `cartorial.email_empresarial`. El email personal del
            // gestor-user va en `cartorial.email`.
            $cartorial['email_empresarial'] = $email;

            if (filled($userData['email_personal'] ?? null)) {
                $cartorial['email'] = (string) $userData['email_personal'];
            }

            // El grupo es fijo por entidad (klios 1818, federal 88), siempre
            // entero; se impone sobre lo que pueda venir en el manifiesto.
            $cartorial['grupo_id'] = $this->resolverGrupoId($userData, $subsystem);

            $faltantes = $this->camposFaltantesCartorial($cartorial);

            if ($faltantes !== []) {
                return SubsystemOperationResult::fail(
                    'Faltam campos obrigatórios do cartorial: '.implode(', ', $faltantes),
                );
            }

            // Los opcionales sin valor (null, '' o solo espacios) no viajan:
            // Adagio los rechaza y basta con omitir la clave.
            $cartorial = $this->sinNulosNiVacios($cartorial);
        }

        $payload = [
            'contexto_id' => $this->resolverContextoId($userData, $subsystem),
            'nome' => $userData['nombre_completo'],
            'documento' => $documento,
            'email' => $email,
        ];

        if ($crearCartorial) {
            $payload['enviar_cartorial'] = (bool) ($userData['enviar_cartorial'] ?? true);
            $payload['cartorial'] = $cartorial;
        }

        $payload = $this->sinNulosNiVacios($payload);

        if ($crearCartorial) {
            $response = $this->kliosRequest(
                $subsystem,
                'POST',
                'proprietarios/internos',
                json: $payload,
                bodyFormat: 'json',
            );
        } else {
            $response = $this->request($subsystem, 'POST', 'proprietarios/internos', form: $payload);
        }

        if ($response->failed()) {
            return SubsystemOperationResult::fail('Adagio recusou a criação do proprietário', $response->json() ?? []);
        }

        $creado = $response->json('usuario') ?? $response->json() ?? [];
        $externalAccountId = isset($creado['id']) ? (string) $creado['id'] : null;
        $meta = [];
        $configuracionAdicional = [];

        if ($crearCartorial) {
            // La respuesta del alta no siempre incluye el cartorial recién
            // creado: se confirma consultando el CPF en Adagio y de ahí se
            // toma `cartorial.id_cartorial_dado` para los documentos.
            $consulta = $this->request($subsystem, 'GET', 'proprietarios/internos', query: ['documento' => $documento]);
            $usuarioConsultado = $this->extraerUsuario($consulta);

            $idCartorialDado = $this->extraerIdCartorialDado($usuarioConsultado)
                ?? $this->extraerIdCartorialDado($creado);

            if ($idCartorialDado !== null) {
                $configuracionAdicional['id_cartorial_dado'] = $idCartorialDado;
                $configuracionAdicional['tem_cartorial'] = true;
            }

            if ($externalAccountId === null && filled($usuarioConsultado['id'] ?? null)) {
                $externalAccountId = (string) $usuarioConsultado['id'];
            }
        }

        return SubsystemOperationResult::ok(
            credencialUsuario: $creado['email'] ?? $email,
            externalAccountId: $externalAccountId,
            estado: 'activo',
            // La contraseña autogenerada por Adagio viaja en $raw['password'];
            // el llamador decide qué hacer con ella (ej. notificar al usuario).
            raw: $creado,
            configuracionAdicional: $configuracionAdicional,
            meta: $meta,
        );
    }

    public function suspendUser(UserSubsystemAccount $account, array $suspensionData): SubsystemOperationResult
    {
        return $this->desactivarConCartorial($account, $suspensionData);
    }

    public function reactivateUser(UserSubsystemAccount $account, array $reactivationData = []): SubsystemOperationResult
    {
        // Primero se reactiva al propietario: el PUT del cartorial solo
        // funciona con el propietario activo en Adagio, así que restaurar
        // la situación antes de reactivarlo devolvería 404. Si la
        // reactivación falla no se toca el cartorial.
        $resultado = $this->cambiarEstado($account, [], activar: true);

        if (! $resultado->success) {
            return $resultado;
        }

        // Restaurar colaborador_situacao_empresa a 1 (ativo) y limpiar las
        // fechas de afastamiento. El id sale de configuracion_adicional
        // (misma fuente que al desactivar). El cartorial puede faltar (p.
        // ej. si Adagio lo eliminó al desactivar al propietario), así que
        // un fallo aquí no debe impedir la reactivación ya lograda: queda
        // registrado en raw.
        $falloCartorial = null;
        $idCartorialDado = $this->idCartorialDesdeConfiguracion($account);

        if ($idCartorialDado !== null) {
            try {
                $cartorialService = app(CartorialService::class);
                $dataCartorial = $reactivationData !== [] ? $reactivationData : [
                    'colaborador_situacao_empresa' => 1,
                    'colaborador_afastamento_data_inicial' => null,
                    'colaborador_afastamento_data_final' => null,
                ];

                $resultadoCartorial = $cartorialService->actualizarCartorial(
                    $idCartorialDado,
                    $dataCartorial,
                    $account->subsystem,
                );

                if (! $resultadoCartorial->success) {
                    $falloCartorial = [
                        'cartorial_actualizar' => [
                            'success' => false,
                            'mensaje' => $resultadoCartorial->mensaje,
                            'raw' => $resultadoCartorial->raw,
                        ],
                    ];
                }
            } catch (\Throwable $exception) {
                $falloCartorial = [
                    'cartorial' => [
                        'success' => false,
                        'mensaje' => $exception->getMessage(),
                    ],
                ];
            }
        }

        if ($falloCartorial !== null) {
            return new SubsystemOperationResult(
                $resultado->success,
                $resultado->credencialUsuario,
                $resultado->externalAccountId,
                $resultado->estado,
                $resultado->mensaje,
                array_merge($resultado->raw, $falloCartorial),
                $resultado->configuracionAdicional,
                $resultado->meta,
            );
        }

        return $resultado;
    }

    private function cambiarEstado(UserSubsystemAccount $account, array $data, bool $activar): SubsystemOperationResult
    {
        $documento = $this->limpiarDocumento((string) ($data['cpf'] ?? $account->user?->cpf ?? ''));

        if ($documento === '') {
            return SubsystemOperationResult::fail('Falta o CPF para alterar o estado do proprietário no Adagio');
        }

        try {
            // alterarStatus exige que documento Y email existan a la vez (404 si
            // no): la credencial guardada puede venir sin @dominio, así que el
            // email se resuelve antes de llamar.
            $email = $this->resolverEmail($account, $documento);

            if ($email === null) {
                return SubsystemOperationResult::fail(
                    'Não foi possível determinar o e-mail do proprietário no Adagio: a credencial não inclui domínio e api_config.dominio não está configurado',
                );
            }

            $response = $this->request($account->subsystem, 'POST', 'proprietarios/internos/alterarStatus', form: [
                'documento' => $documento,
                'email' => $email,
                'status' => $activar ? 1 : 0,
            ]);
        } catch (\Throwable $exception) {
            $this->log('Erro de comunicação ao alterar estado no Adagio', [
                'account_id' => $account->id,
                'error' => $exception->getMessage(),
            ]);

            return SubsystemOperationResult::fail('Erro de comunicação com o Adagio: '.$exception->getMessage());
        }

        if ($response->successful()) {
            $status = $response->json('status');

            if ($status === 'Opção não permitida') {
                // El usuario ya está en el estado solicitado en Adagio:
                // "Opção não permitida" al desactivar significa que ya está
                // desactivado; al activar, que ya está activo. Es idempotente:
                // no hay nada que hacer, la operación se dio por buena.
                return SubsystemOperationResult::ok(
                    estado: $activar ? 'activo' : 'suspendido',
                    mensaje: $activar
                        ? 'O usuário já estava ativo no Adagio'
                        : 'O usuário já estava desativado no Adagio',
                    raw: $response->json() ?? [],
                );
            }

            $estadoInterno = match ($status) {
                'Usuário ativado' => 'activo',
                'Usuário desativado' => 'suspendido',
                default => $activar ? 'activo' : 'suspendido',
            };

            return SubsystemOperationResult::ok(
                estado: $estadoInterno,
                mensaje: $status,
                raw: $response->json() ?? [],
            );
        }

        // 403 = "el usuario já está en el estado pedido" (no está desactivado al
        // activar, o ya lo está al desactivar). Es el estado que se quería, así
        // que se confirma contra Adagio y, si coincide, se devuelve como éxito
        // idempotente. Si la consulta falla, el 403 era otra cosa y se informa.
        if ($response->status() === 403) {
            $remoto = $this->getUserStatus($account);
            $deseado = $activar ? 'activo' : 'suspendido';

            if ($remoto->success && $remoto->estado === $deseado) {
                return SubsystemOperationResult::ok(
                    estado: $deseado,
                    mensaje: $activar
                        ? 'O usuário já estava ativo no Adagio'
                        : 'O usuário já estava desativado no Adagio',
                );
            }
        }

        $mensaje = match ($response->status()) {
            404 => 'Usuário não encontrado no Adagio (documento e e-mail devem existir ambos)',
            403 => $activar
                ? 'Adagio não pôde ativar: o usuário não está desativado'
                : 'Adagio não pôde desativar: o usuário já está desativado',
            default => "Adagio respondeu HTTP {$response->status()}",
        };

        $this->log('Adagio recusou a mudança de estado', [
            'account_id' => $account->id,
            'http_status' => $response->status(),
            'body' => $response->body(),
        ]);

        return SubsystemOperationResult::fail($mensaje, [
            'http_status' => $response->status(),
            'body' => $response->json() ?? $response->body(),
        ]);
    }

    public function disableUser(UserSubsystemAccount $account, array $suspensionData = []): SubsystemOperationResult
    {
        $motivo = $suspensionData['motivo_suspension_gestor'] ?? null;

        return $this->desactivarConCartorial($account, $suspensionData, $motivo);
    }

    /**
     * Actúa sobre el cartorial de Adagio según el motivo de suspensión del gestor.
     *
     * - Desligamento (4) o sin motivo: inactiva el cartorial (comportamiento previo).
     * - Atestado (1): actualiza colaborador_situacao_empresa = 2.
     * - Ferias (2): actualiza colaborador_situacao_empresa = 3.
     * - Afastamento (3): actualiza colaborador_situacao_empresa = 4.
     *
     * Los motivos temporales actualizan el cartorial ANTES de desactivar
     * al propietario (con el propietario activo el PUT funciona en
     * Adagio). Cualquier otro motivo deja el cartorial tal cual y solo
     * cambia el estado del propietario.
     *
     * El id del cartorial sale de configuracion_adicional de la cuenta (la
     * foto que dejan sincronizarCartorial()/getUserStatus()): desactivar no
     * consulta Adagio para buscarlo. Sin id guardado no se toca el
     * cartorial, ni para inactivarlo ni para actualizarlo por motivos
     * temporales.
     */
    private function desactivarConCartorial(
        UserSubsystemAccount $account,
        array $data,
        ?int $motivoSuspensionGestor = null,
    ): SubsystemOperationResult {
        $falloCartorial = null;
        $idCartorialDado = $this->idCartorialDesdeConfiguracion($account);

        if ($idCartorialDado !== null) {
            try {
                $cartorialService = app(CartorialService::class);
                $usuarioId = $account->external_account_id ?: $account->user?->id;

                // Sin motivo (null) o Desligamento (4): inactivar el cartorial
                // por completo (comportamiento previo).
                if ($motivoSuspensionGestor === null
                    || $motivoSuspensionGestor === MotivoSuspensionGestor::Desligamento->value) {
                    $resultadoCartorial = $cartorialService->inactivarCartorial(
                        $idCartorialDado,
                        $usuarioId,
                        $data['motivo'] ?? null,
                        $account->subsystem,
                    );

                    if (! $resultadoCartorial->success) {
                        $falloCartorial = [
                            'cartorial_inactivar' => [
                                'success' => false,
                                'mensaje' => $resultadoCartorial->mensaje,
                                'raw' => $resultadoCartorial->raw,
                            ],
                        ];
                    }

                } else {
                    // Los demás motivos: actualizar colaborador_situacao_empresa
                    // y, cuando correspondan, las fechas de afastamento.
                    $situacao = match ($motivoSuspensionGestor) {
                        MotivoSuspensionGestor::Atestado->value => 2,
                        MotivoSuspensionGestor::Ferias->value => 3,
                        MotivoSuspensionGestor::Afastamento->value => 4,
                        default => null,
                    };

                    if ($situacao !== null) {
                        $dataCartorial = [
                            'colaborador_situacao_empresa' => $situacao,
                        ];

                        if (filled($data['inicio_suspension_gestor'] ?? null)) {
                            $dataCartorial['colaborador_afastamento_data_inicial'] = Carbon::parse(
                                $data['inicio_suspension_gestor']
                            )->format('Y-m-d');
                        }

                        if (filled($data['fin_suspension_gestor'] ?? null)) {
                            $dataCartorial['colaborador_afastamento_data_final'] = Carbon::parse(
                                $data['fin_suspension_gestor']
                            )->format('Y-m-d');
                        }

                        $resultadoCartorial = $cartorialService->actualizarCartorial(
                            $idCartorialDado,
                            $dataCartorial,
                            $account->subsystem,
                        );

                        if (! $resultadoCartorial->success) {
                            $falloCartorial = [
                                'cartorial_actualizar' => [
                                    'success' => false,
                                    'mensaje' => $resultadoCartorial->mensaje,
                                    'raw' => $resultadoCartorial->raw,
                                ],
                            ];
                        }
                    }
                }
            } catch (\Throwable $exception) {
                $falloCartorial = [
                    'cartorial' => [
                        'success' => false,
                        'mensaje' => $exception->getMessage(),
                    ],
                ];
            }
        }

        $resultado = $this->cambiarEstado($account, $data, activar: false);

        if ($falloCartorial !== null) {
            return new SubsystemOperationResult(
                $resultado->success,
                $resultado->credencialUsuario,
                $resultado->externalAccountId,
                $resultado->estado,
                $resultado->mensaje,
                array_merge($resultado->raw, $falloCartorial),
                $resultado->configuracionAdicional,
                $resultado->meta,
            );
        }

        return $resultado;
    }

    public function getUserStatus(UserSubsystemAccount $account): SubsystemOperationResult
    {
        // La relación del modelo se llama user(); gestorUser não existe y
        // devolvía siempre null, de ahí el "Falta el CPF" en cada confirmación.
        $documento = $this->limpiarDocumento((string) ($account->user?->cpf ?? ''));

        if ($documento === '') {
            return SubsystemOperationResult::fail('Falta o CPF para consultar o estado no Adagio');
        }

        try {
            $response = $this->request($account->subsystem, 'GET', 'proprietarios/internos', query: ['documento' => $documento]);
        } catch (\Throwable $exception) {
            return SubsystemOperationResult::fail('Erro de comunicação com o Adagio: '.$exception->getMessage());
        }

        if ($response->failed()) {
            return SubsystemOperationResult::fail(
                "Adagio respondió HTTP {$response->status()} al consultar el estado",
                $response->json() ?? [],
            );
        }

        $usuario = $this->extraerUsuario($response);

        if (empty($usuario)) {
            return SubsystemOperationResult::ok(
                estado: 'suspendido',
                mensaje: 'Usuário não encontrado em Adagio',
                raw: $response->json() ?? [],
            );
        }

        // El estado se determina por el campo deleted_at:
        // null = activo, fecha = desactivado.
        $estado = isset($usuario['deleted_at']) && $usuario['deleted_at'] !== null
            ? 'suspendido'
            : 'activo';

        $meta = [];
        $idCartorialDado = $this->extraerIdCartorialDado($usuario);

        if ($idCartorialDado !== null) {
            $meta['id_cartorial_dado'] = $idCartorialDado;
        }

        // La presencia/ausencia del cartorial queda en configuracion_adicional
        // de la cuenta —la misma foto que ya traen el alta y
        // resolverIdCartorialDado()—, así no hay que volver a consultar
        // Adagio para saber si el propietario tiene cartorial. Si la
        // respuesta no identifica al propietario (sin id ni email) no se
        // toca lo guardado.
        $configuracionAdicional = $account->configuracion_adicional ?? [];

        if (! empty($usuario['id']) || ! empty($usuario['email'])) {
            $configuracionAdicional = $this->guardarCartorialEnConfiguracion($account, $idCartorialDado);
        }

        // Decisión: si el propietario tiene cartorial, su estado también se considera.
        // Un cartorial con deleted_at o status inativo/desativado/suspendido se trata
        // como suspendido. Para usuarios sin cartorial no se cambia el resultado.
        $cartorial = $usuario['cartorial'] ?? null;

        if ($estado === 'activo' && is_array($cartorial)) {
            $cartorialInactivo = (isset($cartorial['deleted_at']) && $cartorial['deleted_at'] !== null)
                || in_array(strtolower((string) ($cartorial['status'] ?? '')), ['inativo', 'inativado', 'desativado', 'suspendido'], true);

            if ($cartorialInactivo) {
                $estado = 'suspendido';
            }
        }

        return SubsystemOperationResult::ok(
            externalAccountId: isset($usuario['id']) ? (string) $usuario['id'] : null,
            estado: $estado,
            raw: $usuario,
            configuracionAdicional: $configuracionAdicional,
            meta: $meta,
        );
    }

    // -----------------------------------------------------------------
    // Autenticación JWT (login + cache + reintento único en 401/403)
    // -----------------------------------------------------------------

    public function supportsUpdateUser(): bool
    {
        return true;
    }

    /**
     * Actualiza los datos de contacto del propietario interno.
     *
     * Adagio usa el email como credencial, así que aquí solo se sincroniza el
     * nombre. El endpoint espera multipart/form-data.
     */
    public function updateUser(UserSubsystemAccount $account, array $userData): SubsystemOperationResult
    {
        $nombre = $userData['nombre_completo'] ?? null;

        if (blank($nombre)) {
            return SubsystemOperationResult::fail('Falta nombre_completo para atualizar o usuário no Adagio');
        }

        $externalId = $account->external_account_id;

        if (blank($externalId)) {
            return SubsystemOperationResult::fail('A conta não tem external_account_id para atualizar no Adagio');
        }

        $response = $this->request($account->subsystem, 'PUT', "proprietarios/internos/{$externalId}", form: [
            'nome' => $nombre,
        ]);

        if ($response->failed()) {
            return SubsystemOperationResult::fail(
                "Adagio respondeu HTTP {$response->status()} ao atualizar o usuário",
                $response->json() ?? [],
            );
        }

        return SubsystemOperationResult::ok(
            estado: 'activo',
            mensaje: 'Usuário atualizado no Adagio',
            raw: $response->json() ?? [],
        );
    }

    /**
     * Email del propietario tal como Adagio lo tiene registrado.
     *
     * Orden: lo que devuelva Adagio para el documento (autoritativo); si no
     * devuelve nada —un propietario desactivado puede no aparecer en el
     * listado—, la credencial guardada si ya es un email; y como último
     * recurso credencial@dominio. Null si no hay forma de armarlo.
     */
    private function resolverEmail(UserSubsystemAccount $account, string $documento): ?string
    {
        $response = $this->request($account->subsystem, 'GET', 'proprietarios/internos', query: ['documento' => $documento]);
        $usuario = $this->extraerUsuario($response);

        if (! blank($usuario['email'] ?? null)) {
            return (string) $usuario['email'];
        }

        $credencial = trim((string) $account->credencial_usuario);

        if ($credencial === '') {
            return null;
        }

        if (str_contains($credencial, '@')) {
            return $credencial;
        }

        $dominio = $this->dominio($account->subsystem, $account->user?->empresa);

        return blank($dominio) ? null : $credencial.'@'.$dominio;
    }

    /**
     * Dominio que Adagio usa en el email del propietario.
     *
     * La empresa es la fuente principal: Adagio es compartido por Klios y
     * Federal, y cada una tiene su propio dominio. `api_config.dominio` queda
     * solo como respaldo cuando el usuario no trae empresa, para no crear
     * direcciones con el placeholder "empresa.com.br".
     */
    private function dominio(Subsystem $subsystem, ?string $empresa, ?string $entidad = null): ?string
    {
        $configurado = trim((string) ($subsystem->api_config['dominio'] ?? ''));

        return DominioCorporativo::para($empresa, $entidad)
            ?? ($configurado !== '' ? $configurado : null);
    }

    private function request(
        Subsystem $subsystem,
        string $method,
        string $endpoint,
        ?array $form = null,
        ?array $query = null,
        ?int $timeout = null,
    ): Response {
        $bodyFormat = $form !== null ? 'form' : ($query !== null ? 'query' : 'json');

        return $this->kliosRequest(
            $subsystem,
            $method,
            $endpoint,
            form: $form ?? [],
            query: $query ?? [],
            bodyFormat: $bodyFormat,
            timeout: $timeout,
        );
    }

    // -----------------------------------------------------------------
    // Helpers de datos
    // -----------------------------------------------------------------

    private function mapearPropietario(Response $response, string $cpfOriginal): ?array
    {
        $usuario = $this->extraerUsuario($response);

        if (empty($usuario['id']) && empty($usuario['email'])) {
            return null;
        }

        return [
            'nombre_completo' => $usuario['nome'] ?? null,
            // El email del propietario ES su credencial corporativa. Se
            // expone como email_corporativo además de la clave histórica
            // email_personal, que el lookup externo sigue devolviendo.
            'email_corporativo' => $usuario['email'] ?? null,
            'email_personal' => $usuario['email'] ?? null,
            'cpf' => $usuario['documento'] ?? $cpfOriginal,
            // Adagio no tiene un campo "login" separado: el email ES la
            // credencial. Se normaliza a la parte local para que "usuario"
            // sea consistente con el resto del sistema (sin @dominio).
            'usuario' => isset($usuario['email']) ? (strstr($usuario['email'], '@', true) ?: $usuario['email']) : null,
            'external_account_id' => isset($usuario['id']) ? (string) $usuario['id'] : null,
        ];
    }

    private function mapearPropietarioRaw(Response $response): array
    {
        return $this->extraerUsuario($response);
    }

    private function extraerUsuario(Response $response): array
    {
        if ($response->failed()) {
            return [];
        }

        $body = $response->json();

        if (! is_array($body)) {
            return [];
        }

        // Adagio a veces anida el registro bajo "usuario", a veces lo devuelve plano.
        return is_array($body['usuario'] ?? null) ? $body['usuario'] : $body;
    }

    /**
     * @param  array<string, mixed>  $cartorial
     * @return array<string, mixed>
     */
    private function normalizarCartorial(array $cartorial): array
    {
        foreach (['uf' => self::UFS, 'vinculo' => self::VINCULOS] as $campo => $mapa) {
            if (! array_key_exists($campo, $cartorial) || $cartorial[$campo] === null) {
                continue;
            }

            $valor = is_string($cartorial[$campo]) ? trim($cartorial[$campo]) : $cartorial[$campo];

            if ($valor === '') {
                continue;
            }

            if (is_numeric($valor)) {
                $cartorial[$campo] = (int) $valor;
            } elseif (is_string($valor)) {
                // Adagio acepta el id numérico, pero el ingreso puede traer
                // el rótulo ("CLT", "SC"...). Se resuelve a id sin acentos y
                // sin distinguir mayúsculas.
                $cartorial[$campo] = $mapa[$this->normalizarRotulo($valor)] ?? $valor;
            }
        }

        if (array_key_exists('colaborador_situacao_empresa', $cartorial) && $cartorial['colaborador_situacao_empresa'] !== null && $cartorial['colaborador_situacao_empresa'] !== '') {
            $cartorial['colaborador_situacao_empresa'] = (int) $cartorial['colaborador_situacao_empresa'];
        }

        if (array_key_exists('cpf_condutor', $cartorial)) {
            $cartorial['cpf_condutor'] = $this->limpiarDocumento((string) $cartorial['cpf_condutor']);
        }

        return $cartorial;
    }

    /**
     * Normaliza un rótulo para buscarlo en los mapas de `vinculo` y `uf`:
     * sin acentos, en mayúsculas y con espacios colapsados.
     */
    private function normalizarRotulo(string $valor): string
    {
        $sinEspaciosExtra = preg_replace('/\s+/', ' ', trim($valor)) ?? trim($valor);

        return Str::upper(Str::ascii($sinEspaciosExtra));
    }

    /**
     * @param  array<string, mixed>  $cartorial
     * @return array<int, string>
     */
    private function camposFaltantesCartorial(array $cartorial): array
    {
        $requeridos = [
            'operacao',
            'contratacao',
            'nome_condutor',
            'rg_condutor',
            'cpf_condutor',
            'nascimento_condutor',
            'funcao',
            'uf',
            'celular',
            'telefone',
        ];

        $faltantes = [];

        foreach ($requeridos as $campo) {
            if (! array_key_exists($campo, $cartorial) || blank($cartorial[$campo])) {
                $faltantes[] = $campo;
            }
        }

        return $faltantes;
    }

    /**
     * @param  array<string, mixed>  $usuario
     */
    private function extraerIdCartorialDado(array $usuario): ?string
    {
        $cartorial = $usuario['cartorial'] ?? null;

        if (! is_array($cartorial)) {
            return null;
        }

        $id = $cartorial['id_cartorial_dado'] ?? null;

        return filled($id) ? (string) $id : null;
    }

    /**
     * Consulta Adagio por el documento de la cuenta y deja en
     * `configuracion_adicional` si el propietario tiene cartorial:
     * `id_cartorial_dado` + `tem_cartorial=true` si tiene, o sin id y
     * `tem_cartorial=false` si no tiene. Un id guardado de antes que ya
     * no exista en Adagio se retira: la foto deja de ser cierta.
     *
     * Si Adagio no responde (error HTTP, excepción, sin CPF o sin
     * propietario para ese documento) no se toca lo guardado y se devuelve
     * el id que ya hubiera en la cuenta, si lo hay.
     *
     * Con $persistir=false (dry-run) la foto calculada queda solo en la
     * instancia recibida: la cuenta en BD no se toca.
     *
     * @return ?string el id_cartorial_dado vigente tras la consulta
     */
    public function sincronizarCartorial(UserSubsystemAccount $account, bool $persistir = true): ?string
    {
        $documento = $this->limpiarDocumento((string) ($account->user?->cpf ?? ''));
        $subsystem = $account->subsystem;

        if ($documento === '' || ! $subsystem instanceof Subsystem) {
            return $this->idCartorialGuardado($account);
        }

        try {
            $response = $this->request($subsystem, 'GET', 'proprietarios/internos', query: ['documento' => $documento]);
        } catch (\Throwable) {
            return $this->idCartorialGuardado($account);
        }

        if ($response->failed()) {
            return $this->idCartorialGuardado($account);
        }

        $usuario = $this->extraerUsuario($response);

        if (empty($usuario['id']) && empty($usuario['email'])) {
            return $this->idCartorialGuardado($account);
        }

        $idCartorialDado = $this->extraerIdCartorialDado($usuario);
        $this->guardarCartorialEnConfiguracion($account, $idCartorialDado, $persistir);

        return $idCartorialDado;
    }

    /**
     * Si el propietario de la cuenta tiene cartorial en Adagio.
     *
     * Consulta y sincroniza como sincronizarCartorial(); ante un fallo de
     * comunicación manda lo que ya hubiera guardado en la cuenta.
     */
    public function tieneCartorial(UserSubsystemAccount $account, bool $persistir = true): bool
    {
        return $this->sincronizarCartorial($account, $persistir) !== null;
    }

    /**
     * Resuelve el id_cartorial_dado de la cuenta.
     *
     * Orden: `configuracion_adicional` (foto vigente), `meta` (legado de
     * las cuentas anteriores a guardar el id en la configuración; al
     * leerlo de ahí se migra a configuracion_adicional sin consultar
     * Adagio) y, si no está en ninguna, sincronizarCartorial().
     */
    public function resolverIdCartorialDado(UserSubsystemAccount $account): ?string
    {
        $idCartorialDado = $this->idCartorialGuardado($account);

        if ($idCartorialDado !== null) {
            $this->guardarCartorialEnConfiguracion($account, $idCartorialDado);

            return $idCartorialDado;
        }

        return $this->sincronizarCartorial($account);
    }

    /**
     * Id cartorial guardado en la cuenta sin consultar Adagio:
     * primero configuracion_adicional, después meta (legado).
     */
    private function idCartorialGuardado(UserSubsystemAccount $account): ?string
    {
        $configuracion = $account->configuracion_adicional ?? [];

        if (filled($configuracion['id_cartorial_dado'] ?? null)) {
            return (string) $configuracion['id_cartorial_dado'];
        }

        $meta = $account->meta ?? [];

        return filled($meta['id_cartorial_dado'] ?? null)
            ? (string) $meta['id_cartorial_dado']
            : null;
    }

    /**
     * Id cartorial guardado en configuracion_adicional de la cuenta.
     *
     * Es la foto que dejan sincronizarCartorial(), getUserStatus() y el
     * alta: si la cuenta no tiene id guardado, se da por hecho que no hay
     * cartorial que desactivar, sin consultar Adagio en el momento de la
     * suspensión. A diferencia de resolverIdCartorialDado(), aquí no se
     * mira meta (legado) ni se sincroniza en vivo.
     */
    private function idCartorialDesdeConfiguracion(UserSubsystemAccount $account): ?string
    {
        $configuracion = $account->configuracion_adicional ?? [];

        return filled($configuracion['id_cartorial_dado'] ?? null)
            ? (string) $configuracion['id_cartorial_dado']
            : null;
    }

    /**
     * Escribe en configuracion_adicional la presencia/ausencia de cartorial
     * y persiste la cuenta solo si la foto cambia. Con $persistir=false la
     * foto queda en la instancia recibida pero no se guarda (dry-run).
     *
     * @return array<string, mixed> la configuración resultante
     */
    private function guardarCartorialEnConfiguracion(UserSubsystemAccount $account, ?string $idCartorialDado, bool $persistir = true): array
    {
        $configuracion = $account->configuracion_adicional ?? [];

        // La clave se llamaba tiene_cartorial; al escribir la foto nueva se
        // retira la vieja para que no queden las dos en la cuenta.
        unset($configuracion['tiene_cartorial']);

        if ($idCartorialDado !== null) {
            $configuracion['id_cartorial_dado'] = $idCartorialDado;
            $configuracion['tem_cartorial'] = true;
        } else {
            unset($configuracion['id_cartorial_dado']);
            $configuracion['tem_cartorial'] = false;
        }

        if ($configuracion !== ($account->configuracion_adicional ?? [])) {
            $account->forceFill(['configuracion_adicional' => $configuracion]);

            if ($persistir) {
                $account->save();
            }
        }

        return $configuracion;
    }

    private function limpiarDocumento(string $documento): string
    {
        return preg_replace('/\D/', '', $documento) ?? '';
    }

    private function resolverEntidad(array $userData, Subsystem $subsystem): string
    {
        $entidad = strtolower((string) ($userData['entidad'] ?? $subsystem->api_config['entidad_default'] ?? ''));

        if (! isset(self::ENTIDAD_CONTEXTO[$entidad])) {
            throw new RuntimeException(
                "[Adagio] entidade inválida ou não informada: '{$entidad}'. Valores permitidos: "
                .implode(', ', array_keys(self::ENTIDAD_CONTEXTO)),
            );
        }

        return $entidad;
    }

    private function resolverContextoId(array $userData, Subsystem $subsystem): string
    {
        return self::ENTIDAD_CONTEXTO[$this->resolverEntidad($userData, $subsystem)];
    }

    private function resolverGrupoId(array $userData, Subsystem $subsystem): int
    {
        return self::GRUPO_POR_ENTIDAD[$this->resolverEntidad($userData, $subsystem)];
    }

    private function resolveSubsystem(): Subsystem
    {
        return Subsystem::proveedorIdentidad()->activos()->firstOrFail();
    }

    /**
     * Reinicia la contraseña de un usuario en Adagio.
     *
     * @param  string  $newPassword  //unsupported, Adagio generates e link and send it by email to user
     */
    public function resetPassword(UserSubsystemAccount $account, string $newPassword): SubsystemOperationResult
    {
        $baseUrl = rtrim((string) $account->subsystem->api_url, '/');

        // ADAGIO_BASE_URL termina en /api,
        // pero el endpoint de reset está fuera de /api.
        $baseUrl = preg_replace('/\/api$/', '', $baseUrl);

        $response = Http::timeout(
            $account->subsystem->api_config['timeout'] ?? 30
        )->post($baseUrl.'/password/email', [
            'email' => $account->credencial_usuario,
        ]);

        if ($response->failed()) {
            return SubsystemOperationResult::fail(
                'Adagio recusou a solicitação de redefinição de senha',
                $response->json() ?? []
            );
        }

        return SubsystemOperationResult::ok(
            mensaje: 'Solicitação de redefinição de senha enviada ao Adagio',
            raw: $response->json() ?? []
        );
    }

    // public function verificaEstadoRemoto(): bool
    // {
    //     // alterarStatus ya confirma con 200 + {"status": "Usuário desativado"}
    //     // y no hay endpoint documentado para leer el estado.
    //     return false;
    // }
}
