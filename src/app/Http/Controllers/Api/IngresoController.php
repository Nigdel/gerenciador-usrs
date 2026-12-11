<?php

namespace App\Http\Controllers\Api;

use App\Enums\CartorialDocumentoEstado;
use App\Enums\GestorUserStatus;
use App\Enums\IngresoStatus;
use App\Enums\OperationType;
use App\Http\Controllers\Api\Concerns\ConservaLaClaveDeIdempotencia;
use App\Http\Controllers\Api\Concerns\RespondeErroresDeProvisionado;
use App\Http\Controllers\Controller;
use App\Http\Requests\IngresoCandidaturaRequest;
use App\Http\Resources\IngresoResource;
use App\Jobs\EnviarDocumentoCartorialJob;
use App\Jobs\ProcessIngresoGlpiTicket;
use App\Models\CartorialDocumento;
use App\Models\GestorUser;
use App\Models\Ingreso;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use App\Services\AuditService;
use App\Services\IngresoCandidaturaService;
use App\Services\ProvisioningOperationService;
use App\Services\UserProvisioningService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;

class IngresoController extends Controller
{
    use ConservaLaClaveDeIdempotencia;
    use RespondeErroresDeProvisionado;

    public function __construct(
        private readonly IngresoCandidaturaService $ingresos,
        private readonly UserProvisioningService $provisioningService,
        private readonly ProvisioningOperationService $operationService,
        private readonly AuditService $audit,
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
                return response()->json((new IngresoResource($existente))->resolve(), 200);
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

            $payloadProvision = [
                'cpf' => $cpf,
                'nombre_completo' => (string) $candidato['nombre_completo'],
                'email_personal' => $candidato['email_personal'] ?? null,
                'telefono_personal' => $candidato['telefono_personal'] ?? null,
                'telefono_trabajo' => $candidato['telefono_trabajo'] ?? null,
                'direccion_particular' => $candidato['direccion_particular'] ?? null,
                'empresa' => (string) data_get($validado, 'empresa.nombre'),
                'subsistemas' => ['adagio'],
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
            }

            $provision = $this->provisioningService->provisionar($payloadProvision);

            /** @var Collection<int, Subsystem|UserSubsystemAccount> $subsistemas */
            $subsistemas = $provision['subsistemas'];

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

            if ($documentos !== []) {
                $cuentaAdagio = UserSubsystemAccount::query()
                    ->where('gestor_user_id', $provision['gestor_user']->id)
                    ->whereHas('subsystem', fn ($q) => $q->where('slug', 'adagio'))
                    ->first();

                $idCartorialDado = $cuentaAdagio?->meta['id_cartorial_dado'] ?? null;

                if ($cuentaAdagio instanceof UserSubsystemAccount && filled($idCartorialDado)) {
                    foreach ($documentos as $documento) {
                        $archivoPath = $documento['archivo_path'] ?? null;
                        $tipoId = $documento['tipo_id'] ?? null;

                        if (! is_string($archivoPath) || $archivoPath === '' || ! is_int($tipoId)) {
                            continue;
                        }

                        $cartorialDocumento = CartorialDocumento::query()->create([
                            'user_subsystem_account_id' => $cuentaAdagio->id,
                            'tipo' => $tipoId,
                            'data_vencimiento' => $documento['data_vencimiento'] ?? null,
                            'archivo_path' => $archivoPath,
                            'estado' => CartorialDocumentoEstado::Pendiente,
                            'intentos' => 0,
                        ]);

                        EnviarDocumentoCartorialJob::dispatch($cartorialDocumento->id)->onQueue('cartorial-documentos');
                    }
                }
            }

            $this->audit->log(AuditService::INGRESO_REGISTRADO, [
                'gestor_user_id' => $provision['gestor_user']->id,
                'operacion_id' => $operacion->uuid,
                'candidatura_id' => $candidaturaId,
                'ingreso_uuid' => $ingreso->uuid,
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
}
