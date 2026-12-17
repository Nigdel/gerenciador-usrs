<?php

namespace App\Services\ZapSign;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Cliente de la API de ZapSign (firma electrónica de documentos).
 *
 * ZapSign no es un subsistema de usuarios: no crea cuentas ni participa
 * en el alta de gestores. Es un servicio externo al que se manda un PDF
 * para que lo firmen y del que se recupera el PDF firmado.
 *
 * Autenticación: Bearer token (`ZAPSIGN_TOKEN`), JSON y timeout de 30 s.
 * La URL base depende del entorno (sandbox|prod) en config/services.php.
 * El token nunca se escribe en logs ni en los mensajes de error.
 */
class ZapSignService
{
    private const TIMEOUT = 30;

    private const MAX_PDF_BYTES = 10 * 1024 * 1024;

    /**
     * Crea un documento en ZapSign para que lo firmen los signers indicados.
     *
     * El PDF se valida antes de viajar: cabecera `%PDF-` y máximo 10 MB
     * (la extensión la valida la petición HTTP, no la ruta temporal).
     *
     * @param  list<array{name: string, email: string, send_automatic_email?: bool}>  $signers
     * @return array<string, mixed> la respuesta de ZapSign (incluye `token`)
     */
    public function createDocument(string $pdfPath, string $name, array $signers): array
    {
        $this->validarPdf($pdfPath);

        $nombre = trim($name) !== '' ? trim($name) : pathinfo($pdfPath, PATHINFO_FILENAME);

        return $this->request('POST', 'docs/', [
            'name' => mb_substr($nombre, 0, 255),
            'base64_pdf' => base64_encode((string) file_get_contents($pdfPath)),
            'lang' => 'pt-br',
            'signers' => array_map(fn (array $signer): array => [
                'name' => trim((string) ($signer['name'] ?? '')),
                'email' => trim((string) ($signer['email'] ?? '')),
                'send_automatic_email' => (bool) ($signer['send_automatic_email'] ?? true),
            ], $signers),
        ], 'criar documento');
    }

    /**
     * El detalle de un documento: estado, firmantes y archivo firmado.
     *
     * @return array<string, mixed>
     */
    public function getDocument(string $token): array
    {
        return $this->request('GET', 'docs/'.trim($token, '/'), null, 'consultar documento');
    }

    /**
     * El listado de documentos de la cuenta.
     *
     * @return array<string, mixed>
     */
    public function listDocuments(int $page = 1): array
    {
        return $this->request('GET', 'docs/', null, 'listar documentos', [
            'page' => $page,
            'deleted' => 'false',
            'sort_order' => 'desc',
        ]);
    }

    /**
     * Descarga el PDF ya firmado desde la URL de ZapSign.
     *
     * El enlace es directo (sin Bearer) y caduca a la hora aprox., por eso
     * el llamador lo baja en cuanto el documento figura como firmado.
     */
    public function downloadSignedFile(string $url): string
    {
        try {
            $response = Http::timeout(self::TIMEOUT)->get($url);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('Erro de comunicação com o ZapSign ao baixar o PDF assinado: '.$exception->getMessage(), previous: $exception);
        }

        if ($response->failed()) {
            throw new RuntimeException("ZapSign respondeu HTTP {$response->status()} ao baixar o PDF assinado.");
        }

        return $response->body();
    }

    /**
     * @param  ?array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function request(string $method, string $endpoint, ?array $payload, string $accion, array $query = []): array
    {
        $token = (string) config('services.zapsign.token', '');

        if ($token === '') {
            throw new RuntimeException('O token da API do ZapSign não está configurado (ZAPSIGN_TOKEN).');
        }

        $client = Http::baseUrl(rtrim((string) config('services.zapsign.base_url'), '/').'/')
            ->timeout(self::TIMEOUT)
            ->acceptJson()
            ->withToken($token);

        try {
            $response = $payload !== null
                ? $client->send($method, $endpoint, ['json' => $payload])
                : $client->send($method, $endpoint, ['query' => $query]);
        } catch (ConnectionException $exception) {
            throw new RuntimeException("Erro de comunicação com o ZapSign ao {$accion}: ".$exception->getMessage(), previous: $exception);
        }

        if ($response->failed()) {
            throw new RuntimeException("ZapSign respondeu HTTP {$response->status()} ao {$accion}: ".Str::limit(trim($response->body()), 200));
        }

        $datos = $response->json();

        return is_array($datos) ? $datos : [];
    }

    private function validarPdf(string $pdfPath): void
    {
        $tamanho = @filesize($pdfPath);

        if ($tamanho === false) {
            throw new InvalidArgumentException('Não foi possível ler o arquivo PDF.');
        }

        if ($tamanho > self::MAX_PDF_BYTES) {
            throw new InvalidArgumentException('O PDF excede o tamanho máximo de 10 MB.');
        }

        $handle = @fopen($pdfPath, 'rb');
        $cabecera = $handle !== false ? fread($handle, 4) : false;

        if ($handle !== false) {
            fclose($handle);
        }

        if ($cabecera !== '%PDF') {
            throw new InvalidArgumentException('O arquivo não é um PDF válido (cabeçalho inválido).');
        }
    }
}
