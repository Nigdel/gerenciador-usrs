<?php

namespace App\Http\Controllers;

use App\Enums\CartorialDocumentoEstado;
use App\Http\Requests\UploadCartorialDocumentoRequest;
use App\Models\CartorialDocumento;
use App\Models\GestorUser;
use App\Models\UserSubsystemAccount;
use App\Services\AuditService;
use App\Services\Ingresos\CartorialDocumentosService;
use Illuminate\Http\RedirectResponse;

/**
 * Subida manual de documentos al cartorial del gestor en Adagio.
 *
 * Es el puente entre el formulario de la pestaña Cartorial y el mismo
 * mecanismo que usan los ingresos: el archivo queda en el disco privado,
 * `CartorialDocumentosService` crea el registro pendiente y encola
 * `EnviarDocumentoCartorialJob`, que es quien habla con Adagio. Aquí no se
 * envía nada en síncrono: el resultado se ve en la propia pestaña, en la
 * lista de envíos con su estado.
 */
class CartorialDocumentoController extends Controller
{
    public function __construct(
        private readonly CartorialDocumentosService $documentos,
        private readonly AuditService $audit,
    ) {}

    public function store(UploadCartorialDocumentoRequest $request, GestorUser $gestorUser): RedirectResponse
    {
        $this->authorize('subirDocumentoCartorial', $gestorUser);

        $cuenta = $this->cuentaAdagio($gestorUser);

        if ($cuenta === null || $cuenta->subsystem === null || blank($cuenta->configuracion_adicional['id_cartorial_dado'] ?? null)) {
            return back()
                ->withInput()
                ->with('error', 'O gestor não tem cartorial no Adagio.');
        }

        $tipo = (int) $request->validated('tipo');
        $vencimiento = $request->validated('data_vencimiento');

        $ruta = $request->file('archivo')->store('cartorial/documentos/'.$gestorUser->id, 'local');

        $this->documentos->encolar($cuenta, [[
            'tipo' => $tipo,
            'archivo_path' => $ruta,
            'data_vencimiento' => filled($vencimiento) ? (string) $vencimiento : null,
        ]]);

        $registro = CartorialDocumento::query()
            ->where('user_subsystem_account_id', $cuenta->id)
            ->where('tipo', $tipo)
            ->where('archivo_path', $ruta)
            ->first();

        $this->audit->log(AuditService::CARTORIAL_DOCUMENTO_SUBIDO, [
            'gestor_user_id' => $gestorUser->id,
            'cartorial_documento_id' => $registro?->id,
            'tipo' => $tipo,
            'tipo_nombre' => config('cartorial_tipos_documento')[$tipo] ?? null,
            'data_vencimiento' => filled($vencimiento) ? (string) $vencimiento : null,
            'archivo' => basename($ruta),
        ]);

        return redirect()
            ->route('gestor-users.show', $gestorUser)
            ->with('success', 'Documento recebido e enfileirado para envio ao cartorial. O estado aparecerá na aba Cartorial.');
    }

    public function reintentar(GestorUser $gestorUser, CartorialDocumento $documento): RedirectResponse
    {
        $this->authorize('subirDocumentoCartorial', $gestorUser);
        $this->documentoDelGestor($gestorUser, $documento);

        if ($documento->estado === CartorialDocumentoEstado::Enviado) {
            return back()->with('error', 'Este documento já foi enviado ao cartorial.');
        }

        $cuenta = $documento->account;

        $this->documentos->encolar($cuenta, [[
            'tipo' => $documento->tipo,
            'archivo_path' => $documento->archivo_path,
            'data_vencimiento' => $documento->data_vencimiento?->format('Y-m-d'),
        ]], forzar: true);

        $this->audit->log(AuditService::CARTORIAL_DOCUMENTO_REINTENTADO, [
            'gestor_user_id' => $gestorUser->id,
            'cartorial_documento_id' => $documento->id,
            'tipo' => $documento->tipo,
            'tipo_nombre' => config('cartorial_tipos_documento')[$documento->tipo] ?? null,
            'intentos' => $documento->intentos,
        ]);

        return back()->with('success', 'Envio do documento enfileirado novamente. O estado aparecerá na aba Cartorial.');
    }

    private function cuentaAdagio(GestorUser $gestorUser): ?UserSubsystemAccount
    {
        return $gestorUser->subsystemAccounts()
            ->whereHas('subsystem', fn ($query) => $query->where('slug', 'adagio'))
            ->with('subsystem')
            ->first();
    }

    /**
     * Un documento de otra persona no existe para esta ruta: 404 y no 403,
     * igual que con los termos de otro gestor.
     */
    private function documentoDelGestor(GestorUser $gestorUser, CartorialDocumento $documento): void
    {
        $account = $documento->account()->with('subsystem')->first();

        abort_unless(
            $account !== null
            && (int) $account->gestor_user_id === (int) $gestorUser->id
            && $account->subsystem?->slug === 'adagio',
            404,
        );
    }
}
