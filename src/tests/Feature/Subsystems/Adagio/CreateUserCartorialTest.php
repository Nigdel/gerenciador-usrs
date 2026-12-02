<?php

namespace Tests\Feature\Subsystems\Adagio;

use App\Services\Subsystems\AdagioService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Subsystems\SubsystemTestCase;

class CreateUserCartorialTest extends SubsystemTestCase
{
    private function adagio(): AdagioService
    {
        return app(AdagioService::class);
    }

    private function subsystem()
    {
        return $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
            'entidad_default' => 'klios',
        ], apiUrl: 'https://adagio.test/api')->subsystem;
    }

    private function datosBase(array $overrides = []): array
    {
        return array_merge([
            'cpf' => '52998224725',
            'usuario' => 'ana.silva',
            'nombre_completo' => 'Ana Silva',
            'empresa' => 'Klios',
            'entidad' => 'klios',
        ], $overrides);
    }

    private function cartorial(array $overrides = []): array
    {
        return array_merge([
            'operacao' => 'inclusao',
            'contratacao' => '2026-12-01',
            'nome_condutor' => 'Ana Silva',
            'rg_condutor' => '1234567',
            'cpf_condutor' => '529.982.247-25',
            'nascimento_condutor' => '1990-01-01',
            'funcao' => 'Analista',
            'uf' => '9',
            'celular' => '11999999999',
            'telefono' => '1133334444',
        ], $overrides);
    }

    public function test_crea_usuario_sin_cartorial_usando_multipart(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => []]);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br']]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->createUser($this->datosBase(), $this->subsystem());

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('77', $result->externalAccountId);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains($request->url(), 'proprietarios/internos')
            && in_array(['name' => 'nome', 'contents' => 'Ana Silva', 'headers' => []], $request->data(), true));
    }

    public function test_crea_usuario_con_cartorial_usando_json_y_obtiene_id_cartorial_dado(): void
    {
        Http::preventStrayRequests();
        $consultas = 0;
        Http::fake(function (Request $request) use (&$consultas) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                $consultas++;

                if ($consultas === 1) {
                    return Http::response(['usuario' => []]);
                }

                return Http::response([
                    'usuario' => [
                        'id' => 77,
                        'email' => 'ana.silva@empresa.com.br',
                        'cartorial' => ['id_cartorial_dado' => 501, 'status' => 'ativo'],
                    ],
                ]);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br']]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->createUser($this->datosBase([
            'crear_cartorial' => true,
            'cartorial' => $this->cartorial(),
        ]), $this->subsystem());

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('77', $result->externalAccountId);
        $this->assertSame('501', $result->meta['id_cartorial_dado'] ?? null);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains($request->url(), 'proprietarios/internos')
            && $request->isJson()
            && $request['enviar_cartorial'] === true
            && $request['cartorial']['uf'] === 9
            && $request['cartorial']['cpf_condutor'] === '52998224725');
    }

    public function test_falla_sin_llamar_api_si_faltan_campos_obligatorios_del_cartorial(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => []]);
            }

            return Http::response(null, 500);
        });

        $cartorial = $this->cartorial();
        unset($cartorial['operacao'], $cartorial['uf']);

        $result = $this->adagio()->createUser($this->datosBase([
            'crear_cartorial' => true,
            'cartorial' => $cartorial,
        ]), $this->subsystem());

        $this->assertFalse($result->success);
        $this->assertStringContainsString('operacao', $result->mensaje);
        $this->assertStringContainsString('uf', $result->mensaje);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos'));
    }

    public function test_usuario_existente_sin_cartorial_devuelve_aviso_y_todo(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br']]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->createUser($this->datosBase([
            'crear_cartorial' => true,
            'cartorial' => $this->cartorial(),
        ]), $this->subsystem());

        $this->assertTrue($result->success);
        $this->assertSame('77', $result->externalAccountId);
        $this->assertStringContainsString('debe realizarse manualmente', $result->mensaje);
        $this->assertArrayNotHasKey('id_cartorial_dado', $result->meta);
    }

    public function test_reintenta_una_sola_vez_en_401_al_crear_con_cartorial(): void
    {
        Http::preventStrayRequests();
        $posteos = 0;
        Http::fake(function (Request $request) use (&$posteos) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'token-nuevo']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => []]);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos')) {
                $posteos++;

                return $posteos === 1
                    ? Http::response(['error' => 'unauthorized'], 401)
                    : Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br', 'cartorial' => ['id_cartorial_dado' => 501]]]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->createUser($this->datosBase([
            'crear_cartorial' => true,
            'cartorial' => $this->cartorial(),
        ]), $this->subsystem());

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('501', $result->meta['id_cartorial_dado'] ?? null);
        $this->assertSame(2, $posteos);
    }

    public function test_get_user_status_considera_cartorial_inactivo(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response([
                    'usuario' => [
                        'id' => 77,
                        'deleted_at' => null,
                        'cartorial' => [
                            'id_cartorial_dado' => 501,
                            'status' => 'inativo',
                            'deleted_at' => '2026-12-01 00:00:00',
                        ],
                    ],
                ]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->getUserStatus($account);

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('suspendido', $result->estado);
        $this->assertSame('501', $result->meta['id_cartorial_dado'] ?? null);
    }

    public function test_get_user_status_no_cambia_para_usuarios_sin_cartorial(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response([
                    'usuario' => [
                        'id' => 77,
                        'deleted_at' => null,
                    ],
                ]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->getUserStatus($account);

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('activo', $result->estado);
    }

    public function test_disable_user_inactiva_cartorial_antes_de_alterar_status(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill([
            'external_account_id' => '77',
            'credencial_usuario' => 'ana.silva',
            'meta' => ['id_cartorial_dado' => '501'],
        ])->save();
        $account->load('user', 'subsystem');

        $orden = [];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$orden) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'PUT' && str_contains($request->url(), 'proprietarios/internos/501/inativar')) {
                $orden[] = 'inativar_cartorial';

                return Http::response(['id_cartorial_dado' => 501, 'status' => 'inativo']);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos/alterarStatus')) {
                $orden[] = 'alterar_status';

                return Http::response(['status' => 'Usuário desativado']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br', 'deleted_at' => '2026-01-01 00:00:00']]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->disableUser($account);

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame(['inativar_cartorial', 'alterar_status'], $orden);
    }
}
