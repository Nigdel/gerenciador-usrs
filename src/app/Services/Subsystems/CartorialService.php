<?php

namespace App\Services\Subsystems;

use App\DTO\SubsystemOperationResult;
use App\Models\Subsystem;
use App\Services\Subsystems\Concerns\UsesKliosApi;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Cartorial (Klios) — gestión del cartorial de un usuario.
 *
 * Usa la MISMA autenticación y configuración que AdagioService:
 *  - Login: POST {api_url}/kliosAnalise/login (multipart email/password).
 *  - Credenciales y timeout en $subsystem->api_config (email, password, timeout).
 *  - El token se guarda en la MISMA clave de caché que AdagioService
 *    ("adagio:token:{id}"), de modo que ambos servicios comparten sesión.
 *  - Reintento único de login ante 401/403.
 *
 * A diferencia de Adagio (multipart), la documentación de la API Cartorial
 * especifica cuerpos JSON, por lo que aquí se envía JSON.
 *
 * Endpoints:
 *  - POST /proprietarios/internos                                  crear
 *  - PUT  /proprietarios/internos/{id}                             actualizar
 *  - PUT  /proprietarios/internos/{id}/inativar                    inactivar
 *  - POST /proprietarios/internos/{id}/enviarDocumento             enviar documento
 *  - GET  /proprietarios/internos/{id}/documentos                  obtener documentos
 */
class CartorialService
{
    use UsesKliosApi;

    /**
     * Grupo del cartorial según el contexto del alta (`cartorial.grupo_id`):
     * contexto 64 (klios) → 1818, contexto 72 (federal) → 88.
     *
     * @var array<string, int>
     */
    private const GRUPO_POR_CONTEXTO = [
        '64' => 1818,
        '72' => 88,
    ];

    public function testConnection(Subsystem $subsystem): SubsystemOperationResult
    {
        Cache::forget($this->kliosTokenCacheKey($subsystem));

        try {
            $this->kliosToken($subsystem);
        } catch (RuntimeException $exception) {
            return SubsystemOperationResult::fail($exception->getMessage());
        }

        return SubsystemOperationResult::ok(mensaje: 'Autenticação contra o Cartorial bem-sucedida');
    }

    /**
     * Crea un usuario con su cartorial.
     *
     * $data: contexto_id, nome, documento, email, email_personal, password,
     *        enviar_cartorial (bool), cartorial => [operacao, contratacao (Y-m-d),
     *        nome_condutor, rg_condutor, cpf_condutor, nascimento_condutor (Y-m-d),
     *        funcao, uf, celular, telefone, nome_social, vinculo, cnpj,
     *        colaborador_situacao_empresa]
     */
    public function crearCartorial(array $data, ?Subsystem $subsystem = null): SubsystemOperationResult
    {
        $subsystem ??= $this->resolveSubsystem();

        $payload = [
            'contexto_id' => $data['contexto_id'] ?? null,
            'nome' => $data['nome'] ?? null,
            'documento' => $this->limpiarDocumento((string) ($data['documento'] ?? '')),
            'email' => $data['email'] ?? null,
            'password' => $data['password'] ?? null,
            'enviar_cartorial' => (bool) ($data['enviar_cartorial'] ?? true),
            'cartorial' => $data['cartorial'] ?? [],
        ];

        // El email del alta es el corporativo y se replica en
        // `cartorial.email_empresarial`; `cartorial.email` es el personal.
        if (filled($payload['email'])) {
            $payload['cartorial']['email_empresarial'] = $payload['email'];
        }

        if (filled($data['email_personal'] ?? null)) {
            $payload['cartorial']['email'] = (string) $data['email_personal'];
        }

        if (isset($payload['cartorial']['cpf_condutor'])) {
            $payload['cartorial']['cpf_condutor'] = $this->limpiarDocumento((string) $payload['cartorial']['cpf_condutor']);
        }

        $grupoId = self::GRUPO_POR_CONTEXTO[(string) ($payload['contexto_id'] ?? '')] ?? null;

        if ($grupoId !== null) {
            $payload['cartorial']['grupo_id'] = $grupoId;
        }

        // Ni la raíz ni el cartorial anidado envían nulls o vacíos a Adagio:
        // las claves sin valor simplemente se omiten.
        $payload['cartorial'] = $this->sinNulosNiVacios((array) ($payload['cartorial'] ?? []));

        $payload = $this->sinNulosNiVacios($payload);

        $result = $this->ejecutar($subsystem, 'POST', 'proprietarios/internos', $payload, 'crear cartorial');

        if (! $result['ok']) {
            return $result['fail'];
        }

        $usuario = $result['response']->json('usuario') ?? $result['response']->json() ?? [];

        return SubsystemOperationResult::ok(
            credencialUsuario: $usuario['email'] ?? ($payload['email'] ?? null),
            externalAccountId: isset($usuario['id']) ? (string) $usuario['id'] : null,
            estado: 'activo',
            mensaje: 'Cartorial creado',
            raw: $usuario,
        );
    }

    /**
     * Actualiza el cartorial.
     *
     * $data: departamento, colaborador_situacao_empresa,
     *        colaborador_afastamento_data_inicial (Y-m-d),
     *        colaborador_afastamento_data_final (Y-m-d)
     */
    public function actualizarCartorial(int|string $idCartorialDado, array $data, ?Subsystem $subsystem = null): SubsystemOperationResult
    {
        $subsystem ??= $this->resolveSubsystem();

        // Solo se envían las claves presentes: un null explícito sirve para
        // limpiar un campo (p. ej. las fechas de afastamiento al reactivar),
        // mientras que una clave ausente no debe tocar el valor remoto.
        $payload = [];

        foreach ([
            'departamento',
            'colaborador_situacao_empresa',
            'colaborador_afastamento_data_inicial',
            'colaborador_afastamento_data_final',
        ] as $campo) {
            if (array_key_exists($campo, $data)) {
                $payload[$campo] = $data[$campo];
            }
        }

        $result = $this->ejecutar(
            $subsystem,
            'PUT',
            "proprietarios/internos/{$idCartorialDado}",
            $payload,
            'actualizar cartorial',
        );

        if (! $result['ok']) {
            return $result['fail'];
        }

        return SubsystemOperationResult::ok(
            externalAccountId: (string) ($result['response']->json('id_cartorial_dado') ?? $idCartorialDado),
            mensaje: 'Cartorial actualizado',
            raw: $result['response']->json() ?? [],
        );
    }

    /**
     * Inactiva el cartorial. El motivo es opcional.
     */
    public function inactivarCartorial(
        int|string $idCartorialDado,
        int|string $usuarioId,
        ?string $motivo = null,
        ?Subsystem $subsystem = null,
    ): SubsystemOperationResult {
        $subsystem ??= $this->resolveSubsystem();

        $payload = $this->sinNulos([
            'usuario_id' => $usuarioId,
            'motivo' => filled($motivo) ? $motivo : null,
        ]);

        $result = $this->ejecutar(
            $subsystem,
            'PUT',
            "proprietarios/internos/{$idCartorialDado}/inativar",
            $payload,
            'inactivar cartorial',
        );

        if (! $result['ok']) {
            return $result['fail'];
        }

        return SubsystemOperationResult::ok(
            externalAccountId: (string) ($result['response']->json('id_cartorial_dado') ?? $idCartorialDado),
            estado: 'suspendido',
            mensaje: 'Cartorial inactivado',
            raw: $result['response']->json() ?? [],
        );
    }

    /**
     * Envía uno o varios documentos al cartorial.
     *
     * $documentos: lista de ['tipo' => int, 'descricao' => string (opcional), 'base64' => string, 'data_vencimiento' => 'Y-m-d' (opcional)]
     *
     * Tras `tipo` viaja siempre `descricao`: la que pase el llamante (p. ej.
     * el termo, con su tipo de medio y equipo) o, si no pasa ninguna, el
     * nombre del tipo en el catálogo de Adagio.
     *
     * En el envío, Adagio espera la clave `data_vencimento` (así, con «c»):
     * es el nombre correcto en portugués y el que devuelve la consulta en
     * `pivot.data_vencimento`. Internamente la columna y los llamantes usan
     * `data_vencimiento`; solo cambia el nombre en el payload, y se aceptan
     * ambas claves de entrada para no romper a ningún llamante.
     */
    public function enviarDocumento(
        int|string $idCartorialDado,
        int|string $usuarioId,
        array $documentos,
        ?Subsystem $subsystem = null,
    ): SubsystemOperationResult {
        $subsystem ??= $this->resolveSubsystem();

        if ($documentos === []) {
            return SubsystemOperationResult::fail('Deve ser enviado ao menos um documento ao cartorial');
        }

        $items = [];

        foreach ($documentos as $indice => $documento) {
            if (! isset($documento['tipo']) || blank($documento['base64'] ?? null)) {
                return SubsystemOperationResult::fail("O documento #{$indice} requer 'tipo' e 'base64'");
            }

            $descricao = filled($documento['descricao'] ?? null)
                ? trim((string) $documento['descricao'])
                : (config('cartorial_tipos_documento')[(int) $documento['tipo']] ?? 'Documento '.$documento['tipo']);

            // El vencimiento es opcional: no todos los documentos vencen.
            // Se envía como `data_vencimento`, que es lo que Adagio espera,
            // y la descripción va justo después del tipo.
            $items[] = $this->sinNulos([
                'tipo' => $documento['tipo'],
                'descricao' => $descricao,
                'data_vencimento' => $documento['data_vencimiento'] ?? $documento['data_vencimento'] ?? null,
                'base64' => $documento['base64'],
            ]);
        }

        $result = $this->ejecutar(
            $subsystem,
            'POST',
            "proprietarios/internos/{$idCartorialDado}/enviarDocumento",
            ['usuario_id' => $usuarioId, 'documentos' => $items],
            'enviar documento ao cartorial',
        );

        if (! $result['ok']) {
            return $result['fail'];
        }

        return SubsystemOperationResult::ok(
            mensaje: (string) ($result['response']->json('msg') ?? 'Documento(s) enviado(s)'),
            raw: $result['response']->json() ?? [],
        );
    }

    /**
     * Obtiene los documentos del cartorial del usuario.
     *
     * GET /proprietarios/internos/{id}/documentos devuelve `arquivos`, donde
     * cada archivo trae en `pivot.arquivo_type` el id numérico del tipo de
     * documento en Adagio. Ese id se resuelve a nombre con el catálogo de
     * config/cartorial_tipos_documento.php y se agrega como `tipo_nombre`
     * (null si el id no está en el catálogo); el resto de cada archivo y
     * del pivot se entrega tal cual vino de Adagio.
     */
    public function obtenerDocumentos(int|string $idCartorialDado, ?Subsystem $subsystem = null): SubsystemOperationResult
    {
        $subsystem ??= $this->resolveSubsystem();

        $result = $this->ejecutar(
            $subsystem,
            'GET',
            "proprietarios/internos/{$idCartorialDado}/documentos",
            [],
            'obtener documentos del cartorial',
        );

        if (! $result['ok']) {
            return $result['fail'];
        }

        $archivos = $result['response']->json('arquivos') ?? [];
        $tipos = config('cartorial_tipos_documento', []);

        $archivos = array_map(function ($archivo) use ($tipos) {
            $tipoId = $archivo['pivot']['arquivo_type'] ?? null;
            $archivo['arquivo_type'] = $tipoId !== null ? (int) $tipoId : null;
            $archivo['tipo_nombre'] = $tipoId !== null ? ($tipos[(int) $tipoId] ?? null) : null;

            return $archivo;
        }, is_array($archivos) ? $archivos : []);

        return SubsystemOperationResult::ok(
            externalAccountId: (string) $idCartorialDado,
            mensaje: 'Documentos obtidos',
            raw: ['arquivos' => $archivos],
        );
    }

    // -----------------------------------------------------------------
    // HTTP + autenticación (mismo login y caché que AdagioService)
    // -----------------------------------------------------------------

    /**
     * @return array{ok: bool, response?: Response, fail?: SubsystemOperationResult}
     */
    private function ejecutar(Subsystem $subsystem, string $method, string $endpoint, array $json, string $accion): array
    {
        try {
            $response = $this->kliosRequest($subsystem, $method, $endpoint, json: $json, bodyFormat: 'json');
        } catch (\Throwable $exception) {
            $this->log("Erro de comunicação ao {$accion}", ['error' => $exception->getMessage()]);

            return [
                'ok' => false,
                'fail' => SubsystemOperationResult::fail('Erro de comunicação com o Cartorial: '.$exception->getMessage()),
            ];
        }

        if ($response->failed()) {
            $this->log("Cartorial rechazó: {$accion}", [
                'http_status' => $response->status(),
                'body' => $response->body(),
            ]);

            $mensaje = match ($response->status()) {
                404 => "Cartorial no encontrado al {$accion}",
                422 => "Dados inválidos al {$accion}",
                default => "Cartorial respondió HTTP {$response->status()} al {$accion}",
            };

            return [
                'ok' => false,
                'fail' => SubsystemOperationResult::fail($mensaje, [
                    'http_status' => $response->status(),
                    'body' => $response->json() ?? $response->body(),
                ]),
            ];
        }

        return ['ok' => true, 'response' => $response];
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function limpiarDocumento(string $documento): string
    {
        return preg_replace('/\D/', '', $documento) ?? '';
    }

    private function sinNulos(array $datos): array
    {
        return array_filter($datos, fn ($valor) => $valor !== null);
    }

    private function resolveSubsystem(): Subsystem
    {
        return Subsystem::proveedorIdentidad()->activos()->firstOrFail();
    }
}
