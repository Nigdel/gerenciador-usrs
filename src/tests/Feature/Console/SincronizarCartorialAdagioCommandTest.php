<?php

namespace Tests\Feature\Console;

use App\Models\GestorUser;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SincronizarCartorialAdagioCommandTest extends TestCase
{
    use RefreshDatabase;

    private function subsystemAdagio(): Subsystem
    {
        return Subsystem::create([
            'nombre' => 'Adagio',
            'slug' => 'adagio',
            'api_url' => 'https://adagio.test/api',
            'api_config' => ['email' => 'a@b.com', 'password' => 'secret'],
            'activo' => true,
            'es_proveedor_identidad' => true,
        ]);
    }

    private function crearCuenta(Subsystem $subsystem, string $cpf, string $estado = 'activo', ?array $configuracionAdicional = null): UserSubsystemAccount
    {
        $gestor = GestorUser::create([
            'nombre_completo' => 'Teste '.$cpf,
            'cpf' => $cpf,
            'password_general' => 'secret',
            'usuario' => 'teste.'.$cpf,
            'empresa' => 'Klios',
        ]);

        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id,
            'subsystem_id' => $subsystem->id,
            'credencial_usuario' => 'teste.'.$cpf,
            'external_account_id' => '42',
            'estado' => $estado,
            'configuracion_adicional' => $configuracionAdicional,
        ]);
    }

    /**
     * @param  array<int, string|null>  $consultas  documentos consultados en Adagio, por referencia
     */
    private function fakeAdagio(array &$consultas): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$consultas) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $documento = $query['documento'] ?? null;
                $consultas[] = $documento;

                return Http::response(['usuario' => match ($documento) {
                    '52998224725' => ['id' => 77, 'deleted_at' => null, 'cartorial' => ['id_cartorial_dado' => 501, 'status' => 'ativo']],
                    '12345678909' => ['id' => 78, 'deleted_at' => null, 'cartorial' => null],
                    default => ['id' => 99, 'deleted_at' => null],
                }]);
            }

            return Http::response(null, 404);
        });
    }

    public function test_sincroniza_todas_las_cuentas_de_adagio(): void
    {
        $subsystem = $this->subsystemAdagio();
        $conCartorial = $this->crearCuenta($subsystem, '52998224725');
        $sinCartorial = $this->crearCuenta($subsystem, '12345678909', configuracionAdicional: ['id_cartorial_dado' => '999', 'tiene_cartorial' => true]);
        $borrada = $this->crearCuenta($subsystem, '98765432100', estado: 'borrado', configuracionAdicional: ['id_cartorial_dado' => '888']);

        $otroSubsystem = Subsystem::create([
            'nombre' => 'Glpi',
            'slug' => 'glpi',
            'api_url' => 'https://glpi.test/api',
            'api_config' => [],
            'activo' => true,
        ]);
        $deOtro = $this->crearCuenta($otroSubsystem, '11144477735');

        $consultas = [];
        $this->fakeAdagio($consultas);

        $this->artisan('adagio:sincronizar-cartorial')
            ->assertSuccessful()
            ->expectsOutputToContain('Foram processadas 2 contas');

        $conCartorial->refresh();
        $this->assertSame('501', $conCartorial->configuracion_adicional['id_cartorial_dado'] ?? null);
        $this->assertTrue($conCartorial->configuracion_adicional['tem_cartorial'] ?? null);

        $sinCartorial->refresh();
        $this->assertArrayNotHasKey('id_cartorial_dado', $sinCartorial->configuracion_adicional ?? []);
        $this->assertFalse($sinCartorial->configuracion_adicional['tem_cartorial'] ?? null);
        $this->assertArrayNotHasKey('tiene_cartorial', $sinCartorial->configuracion_adicional ?? []);

        // Las cuentas borradas y las de otros subsistemas no se consultan ni se tocan.
        $this->assertNotContains('98765432100', $consultas);
        $this->assertNotContains('11144477735', $consultas);

        $borrada->refresh();
        $this->assertSame('888', $borrada->configuracion_adicional['id_cartorial_dado'] ?? null);

        $deOtro->refresh();
        $this->assertNull($deOtro->configuracion_adicional);
    }

    public function test_dry_run_muestra_el_resultado_sin_grabar(): void
    {
        $subsystem = $this->subsystemAdagio();
        $cuenta = $this->crearCuenta($subsystem, '52998224725', configuracionAdicional: ['id_cartorial_dado' => '999', 'tiene_cartorial' => true]);

        $consultas = [];
        $this->fakeAdagio($consultas);

        $this->artisan('adagio:sincronizar-cartorial', ['--dry-run' => true])
            ->assertSuccessful()
            ->expectsOutputToContain('501')
            ->expectsOutputToContain('atualizada');

        $cuenta->refresh();
        $this->assertSame('999', $cuenta->configuracion_adicional['id_cartorial_dado'] ?? null);
        // El dry-run no graba: queda la clave legada tal cual estaba.
        $this->assertTrue($cuenta->configuracion_adicional['tiene_cartorial'] ?? null);
        $this->assertArrayNotHasKey('tem_cartorial', $cuenta->configuracion_adicional ?? []);
    }
}
