<?php

namespace Tests\Feature\Jobs;

use App\Enums\CartorialDocumentoEstado;
use App\Jobs\EnviarDocumentoCartorialJob;
use App\Models\CartorialDocumento;
use App\Models\GestorUser;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use App\Services\Subsystems\AdagioService;
use App\Services\Subsystems\CartorialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EnviarDocumentoCartorialJobTest extends TestCase
{
    use RefreshDatabase;

    private function crearCuenta(array $meta = ['id_cartorial_dado' => '501']): UserSubsystemAccount
    {
        $gestor = GestorUser::create([
            'nombre_completo' => 'Ana Silva',
            'cpf' => '52998224725',
            'password_general' => 'secret',
            'usuario' => 'ana.silva',
            'empresa' => 'Klios',
        ]);

        $subsystem = Subsystem::create([
            'nombre' => 'Adagio',
            'slug' => 'adagio',
            'api_url' => 'https://adagio.test/api',
            'api_config' => [
                'email' => 'a@b.com',
                'password' => 'secret',
            ],
            'activo' => true,
            'es_proveedor_identidad' => true,
        ]);

        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id,
            'subsystem_id' => $subsystem->id,
            'credencial_usuario' => 'ana.silva',
            'external_account_id' => '77',
            'estado' => 'activo',
            'meta' => $meta,
        ]);
    }

    private function crearDocumento(UserSubsystemAccount $account, string $path = 'cartorial/docs/doc.pdf'): CartorialDocumento
    {
        Storage::fake('local');
        Storage::put($path, 'contenido-pdf');

        return CartorialDocumento::create([
            'user_subsystem_account_id' => $account->id,
            'tipo' => 1,
            'data_vencimiento' => '2026-12-31',
            'archivo_path' => $path,
            'estado' => CartorialDocumentoEstado::Pendiente,
            'intentos' => 0,
        ]);
    }

    public function test_envia_documento_con_exito(): void
    {
        $account = $this->crearCuenta();
        $documento = $this->crearDocumento($account);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if (str_contains($request->url(), '/enviarDocumento')) {
                return Http::response(['msg' => 'ok']);
            }

            return Http::response(null, 404);
        });

        (new EnviarDocumentoCartorialJob($documento->id))->handle(app(AdagioService::class), app(CartorialService::class));

        $documento->refresh();
        $this->assertSame(CartorialDocumentoEstado::Enviado, $documento->estado);
        $this->assertSame(1, $documento->intentos);
        $this->assertSame('ok', $documento->respuesta['msg'] ?? null);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/enviarDocumento')
            && $request['usuario_id'] == '77'
            && $request['documentos'][0]['tipo'] === 1
            && ($request['documentos'][0]['descricao'] ?? null) === 'CONSULTA DE RISCO'
            && array_keys($request['documentos'][0]) === ['tipo', 'descricao', 'data_vencimento', 'base64']
            && ($request['documentos'][0]['data_vencimento'] ?? null) === '2026-12-31'
            && $request['documentos'][0]['base64'] === base64_encode('contenido-pdf'));
    }

    public function test_falla_de_forma_reintentable_si_falta_id_cartorial_dado(): void
    {
        $account = $this->crearCuenta(meta: []);
        $documento = $this->crearDocumento($account);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => ['id' => 77]]);
            }

            return Http::response(null, 404);
        });

        try {
            (new EnviarDocumentoCartorialJob($documento->id))->handle(app(AdagioService::class), app(CartorialService::class));
            $this->fail('Se esperaba excepción reintentable');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('id_cartorial_dado', $exception->getMessage());
        }

        $documento->refresh();
        $this->assertSame(CartorialDocumentoEstado::Pendiente, $documento->estado);
        $this->assertSame(1, $documento->intentos);
    }

    public function test_error_de_api_marca_documento_como_error_en_failed(): void
    {
        $account = $this->crearCuenta();
        $documento = $this->crearDocumento($account);

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if (str_contains($request->url(), '/enviarDocumento')) {
                return Http::response(['error' => 'falha'], 500);
            }

            return Http::response(null, 404);
        });

        $job = new EnviarDocumentoCartorialJob($documento->id);

        try {
            $job->handle(app(AdagioService::class), app(CartorialService::class));
            $this->fail('Se esperaba excepción');
        } catch (\RuntimeException $exception) {
            $job->failed($exception);
        }

        $documento->refresh();
        $this->assertSame(CartorialDocumentoEstado::Error, $documento->estado);
        $this->assertStringContainsString('Cartorial respondió HTTP 500', (string) ($documento->respuesta['error'] ?? ''));
    }
}
