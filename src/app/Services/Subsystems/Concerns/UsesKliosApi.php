<?php

namespace App\Services\Subsystems\Concerns;

use App\Models\Subsystem;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Cliente HTTP común para la API Klios (Adagio/Cartorial).
 *
 * Centraliza autenticación JWT por sesión (login multipart), caché del token,
 * reintento único ante 401/403 y envío de requests en distintos formatos.
 */
trait UsesKliosApi
{
    protected function kliosRequest(
        Subsystem $subsystem,
        string $method,
        string $endpoint,
        array $json = [],
        array $form = [],
        array $query = [],
        string $bodyFormat = 'json',
        ?int $timeout = null,
    ): Response {
        $response = $this->kliosSend($subsystem, $method, $endpoint, $json, $form, $query, $bodyFormat, $this->kliosToken($subsystem), $timeout);

        if (in_array($response->status(), [401, 403], true)) {
            Cache::forget($this->kliosTokenCacheKey($subsystem));
            $response = $this->kliosSend($subsystem, $method, $endpoint, $json, $form, $query, $bodyFormat, $this->kliosToken($subsystem), $timeout);
        }

        return $response;
    }

    protected function kliosSend(
        Subsystem $subsystem,
        string $method,
        string $endpoint,
        array $json,
        array $form,
        array $query,
        string $bodyFormat,
        string $token,
        ?int $timeout = null,
    ): Response {
        $client = $this->kliosClient($subsystem, $token, $timeout);
        $url = trim($endpoint, '/');
        $method = strtoupper($method);

        if ($bodyFormat === 'form') {
            foreach (array_filter($form, fn ($value) => $value !== null) as $name => $value) {
                $client = $client->attach($name, (string) $value);
            }

            return match ($method) {
                'GET' => $client->get($url, $query),
                'POST' => $client->post($url),
                'PUT' => $client->put($url),
                'PATCH' => $client->patch($url),
                'DELETE' => $client->delete($url),
                default => throw new RuntimeException("Método HTTP não suportado pelo cliente Klios: {$method}"),
            };
        }

        if ($bodyFormat === 'query') {
            return match ($method) {
                'GET' => $client->get($url, $query),
                'POST' => $client->post($url, $query),
                'PUT' => $client->put($url, $query),
                'PATCH' => $client->patch($url, $query),
                'DELETE' => $client->delete($url, $query),
                default => throw new RuntimeException("Método HTTP não suportado pelo cliente Klios: {$method}"),
            };
        }

        $client = $client->asJson();

        return match ($method) {
            'GET' => $client->get($url, $query ?: $json),
            'POST' => $client->post($url, $json),
            'PUT' => $client->put($url, $json),
            'PATCH' => $client->patch($url, $json),
            'DELETE' => $client->delete($url, $json),
            default => throw new RuntimeException("Método HTTP não suportado pelo cliente Klios: {$method}"),
        };
    }

    protected function kliosClient(Subsystem $subsystem, string $token, ?int $timeout = null): PendingRequest
    {
        return Http::baseUrl(rtrim((string) $subsystem->api_url, '/').'/')
            ->timeout($timeout ?? ($subsystem->api_config['timeout'] ?? 30))
            ->acceptJson()
            ->withHeaders([
                'Authorization' => "Bearer {$token}",
                'Cache-Control' => 'no-cache, private',
            ]);
    }

    protected function kliosToken(Subsystem $subsystem): string
    {
        return Cache::remember($this->kliosTokenCacheKey($subsystem), now()->addMinutes(15), function () use ($subsystem) {
            return $this->kliosLogin($subsystem);
        });
    }

    protected function kliosLogin(Subsystem $subsystem): string
    {
        $email = $subsystem->api_config['email'] ?? null;
        $password = $subsystem->api_config['password'] ?? null;

        if (! $email || ! $password) {
            throw new RuntimeException('Faltam api_config.email / api_config.password do subsistema');
        }

        $response = Http::baseUrl(rtrim((string) $subsystem->api_url, '/').'/')
            ->timeout($subsystem->api_config['timeout'] ?? 30)
            ->withHeaders(['Cache-Control' => 'no-cache, private'])
            ->attach('email', $email)
            ->attach('password', $password)
            ->post('kliosAnalise/login');

        if ($response->failed() || empty($response->json('token'))) {
            throw new RuntimeException('[Klios] Não foi possível autenticar: '.$response->body());
        }

        return $response->json('token');
    }

    protected function kliosTokenCacheKey(Subsystem $subsystem): string
    {
        return "adagio:token:{$subsystem->id}";
    }

    /**
     * Quita las claves con valor null o string vacío (solo espacios incluidos).
     *
     * Adagio/Cartorial rechaza campos vacíos en el alta; las claves ausentes
     * simplemente no se envían. Se conservan false, 0 y '0'.
     *
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    protected function sinNulosNiVacios(array $datos): array
    {
        return array_filter(
            $datos,
            fn ($valor) => $valor !== null && ! (is_string($valor) && trim($valor) === ''),
        );
    }

    protected function kliosLog(string $mensaje, array $contexto = []): void
    {
        Log::channel(config('logging.default'))->info('[gestor:'.static::class.'] '.$mensaje, $contexto);
    }

    protected function log(string $mensaje, array $contexto = []): void
    {
        $this->kliosLog($mensaje, $contexto);
    }
}
