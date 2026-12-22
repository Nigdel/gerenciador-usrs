<?php

namespace Tests\Feature\Subsystems\Adagio;

use App\Services\Subsystems\AdagioService;
use App\Services\Subsystems\CartorialService;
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
            'telefone' => '1133334444',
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
            'email_personal' => 'ana.pessoal@example.com',
            'crear_cartorial' => true,
            'cartorial' => $this->cartorial([
                'nome_social' => 'ana.silva',
                'vinculo' => 'CLT',
                'uf' => 'SC',
                'cnpj' => '1234',
                'colaborador_situacao_empresa' => '1',
            ]),
        ]), $this->subsystem());

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('77', $result->externalAccountId);
        $this->assertSame('501', $result->configuracionAdicional['id_cartorial_dado'] ?? null);

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains($request->url(), 'proprietarios/internos')
            && $request->isJson()
            && $request['email'] === 'ana.silva@klios.com.br'
            && $request['enviar_cartorial'] === true
            && $request['cartorial']['email'] === 'ana.pessoal@example.com'
            && $request['cartorial']['email_empresarial'] === 'ana.silva@klios.com.br'
            && $request['cartorial']['uf'] === 24
            && $request['cartorial']['cpf_condutor'] === '52998224725'
            && $request['cartorial']['nome_social'] === 'ana.silva'
            && $request['cartorial']['vinculo'] === 3
            && $request['cartorial']['cnpj'] === '1234'
            && $request['cartorial']['grupo_id'] === 1818
            && $request['cartorial']['colaborador_situacao_empresa'] === 1);
    }

    public function test_crea_usuario_federal_envia_grupo_88_en_el_cartorial(): void
    {
        Http::preventStrayRequests();
        $consultas = 0;
        $payloadEnviado = null;
        Http::fake(function (Request $request) use (&$consultas, &$payloadEnviado) {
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
                        'email' => 'ana.silva@federalst.com.br',
                        'cartorial' => ['id_cartorial_dado' => 501, 'status' => 'ativo'],
                    ],
                ]);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos')) {
                $payloadEnviado = $request->data();

                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@federalst.com.br']]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->createUser($this->datosBase([
            'entidad' => 'federal',
            'crear_cartorial' => true,
            'cartorial' => $this->cartorial(['grupo_id' => 999]),
        ]), $this->subsystem());

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertNotNull($payloadEnviado);
        $this->assertSame('72', $payloadEnviado['contexto_id']);
        $this->assertSame(88, $payloadEnviado['cartorial']['grupo_id']);
    }

    public function test_crea_usuario_omituiendo_nulls_y_vacios_del_payload_y_del_cartorial(): void
    {
        Http::preventStrayRequests();
        $consultas = 0;
        $payloadEnviado = null;
        Http::fake(function (Request $request) use (&$consultas, &$payloadEnviado) {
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
                $payloadEnviado = $request->data();

                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br']]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->createUser($this->datosBase([
            'crear_cartorial' => true,
            'cartorial' => $this->cartorial([
                'nome_social' => null,
                'cnpj' => '',
                'vinculo' => '   ',
                'email' => '',
                'colaborador_situacao_empresa' => null,
            ]),
        ]), $this->subsystem());

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertNotNull($payloadEnviado);

        foreach (array_keys($payloadEnviado) as $clave) {
            $this->assertNotNull($payloadEnviado[$clave], "La raíz no debe enviar null en {$clave}");
            $this->assertFalse(is_string($payloadEnviado[$clave]) && trim($payloadEnviado[$clave]) === '', "La raíz no debe enviar vacíos en {$clave}");
        }

        foreach (['nome_social', 'cnpj', 'vinculo', 'colaborador_situacao_empresa'] as $clave) {
            $this->assertArrayNotHasKey($clave, $payloadEnviado['cartorial'], "El cartorial no debe enviar {$clave} sin valor");
        }

        $this->assertSame('inclusao', $payloadEnviado['cartorial']['operacao']);
        $this->assertSame('ana.silva@klios.com.br', $payloadEnviado['cartorial']['email_empresarial']);
        $this->assertArrayNotHasKey('email', $payloadEnviado['cartorial']);
    }

    public function test_crear_cartorial_omite_nulls_y_vacios_pero_conserva_false(): void
    {
        Http::preventStrayRequests();
        $payloadEnviado = null;
        Http::fake(function (Request $request) use (&$payloadEnviado) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos')) {
                $payloadEnviado = $request->data();

                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br']]);
            }

            return Http::response(null, 404);
        });

        $result = app(CartorialService::class)->crearCartorial([
            'contexto_id' => '64',
            'nome' => 'Ana Silva',
            'documento' => '529.982.247-25',
            'email' => 'ana.silva@klios.com.br',
            'password' => null,
            'enviar_cartorial' => false,
            'cartorial' => array_merge($this->cartorial(), [
                'nome_social' => null,
                'cnpj' => '',
                'colaborador_situacao_empresa' => null,
            ]),
        ], $this->subsystem());

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertNotNull($payloadEnviado);
        $this->assertArrayNotHasKey('password', $payloadEnviado);
        $this->assertFalse($payloadEnviado['enviar_cartorial']);

        foreach (['nome_social', 'cnpj', 'colaborador_situacao_empresa'] as $clave) {
            $this->assertArrayNotHasKey($clave, $payloadEnviado['cartorial'], "El cartorial no debe enviar {$clave} sin valor");
        }

        $this->assertSame('52998224725', $payloadEnviado['cartorial']['cpf_condutor']);
        $this->assertSame('ana.silva@klios.com.br', $payloadEnviado['cartorial']['email_empresarial']);
        $this->assertSame(1818, $payloadEnviado['cartorial']['grupo_id']);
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
        $this->assertStringContainsString('deve ser feita manualmente', $result->mensaje);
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
        $this->assertSame('501', $result->configuracionAdicional['id_cartorial_dado'] ?? null);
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

    public function test_sincronizar_cartorial_guarda_id_en_configuracion_adicional(): void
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
                        'cartorial' => ['id_cartorial_dado' => 501, 'status' => 'ativo'],
                    ],
                ]);
            }

            return Http::response(null, 404);
        });

        $this->assertSame('501', $this->adagio()->sincronizarCartorial($account));

        $account->refresh();
        $this->assertSame('501', $account->configuracion_adicional['id_cartorial_dado'] ?? null);
        $this->assertTrue($account->configuracion_adicional['tem_cartorial'] ?? null);

        $this->assertTrue($this->adagio()->tieneCartorial($account));
    }

    public function test_sincronizar_cartorial_sin_cartorial_limpia_el_id_guardado(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill([
            'configuracion_adicional' => ['id_cartorial_dado' => '999', 'tiene_cartorial' => true, 'otra_clave' => 'x'],
        ])->save();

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
                        'cartorial' => null,
                    ],
                ]);
            }

            return Http::response(null, 404);
        });

        $this->assertNull($this->adagio()->sincronizarCartorial($account));

        $account->refresh();
        $this->assertArrayNotHasKey('id_cartorial_dado', $account->configuracion_adicional ?? []);
        $this->assertFalse($account->configuracion_adicional['tem_cartorial'] ?? null);
        $this->assertArrayNotHasKey('tiene_cartorial', $account->configuracion_adicional ?? []);
        $this->assertSame('x', $account->configuracion_adicional['otra_clave'] ?? null);

        $this->assertFalse($this->adagio()->tieneCartorial($account));
    }

    public function test_sincronizar_cartorial_ante_fallo_no_toca_la_configuracion(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill([
            'configuracion_adicional' => ['id_cartorial_dado' => '501', 'tiene_cartorial' => true],
        ])->save();

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            return Http::response(['errors' => ['server' => 'boom']], 500);
        });

        // Sin respuesta válida de Adagio manda lo guardado y no se toca la cuenta.
        $this->assertSame('501', $this->adagio()->sincronizarCartorial($account));
        $this->assertTrue($this->adagio()->tieneCartorial($account));

        $account->refresh();
        $this->assertSame('501', $account->configuracion_adicional['id_cartorial_dado'] ?? null);
        // Al no haber foto nueva, la configuración queda tal cual estaba
        // (con la clave legada tiene_cartorial todavía presente).
        $this->assertTrue($account->configuracion_adicional['tiene_cartorial'] ?? null);
        $this->assertArrayNotHasKey('tem_cartorial', $account->configuracion_adicional ?? []);
    }

    public function test_resolver_id_cartorial_dado_migra_meta_a_configuracion_adicional_sin_consultar(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill(['meta' => ['id_cartorial_dado' => '501']])->save();

        $consultas = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$consultas) {
            $consultas++;

            return Http::response(null, 404);
        });

        $this->assertSame('501', $this->adagio()->resolverIdCartorialDado($account));
        $this->assertSame(0, $consultas);

        $account->refresh();
        $this->assertSame('501', $account->configuracion_adicional['id_cartorial_dado'] ?? null);
        $this->assertTrue($account->configuracion_adicional['tem_cartorial'] ?? null);
    }

    public function test_get_user_status_guarda_el_cartorial_en_configuracion_adicional(): void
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
                        'cartorial' => ['id_cartorial_dado' => 501, 'status' => 'ativo'],
                    ],
                ]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->getUserStatus($account);

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('501', $result->configuracionAdicional['id_cartorial_dado'] ?? null);
        $this->assertTrue($result->configuracionAdicional['tem_cartorial'] ?? null);

        $account->refresh();
        $this->assertSame('501', $account->configuracion_adicional['id_cartorial_dado'] ?? null);
        $this->assertTrue($account->configuracion_adicional['tem_cartorial'] ?? null);
    }

    public function test_get_user_status_sin_cartorial_marca_tem_cartorial_false(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill([
            'configuracion_adicional' => ['id_cartorial_dado' => '999', 'tiene_cartorial' => true],
        ])->save();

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
        $this->assertFalse($result->configuracionAdicional['tem_cartorial'] ?? null);
        $this->assertArrayNotHasKey('tiene_cartorial', $result->configuracionAdicional);
        $this->assertArrayNotHasKey('id_cartorial_dado', $result->configuracionAdicional);

        $account->refresh();
        $this->assertArrayNotHasKey('id_cartorial_dado', $account->configuracion_adicional ?? []);
        $this->assertFalse($account->configuracion_adicional['tem_cartorial'] ?? null);
        $this->assertArrayNotHasKey('tiene_cartorial', $account->configuracion_adicional ?? []);
    }

    public function test_disable_user_con_desligamento_actualiza_situacao_4_sin_inactivar_el_cartorial(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill([
            'external_account_id' => '77',
            'credencial_usuario' => 'ana.silva',
            'configuracion_adicional' => ['id_cartorial_dado' => '501', 'tem_cartorial' => true],
        ])->save();
        $account->load('user', 'subsystem');

        $orden = [];
        $payloadCartorial = null;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$orden, &$payloadCartorial) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'PUT' && str_contains($request->url(), 'proprietarios/internos/501/inativar')) {
                $orden[] = 'inativar_cartorial';

                return Http::response(['id_cartorial_dado' => 501, 'status' => 'inativo']);
            }

            if ($request->method() === 'PUT' && str_ends_with($request->url(), 'proprietarios/internos/501')) {
                $orden[] = 'actualizar_cartorial';
                $payloadCartorial = $request->data();

                return Http::response(['id_cartorial_dado' => 501]);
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

        $result = $this->adagio()->disableUser($account, [
            'motivo_suspension_gestor' => 4,
            'inicio_suspension_gestor' => '2026-12-15T00:00:00+00:00',
            'fin_suspension_gestor' => '2026-12-21T00:00:00+00:00',
        ]);

        $this->assertTrue($result->success, $result->mensaje ?? '');
        // El cartorial nunca se inactiva: se actualiza (situacao 4) antes de
        // desactivar al propietario, como en los demás motivos.
        $this->assertSame(['actualizar_cartorial', 'alterar_status'], $orden);
        $this->assertSame(4, $payloadCartorial['colaborador_situacao_empresa'] ?? null);
        $this->assertSame('2026-12-15', $payloadCartorial['colaborador_afastamento_data_inicial'] ?? null);
        $this->assertSame('2026-12-21', $payloadCartorial['colaborador_afastamento_data_final'] ?? null);
    }

    public function test_disable_user_con_id_solo_en_meta_no_toca_el_cartorial(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill([
            'external_account_id' => '77',
            'credencial_usuario' => 'ana.silva',
            // El id quedó solo en meta (legado): desactivar solo mira
            // configuracion_adicional, así que no hay nada que inactivar.
            'meta' => ['id_cartorial_dado' => '501'],
            'configuracion_adicional' => ['tem_cartorial' => false],
        ])->save();
        $account->load('user', 'subsystem');

        $llamadasCartorial = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$llamadasCartorial) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'PUT' && str_contains($request->url(), 'proprietarios/internos/501/inativar')) {
                $llamadasCartorial++;

                return Http::response(['id_cartorial_dado' => 501, 'status' => 'inativo']);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos/alterarStatus')) {
                return Http::response(['status' => 'Usuário desativado']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br', 'deleted_at' => '2026-01-01 00:00:00']]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->disableUser($account);

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('suspendido', $result->estado);
        $this->assertSame(0, $llamadasCartorial);
    }

    public function test_disable_user_con_motivo_ferias_actualiza_situacion_y_fechas_antes_de_desactivar(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill([
            'external_account_id' => '77',
            'credencial_usuario' => 'ana.silva',
            'configuracion_adicional' => ['id_cartorial_dado' => '501', 'tem_cartorial' => true],
        ])->save();
        $account->load('user', 'subsystem');

        $orden = [];
        $payloadCartorial = null;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$orden, &$payloadCartorial) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'PUT' && str_ends_with($request->url(), 'proprietarios/internos/501')) {
                $orden[] = 'actualizar_cartorial';
                $payloadCartorial = $request->data();

                return Http::response(['id_cartorial_dado' => 501]);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos/alterarStatus')) {
                $orden[] = 'alterar_status';

                return Http::response(['status' => 'Usuário desativado']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br', 'deleted_at' => null]]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->disableUser($account, [
            'motivo_suspension_gestor' => 2,
            'inicio_suspension_gestor' => '2026-12-15T00:00:00+00:00',
            'fin_suspension_gestor' => '2026-12-21T00:00:00+00:00',
        ]);

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame(['actualizar_cartorial', 'alterar_status'], $orden);
        $this->assertSame(3, $payloadCartorial['colaborador_situacao_empresa'] ?? null);
        $this->assertSame('2026-12-15', $payloadCartorial['colaborador_afastamento_data_inicial'] ?? null);
        $this->assertSame('2026-12-21', $payloadCartorial['colaborador_afastamento_data_final'] ?? null);
    }

    public function test_reactivate_user_limpia_las_fechas_de_afastamiento(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill([
            'external_account_id' => '77',
            'credencial_usuario' => 'ana.silva',
            'configuracion_adicional' => ['id_cartorial_dado' => '501', 'tem_cartorial' => true],
        ])->save();
        $account->load('user', 'subsystem');

        $orden = [];
        $payloadCartorial = null;
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$orden, &$payloadCartorial) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'PUT' && str_ends_with($request->url(), 'proprietarios/internos/501')) {
                $orden[] = 'actualizar_cartorial';
                $payloadCartorial = $request->data();

                return Http::response(['id_cartorial_dado' => 501]);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos/alterarStatus')) {
                $orden[] = 'alterar_status';

                return Http::response(['status' => 'Usuário ativado']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br', 'deleted_at' => null]]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->reactivateUser($account);

        $this->assertTrue($result->success, $result->mensaje ?? '');
        // Primero el propietario (el PUT del cartorial exige propietario activo).
        $this->assertSame(['alterar_status', 'actualizar_cartorial'], $orden);
        $this->assertSame(1, $payloadCartorial['colaborador_situacao_empresa'] ?? null);
        $this->assertArrayHasKey('colaborador_afastamento_data_inicial', $payloadCartorial);
        $this->assertArrayHasKey('colaborador_afastamento_data_final', $payloadCartorial);
        $this->assertNull($payloadCartorial['colaborador_afastamento_data_inicial']);
        $this->assertNull($payloadCartorial['colaborador_afastamento_data_final']);
    }

    public function test_reactivate_user_activa_aunque_el_cartorial_ya_no_exista(): void
    {
        $account = $this->makeAccount('adagio', [
            'email' => 'a@b.com',
            'password' => 'secret',
            'dominio' => 'empresa.com.br',
        ], apiUrl: 'https://adagio.test/api');
        $account->forceFill([
            'external_account_id' => '77',
            'credencial_usuario' => 'ana.silva',
            'configuracion_adicional' => ['id_cartorial_dado' => '501', 'tem_cartorial' => true],
        ])->save();
        $account->load('user', 'subsystem');

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'PUT' && str_ends_with($request->url(), 'proprietarios/internos/501')) {
                return Http::response(['msg' => 'Cartorial não encontrado!'], 404);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos/alterarStatus')) {
                return Http::response(['status' => 'Usuário ativado']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => ['id' => 77, 'email' => 'ana.silva@empresa.com.br', 'deleted_at' => null]]);
            }

            return Http::response(null, 404);
        });

        $result = $this->adagio()->reactivateUser($account);

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('activo', $result->estado);
        $this->assertArrayHasKey('cartorial_actualizar', $result->raw);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains($request->url(), 'proprietarios/internos/alterarStatus'));
    }

    public function test_obtener_documentos_resuelve_tipo_nombre_desde_arquivo_type(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_ends_with($request->url(), 'proprietarios/internos/501/documentos')) {
                return Http::response(['arquivos' => [
                    ['id' => 9843014, 'sha256' => 'abc', 'url' => 'https://adagio.test/storage/abc', 'pivot' => ['arquivo_type' => 114, 'data_vencimento' => null, 'aprovado' => 1]],
                    ['id' => 9843009, 'sha256' => 'def', 'url' => 'https://adagio.test/storage/def', 'pivot' => ['arquivo_type' => 5, 'data_vencimento' => null, 'aprovado' => 1]],
                    ['id' => 1, 'sha256' => 'ghi', 'url' => 'https://adagio.test/storage/ghi', 'pivot' => ['arquivo_type' => 9999, 'data_vencimento' => null, 'aprovado' => 1]],
                ]]);
            }

            return Http::response(null, 404);
        });

        $result = app(CartorialService::class)->obtenerDocumentos(501, $this->subsystem());

        $this->assertTrue($result->success, $result->mensaje ?? '');
        $this->assertSame('501', $result->externalAccountId);

        $archivos = $result->raw['arquivos'] ?? [];
        $this->assertCount(3, $archivos);
        $this->assertSame(114, $archivos[0]['arquivo_type']);
        $this->assertSame('FOTO 3X4', $archivos[0]['tipo_nombre']);
        $this->assertSame('ASO', $archivos[1]['tipo_nombre']);
        $this->assertNull($archivos[2]['tipo_nombre']);
        $this->assertSame(1, $archivos[0]['pivot']['aprovado']);
    }

    public function test_obtener_documentos_falla_si_el_cartorial_no_existe(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            return Http::response(['msg' => 'Cartorial não encontrado!'], 404);
        });

        $result = app(CartorialService::class)->obtenerDocumentos(501, $this->subsystem());

        $this->assertFalse($result->success);
        $this->assertStringContainsString('no encontrado', $result->mensaje ?? '');
    }

    public function test_traduce_rotulos_de_vinculo_y_uf_a_los_ids_de_adagio(): void
    {
        $servicio = $this->adagio();
        $metodo = new \ReflectionMethod($servicio, 'normalizarCartorial');
        $metodo->setAccessible(true);

        $casos = [
            ['vinculo' => 'Frota', 'uf' => 'SC', 'esperado' => ['vinculo' => 1, 'uf' => 24]],
            ['vinculo' => 'Prestador de Serviço', 'uf' => 'SP', 'esperado' => ['vinculo' => 5, 'uf' => 25]],
            ['vinculo' => 'Autônomo', 'uf' => 'GO', 'esperado' => ['vinculo' => 6, 'uf' => 9]],
            ['vinculo' => 'Pessoa Jurídica', 'uf' => 'DF', 'esperado' => ['vinculo' => 4, 'uf' => 7]],
            ['vinculo' => 'Estagiário', 'uf' => 'RJ', 'esperado' => ['vinculo' => 11, 'uf' => 19]],
            ['vinculo' => 'Colaborador(a)', 'uf' => 'MG', 'esperado' => ['vinculo' => 13, 'uf' => 13]],
            ['vinculo' => 'CLT', 'uf' => 'BA', 'esperado' => ['vinculo' => 3, 'uf' => 5]],
            ['vinculo' => 'Cooperado', 'uf' => 'RS', 'esperado' => ['vinculo' => 19, 'uf' => 21]],
            // Los ids numéricos se conservan, vengan como int o como string.
            ['vinculo' => '3', 'uf' => '24', 'esperado' => ['vinculo' => 3, 'uf' => 24]],
            ['vinculo' => 'clt', 'uf' => 'sc', 'esperado' => ['vinculo' => 3, 'uf' => 24]],
        ];

        foreach ($casos as $caso) {
            $resultado = $metodo->invoke($servicio, [
                'vinculo' => $caso['vinculo'],
                'uf' => $caso['uf'],
            ]);

            $this->assertSame($caso['esperado']['vinculo'], $resultado['vinculo'], 'vinculo: '.$caso['vinculo']);
            $this->assertSame($caso['esperado']['uf'], $resultado['uf'], 'uf: '.$caso['uf']);
        }
    }
}
