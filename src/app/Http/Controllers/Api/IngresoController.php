<?php

namespace App\Http\Controllers\Api;

use App\Enums\GestorUserStatus;
use App\Enums\IngresoStatus;
use App\Enums\OperationType;
use App\Http\Controllers\Api\Concerns\ConservaLaClaveDeIdempotencia;
use App\Http\Controllers\Api\Concerns\RespondeErroresDeProvisionado;
use App\Http\Controllers\Controller;
use App\Http\Requests\IngresoCandidaturaRequest;
use App\Http\Resources\IngresoResource;
use App\Jobs\ProcessIngresoGlpiTicket;
use App\Models\GestorUser;
use App\Models\Ingreso;
use App\Models\ProvisioningOperation;
use App\Services\AuditService;
use App\Services\IngresoCandidaturaService;
use App\Services\Ingresos\CartorialDocumentosService;
use App\Services\ProvisioningOperationService;
use App\Services\SubsystemServiceRegistry;
use App\Services\UserProvisioningService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class IngresoController extends Controller
{
    use ConservaLaClaveDeIdempotencia;
    use RespondeErroresDeProvisionado;

    public function __construct(
        private readonly IngresoCandidaturaService $ingresos,
        private readonly UserProvisioningService $provisioningService,
        private readonly ProvisioningOperationService $operationService,
        private readonly AuditService $audit,
        private readonly CartorialDocumentosService $cartorialDocumentos,
        private readonly SubsystemServiceRegistry $registry,
    ) {
        $this->usaRespuestasControladas();
    }

    public function store(IngresoCandidaturaRequest $request): JsonResponse
    {
        return $this->conErroresControlados(function () use ($request): JsonResponse {
            $validado = $request->validated();
            $candidaturaId = (string) data_get($validado, 'candidatura.id');

            $existente = Ingreso::query()
                ->with('provisioningOperation')
                ->where('candidatura_id', $candidaturaId)
                ->first();
            if ($existente instanceof Ingreso) {
                $this->retomarIngreso($existente);

                return response()->json((new IngresoResource($existente->fresh(['provisioningOperation'])))->resolve(), 200);
            }

            $candidato = (array) $validado['candidato'];
            $cpf = (string) $candidato['cpf'];
            $gestorExistente = GestorUser::query()->where('cpf', $cpf)->first();
            if ($gestorExistente instanceof GestorUser && $gestorExistente->estado !== GestorUserStatus::Activo) {
                return response()->json([
                    'message' => 'O usuário associado ao CPF informado não está ativo.',
                ], 422);
            }

            $documentos = $this->ingresos->procesar(
                $request->file('archivo'),
                (array) ($validado['documentos'] ?? []),
                ['candidatura_id' => $candidaturaId],
            );

            // Sin bloque `subsistemas` (ZIPs antiguos) se conserva el
            // comportamiento de siempre: alta solo en Adagio. Con bloque,
            // manda el bloque: cuentas únicamente en los subsistemas
            // pedidos que existan en el registro interno.
            $bloquePresente = array_key_exists('subsistemas', $validado) && is_array($validado['subsistemas']);
            $registroSubsistemas = [];
            $subsistemasPedidos = ['adagio'];

            if ($bloquePresente) {
                [$subsistemasPedidos, $registroSubsistemas] = $this->resolverSubsistemasPedidos($validado['subsistemas'], $candidaturaId);
            }

            $payloadProvision = [
                'cpf' => $cpf,
                'nombre_completo' => (string) $candidato['nombre_completo'],
                'email_personal' => $candidato['email_personal'] ?? null,
                'telefono_personal' => $candidato['telefono_personal'] ?? null,
                'telefono_trabajo' => $candidato['telefono_trabajo'] ?? null,
                'direccion_particular' => $candidato['direccion_particular'] ?? null,
                'empresa' => (string) data_get($validado, 'empresa.nombre'),
                'subsistemas' => $subsistemasPedidos,
                'subsystem_config' => [
                    'adagio' => [
                        'entidad' => (string) data_get($validado, 'empresa.entidad'),
                    ],
                ],
            ];

            if ($documentos !== []) {
                $payloadProvision['crear_cartorial'] = true;
                $payloadProvision['enviar_cartorial'] = true;
                $payloadProvision['cartorial'] = (array) ($validado['cartorial'] ?? []);
                $payloadProvision['cartorial_documentos'] = $this->cartorialDocumentos->desdeManifiesto($documentos);
            }

            $provision = $this->provisioningService->provisionar($payloadProvision);

            /** @var Collection<int, mixed> $subsistemas */
            $subsistemas = $provision['subsistemas'];

            if ($bloquePresente) {
                $registroSubsistemas = $this->marcarIgnoradosPorInactividad($registroSubsistemas, $subsistemas);
            }

            $operacion = $this->operationService->describir(
                OperationType::Alta,
                $provision['gestor_user'],
                $subsistemas,
                $provision['datos'],
            );

            $this->operationService->despachar($operacion);
            $this->enlazaLaClave($operacion);

            try {
                $ingreso = Ingreso::query()->create([
                    'candidatura_id' => $candidaturaId,
                    'gestor_user_id' => $provision['gestor_user']->id,
                    'provisioning_operation_id' => $operacion->id,
                    'estado' => IngresoStatus::TicketPendiente,
                    'documentos' => $documentos,
                    'subsistemas' => $bloquePresente ? $registroSubsistemas : null,
                ]);
            } catch (UniqueConstraintViolationException) {
                $ingreso = Ingreso::query()
                    ->with('provisioningOperation')
                    ->where('candidatura_id', $candidaturaId)
                    ->firstOrFail();

                return response()->json((new IngresoResource($ingreso))->resolve(), 200);
            }

            try {
                ProcessIngresoGlpiTicket::dispatch($ingreso->id)->onQueue('subsistemas');
            } catch (\Throwable) {
                // El job ya registró el fallo en failed(); no debe afectar al alta.
            }

            $this->audit->log(AuditService::INGRESO_REGISTRADO, [
                'gestor_user_id' => $provision['gestor_user']->id,
                'operacion_id' => $operacion->uuid,
                'candidatura_id' => $candidaturaId,
                'ingreso_uuid' => $ingreso->uuid,
                'subsistemas' => $registroSubsistemas,
            ]);

            return response()->json((new IngresoResource($ingreso->fresh(['provisioningOperation'])))->resolve(), 202);
        });
    }

    public function show(string $uuid): JsonResponse
    {
        $ingreso = Ingreso::query()
            ->with('provisioningOperation')
            ->where('uuid', $uuid)
            ->firstOrFail();

        return response()->json((new IngresoResource($ingreso))->resolve());
    }

    /**
     * Separa los slugs pedidos entre los que el registro interno conoce y
     * los desconocidos. Los desconocidos no cortan el ingreso: quedan
     * ignorados, con constancia en el log (sin datos personales) y en el
     * registro que se guarda en el ingreso.
     *
     * @param  array<int, mixed>  $bloque
     * @return array{0: array<int, string>, 1: array<int, array<string, string>>}
     */
    private function resolverSubsistemasPedidos(array $bloque, string $candidaturaId): array
    {
        $pedidos = [];
        $registro = [];

        if ($bloque === []) {
            Log::info('Nenhum subsistema solicitado no ingresso.', [
                'candidatura_id' => $candidaturaId,
            ]);
        }

        foreach ($bloque as $item) {
            $slug = is_array($item) ? (string) ($item['slug'] ?? '') : '';

            if (! $this->registry->soporta($slug)) {
                Log::warning('Subsistema desconhecido ignorado no ingresso.', [
                    'candidatura_id' => $candidaturaId,
                    'subsistema' => $slug,
                ]);
                $registro[] = [
                    'slug' => $slug,
                    'estado' => 'ignorado',
                    'mensagem' => 'Subsistema desconhecido e ignorado.',
                ];

                continue;
            }

            $pedidos[] = $slug;
            $registro[] = ['slug' => $slug];
        }

        return [$pedidos, $registro];
    }

    /**
     * Marca como ignorados los slugs conocidos que no llegaron a la
     * operación porque su subsistema no está activo en la base.
     *
     * @param  array<int, array<string, string>>  $registro
     * @param  Collection<int, mixed>  $subsistemas
     * @return array<int, array<string, string>>
     */
    private function marcarIgnoradosPorInactividad(array $registro, Collection $subsistemas): array
    {
        $creables = $subsistemas->pluck('slug')->all();

        return array_map(function (array $entrada) use ($creables): array {
            if (($entrada['estado'] ?? null) === 'ignorado' || in_array($entrada['slug'], $creables, true)) {
                return $entrada;
            }

            Log::warning('Subsistema inativo ou indisponível ignorado no ingresso.', [
                'subsistema' => $entrada['slug'],
            ]);

            return [
                'slug' => $entrada['slug'],
                'estado' => 'ignorado',
                'mensagem' => 'Subsistema inativo ou indisponível e ignorado.',
            ];
        }, $registro);
    }

    /**
     * Al reenviar un ingreso ya registrado solo se reintentan las cuentas
     * que quedaron en error (las pendientes siguen su cola). Un fallo aquí
     * no debe tumbar la respuesta 200 del reenvío.
     */
    private function retomarIngreso(Ingreso $ingreso): void
    {
        try {
            $operacion = $ingreso->provisioningOperation;

            if ($operacion instanceof ProvisioningOperation) {
                $this->operationService->retomar($operacion);
            }

            if ($ingreso->estado === IngresoStatus::TicketFallido) {
                ProcessIngresoGlpiTicket::dispatch($ingreso->id)->onQueue('subsistemas');
            }
        } catch (\Throwable) {
            // Igual que el despacho inicial del ticket: el fallo queda
            // registrado por el propio job/servicio y no afecta al alta.
        }
    }
}
