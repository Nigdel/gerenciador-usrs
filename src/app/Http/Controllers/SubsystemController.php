<?php

namespace App\Http\Controllers;

use App\Contracts\SubsystemConnectionInterface;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use App\Services\AccountStateConfirmationService;
use App\Services\AuditService;
use App\Services\Subsystems\BaseSubsystemService;
use App\Services\Subsystems\SubsystemsTestConection;
use App\Services\SubsystemServiceRegistry;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

class SubsystemController extends Controller
{
    public function __construct(
        private readonly SubsystemServiceRegistry $registry,
        private readonly AuditService $audit,
        private readonly AccountStateConfirmationService $confirmaciones,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Subsystem::class);

        $busqueda = trim((string) $request->query('q'));
        $esAdmin = $request->user()->isAdmin();

        $subsistemas = Subsystem::query()
            ->when(! $esAdmin, fn ($query) => $query->where('activo', true))
            ->withCount('accounts')
            ->when($busqueda !== '', fn ($query) => $query->where(
                fn ($query) => $query->where('nombre', 'like', '%'.$busqueda.'%')
                    ->orWhere('slug', 'like', '%'.$busqueda.'%')
            ))
            ->orderBy('nombre')
            ->paginate(25)
            ->withQueryString();

        return view('subsystems.index', [
            'subsystems' => $subsistemas,
            'busqueda' => $busqueda,
            'esAdmin' => $esAdmin,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Subsystem::class);

        return view('subsystems.create');
    }

    public function show(Subsystem $subsystem): View
    {
        $this->authorize('view', $subsystem);

        $connectionTestable = false;

        try {
            $connectionTestable = $this->registry->resolve($subsystem->slug) instanceof SubsystemConnectionInterface;
        } catch (Throwable) {
            // El detalle del subsistema sigue siendo accesible aunque no exista driver.
        }

        return view('subsystems.show', [
            'subsystem' => $subsystem->load(['accounts.user'])->loadCount('accounts'),
            'connectionTestable' => $connectionTestable,
        ]);
    }

    public function chatwootTeams(Subsystem $subsystem, Request $request): JsonResponse
    {
        $this->authorize('view', $subsystem);

        if (! $subsystem->exists) {
            $raw = $request->route('subsystem');
            $subsystem = Subsystem::query()->findOrFail(is_object($raw) ? $raw->getRouteKey() : $raw);
        }

        if ($subsystem->slug !== 'chatwoot') {
            return response()->json([
                'message' => 'Este endpoint se aplica apenas ao Chatwoot.',
            ], 400);
        }

        $empresa = strtolower(trim((string) $request->query('empresa', '')));

        if ($empresa === '') {
            return response()->json([
                'message' => 'Informe a empresa para consultar as equipes do Chatwoot.',
            ], 422);
        }

        try {
            $service = $this->registry->resolve($subsystem->slug);

            if (! method_exists($service, 'listTeams')) {
                throw new \RuntimeException('El subsistema Chatwoot no expone equipos disponibles.');
            }

            return response()->json([
                'teams' => $service->listTeams($subsystem, $empresa),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => $exception->getMessage(),
            ], 500);
        }
    }

    public function accountAction(Request $request, Subsystem $subsystem, UserSubsystemAccount $userSubsystemAccount): RedirectResponse
    {
        abort_if($userSubsystemAccount->subsystem_id !== $subsystem->id, 404);

        $operation = $request->validate([
            'operation' => ['required', Rule::in(['disable', 'enable', 'delete'])],
        ])['operation'];

        $this->authorize(match ($operation) {
            'disable' => 'disable',
            'enable' => 'reactivate',
            'delete' => 'delete',
        }, $userSubsystemAccount);

        if ($operation === 'delete') {
            try {
                $service = $this->registry->resolve($subsystem->slug);

                if ($service instanceof BaseSubsystemService && $service->supportsDeleteUser()) {
                    $result = $service->deleteUser($userSubsystemAccount);

                    if (! $result->success) {
                        return $this->accountActionRedirect($request, $subsystem, $userSubsystemAccount)
                            ->with('error', $result->mensaje ?? 'Não foi possível excluir a conta no subsistema.');
                    }
                }
            } catch (Throwable $exception) {
                report($exception);

                return $this->accountActionRedirect($request, $subsystem, $userSubsystemAccount)
                    ->with('error', $exception->getMessage());
            }

            $userSubsystemAccount->delete();

            return $this->accountActionRedirect($request, $subsystem, $userSubsystemAccount)
                ->with('success', 'Conta excluída corretamente.');
        }

        try {
            $service = $this->registry->resolve($subsystem->slug);
            $result = $operation === 'enable'
                ? $service->reactivateUser($userSubsystemAccount)
                : $service->disableUser($userSubsystemAccount);
        } catch (Throwable $exception) {
            report($exception);

            return $this->accountActionRedirect($request, $subsystem, $userSubsystemAccount)
                ->with('error', $exception->getMessage());
        }

        $expectedState = $operation === 'enable' ? 'activo' : 'deshabilitado';
        $acceptedStates = $operation === 'enable'
            ? ['activo']
            : ['deshabilitado', 'suspendido'];
        if ($result->success) {
            $confirmed = $this->confirmaciones
                ->confirmar($service, $userSubsystemAccount, $acceptedStates, $result->estado)['confirmado'];

            if (! $confirmed) {
                return $this->accountActionRedirect($request, $subsystem, $userSubsystemAccount)
                    ->with('error', 'O subsistema não confirmou a mudança de status da conta.');
            }
        }

        if ($result->success) {
            // Al reactivar se limpia además el rastro de la suspensión (Fase 2.5);
            // al deshabilitar no, porque no viene de una suspensión nuestra.
            $atributos = $operation === 'enable'
                ? $userSubsystemAccount->atributosAlReactivar()
                : ['estado' => $expectedState];

            // La configuración guardada de la cuenta (cajas de entrada y
            // equipos) se actualiza con lo que devuelve el subsistema al
            // reactivar, para que siga reflejando los accesos reales.
            if ($result->configuracionAdicional !== []) {
                $atributos['configuracion_adicional'] = $result->configuracionAdicional;
            }

            // Si el subsistema devuelve un id de agente nuevo —Chatwoot lo
            // recrea cuando ya no existe— se guarda: el anterior ya no vale.
            if (! blank($result->externalAccountId)) {
                $atributos['external_account_id'] = $result->externalAccountId;
            }

            $userSubsystemAccount->update($atributos + ['meta' => $result->raw]);
        }

        // El cambio de estado ya deja rastro en account_state_logs por el
        // observer; esta entrada añade lo que allí no cabe, que es que lo hizo
        // una persona desde la ficha del subsistema y no un proceso.
        if ($result->success) {
            $this->audit->log(AuditService::CUENTA_ACCION, [
                'accion' => $operation,
                'gestor_user_id' => $userSubsystemAccount->gestor_user_id,
                'subsistema' => $subsystem->slug,
                'cuenta_id' => $userSubsystemAccount->id,
                'estado' => $userSubsystemAccount->estado->value,
            ]);
        }

        return $this->accountActionRedirect($request, $subsystem, $userSubsystemAccount)
            ->with($result->success ? 'success' : 'error', $result->mensaje ?? ($result->success ? 'Operação concluída.' : 'Não foi possível concluir a operação.'));
    }

    private function accountActionRedirect(Request $request, Subsystem $subsystem, UserSubsystemAccount $account): RedirectResponse
    {
        if ($request->input('return_to') === 'gestor-user') {
            return redirect()->route('gestor-users.show', $account->gestor_user_id);
        }

        return redirect()->route('subsystems.show', $subsystem);
    }

    /**
     * Prueba la conexión con todos los subsistemas activos de una sola pasada.
     *
     * Devuelve al listado con el filtro de búsqueda intacto: el resumen va en
     * el flash y el detalle se ve en la columna "Último Test", que la propia
     * pasada acaba de refrescar.
     */
    public function testConnections(Request $request, SubsystemsTestConection $subsistemas): RedirectResponse
    {
        $this->authorize('testAnyConnection', Subsystem::class);

        $busqueda = trim((string) $request->input('q'));
        $redirect = redirect()->route('subsystems.index', $busqueda === '' ? [] : ['q' => $busqueda]);

        $resultados = $subsistemas->ejecutar();

        if ($resultados->isEmpty()) {
            return $redirect->with('warning', 'Não há subsistemas ativos para testar.');
        }

        // Solo cuentan como corte los que se probaron y no conectaron: los que
        // no admiten prueba (sin driver, o con un driver que no la soporta) se
        // listan aparte para no hacer creer que están caídos.
        $fallos = $resultados->where(fn (array $resultado): bool => $resultado['probada'] && ! $resultado['exito']);
        $noProbados = $resultados->where(fn (array $resultado): bool => ! $resultado['probada']);

        $sinProbar = $noProbados->isEmpty()
            ? ''
            : sprintf('Sem teste: %s.', $noProbados->pluck('slug')->implode(', '));

        if ($fallos->isNotEmpty()) {
            return $redirect->with('error', rtrim(sprintf(
                'Sem conexão com %s. %s',
                $fallos->pluck('slug')->implode(', '),
                $sinProbar,
            )));
        }

        return $redirect->with('success', rtrim(sprintf(
            'Conectaram %d de %d subsistemas testados. %s',
            $resultados->where('exito', true)->count(),
            $resultados->where('probada', true)->count(),
            $sinProbar,
        )));
    }

    public function testConnection(Subsystem $subsystem): RedirectResponse
    {
        $this->authorize('testConnection', $subsystem);

        try {
            $service = $this->registry->resolve($subsystem->slug);

            if (! $service instanceof SubsystemConnectionInterface) {
                throw new \InvalidArgumentException('Este subsistema não suporta testes de conexão.');
            }

            $result = $service->testConnection($subsystem);

            // Actualizar los campos de última prueba de conexión
            $subsystem->update([
                'last_connection_test_at' => now(),
                'last_connection_test_success' => $result->success,
            ]);
            $this->audit->log(AuditService::SUBSISTEMA_CONEXION_PROBADA, [
                'subsistema_id' => $subsystem->id,
                'nombre' => $subsystem->nombre,
                'exito' => $result->success,
            ]);
        } catch (Throwable $exception) {
            report($exception);

            // Registrar el fallo en la prueba de conexión
            $subsystem->update([
                'last_connection_test_at' => now(),
                'last_connection_test_success' => false,
            ]);

            $this->audit->log(AuditService::SUBSISTEMA_CONEXION_PROBADA, [
                'subsistema_id' => $subsystem->id,
                'nombre' => $subsystem->nombre,
                'exito' => false,
            ]);

            return redirect()
                ->route('subsystems.show', $subsystem)
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('subsystems.show', $subsystem)
            ->with($result->success ? 'success' : 'error', $result->mensaje);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', Subsystem::class);

        $subsystem = Subsystem::create($this->validatedData($request));

        $this->audit->log(AuditService::SUBSISTEMA_CREADO, [
            'subsistema_id' => $subsystem->id,
            'nombre' => $subsystem->nombre,
            'slug' => $subsystem->slug,
        ]);

        return redirect()
            ->route('subsystems.index')
            ->with('success', "O subsistema {$subsystem->nombre} foi criado corretamente.");
    }

    public function edit(Subsystem $subsystem): View
    {
        $this->authorize('update', $subsystem);

        return view('subsystems.edit', compact('subsystem'));
    }

    public function update(Request $request, Subsystem $subsystem): RedirectResponse
    {
        $this->authorize('update', $subsystem);

        $data = $this->validatedData($request, $subsystem);

        // Solo el nombre de las claves de `api_config`, nunca su valor: es el
        // campo que guarda el token del subsistema, y un cambio de
        // configuración se audita por qué claves se tocaron, no por lo que
        // valían.
        $cambios = array_diff_key($data, ['api_config' => true]);
        $antes = array_keys($subsystem->api_config ?? []);
        $despues = isset($data['api_config']) ? array_keys($data['api_config']) : $antes;

        $subsystem->update($data);

        $this->audit->log(AuditService::SUBSISTEMA_ACTUALIZADO, [
            'subsistema_id' => $subsystem->id,
            'nombre' => $subsystem->nombre,
            'cambios' => $this->diffAuditable($subsystem, $cambios),
            'api_config' => ['desde' => $antes, 'hasta' => $despues],
        ]);

        return redirect()
            ->route('subsystems.index')
            ->with('success', "O subsistema {$subsystem->nombre} foi atualizado corretamente.");
    }

    public function destroy(Subsystem $subsystem): RedirectResponse
    {
        $this->authorize('delete', $subsystem);

        if ($subsystem->accounts()->exists()) {
            return redirect()
                ->route('subsystems.index')
                ->with('error', 'Não é possível excluir um subsistema que possui contas associadas.');
        }

        $name = $subsystem->nombre;
        $datos = ['subsistema_id' => $subsystem->id, 'nombre' => $name, 'slug' => $subsystem->slug];
        $subsystem->delete();

        $this->audit->log(AuditService::SUBSISTEMA_ELIMINADO, $datos);

        return redirect()
            ->route('subsystems.index')
            ->with('success', "O subsistema {$name} foi excluído corretamente.");
    }

    /**
     * Campos que cambian de verdad, sin incluir `api_config`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array<string, mixed>>
     */
    private function diffAuditable(Subsystem $subsystem, array $data): array
    {
        $cambios = [];

        foreach ($data as $campo => $valor) {
            if ($subsystem->getOriginal($campo) === $valor) {
                continue;
            }

            $cambios[$campo] = [
                'desde' => $this->valorAuditable($subsystem->getOriginal($campo)),
                'hasta' => $this->valorAuditable($valor),
            ];
        }

        return $cambios;
    }

    private function valorAuditable(mixed $valor): mixed
    {
        if ($valor instanceof BackedEnum) {
            return $valor->value;
        }

        return is_scalar($valor) || $valor === null ? $valor : 'cambiado';
    }

    private function validatedData(Request $request, ?Subsystem $subsystem = null): array
    {
        $subsystemId = $subsystem?->id;

        $validated = $request->validate([
            'nombre' => ['required', 'string', 'max:255', Rule::unique('subsystems', 'nombre')->ignore($subsystemId)],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', Rule::unique('subsystems', 'slug')->ignore($subsystemId)],
            'descripcion' => ['nullable', 'string'],
            'api_url' => ['nullable', 'url', 'max:255'],
            'api_config' => ['nullable', 'json'],
            'external_subsystem_id' => ['nullable', 'string', 'max:255'],
            'activo' => ['nullable', 'boolean'],
            'es_proveedor_identidad' => ['nullable', 'boolean'],
        ]);

        foreach (['activo', 'es_proveedor_identidad'] as $boolean) {
            $validated[$boolean] = $request->boolean($boolean);
        }

        if (isset($validated['api_config'])) {
            $validated['api_config'] = json_decode($validated['api_config'], true, 512, JSON_THROW_ON_ERROR);
        }

        return $validated;
    }
}
