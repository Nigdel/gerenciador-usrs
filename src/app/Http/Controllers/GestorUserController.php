<?php

namespace App\Http\Controllers;

use App\Contracts\IdentityProviderInterface;
use App\Enums\MotivoSuspensionGestor;
use App\Enums\OperationType;
use App\Exceptions\ProvisioningException;
use App\Http\Requests\GestorUserListRequest;
use App\Http\Requests\GestorUserRequest;
use App\Http\Requests\OffboardGestorUserRequest;
use App\Http\Requests\SuspendGestorUserManagerRequest;
use App\Http\Requests\SuspendGestorUserRequest;
use App\Http\Requests\SyncGestorUserRequest;
use App\Models\CartorialDocumento;
use App\Models\GestorUser;
use App\Models\ProvisioningOperation;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use App\Rules\Cpf;
use App\Services\AuditService;
use App\Services\GestorUserCartorialService;
use App\Services\GestorUserReactivationService;
use App\Services\GestorUserSuspensionService;
use App\Services\ProvisioningOperationService;
use App\Services\Subsystems\CartorialService;
use App\Services\Subsystems\GlpiMediosService;
use App\Services\SubsystemServiceRegistry;
use App\Services\Termos\PendenciasDevolucaoService;
use App\Services\UserDataSyncService;
use App\Services\UserOffboardingService;
use App\Services\UserProvisioningService;
use App\Services\UserSuspensionService;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;
use ValueError;

class GestorUserController extends Controller
{
    /**
     * Entradas del histórico por página.
     *
     * Vive aquí y no en la vista para que los tests puedan derivar de él el
     * volumen de datos que necesitan: si el número cambia, los tests siguen
     * comprobando la paginación en vez de romperse por un literal.
     */
    public const HISTORIAL_POR_PAGINA = 10;

    public function __construct(
        private readonly UserProvisioningService $provisioningService,
        private readonly UserSuspensionService $suspensionService,
        private readonly UserOffboardingService $offboardingService,
        private readonly UserDataSyncService $syncService,
        private readonly ProvisioningOperationService $operationService,
        private readonly GestorUserReactivationService $gestorReactivationService,
        private readonly GestorUserSuspensionService $gestorSuspensionService,
        private readonly GestorUserCartorialService $cartorialService,
        private readonly GlpiMediosService $mediosGlpi,
        private readonly SubsystemServiceRegistry $registry,
        private readonly AuditService $audit,
    ) {}

    public function index(GestorUserListRequest $request): View
    {
        $this->authorize('viewAny', GestorUser::class);

        // `dp` busca y lista gestores, pero sin el filtro de subsistema: no
        // trabaja con cuentas de subsistemas, así que ese criterio ni se le
        // ofrece ni se le aplica aunque llegue en la URL.
        $esDp = $request->user()?->isDp() ?? false;

        $gestorUsers = GestorUser::query()
            ->withCount('subsystemAccounts')
            ->buscar($request->busqueda())
            ->delEstado($request->estado())
            ->enSubsistema($esDp ? null : $request->subsistema())
            ->orderBy('nombre_completo')
            // withQueryString es lo que mantiene los filtros al ir a la
            // página 2; sin él el listado vuelve a mostrarlo todo.
            ->paginate(25)
            ->withQueryString();

        // El propio listado siempre trae todos los subsistemas: el desplegable
        // de filtro no puede ofrecerse solo los que ya se está filtrando.
        $subsistemas = $esDp
            ? collect()
            : Subsystem::query()->orderBy('nombre')->get();

        return view('gestor-users.index', [
            'gestorUsers' => $gestorUsers,
            'subsistemas' => $subsistemas,
            'filtros' => $request->only('q', 'estado', 'subsistema'),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', GestorUser::class);

        return view('gestor-users.create', [
            'subsystems' => Subsystem::query()->activos()->orderBy('nombre')->get(),
        ]);
    }

    public function lookupByCpf(Request $request): JsonResponse
    {
        $this->authorize('create', GestorUser::class);

        // Mismo criterio que GestorUserRequest: la búsqueda y el alta tienen
        // que validar la misma cadena. Sin esto, un CPF con dígitos
        // verificadores inválidos llegaba a Adagio, devolvía "no encontrado"
        // y el operador solo descubría el problema al enviar el formulario.
        if (is_string($request->input('cpf'))) {
            $request->merge(['cpf' => preg_replace('/\D/', '', $request->input('cpf'))]);
        }

        $cpf = $request->validate([
            'cpf' => ['required', 'string', 'max:20', new Cpf],
        ])['cpf'];

        try {
            $identityProvider = $this->registry->resolveIdentityProvider();

            if (! $identityProvider instanceof IdentityProviderInterface) {
                throw new ProvisioningException('O provedor de identidade não permite buscas por CPF.');
            }

            $user = $identityProvider->findByCpf($cpf);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'Não foi possível consultar o CPF no Adagio.',
            ], 503);
        }

        if (! $user) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found' => true,
            'user' => array_filter([
                'cpf' => $user['cpf'] ?? $cpf,
                'nombre_completo' => $user['nombre_completo'] ?? null,
                'email_personal' => $user['email_personal'] ?? null,
                'email_corporativo' => $user['email_corporativo'] ?? $user['email_personal'] ?? null,
                'usuario' => $user['usuario'] ?? null,
            ], static fn ($value) => $value !== null && $value !== ''),
        ]);
    }

    /**
     * Alta de un usuario (Fase 3.2).
     *
     * Se guarda el usuario y se propone el login de forma síncrona —una
     * consulta a Adagio y un INSERT, y el operador necesita la ficha ya
     * creada para poder redirigir— y se encola el alta en cada subsistema. La
     * respuesta dice "em andamento", nunca "creado": en este punto ninguna cuenta
     * se ha tocado todavía.
     */
    public function store(GestorUserRequest $request): RedirectResponse
    {
        $this->authorize('create', GestorUser::class);

        try {
            $resultado = $this->provisioningService->provisionar($request->validated());
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('gestor-users.create')
                ->withInput()
                ->with('error', $this->mensajeAlOperador($exception));
        }

        $gestorUser = $resultado['gestor_user'];
        $subsistemas = $resultado['subsistemas'];

        if ($subsistemas->isEmpty()) {
            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('warning', 'O usuário foi criado, mas não há subsistemas ativos onde cadastrá-lo.');
        }

        $operacion = $this->operationService->describir(
            OperationType::Alta,
            $gestorUser,
            $subsistemas,
            // El payload va cifrado (encrypted:array) y lleva la contraseña
            // general, que es lo que los drivers necesitan para crearla.
            $resultado['datos'],
        );

        $this->operationService->despachar($operacion);

        // Los datos de entrada, no los de la operación: el payload lleva la
        // contraseña general en claro y el registro de auditoría se limpia
        // solo, pero no hace falta darle la razón para pedírsela.
        $this->audit->log(AuditService::USUARIO_CREADO, [
            'gestor_user_id' => $gestorUser->id,
            'nombre_completo' => $gestorUser->nombre_completo,
            'cpf' => $gestorUser->cpf,
            'operacion_id' => $operacion->uuid,
            'subsistemas' => $operacion->cuentas->pluck('subsistema')->all(),
        ]);

        return $this->redirigirTrasEncolar(
            $gestorUser,
            $operacion,
            $resultado['login_no_verificado'] ?? null,
        );
    }

    public function show(Request $request, GestorUser $gestorUser): View
    {
        // La entrada a la ficha es `viewCartorial`: quien la tiene ve los
        // datos básicos, el cartorial y los termos. La ficha completa
        // (cuentas, operaciones, histórico) exige además `view`, y solo se
        // carga para quien la tiene; `dp` ni siquiera recibe esas consultas.
        $this->authorize('viewCartorial', $gestorUser);

        $verFichaCompleta = $request->user()?->can('view', $gestorUser) ?? false;

        if ($verFichaCompleta) {
            $gestorUser->load('subsystemAccounts.subsystem');

            $subsistemasDisponibles = Subsystem::query()
                ->activos()
                ->whereNotIn('id', $gestorUser->subsystemAccounts->pluck('subsystem_id'))
                ->orderBy('nombre')
                ->get();

            // El histórico crece sin límite (cada cambio de estado de cada
            // cuenta escribe una fila), así que va paginado en vez de recortado:
            // con `limit(50)` el operador no tenía forma de llegar a nada más
            // reciente que las 50 últimas, ni de ver que había más.
            // `latest('id')` desempaeta por id además de por fecha: dos cambios
            // del mismo segundo son indistinguibles al ordenar, y sin un
            // desempate estable una fila puede repetirse o perderse al pasar de
            // página.
            $historial = $gestorUser->historial()
                ->latest('id')
                ->paginate(self::HISTORIAL_POR_PAGINA)
                ->withQueryString();

            // Las 10 últimas operaciones con su detalle por cuenta, que es lo
            // que alimenta el polling del panel (Fase 3.2).
            $operaciones = $gestorUser->operaciones()->with('cuentas')->limit(10)->get();
        } else {
            $subsistemasDisponibles = collect();
            $historial = new LengthAwarePaginator([], 0, self::HISTORIAL_POR_PAGINA);
            $operaciones = collect();
        }

        return view('gestor-users.show', [
            'gestorUser' => $gestorUser,
            // Solo se pueden vincular subsistemas activos en los que el gestor
            // todavía não tem conta: el alta de una cuenta es única por
            // gestor y subsistema.
            'subsistemasDisponibles' => $subsistemasDisponibles,
            'historial' => $historial,
            'operaciones' => $operaciones,
            // El cartorial: los bloques que documentan a esta persona. Los arma
            // el servicio, no la vista, porque van a crecer sección a sección.
            // El panel de GLPI lleva solo los medios atribuidos: sin la fila
            // de login/id externo de la cuenta.
            'cartorial' => $this->cartorialService->bloques($gestorUser),
            // Los documentos del cartorial no viajan aquí: viven en Adagio y
            // se piden bajo demanda al activar la pestaña (cartorialDocumentos).
            // Los termos emitidos para esta persona, con su ciclo de vida.
            'cartorialTermos' => $this->cartorialService->termosDe($gestorUser),
            // Quais termos já viajaram ao cartorial (para o ícone de reenvio).
            'termosEnviadosCartorial' => $this->cartorialService->idsTermosEnviadosCartorial($gestorUser),
            // Catálogo de tipos para el selector de subida de documentos,
            // ordenado por nombre para encontrarlo en el desplegable.
            'tiposDocumentosCartorial' => $this->tiposDocumentosCartorial(),
        ]);
    }

    /**
     * Tipos de documento del cartorial (id => nombre en Adagio), ordenados
     * por nombre. El catálogo es `config/cartorial_tipos_documento.php`.
     *
     * @return array<int, string>
     */
    private function tiposDocumentosCartorial(): array
    {
        $tipos = (array) config('cartorial_tipos_documento', []);

        uksort($tipos, function (int $a, int $b) use ($tipos): int {
            $comparacion = Str::lower(Str::ascii((string) ($tipos[$a] ?? '')))
                <=> Str::lower(Str::ascii((string) ($tipos[$b] ?? '')));

            return $comparacion !== 0 ? $comparacion : ($a <=> $b);
        });

        return $tipos;
    }

    /**
     * El detalle de un medio del gestor, tal como está en el inventario de GLPI.
     *
     * Es lo que se abre al pulsar el nombre de un medio en el listado del
     * cartorial: los datos no vienen en la respuesta de la ficha (son muchos,
     * y la ficha se abre en cada consulta), así que se piden aquí, bajo demanda
     * y solo para el medio que se ha pulsado.
     */
    public function medio(
        GestorUser $gestorUser,
        string $tipo,
        string $id,
    ): JsonResponse {
        $this->authorize('viewCartorial', $gestorUser);

        $cuenta = $gestorUser->subsystemAccounts
            ->first(fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'glpi');

        if ($cuenta === null || $cuenta->subsystem === null) {
            abort(404);
        }

        $medio = $this->mediosGlpi->medio($cuenta->subsystem, $tipo, $id);

        if ($medio === null) {
            abort(404);
        }

        // Los últimos adjuntos (fotos o documentos) viajan con su URL de
        // descarga servida por esta ruta: el modal los pinta como iconos y
        // al pulsarlos se abren en una pestaña nueva.
        return response()->json([
            ...$medio,
            'adjuntos' => $this->adjuntosMedio($gestorUser, $cuenta, $tipo, $id),
        ]);
    }

    /**
     * El contenido de un adjunto del medio en GLPI (foto o documento),
     * servido en línea: como miniatura en el modal o abierto en una
     * pestaña nueva. Solo si el documento está enlazado a este medio.
     */
    public function documentoMedio(
        GestorUser $gestorUser,
        string $tipo,
        string $id,
        string $documento,
    ): Response {
        $this->authorize('viewCartorial', $gestorUser);

        $cuenta = $gestorUser->subsystemAccounts
            ->first(fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'glpi');

        if ($cuenta === null || $cuenta->subsystem === null || ! ctype_digit($documento)) {
            abort(404);
        }

        $adjunto = $this->mediosGlpi->contenidoDocumentoMedio($cuenta->subsystem, $tipo, $id, (int) $documento);

        if ($adjunto === null) {
            abort(404);
        }

        $nombre = $adjunto['nombre'] ?? 'documento';
        $nombre = str_replace(['"', '\\', "\r", "\n"], '', basename($nombre));

        return response($adjunto['contenido'], 200, [
            'Content-Type' => $adjunto['mime'],
            'Content-Disposition' => 'inline; filename="'.$nombre.'"',
        ]);
    }

    /**
     * Los medios de GLPI sin asignar, en el formato del Select2 del modal
     * de atribución: id «Tipo:id» y texto legible, filtrados por `q`
     * (nombre o serial) en el servidor.
     */
    public function mediosDisponibles(Request $request, GestorUser $gestorUser): JsonResponse
    {
        $this->authorize('actualizarTermo', $gestorUser);

        $cuenta = $gestorUser->subsystemAccounts
            ->first(fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'glpi');

        if ($cuenta === null || $cuenta->subsystem === null) {
            return response()->json(['message' => 'Não foi possível consultar o GLPI.'], 404);
        }

        $busqueda = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        $medios = $this->mediosGlpi->buscarMediosDisponibles(
            $cuenta->subsystem,
            $busqueda !== '' ? $busqueda : null,
        );

        // Sin resultados porque GLPI no respondió (p. ej. sin VPN) no es
        // lo mismo que sin medios disponibles: se dice explícitamente.
        if ($medios === [] && $this->mediosGlpi->falloEnUltimaConsulta()) {
            return response()->json(['message' => 'Não foi possível consultar os meios no GLPI.'], 502);
        }

        $resultados = array_map(fn (array $medio): array => [
            'id' => $medio['tipo'].':'.$medio['id'],
            'text' => $medio['texto'],
        ], $medios);

        return response()->json([
            'results' => $resultados,
            'pagination' => ['more' => false],
        ]);
    }

    /**
     * Atribuye el medio indicado al usuario en GLPI (`users_id`) y
     * resincroniza el listado de la card para que aparezca ya asignado.
     */
    public function asignarMedio(
        GestorUser $gestorUser,
        string $tipo,
        string $id,
    ): JsonResponse {
        $this->authorize('actualizarTermo', $gestorUser);

        $cuenta = $gestorUser->subsystemAccounts
            ->first(fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'glpi');

        $glpiUserId = $cuenta !== null ? (int) $cuenta->external_account_id : 0;

        if ($cuenta === null || $cuenta->subsystem === null || $glpiUserId <= 0) {
            return response()->json([
                'message' => 'O gestor não tem conta no GLPI.',
            ], 422);
        }

        $resultado = $this->mediosGlpi->asignarUsuario($cuenta->subsystem, $tipo, $id, $glpiUserId);

        if (! $resultado['ok']) {
            return response()->json([
                'message' => $resultado['mensaje'] ?? 'Não foi possível atribuir o meio ao usuário.',
            ], 422);
        }

        $this->mediosGlpi->sincronizarMedios($cuenta);

        return response()->json(['mensaje' => 'Meio atribuído ao usuário no GLPI.']);
    }

    /**
     * Si el medio puede desasignarse del usuario: sin entrega firmada ni
     * documento de entrega en el cartorial, o con la devolução ya firmada.
     */
    public function estadoEntregaMedio(
        GestorUser $gestorUser,
        string $tipo,
        string $id,
        PendenciasDevolucaoService $pendencias,
    ): JsonResponse {
        $this->authorize('actualizarTermo', $gestorUser);

        return response()->json($pendencias->estadoEntregaMedio($gestorUser->id, $tipo, $id));
    }

    /**
     * Desasigna el medio del usuario en GLPI (`users_id` en 0), previa
     * comprobación documental: con entrega firmada o en el cartorial hay
     * que generar antes el termo de devolução.
     *
     * El destino indicado se recoge pero hoy no se aplica: en el futuro
     * aquí se moverá también la ubicación del medio en GLPI.
     */
    public function desasignarMedio(
        Request $request,
        GestorUser $gestorUser,
        string $tipo,
        string $id,
        PendenciasDevolucaoService $pendencias,
    ): JsonResponse {
        $this->authorize('actualizarTermo', $gestorUser);

        $request->validate([
            'destino' => ['nullable', 'string', 'max:255'],
        ]);

        $estado = $pendencias->estadoEntregaMedio($gestorUser->id, $tipo, $id);

        if (! ($estado['puede_desasignar'] ?? false)) {
            return response()->json([
                'message' => $estado['motivo'] ?? 'Não é possível desatribuir o meio.',
                'estado' => $estado,
            ], 422);
        }

        $cuenta = $gestorUser->subsystemAccounts
            ->first(fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'glpi');

        if ($cuenta === null || $cuenta->subsystem === null) {
            return response()->json([
                'message' => 'O gestor não tem conta no GLPI.',
                'estado' => $estado,
            ], 422);
        }

        $resultado = $this->mediosGlpi->desasignarUsuario($cuenta->subsystem, $tipo, $id, (int) $cuenta->external_account_id);

        if (! $resultado['ok']) {
            return response()->json([
                'message' => $resultado['mensaje'] ?? 'Não foi possível desatribuir o meio do usuário.',
                'estado' => $estado,
            ], 422);
        }

        $this->mediosGlpi->sincronizarMedios($cuenta);

        return response()->json([
            'mensaje' => 'Meio desatribuído do usuário no GLPI.',
            'estado' => $estado,
        ]);
    }

    /**
     * Sube fotos al medio en GLPI como documentos enlazados a él.
     *
     * Solo se ofrece cuando el medio todavía no tiene adjuntos: si ya los
     * tiene, el modal muestra los que hay. Devuelve la lista fresca de
     * adjuntos para repintar el modal sin recargar la ficha.
     */
    public function subirDocumentosMedio(
        Request $request,
        GestorUser $gestorUser,
        string $tipo,
        string $id,
    ): JsonResponse {
        $this->authorize('actualizarTermo', $gestorUser);

        $cuenta = $gestorUser->subsystemAccounts
            ->first(fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'glpi');

        if ($cuenta === null || $cuenta->subsystem === null) {
            return response()->json([
                'message' => 'Não foi possível consultar o meio no GLPI.',
                'adjuntos' => [],
                'subidas' => 0,
                'errores' => [],
            ], 404);
        }

        // mimetypes/mimes miran el contenido real del archivo (no la
        // extensión del cliente) y excluyen el SVG: solo imágenes raster.
        $request->validate([
            'fotos' => ['required', 'array', 'min:1', 'max:10'],
            'fotos.*' => ['required', 'file', 'mimetypes:image/png,image/jpeg,image/gif,image/webp,image/bmp', 'mimes:png,jpg,jpeg,gif,webp,bmp', 'max:10240'],
        ]);

        $subidas = 0;
        $errores = [];

        foreach ((array) $request->file('fotos', []) as $foto) {
            $nombre = (string) $foto->getClientOriginalName();
            $contenido = (string) (file_get_contents($foto->getRealPath()) ?: '');

            $resultado = $this->mediosGlpi->subirDocumentoMedio(
                $cuenta->subsystem,
                $tipo,
                $id,
                $contenido,
                $nombre,
                $foto->getClientMimeType() ?: null,
            );

            if ($resultado['ok']) {
                $subidas++;
            } else {
                $errores[] = $nombre.': '.($resultado['mensaje'] ?? 'Não foi possível enviar o arquivo ao GLPI.');
            }
        }

        return response()->json([
            'adjuntos' => $this->adjuntosMedio($gestorUser, $cuenta, $tipo, $id),
            'subidas' => $subidas,
            'errores' => $errores,
            'mensaje' => $subidas > 0 ? 'Foto(s) enviada(s) ao GLPI.' : null,
        ], $subidas > 0 ? 200 : 422);
    }

    /**
     * Los adjuntos recientes del medio con la URL de descarga de esta
     * aplicación, tal como viajan al modal.
     *
     * @return list<array<string, mixed>>
     */
    private function adjuntosMedio(GestorUser $gestorUser, UserSubsystemAccount $cuenta, string $tipo, string $id): array
    {
        return array_map(fn (array $adjunto): array => [
            ...$adjunto,
            'url' => route('gestor-users.medios.documento', [$gestorUser, $tipo, $id, $adjunto['id']]),
        ], $this->mediosGlpi->adjuntosRecientes($cuenta->subsystem, $tipo, $id));
    }

    /**
     * Los documentos del cartorial del gestor, tal como están en Adagio.
     *
     * Es lo que se muestra al activar la pestaña Cartorial: los archivos
     * viven en Adagio, así que se piden bajo demanda y no vienen en la
     * respuesta de la ficha. El id del cartorial es el guardado en
     * configuracion_adicional de la cuenta de Adagio; sin ese id no hay
     * nada que consultar y el listado viene vacío.
     */
    public function cartorialDocumentos(
        GestorUser $gestorUser,
        CartorialService $cartorial,
    ): JsonResponse {
        $this->authorize('viewCartorial', $gestorUser);

        $cuenta = $gestorUser->subsystemAccounts
            ->first(fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'adagio');

        $idCartorialDado = $cuenta?->configuracion_adicional['id_cartorial_dado'] ?? null;

        if ($cuenta === null || $cuenta->subsystem === null || blank($idCartorialDado)) {
            return response()->json([
                'documentos' => [],
                'envios' => $this->enviosCartorialLocales($cuenta),
                'mensaje' => 'O gestor não tem cartorial no Adagio.',
            ]);
        }

        $resultado = $cartorial->obtenerDocumentos($idCartorialDado, $cuenta->subsystem);

        if (! $resultado->success) {
            return response()->json([
                'message' => $resultado->mensaje ?? 'Não foi possível consultar os documentos no Adagio.',
            ], 502);
        }

        $documentos = array_map(fn (array $archivo): array => [
            'id' => $archivo['id'] ?? null,
            'arquivo_type' => $archivo['arquivo_type'] ?? null,
            'tipo_nombre' => $archivo['tipo_nombre'] ?? null,
            'url' => $archivo['url'] ?? $archivo['src'] ?? null,
            'data_vencimento' => $archivo['pivot']['data_vencimento'] ?? null,
            'aprovado' => $archivo['pivot']['aprovado'] ?? null,
        ], $resultado->raw['arquivos'] ?? []);

        // Alfabético por tipo de documento (sin acentos ni mayúsculas); los
        // de tipo desconocido (sin nombre en el catálogo) van al final.
        usort($documentos, function (array $a, array $b): int {
            $nombreA = filled($a['tipo_nombre'] ?? null) ? Str::lower(Str::ascii($a['tipo_nombre'])) : null;
            $nombreB = filled($b['tipo_nombre'] ?? null) ? Str::lower(Str::ascii($b['tipo_nombre'])) : null;

            if ($nombreA === null || $nombreB === null) {
                return $nombreA === $nombreB ? 0 : ($nombreA === null ? 1 : -1);
            }

            return ($nombreA <=> $nombreB) ?: (($a['id'] ?? 0) <=> ($b['id'] ?? 0));
        });

        return response()->json([
            'documentos' => $documentos,
            'envios' => $this->enviosCartorialLocales($cuenta),
            'mensaje' => $resultado->mensaje,
        ]);
    }

    /**
     * Los envíos de documentos registrados en esta aplicación para la cuenta
     * de Adagio del gestor (los que encola `CartorialDocumentosService`).
     *
     * Viajan junto a los documentos que ya están en Adagio: aquellos
     * residen allí, pero estos tienen estado propio (`pendiente`, `enviado`
     * o `error`, con sus intentos y el último error), que es lo que la
     * pestaña necesita para decir en qué va cada subida y permitir
     * reintentar la que falló.
     *
     * @return list<array<string, mixed>>
     */
    private function enviosCartorialLocales(?UserSubsystemAccount $cuenta): array
    {
        if ($cuenta === null) {
            return [];
        }

        $tipos = (array) config('cartorial_tipos_documento', []);

        return CartorialDocumento::query()
            ->where('user_subsystem_account_id', $cuenta->id)
            ->latest('id')
            ->get()
            ->map(fn (CartorialDocumento $documento): array => [
                'id' => $documento->id,
                'tipo' => $documento->tipo,
                'tipo_nombre' => $tipos[$documento->tipo] ?? null,
                'data_vencimento' => $documento->data_vencimiento?->format('Y-m-d'),
                'estado' => $documento->estado->value,
                'estado_etiqueta' => $documento->estado->etiqueta(),
                'intentos' => $documento->intentos,
                'error' => $documento->mensajeErrorVisible(),
                'created_at' => $documento->created_at?->format('d/m/Y H:i'),
            ])
            ->all();
    }

    /**
     * La ficha del cartorial del gestor, tal como está en Adagio.
     *
     * Se pide al activar la pestaña Cartorial, en diferido: consultar a
     * Adagio en cada carga de la ficha hacía esperar la página entera por
     * una sección que quizá no se mira. Los datos ya vienen mapeados del
     * servicio (incluido el aviso cuando Adagio no responde).
     */
    public function cartorialFicha(GestorUser $gestorUser): JsonResponse
    {
        $this->authorize('viewCartorial', $gestorUser);

        return response()->json($this->cartorialService->fichaCartorial($gestorUser));
    }

    /**
     * Sincroniza los medios de este gestor con GLPI y devuelve la tabla repintada.
     *
     * Se llama en segundo plano al cargar la ficha: refresca solo a este
     * gestor (tipo+id en configuracion_adicional) y devuelve el HTML del
     * listado ya actualizado para reemplazarlo sin recargar la página. La
     * tabla inicial sale de lo guardado, así que si esto falla la ficha
     * queda como estaba.
     */
    public function sincronizarMedios(GestorUser $gestorUser): JsonResponse
    {
        $this->authorize('viewCartorial', $gestorUser);

        $cuenta = $gestorUser->subsystemAccounts
            ->first(fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'glpi');

        if ($cuenta === null) {
            return response()->json(['html' => '']);
        }

        $this->mediosGlpi->sincronizarMedios($cuenta);

        $html = view('gestor-users._cartorial-medios', [
            'tabla' => $this->cartorialService->tablaMedios($gestorUser, $cuenta),
            'gestorUser' => $gestorUser,
        ])->render();

        return response()->json(['html' => $html]);
    }

    /**
     * Estado de una operación, para el polling del panel (Fase 3.2).
     *
     * Es un GET de solo lectura con la misma autorización que la ficha: quien
     * puede ver al usuario puede ver lo que se le está haciendo. Solo devuelve
     * el desglose por cuenta —subsistema, estado, mensaje e intentos—, nunca
     * el payload, que en el alta lleva la contraseña general.
     */
    public function operacion(
        GestorUser $gestorUser,
        string $operacion,
        ProvisioningOperationService $operaciones,
    ): JsonResponse {
        $this->authorize('view', $gestorUser);

        // 404 y no 403 a propósito: si la operación es de otra persona, su
        // existencia tampoco es información que deba darse.
        abort_unless(
            $gestorUser->operaciones()->where('uuid', $operacion)->exists(),
            404,
        );

        return response()->json(
            $operaciones->serializar($gestorUser->operaciones()->where('uuid', $operacion)->firstOrFail()),
        );
    }

    /**
     * Reintenta una cuenta que terminó con error (Sprint 1.2).
     *
     * Autorizar con la ability del tipo de operación y no con una propia: el
     * reintento repite la acción original, así que no puede autorizar a más
     * gente que la que podía hacerla la primera vez.
     */
    public function reintentar(
        GestorUser $gestorUser,
        string $operacion,
        int $cuenta,
        ProvisioningOperationService $operaciones,
    ): RedirectResponse {
        $fila = $gestorUser->operaciones()
            ->where('uuid', $operacion)
            ->firstOrFail()
            ->cuentas()
            ->findOrFail($cuenta);

        $this->authorize($fila->operacion->tipo->ability(), $gestorUser);

        try {
            $operaciones->reintentar($fila);
        } catch (ProvisioningException $exception) {
            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('error', $exception->getMessage());
        }

        $this->audit->log(AuditService::OPERACION_REINTENTADA, [
            'gestor_user_id' => $gestorUser->id,
            'operacion_id' => $fila->operacion->uuid,
            'subsistema' => $fila->subsistema,
            'cuenta' => $fila->id,
        ]);

        return redirect()
            ->route('gestor-users.show', $gestorUser)
            ->with('success', sprintf(
                'Tentativa de reprocessamento em andamento para %s. O resultado aparecerá nesta mesma ficha.',
                $fila->subsistema ?: 'o subsistema',
            ));
    }

    /**
     * Baja completa (Fase 2.6): deshabilita la cuenta en todos los subsistemas
     * y marca al usuario como dado de baja.
     *
     * Desde la Fase 3.2 sale de la petición: se comprueban las precondiciones y
     * se encola una cuenta por job. El usuario **no** queda marcado de baja
     * todavía —eso ocurre cuando la operación se cierra sin errores, en
     * ProvisioningOperationService::cerrar()—, así que el mensaje dice
     * "em andamento" y no "dado de baja".
     */
    public function offboard(OffboardGestorUserRequest $request, GestorUser $gestorUser): RedirectResponse
    {
        $this->authorize('offboard', $gestorUser);

        try {
            $this->offboardingService->validarBaja($gestorUser);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('error', $this->mensajeAlOperador($exception));
        }

        $cuentas = $this->offboardingService->cuentasABajas($gestorUser);

        if ($cuentas->isEmpty()) {
            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('warning', 'O usuário não tem contas em subsistemas para desligar.');
        }

        $motivo = $request->validated('motivo_baja');

        $operacion = $this->operationService->describir(
            OperationType::Baja,
            $gestorUser,
            $cuentas,
            ['motivo_baja' => $motivo],
        );

        $this->operationService->despachar($operacion);

        $this->audit->log(AuditService::USUARIO_DADO_DE_BAJA, [
            'gestor_user_id' => $gestorUser->id,
            'nombre_completo' => $gestorUser->nombre_completo,
            'operacion_id' => $operacion->uuid,
            'motivo_baja' => $motivo,
            'cuentas' => $cuentas->pluck('subsistema')->all(),
        ]);

        return $this->redirigirTrasEncolar($gestorUser, $operacion);
    }

    public function suspendManager(
        SuspendGestorUserManagerRequest $request,
        GestorUser $gestorUser,
    ): RedirectResponse {
        $this->authorize('suspendManager', $gestorUser);

        try {
            $motivo = MotivoSuspensionGestor::from($request->validated('motivo_suspension_gestor'));
        } catch (ValueError) {
            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('error', 'Motivo de suspensão inválido.');
        }

        try {
            $operacion = $this->gestorSuspensionService->suspender(
                $gestorUser,
                $motivo,
                inicio: $request->validated('inicio_suspension_gestor') ?: null,
                fin: $request->validated('fin_suspension_gestor') ?: null,
            );
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('error', $this->mensajeAlOperador($exception));
        }

        return $this->redirigirTrasEncolar($gestorUser, $operacion);
    }

    public function reactivateManager(GestorUser $gestorUser): RedirectResponse
    {
        $this->authorize('reactivateManager', $gestorUser);

        try {
            $operacion = $this->gestorReactivationService->reactivar($gestorUser);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('error', $this->mensajeAlOperador($exception));
        }

        return $this->redirigirTrasEncolar($gestorUser, $operacion);
    }

    /**
     * Revierte una baja: reactiva las cuentas en los subsistemas y devuelve al
     * usuario a activo.
     */
    public function reactivate(GestorUser $gestorUser): RedirectResponse
    {
        $this->authorize('offboard', $gestorUser);

        try {
            $this->offboardingService->validarReactivacion($gestorUser);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('error', $this->mensajeAlOperador($exception));
        }

        $cuentas = $this->offboardingService->cuentasAReactivar($gestorUser);

        if ($cuentas->isEmpty()) {
            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('success', 'Não há contas desligadas para reativar.');
        }

        $operacion = $this->operationService->describir(
            OperationType::Reactivacion,
            $gestorUser,
            $cuentas,
        );

        $this->operationService->despachar($operacion);

        $this->audit->log(AuditService::USUARIO_REACTIVADO, [
            'gestor_user_id' => $gestorUser->id,
            'nombre_completo' => $gestorUser->nombre_completo,
            'operacion_id' => $operacion->uuid,
            'cuentas' => $cuentas->pluck('subsistema')->all(),
        ]);

        return $this->redirigirTrasEncolar($gestorUser, $operacion);
    }

    public function edit(GestorUser $gestorUser): View
    {
        $this->authorize('update', $gestorUser);

        return view('gestor-users.edit', compact('gestorUser'));
    }

    /**
     * Propaga los datos de contacto del usuario a sus cuentas en subsistemas
     * (Fase 2.7).
     *
     * Es una acción aparte del guardado y no automática a propósito: el
     * operador decide cuándo salir a los subsistemas, en lugar de que corregir
     * una dirección dispare N llamadas externas sin querer.
     */
    public function syncSubsystems(SyncGestorUserRequest $request, GestorUser $gestorUser): RedirectResponse
    {
        $this->authorize('update', $gestorUser);

        $cuentas = $this->syncService->cuentasASincronizar(
            $gestorUser,
            $request->validated('subsistemas') ?: null,
        );

        if ($cuentas->isEmpty()) {
            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('warning', 'O usuário não tem contas nos subsistemas selecionados.');
        }

        $operacion = $this->operationService->describir(
            OperationType::Sincronizacion,
            $gestorUser,
            $cuentas,
        );

        $this->operationService->despachar($operacion);

        $this->audit->log(AuditService::USUARIO_SINCRONIZADO, [
            'gestor_user_id' => $gestorUser->id,
            'operacion_id' => $operacion->uuid,
            'subsistemas' => $cuentas->pluck('subsistema')->all(),
        ]);

        return $this->redirigirTrasEncolar($gestorUser, $operacion);
    }

    public function update(GestorUserRequest $request, GestorUser $gestorUser): RedirectResponse
    {
        $this->authorize('update', $gestorUser);

        $data = $request->validated();

        if (blank($data['password_general'] ?? null)) {
            unset($data['password_general']);
        }

        unset($data['subsistemas']);

        // El diff se calcula antes de actualizar: después, getDirty() ya está
        // limpio y no queda con qué comparar.
        $cambios = $this->diffAuditable($gestorUser, $data);

        $gestorUser->update($data);

        $this->audit->log(AuditService::USUARIO_ACTUALIZADO, [
            'gestor_user_id' => $gestorUser->id,
            'cambios' => $cambios,
        ]);

        return redirect()
            ->route('gestor-users.show', $gestorUser)
            ->with('success', 'Dados do usuário atualizados corretamente.');
    }

    public function destroy(GestorUser $gestorUser): RedirectResponse
    {
        $this->authorize('delete', $gestorUser);

        if ($gestorUser->subsystemAccounts()->exists()) {
            return redirect()
                ->route('gestor-users.index')
                ->with('error', 'Não é possível excluir um usuário que possui contas em subsistemas.');
        }

        $datos = ['gestor_user_id' => $gestorUser->id, 'nombre_completo' => $gestorUser->nombre_completo];
        $gestorUser->delete();

        // Se audita después del borrado, y por eso los datos se copian antes:
        // una vez borrada la fila, el modelo ya no tiene nombre que guardar.
        $this->audit->log(AuditService::USUARIO_ELIMINADO, $datos);

        return redirect()
            ->route('gestor-users.index')
            ->with('success', 'Usuário excluído corretamente.');
    }

    /**
     * Suspensión en uno, varios o todos los subsistemas (Fases 2.3 y 3.2).
     *
     * Los datos de la suspensión (motivo y fechas) viajan en el payload de la
     * operación, no en el job: el job se serializa y las fechas se leen del
     * JSON de la base, así que se guardan como texto ISO.
     */
    public function suspend(SuspendGestorUserRequest $request, GestorUser $gestorUser): RedirectResponse
    {
        $this->authorize('suspend', $gestorUser);

        $cuentas = $this->suspensionService->cuentasASuspender(
            $gestorUser,
            $request->validated('subsistemas') ?: null,
        );

        if ($cuentas->isEmpty()) {
            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('warning', 'O usuário não tem contas nos subsistemas selecionados.');
        }

        $datos = $this->suspensionService->datosDeSuspension([
            'motivo_suspension' => $request->validated('motivo_suspension'),
            'inicio_suspension' => $request->validated('inicio_suspension') ?: null,
            'fin_suspension' => $request->validated('fin_suspension') ?: null,
        ]);

        $operacion = $this->operationService->describir(
            OperationType::Suspension,
            $gestorUser,
            $cuentas,
            // Los mismos datos van también por cuenta: es lo único que el job
            // necesita para ejecutar una, y así no depende de releer la
            // cabecera.
            ['motivo_suspension' => $datos['motivo_suspension']],
            array_fill_keys($cuentas->pluck('id')->all(), $datos),
        );

        $this->operationService->despachar($operacion);

        $this->audit->log(AuditService::USUARIO_SUSPENDIDO, [
            'gestor_user_id' => $gestorUser->id,
            'nombre_completo' => $gestorUser->nombre_completo,
            'operacion_id' => $operacion->uuid,
            'subsistemas' => $cuentas->pluck('subsistema')->all(),
            'motivo_suspension' => $datos['motivo_suspension'],
            'inicio_suspension' => $datos['inicio_suspension'],
            'fin_suspension' => $datos['fin_suspension'],
        ]);

        return $this->redirigirTrasEncolar($gestorUser, $operacion);
    }

    /**
     * Redirección común de las cuatro acciones encoladas.
     *
     * El mensaje es deliberadamente «em andamento» y no «hecho»: en este punto
     * ningún subsistema se ha tocado todavía, y decir lo contrario sería
     * mentirle al operador sobre el estado real de sus cuentas.
     */
    private function redirigirTrasEncolar(
        GestorUser $gestorUser,
        ProvisioningOperation $operacion,
        ?string $aviso = null,
    ): RedirectResponse {
        $mensaje = sprintf(
            '%s (%d conta(s) na fila). O resultado aparecerá nesta mesma ficha.',
            $operacion->tipo->aviso(),
            $operacion->cuentas()->count(),
        );

        // El aviso extra (el login sin verificar del 2.8, por ejemplo) y el de
        // la cola se juntan en un único mensaje: los toasts se renderizan
        // todos en la misma posición fija, así que dos claves a la vez se
        // solaparían.
        $mensajes = array_filter([$aviso, $mensaje]);

        return redirect()
            ->route('gestor-users.show', $gestorUser)
            ->with(count($mensajes) > 1 ? 'warning' : 'success', implode(' ', $mensajes));
    }

    public function resetPassword(GestorUser $gestorUser): RedirectResponse
    {
        $this->authorize('resetPassword', $gestorUser);

        try {
            $resultado = $this->provisioningService->resetAllPasswords($gestorUser);
            $results = $resultado['resultados'];
            $fallos = collect($results)->where('exito', false);

            // Ni la contraseña ni su hash entran en la bitácora. Se anota qué
            // subsistemas la recibieron y cuáles no, que es la información que
            // hace falta para saber si hay que volver a intentarlo, y se
            // no el nombre de la cuenta.
            $this->audit->log(AuditService::USUARIO_CONTRASENA_RESTABLECIDA, [
                'gestor_user_id' => $gestorUser->id,
                'subsistemas' => array_map(
                    fn (array $r): ?string => $r['subsistema'],
                    $results,
                ),
                'fallos' => $fallos->count(),
            ]);

            // La contraseña va en el flash de una sola vez y no se guarda en
            // ningún sitio: en la siguiente petición ya no está. Por eso la
            // vista tiene que avisar de que no se va a repetir.
            $flash = ['contrasena_temporal' => $resultado['contrasena']];

            if ($fallos->isEmpty()) {
                return redirect()
                    ->route('gestor-users.show', $gestorUser)
                    ->with($flash + ['success' => 'Senhas redefinidas corretamente.']);
            }

            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with($flash + [
                    'warning' => 'Algumas senhas não puderam ser redefinidas.',
                    'provisioning_results' => $results,
                ]);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()
                ->route('gestor-users.show', $gestorUser)
                ->with('error', $this->mensajeAlOperador($exception, 'Não foi possível redefinir as senhas'));
        }
    }

    /**
     * Qué campos cambiaron de verdad, en {campo: [antes, después]}.
     *
     * `password_general` queda fuera a propósito, y no solo por no escribir la
     * contraseña nueva: la anterior tampoco se puede registrar, porque en el
     * modelo já está hasheada y el hash es exactamente igual de secreto que la
     * clave. Anotarlo convertiría la bitácora en una segunda copia de la
     * credencial, solo que ilegible. Se anota que cambió, sin más.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, mixed>>
     */
    private function diffAuditable(GestorUser $gestorUser, array $data): array
    {
        $cambios = [];

        foreach ($data as $campo => $valor) {
            if ($campo === 'password_general') {
                $cambios[$campo] = ['cambiada' => true];

                continue;
            }

            if ($gestorUser->getOriginal($campo) === $valor) {
                continue;
            }

            $cambios[$campo] = [
                'desde' => $this->valorAuditable($gestorUser->getOriginal($campo)),
                'hasta' => $this->valorAuditable($valor),
            ];
        }

        return $cambios;
    }

    private function valorAuditable(mixed $valor): mixed
    {
        return $valor instanceof BackedEnum ? $valor->value : $valor;
    }

    /**
     * Traduce una excepción a lo que ve el operador (Sprint 2.1).
     *
     * Solo ProvisioningException —y OperationInProgressException, que hereda de
     * ella— enseñan su mensaje: describen una situación que un humano entiende
     * y sobre la que puede actuar. Cualquier otra cosa se reporta en el log y
     * se muestra como un fallo genérico, porque su texto puede traer un nombre
     * de columna, una URL o un rastro de pila, que no le sirven de nada al
     * operador y sí de mucho a quien esté mirando su pantalla.
     */
    private function mensajeAlOperador(Throwable $exception, string $prefijo = ''): string
    {
        $mensaje = $exception instanceof ProvisioningException
            ? $exception->getMessage()
            : 'Ocorreu um erro inesperado. Tente novamente ou avise o time de TI.';

        return $prefijo === '' ? $mensaje : $prefijo.': '.$mensaje;
    }
}
