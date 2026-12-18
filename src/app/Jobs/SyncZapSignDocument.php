<?php

namespace App\Jobs;

use App\Enums\TermoEstado;
use App\Models\Termo;
use App\Models\ZapSignDocument;
use App\Services\ZapSign\ZapSignService;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * Sincroniza un documento de ZapSign: estado, firmantes y —cuando el
 * documento ya está firmado del todo— la descarga del PDF firmado.
 *
 * Idempotente: puede correr por webhook, por comando o a mano, y el PDF
 * se baja una sola vez. El enlace de ZapSign caduca a la hora aprox., así
 * que la descarga ocurre en cuanto el documento figura firmado; mientras
 * `signed_file` sea null no hay nada que bajar y se reintenta después.
 */
class SyncZapSignDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 60, 120, 300];
    }

    public function __construct(public readonly string $token) {}

    public function handle(ZapSignService $zapSign): void
    {
        $documento = ZapSignDocument::where('token', $this->token)->first();

        if ($documento === null) {
            return;
        }

        $detalle = $zapSign->getDocument($this->token);

        $actualizacion = [
            'status' => $detalle['status'] ?? $documento->status,
            'signers' => $detalle['signers'] ?? $documento->signers,
        ];

        $firmado = ($detalle['status'] ?? null) === 'signed';

        if ($firmado && blank($documento->signed_at)) {
            $actualizacion['signed_at'] = $this->fechaDetalle($detalle['signed_at'] ?? null) ?? now();
        }

        $documento->forceFill($actualizacion)->save();

        if (! $firmado || blank($detalle['signed_file'] ?? null)) {
            return;
        }

        if (filled($documento->signed_path) && Storage::disk('local')->exists($documento->signed_path)) {
            return;
        }

        $contenido = $zapSign->downloadSignedFile((string) $detalle['signed_file']);
        $ruta = "zapsign/{$documento->token}.pdf";

        Storage::disk('local')->put($ruta, $contenido);

        $documento->forceFill([
            'signed_path' => $ruta,
            'downloaded_at' => now(),
        ])->save();

        if ($documento->termo_id) {
            $this->marcarTermoFirmado($documento);
        }
    }

    /**
     * Guarda el PDF firmado de ZapSign como el `pdf_firmado` del termo.
     *
     * Solo si el termo todavía admite el firmado (Generado/Enviado): si ya
     * se subió uno a mano o el termo se anuló, no se pisa nada.
     */
    private function marcarTermoFirmado(ZapSignDocument $documento): void
    {
        $termo = Termo::find($documento->termo_id);

        if ($termo === null || ! $termo->permiteSubirFirmado() || blank($documento->signed_path)) {
            return;
        }

        $destino = 'termos/'.$termo->gestor_user_id.'/firmado-'.$termo->id.'-'.now()->format('YmdHis').'.pdf';

        Storage::disk('local')->put($destino, (string) Storage::disk('local')->get($documento->signed_path));

        $termo->forceFill([
            'estado' => TermoEstado::Firmado,
            'pdf_firmado' => $destino,
            'firmado_at' => $documento->signed_at ?? now(),
        ])->save();
    }

    private function fechaDetalle(mixed $valor): ?Carbon
    {
        if (blank($valor) || ! is_scalar($valor)) {
            return null;
        }

        try {
            return Carbon::parse((string) $valor);
        } catch (\Throwable) {
            return null;
        }
    }
}
