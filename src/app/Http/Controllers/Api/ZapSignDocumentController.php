<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SyncZapSignDocument;
use App\Models\ZapSignDocument;
use App\Services\ZapSign\ZapSignService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Documentos enviados a firmar a ZapSign.
 *
 * Crear manda el PDF y devuelve el documento ya guardado con el token que
 * le dio ZapSign; consultar devuelve lo último sincronizado (el job y el
 * comando zapsign:sync mantienen la fila al día); descargar sirve el PDF
 * firmado ya bajado al disco privado.
 *
 * El webhook no lleva sesión: lo protege el secreto en la URL y de su
 * payload solo se toma el token —el estado y las URLs se vuelven a pedir
 * a la API en el job, nunca se cree en lo que trae el aviso—.
 */
class ZapSignDocumentController extends Controller
{
    public function store(Request $request, ZapSignService $zapSign): JsonResponse
    {
        $datos = $request->validate([
            'pdf' => ['required', 'file', 'mimes:pdf', 'max:10240'],
            'name' => ['nullable', 'string', 'max:255'],
            'signers' => ['required', 'array', 'min:1'],
            'signers.*.name' => ['required', 'string', 'max:255'],
            'signers.*.email' => ['required', 'email', 'max:255'],
            'signers.*.send_automatic_email' => ['nullable', 'boolean'],
        ]);

        $nombre = trim((string) ($datos['name'] ?? '')) ?: pathinfo($request->file('pdf')->getClientOriginalName(), PATHINFO_FILENAME);

        try {
            $creado = $zapSign->createDocument($request->file('pdf')->getRealPath(), $nombre, $datos['signers']);
        } catch (InvalidArgumentException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Não foi possível criar o documento no ZapSign.'], 502);
        }

        $token = $creado['token'] ?? null;

        if (! is_string($token) || $token === '') {
            report(new RuntimeException('ZapSign não devolveu o token do documento criado.'));

            return response()->json(['message' => 'O ZapSign não devolveu o token do documento.'], 502);
        }

        $documento = ZapSignDocument::create([
            'token' => $token,
            'nombre' => $nombre,
            'entorno' => (string) config('services.zapsign.env', 'sandbox'),
            'status' => $creado['status'] ?? null,
            'signers' => $creado['signers'] ?? $datos['signers'],
        ]);

        return response()->json($documento, 201);
    }

    public function show(string $token): JsonResponse
    {
        return response()->json(ZapSignDocument::where('token', $token)->firstOrFail());
    }

    public function descargar(string $token): BinaryFileResponse
    {
        $documento = ZapSignDocument::where('token', $token)->firstOrFail();

        abort_unless(
            is_string($documento->signed_path) && $documento->signed_path !== '' && Storage::disk('local')->exists($documento->signed_path),
            404,
        );

        return response()->file(Storage::disk('local')->path($documento->signed_path), [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$documento->token.'.pdf"',
        ]);
    }

    public function webhook(Request $request, string $secret): JsonResponse
    {
        $esperado = (string) config('services.zapsign.webhook_secret', '');

        if ($esperado === '' || ! hash_equals($esperado, $secret)) {
            abort(404);
        }

        $token = $this->tokenDelPayload($request->all());

        if ($token !== null && ZapSignDocument::where('token', $token)->exists()) {
            SyncZapSignDocument::dispatch($token);
        }

        return response()->json(['received' => true]);
    }

    /**
     * El token del documento en el payload del webhook.
     *
     * ZapSign no documenta una única forma para este campo según el evento,
     * así que se buscan las claves habituales; cualquier otra cosa del
     * payload se ignora.
     *
     * @param  array<string, mixed>  $payload
     */
    private function tokenDelPayload(array $payload): ?string
    {
        $candidatos = [
            $payload['token'] ?? null,
            $payload['doc_token'] ?? null,
            $payload['data']['token'] ?? null,
            $payload['document']['token'] ?? null,
        ];

        foreach ($candidatos as $valor) {
            if (is_string($valor) && trim($valor) !== '') {
                return trim($valor);
            }
        }

        return null;
    }
}
