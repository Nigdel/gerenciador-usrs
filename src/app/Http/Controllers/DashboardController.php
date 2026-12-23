<?php

namespace App\Http\Controllers;

use App\Enums\CartorialDocumentoEstado;
use App\Enums\GestorUserStatus;
use App\Enums\MotivoSuspensionGestor;
use App\Enums\OperationStatus;
use App\Enums\OperationType;
use App\Enums\SubsystemAccountStatus;
use App\Enums\TermoEstado;
use App\Enums\TermoTipo;
use App\Models\AuditLog;
use App\Models\CartorialDocumento;
use App\Models\GestorUser;
use App\Models\ProvisioningOperation;
use App\Models\Subsystem;
use App\Models\Termo;
use App\Models\UserSubsystemAccount;
use App\Services\AuditService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(): View
    {
        // `dp` (Departamento Pessoal) tiene su propio panel: no métricas de
        // operación, sino su cola de trabajo (termos pendientes, documentos
        // con error y atenciones documentales). El resto de roles conserva
        // el panel de métricas de siempre.
        if (request()->user()?->isDp()) {
            return view('dashboard-dp', ['painel' => $this->buildDpPanel()]);
        }

        // Clave nueva (_v3) para descartar entradas viejas con otra forma
        $metrics = Cache::remember('dashboard_metrics_v3', 60, fn () => $this->buildMetrics());

        // Los gestores suspendidos se leen fuera de la caché: una suspensión
        // recién completada tiene que aparecer en el panel como pendiente de
        // reactivación sin esperar a que expire la métrica.
        $metrics['suspended_managers'] = $this->suspendedManagers();

        return view('dashboard', ['metrics' => $metrics]);
    }

    /**
     * Gestores con suspensión vigente: son los que hay que reactivar.
     *
     * @return array<int, array<string, string|null|bool>>
     */
    private function suspendedManagers(): array
    {
        return GestorUser::query()
            ->where('estado', GestorUserStatus::Suspendido)
            ->orderBy('suspendido_at')
            ->get(['id', 'nombre_completo', 'usuario', 'empresa', 'motivo_suspension_gestor', 'suspendido_at', 'fin_suspension_gestor'])
            ->map(fn (GestorUser $gestor) => [
                'nombre' => (string) $gestor->nombre_completo,
                'usuario' => (string) $gestor->usuario,
                'empresa' => (string) $gestor->empresa,
                'motivo' => $gestor->motivo_suspension_gestor?->etiqueta(),
                'suspendido_at' => $gestor->suspendido_at?->format('d/m/Y H:i'),
                'fin' => $gestor->fin_suspension_gestor?->format('d/m/Y'),
                'url' => route('gestor-users.show', $gestor),
                'can_reactivate' => Gate::allows('reactivateManager', $gestor),
                'reactivate_url' => route('gestor-users.reactivate-manager', $gestor),
            ])
            ->all();
    }

    /**
     * Panel de `dp`: solo trabajo accionable, todo desde la base local.
     *
     * Nada de llamar a Adagio o GLPI al cargar: esas consultas ya viven en
     * la ficha, bajo demanda. Aquí la pregunta es otra —qué necesita hoy
     * la persona de Departamento Pessoal—: termos a medio camino,
     * documentos que no llegaron al cartorial y gestores a los que hay que
     * mirar algo antes de poder trabajar con ellos.
     *
     * @return array<string, mixed>
     */
    private function buildDpPanel(): array
    {
        [$termos, $termosTotal] = $this->dpPendingTermos();
        [$documentosErro, $documentosErroTotal] = $this->dpFailedDocuments();

        return [
            'termos' => $termos,
            'termos_total' => $termosTotal,
            'documentos_erro' => $documentosErro,
            'documentos_erro_total' => $documentosErroTotal,
            'medios_sem_termo' => $this->dpTermolessMedia(),
            'pendencias_devolucao' => $this->dpDevolucaoPendencias(),
            'sem_cartorial' => $this->dpGestorsWithoutCartorial(),
            'suspensoes_programadas' => $this->dpScheduledSuspensions(),
            'suspensos' => $this->suspendedManagers(),
            'vencendo' => $this->dpExpiringDocuments(),
        ];
    }

    /**
     * Termos que esperan una acción de `dp`, con la siguiente acción dicha
     * en voz alta: enviar para assinatura, aguardando assinatura (y há
     * quantos dias) o enviar ao cartorial. Un termo assinado que ya viajó
     * ao cartorial (consta en auditoría) no es una pendencia.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function dpPendingTermos(): array
    {
        $enviadosAoCartorial = AuditLog::query()
            ->where('action', AuditService::TERMO_ENVIADO_CARTORIAL)
            ->get(['payload'])
            ->map(fn (AuditLog $log): int => (int) ($log->payload['termo_id'] ?? 0))
            ->filter()
            ->all();

        $prioridad = [
            TermoEstado::Generado->value => 0,
            TermoEstado::Firmado->value => 1,
            TermoEstado::Enviado->value => 2,
        ];

        $accion = [
            TermoEstado::Generado->value => 'Enviar para assinatura',
            TermoEstado::Firmado->value => 'Enviar ao cartorial',
            TermoEstado::Enviado->value => 'Aguardando assinatura',
        ];

        // Sin el snapshot `datos` (fotos en base64): aquí solo hacen falta
        // el medio, el estado y las fechas, y cargarlo entero dispara la
        // memoria de ordenación de MySQL (1038) en cuanto hay termos con foto.
        $termos = Termo::query()
            ->select(['id', 'gestor_user_id', 'item_type', 'item_id', 'item_name', 'item_serial', 'tipo', 'estado', 'generado_at', 'enviado_at', 'firmado_at', 'created_at'])
            ->with('gestorUser:id,nombre_completo,usuario,empresa')
            ->whereIn('estado', array_keys($prioridad))
            ->get()
            ->filter(fn (Termo $termo): bool => $termo->estado !== TermoEstado::Firmado
                || ! in_array($termo->id, $enviadosAoCartorial, true))
            ->sortBy([
                fn (Termo $a, Termo $b): int => ($prioridad[$a->estado->value] ?? 9) <=> ($prioridad[$b->estado->value] ?? 9),
                fn (Termo $a, Termo $b): int => $this->dpTermoFecha($a)?->timestamp <=> $this->dpTermoFecha($b)?->timestamp,
            ])
            ->values();

        $total = $termos->count();

        $items = $termos->take(25)->map(function (Termo $termo) use ($accion): array {
            $fecha = $this->dpTermoFecha($termo);

            return [
                'gestor' => $termo->gestorUser,
                'equipo' => $termo->item_name ?: 'Equipamento sem nome',
                'equipo_detalle' => trim($termo->item_type.' #'.$termo->item_id.($termo->item_serial ? ' · '.$termo->item_serial : '')),
                'estado' => $termo->estado->etiqueta(),
                'estado_valor' => $termo->estado->value,
                'accion' => $accion[$termo->estado->value] ?? '',
                'fecha' => $fecha?->format('d/m/Y'),
                'fecha_humana' => $fecha?->diffForHumans(),
                'dias' => $fecha ? (int) Carbon::today()->diffInDays($fecha->copy()->startOfDay(), false) * -1 : 0,
                'url' => route('gestor-users.show', [$termo->gestor_user_id, 'tab' => 'termos']),
            ];
        })->all();

        return [$items, $total];
    }

    private function dpTermoFecha(Termo $termo): ?Carbon
    {
        return match ($termo->estado) {
            TermoEstado::Generado => $termo->generado_at ?? $termo->created_at,
            TermoEstado::Enviado => $termo->enviado_at ?? $termo->generado_at ?? $termo->created_at,
            TermoEstado::Firmado => $termo->firmado_at ?? $termo->created_at,
            default => $termo->created_at,
        };
    }

    /**
     * Documentos subidos al cartorial cuyo envío quedó en error: son los
     * que DP puede reintentar desde el propio panel.
     *
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    private function dpFailedDocuments(): array
    {
        $total = CartorialDocumento::query()
            ->where('estado', CartorialDocumentoEstado::Error->value)
            ->count();

        $tipos = (array) config('cartorial_tipos_documento', []);

        $items = CartorialDocumento::query()
            ->with('account.user:id,nombre_completo,usuario,empresa')
            ->where('estado', CartorialDocumentoEstado::Error->value)
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (CartorialDocumento $documento): array => [
                'gestor' => $documento->account?->user,
                'tipo_nombre' => $tipos[$documento->tipo] ?? ('Documento '.$documento->tipo),
                'error' => $documento->mensajeErrorVisible(),
                'intentos' => $documento->intentos,
                'fecha' => $documento->created_at?->format('d/m/Y H:i'),
                'reintentar_url' => $documento->account?->user
                    ? route('gestor-users.cartorial-documentos.reintentar', [$documento->account->gestor_user_id, $documento->id])
                    : null,
                'url' => $documento->account?->user
                    ? route('gestor-users.show', [$documento->account->gestor_user_id, 'tab' => 'cartorial'])
                    : null,
            ])
            ->all();

        return [$items, $total];
    }

    /**
     * Gestores con equipamentos atribuídos en GLPI que todavía no tienen un
     * termo vigente: la cola desde la que DP emite termos nuevos. Sale de
     * lo ya sincronizado en la cuenta, sin consultar a GLPI.
     *
     * @return list<array<string, mixed>>
     */
    private function dpTermolessMedia(): array
    {
        $conTermoVigente = Termo::query()
            ->vigentes()
            ->get(['gestor_user_id', 'item_type', 'item_id'])
            ->mapWithKeys(fn (Termo $termo): array => [
                $termo->gestor_user_id.':'.$termo->item_type.':'.$termo->item_id => true,
            ]);

        $cuentas = UserSubsystemAccount::query()
            ->with('user:id,nombre_completo,usuario,empresa,estado')
            ->whereHas('subsystem', fn (Builder $query): Builder => $query->where('slug', 'glpi'))
            ->get()
            ->filter(fn (UserSubsystemAccount $cuenta): bool => $cuenta->user !== null
                && $cuenta->user->estado !== GestorUserStatus::Baja);

        $porGestor = [];

        foreach ($cuentas as $cuenta) {
            $medios = $cuenta->configuracion_adicional['medios'] ?? [];

            if (! is_array($medios)) {
                continue;
            }

            $sinTermo = 0;

            foreach ($medios as $medio) {
                $tipo = trim((string) ($medio['tipo'] ?? ''));
                $id = trim((string) ($medio['id'] ?? ''));

                if ($tipo === '' || $id === '' || isset($conTermoVigente[$cuenta->user->id.':'.$tipo.':'.$id])) {
                    continue;
                }

                $sinTermo++;
            }

            if ($sinTermo > 0) {
                $porGestor[$cuenta->user->id] = [
                    'gestor' => $cuenta->user,
                    'cantidad' => $sinTermo,
                    'url' => route('gestor-users.show', [$cuenta->user->id, 'tab' => 'termos']),
                ];
            }
        }

        usort($porGestor, fn (array $a, array $b): int => $b['cantidad'] <=> $a['cantidad']);

        return array_slice(array_values($porGestor), 0, 10);
    }

    /**
     * Resumen de pendencias de devolução para el panel: conteo local, sin
     * llamar a GLPI ni a Adagio por gestor. Cruza los medios ya
     * sincronizados en GLPI y los termos de entrega locales contra las
     * devoluções firmadas locales; el detalle por gestor (con el cartorial
     * delante) se genera en su ficha.
     *
     * @return array{total: int, por_gestor: list<array<string, mixed>>}
     */
    private function dpDevolucaoPendencias(): array
    {
        $firmadas = Termo::query()
            ->select(['gestor_user_id', 'item_type', 'item_id'])
            ->where('tipo', TermoTipo::Devolucion->value)
            ->where('estado', TermoEstado::Firmado->value)
            ->get()
            ->mapWithKeys(fn (Termo $termo): array => [
                $termo->gestor_user_id.':'.$termo->item_type.':'.(string) $termo->item_id => true,
            ]);

        $universo = []; // gestor_id => [clave => true]

        $cuentasGlpi = UserSubsystemAccount::query()
            ->with('user:id,nombre_completo,usuario,empresa,estado')
            ->whereHas('subsystem', fn (Builder $query): Builder => $query->where('slug', 'glpi'))
            ->get()
            ->filter(fn (UserSubsystemAccount $cuenta): bool => $cuenta->user !== null
                && $cuenta->user->estado !== GestorUserStatus::Baja);

        foreach ($cuentasGlpi as $cuenta) {
            $medios = $cuenta->configuracion_adicional['medios'] ?? [];

            if (! is_array($medios)) {
                continue;
            }

            foreach ($medios as $medio) {
                $tipo = trim((string) ($medio['tipo'] ?? ''));
                $id = trim((string) ($medio['id'] ?? ''));

                if ($tipo !== '' && $id !== '') {
                    $universo[$cuenta->user->id][$cuenta->user->id.':'.$tipo.':'.$id] = true;
                }
            }
        }

        $entregas = Termo::query()
            ->select(['gestor_user_id', 'item_type', 'item_id', 'tipo', 'estado'])
            ->with('gestorUser:id,estado')
            ->where('tipo', TermoTipo::Entrega->value)
            ->vigentes()
            ->get()
            ->filter(fn (Termo $termo): bool => $termo->gestorUser !== null
                && $termo->gestorUser->estado !== GestorUserStatus::Baja);

        foreach ($entregas as $termo) {
            $universo[$termo->gestor_user_id][$termo->gestor_user_id.':'.$termo->item_type.':'.(string) $termo->item_id] = true;
        }

        $conteos = [];

        foreach ($universo as $gestorId => $claves) {
            $pendientes = array_filter(array_keys($claves), fn (string $clave): bool => ! isset($firmadas[$clave]));

            if ($pendientes !== []) {
                $conteos[$gestorId] = count($pendientes);
            }
        }

        arsort($conteos);

        $gestores = GestorUser::query()
            ->whereIn('id', array_keys($conteos))
            ->get()
            ->keyBy('id');

        $porGestor = [];

        foreach (array_slice($conteos, 0, 10, true) as $gestorId => $cantidad) {
            if (! isset($gestores[$gestorId])) {
                continue;
            }

            $porGestor[] = [
                'gestor' => $gestores[$gestorId],
                'cantidad' => $cantidad,
                'url' => route('gestor-users.show', [$gestorId, 'tab' => 'termos']),
            ];
        }

        return [
            'total' => (int) array_sum($conteos),
            'por_gestor' => $porGestor,
        ];
    }

    /**
     * Gestores dados de alta a los que les falta el id del cartorial en
     * Adagio: sin él no se puede consultar ni subir nada de su cartorial.
     *
     * @return list<array<string, mixed>>
     */
    private function dpGestorsWithoutCartorial(): array
    {
        return GestorUser::query()
            ->with('subsystemAccounts.subsystem:id,slug')
            ->where('estado', '!=', GestorUserStatus::Baja->value)
            ->orderBy('nombre_completo')
            ->get()
            ->filter(function (GestorUser $gestor): bool {
                $cuenta = $gestor->subsystemAccounts
                    ->first(fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'adagio');

                return $cuenta === null || blank($cuenta->configuracion_adicional['id_cartorial_dado'] ?? null);
            })
            ->take(10)
            ->map(fn (GestorUser $gestor): array => [
                'gestor' => $gestor,
                'url' => route('gestor-users.show', [$gestor->id, 'tab' => 'cartorial']),
            ])
            ->values()
            ->all();
    }

    /**
     * Suspensiones de gestor programadas (pendientes de su fecha de inicio):
     * DP las creó o las va a ejecutar el scheduler; aquí se ven para no
     * perderlas de vista.
     *
     * @return list<array<string, mixed>>
     */
    private function dpScheduledSuspensions(): array
    {
        return ProvisioningOperation::query()
            ->with('usuario:id,nombre_completo,usuario,empresa')
            ->where('tipo', OperationType::SuspensionGestor->value)
            ->where('estado', OperationStatus::Pendiente->value)
            ->get()
            ->sortBy(fn (ProvisioningOperation $operacion): int => Carbon::parse($operacion->payload['inicio_suspension_gestor'] ?? 'now')->timestamp)
            ->map(function (ProvisioningOperation $operacion): array {
                $inicio = $operacion->payload['inicio_suspension_gestor'] ?? null;
                $fin = $operacion->payload['fin_suspension_gestor'] ?? null;
                $motivo = MotivoSuspensionGestor::tryFrom((int) ($operacion->payload['motivo_suspension_gestor'] ?? 0));

                return [
                    'gestor' => $operacion->usuario,
                    'motivo' => $motivo?->etiqueta(),
                    'inicio' => $inicio ? Carbon::parse($inicio)->format('d/m/Y') : null,
                    'fin' => $fin ? Carbon::parse($fin)->format('d/m/Y') : 'Sem data de fim',
                    'url' => route('gestor-users.show', [$operacion->gestor_user_id, 'tab' => 'cartorial']),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Documentos ya enviados por el sistema cuyo vencimiento registrado
     * llega en los próximos 30 días (o ya pasó): es el aviso para pedir la
     * renovación antes de que el cartorial quede sin el documento vigente.
     * Solo cubre los envíos locales; el resto se ve en la ficha.
     *
     * @return list<array<string, mixed>>
     */
    private function dpExpiringDocuments(): array
    {
        $tipos = (array) config('cartorial_tipos_documento', []);

        return CartorialDocumento::query()
            ->with('account.user:id,nombre_completo,usuario,empresa')
            ->where('estado', CartorialDocumentoEstado::Enviado->value)
            ->whereNotNull('data_vencimiento')
            ->whereDate('data_vencimiento', '<=', Carbon::today()->addDays(30)->toDateString())
            ->orderBy('data_vencimiento')
            ->limit(10)
            ->get()
            ->map(fn (CartorialDocumento $documento): array => [
                'gestor' => $documento->account?->user,
                'tipo_nombre' => $tipos[$documento->tipo] ?? ('Documento '.$documento->tipo),
                'vencimiento' => $documento->data_vencimiento?->format('d/m/Y'),
                'dias' => $documento->data_vencimiento
                    ? (int) Carbon::today()->startOfDay()->diffInDays($documento->data_vencimiento->copy()->startOfDay(), false)
                    : 0,
                'url' => $documento->account?->user
                    ? route('gestor-users.show', [$documento->account->gestor_user_id, 'tab' => 'cartorial'])
                    : null,
            ])
            ->all();
    }

    private function buildMetrics(): array
    {
        return [
            'users' => [
                'total' => GestorUser::count(),
                'by_status' => $this->countByStatus(GestorUser::query()),
            ],
            'accounts' => [
                'total' => UserSubsystemAccount::count(),
                'by_status' => $this->countByStatus(UserSubsystemAccount::query()),
                'by_subsystem' => UserSubsystemAccount::query()
                    ->toBase()
                    ->join('subsystems', 'user_subsystem_accounts.subsystem_id', '=', 'subsystems.id')
                    ->selectRaw('subsystems.nombre as nombre, count(*) as total')
                    ->groupBy('subsystems.nombre')
                    ->pluck('total', 'nombre')
                    ->map(fn ($n) => (int) $n)
                    ->all(),
            ],
            'operations' => [
                'failed' => ProvisioningOperation::query()
                    ->where('estado', OperationStatus::Fallida)
                    ->count(),
                'in_progress' => ProvisioningOperation::query()
                    ->where('estado', OperationStatus::EnCurso)
                    ->count(),
            ],
            'expiring_suspensions' => UserSubsystemAccount::query()
                ->whereNotNull('fin_suspension')
                ->where('fin_suspension', '<=', Carbon::now()->addDays(7))
                ->where('estado', SubsystemAccountStatus::Suspendido)
                ->count(),
            'connectivity' => Subsystem::query()
                ->get(['nombre', 'last_connection_test_at', 'last_connection_test_success'])
                ->map(fn ($s) => [
                    'nombre' => (string) $s->nombre,
                    'last_test' => $s->last_connection_test_at
                        ? Carbon::parse($s->last_connection_test_at)->diffForHumans()
                        : null,
                    'success' => (bool) $s->last_connection_test_success,
                ])
                ->all(),
        ];
    }

    /**
     * Cuenta registros agrupados por "estado" usando el valor crudo de la BD
     * (sin hidratar modelos ni enums), devolviendo siempre ['estado' => int].
     */
    private function countByStatus(Builder $query): array
    {
        return $query
            ->toBase()
            ->selectRaw('estado, count(*) as total')
            ->groupBy('estado')
            ->pluck('total', 'estado')
            ->map(fn ($n) => (int) $n)
            ->all();
    }
}
