<?php

namespace App\Jobs;

use App\Enums\CartorialDocumentoEstado;
use App\Models\CartorialDocumento;
use App\Services\Subsystems\AdagioService;
use App\Services\Subsystems\CartorialService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class EnviarDocumentoCartorialJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 60, 120, 300];
    }

    public function __construct(public readonly int $cartorialDocumentoId)
    {
        $this->onQueue('cartorial-documentos');
    }

    public function handle(AdagioService $adagioService, CartorialService $cartorialService): void
    {
        $documento = CartorialDocumento::query()->with('account.subsystem', 'account.user')->find($this->cartorialDocumentoId);

        if (! $documento instanceof CartorialDocumento) {
            return;
        }

        if ($documento->estado === CartorialDocumentoEstado::Enviado) {
            return;
        }

        $documento->forceFill([
            'intentos' => $documento->intentos + 1,
            'estado' => CartorialDocumentoEstado::Pendiente,
        ])->save();

        $account = $documento->account;

        if ($account === null || $account->subsystem === null) {
            throw new RuntimeException('O documento cartorial não tem uma conta/subsistema associado.');
        }

        $idCartorialDado = $adagioService->resolverIdCartorialDado($account);

        if (blank($idCartorialDado)) {
            throw new RuntimeException('Ainda não existe id_cartorial_dado para a conta; a tentativa será repetida quando estiver disponível.');
        }

        if (! Storage::exists($documento->archivo_path)) {
            throw new RuntimeException("Não foi encontrado o arquivo do documento cartorial: {$documento->archivo_path}");
        }

        $contenido = Storage::get($documento->archivo_path);
        $base64 = base64_encode($contenido);

        $payloadDocumento = [
            'tipo' => $documento->tipo,
            'base64' => $base64,
        ];

        if ($documento->data_vencimiento !== null) {
            $payloadDocumento['data_vencimiento'] = $documento->data_vencimiento->format('Y-m-d');
        }

        $usuarioId = $account->external_account_id ?: $account->user?->id;
        $resultado = $cartorialService->enviarDocumento($idCartorialDado, $usuarioId, [$payloadDocumento], $account->subsystem);

        if (! $resultado->success) {
            throw new RuntimeException($resultado->mensaje ?? 'Falhou o envio do documento ao cartorial.');
        }

        $documento->forceFill([
            'estado' => CartorialDocumentoEstado::Enviado,
            'respuesta' => $resultado->raw !== [] ? $resultado->raw : ['mensaje' => $resultado->mensaje],
        ])->save();
    }

    public function failed(?Throwable $exception): void
    {
        $documento = CartorialDocumento::query()->find($this->cartorialDocumentoId);

        if (! $documento instanceof CartorialDocumento) {
            return;
        }

        $documento->forceFill([
            'estado' => CartorialDocumentoEstado::Error,
            'respuesta' => [
                'error' => $exception?->getMessage(),
            ],
        ])->save();
    }
}
