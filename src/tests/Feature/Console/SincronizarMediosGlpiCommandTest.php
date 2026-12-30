<?php

namespace Tests\Feature\Console;

use App\Models\AccountStateLog;
use App\Models\GestorUser;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SincronizarMediosGlpiCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Detalle de los equipos que GLPI devuelve, por id de usuario GLPI.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $mediosPorUsuario = [];

    /**
     * Valores de usuario buscados en GLPI, en orden.
     *
     * @var list<string|null>
     */
    private array $busquedas = [];

    private bool $glpiFallaBusqueda = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Las cachés (sesión, opciones de búsqueda y medios) sobreviven entre
        // pruebas en el mismo proceso.
        Cache::flush();

        $this->fakeGlpi();
    }

    private function subsystemGlpi(): Subsystem
    {
        return Subsystem::create([
            'nombre' => 'GLPI',
            'slug' => 'glpi',
            'api_url' => 'https://glpi.test/apirest.php',
            'api_config' => [
                'token' => 'user-token',
                'headers' => ['App-Token' => 'app-token'],
            ],
            'activo' => true,
        ]);
    }

    private function crearCuenta(Subsystem $subsystem, string $cpf, string $externalId, string $estado = 'activo', ?array $configuracionAdicional = null): UserSubsystemAccount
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
            'external_account_id' => $externalId,
            'estado' => $estado,
            'configuracion_adicional' => $configuracionAdicional,
        ]);
    }

    private function fakeGlpi(): void
    {
        Http::preventStrayRequests();

        Http::fake(function (Request $peticion) {
            if (str_contains($peticion->url(), '/initSession')) {
                return Http::response(['session_token' => 'session-token']);
            }

            if (str_contains($peticion->url(), '/listSearchOptions/')) {
                // Con la numeración real de GLPI: 1 = nombre, 2 = id,
                // 70 = usuario, 24 = técnico responsable.
                return Http::response([
                    '1' => ['name' => 'Nome', 'table' => 'glpi_computers', 'field' => 'name', 'linkfield' => 'name'],
                    '2' => ['name' => 'ID', 'table' => 'glpi_computers', 'field' => 'id', 'linkfield' => 'id'],
                    '24' => ['name' => 'Técnico encarregado', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id_tech'],
                    '70' => ['name' => 'Usuário', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id'],
                ]);
            }

            if (preg_match('#/search/(Computer|Peripheral|Phone|Monitor|Printer)#', $peticion->url(), $coincidencias)) {
                if ($this->glpiFallaBusqueda) {
                    return Http::response(['errors' => ['server' => 'boom']], 500);
                }

                parse_str((string) parse_url($peticion->url(), PHP_URL_QUERY), $query);
                $usuario = $query['criteria'][0]['value'] ?? null;
                $this->busquedas[] = $usuario;

                // Solo hay equipos de tipo Computer: los demás tipos se
                // consultan igual, pero no devuelven nada.
                if ($coincidencias[1] !== 'Computer') {
                    return Http::response(['totalcount' => 0, 'count' => 0, 'data' => []]);
                }

                $data = [];

                foreach ($this->mediosPorUsuario[$usuario] ?? [] as $item) {
                    $data[(string) $item['id']] = ['2' => (string) $item['id']];
                }

                return Http::response(['totalcount' => count($data), 'count' => count($data), 'data' => $data]);
            }

            if (preg_match('#/(Computer|Peripheral|Phone|Monitor|Printer)/(\d+)#', $peticion->url(), $coincidencias)) {
                foreach ($this->mediosPorUsuario as $items) {
                    foreach ($items as $item) {
                        if ((string) $item['id'] === $coincidencias[2]) {
                            return Http::response($item);
                        }
                    }
                }

                return Http::response(['status' => 'ERROR_ITEM_NOT_FOUND'], 404);
            }

            return Http::response([], 404);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function equipoUno(): array
    {
        return [[
            'id' => 71,
            'name' => 'Notebook Dell Latitude 5440',
            'serial' => 'DL5440-88421',
            'states_id' => 'Em produção',
            'locations_id' => 'Sede — Sala 3',
            'date_creation' => '2026-04-15 10:00:00',
        ]];
    }

    public function test_sincroniza_los_medios_de_todas_las_cuentas_glpi(): void
    {
        $subsystem = $this->subsystemGlpi();
        $conMedios = $this->crearCuenta($subsystem, '52998224725', '621');
        $sinMedios = $this->crearCuenta($subsystem, '12345678909', '999', configuracionAdicional: ['otra_clave' => 'x']);
        $borrada = $this->crearCuenta($subsystem, '98765432100', '888', estado: 'borrado');

        $otroSubsystem = Subsystem::create([
            'nombre' => 'Adagio',
            'slug' => 'adagio',
            'api_url' => 'https://adagio.test/api',
            'api_config' => [],
            'activo' => true,
            'es_proveedor_identidad' => true,
        ]);
        $deOtro = $this->crearCuenta($otroSubsystem, '11144477735', '777');

        $this->mediosPorUsuario = [
            '621' => $this->equipoUno(),
            '888' => $this->equipoUno(),
            '777' => $this->equipoUno(),
        ];

        $this->artisan('glpi:sincronizar-medios')
            ->assertSuccessful()
            ->expectsOutputToContain('Foram processadas 2 contas');

        $conMedios->refresh();
        $this->assertTrue($conMedios->configuracion_adicional['tem_meios'] ?? null);
        // De cada medio se guarda su referencia (tipo e id) y el nombre y
        // serial del listado, para mostrarlos sin consultar a GLPI.
        $this->assertSame([['tipo' => 'Computer', 'id' => '71', 'nombre' => 'Notebook Dell Latitude 5440', 'serial' => 'DL5440-88421']], $conMedios->configuracion_adicional['medios'] ?? null);

        $sinMedios->refresh();
        $this->assertFalse($sinMedios->configuracion_adicional['tem_meios'] ?? null);
        $this->assertSame([], $sinMedios->configuracion_adicional['medios'] ?? null);
        $this->assertSame('x', $sinMedios->configuracion_adicional['otra_clave'] ?? null);

        // Las cuentas borradas y las de otros subsistemas no se consultan ni se tocan.
        $this->assertNotContains('888', $this->busquedas);
        $this->assertNotContains('777', $this->busquedas);

        $borrada->refresh();
        $this->assertNull($borrada->configuracion_adicional);

        $deOtro->refresh();
        $this->assertNull($deOtro->configuracion_adicional);
    }

    public function test_una_sincronizacion_sin_cambios_no_reescribe_ni_registra_en_el_historico(): void
    {
        // Lo guardado trae las claves del JSON en el orden en que MySQL las
        // devuelve (`id` antes que `tipo`); la sincronización las construye
        // al revés. Ese reordenamiento no es un cambio: sin esto, la pasada
        // periódica (cada diez minutos) reescribía la cuenta y dejaba una
        // entrada idéntica en el histórico en cada ejecución.
        $subsystem = $this->subsystemGlpi();
        $guardado = [
            'medios' => [['id' => '71', 'tipo' => 'Computer', 'nombre' => 'Notebook Dell Latitude 5440', 'serial' => 'DL5440-88421']],
            'tem_meios' => true,
        ];
        $cuenta = $this->crearCuenta($subsystem, '52998224725', '621', configuracionAdicional: $guardado);
        $this->mediosPorUsuario = ['621' => $this->equipoUno()];

        $entradas = AccountStateLog::where('user_subsystem_account_id', $cuenta->id)->count();

        $this->artisan('glpi:sincronizar-medios')
            ->assertSuccessful()
            ->expectsOutputToContain('sem mudanças')
            ->expectsOutputToContain('0 atualizadas');

        $this->assertSame($entradas, AccountStateLog::where('user_subsystem_account_id', $cuenta->id)->count());
        $this->assertEquals($guardado, $cuenta->refresh()->configuracion_adicional);
    }

    public function test_dry_run_muestra_el_resultado_sin_grabar(): void
    {
        $subsystem = $this->subsystemGlpi();
        $cuenta = $this->crearCuenta($subsystem, '52998224725', '621', configuracionAdicional: ['medios' => [], 'tem_meios' => false]);
        $this->mediosPorUsuario = ['621' => $this->equipoUno()];

        $this->artisan('glpi:sincronizar-medios', ['--dry-run' => true])
            ->assertSuccessful();

        $cuenta->refresh();
        $this->assertSame([], $cuenta->configuracion_adicional['medios'] ?? null);
        $this->assertFalse($cuenta->configuracion_adicional['tem_meios'] ?? null);
    }

    public function test_si_glpi_falla_se_conserva_lo_guardado(): void
    {
        $subsystem = $this->subsystemGlpi();
        $guardado = [['tipo' => 'Computer', 'id' => '70']];
        $cuenta = $this->crearCuenta($subsystem, '52998224725', '621', configuracionAdicional: ['medios' => $guardado, 'tem_meios' => true]);
        $this->mediosPorUsuario = ['621' => $this->equipoUno()];
        $this->glpiFallaBusqueda = true;

        $this->artisan('glpi:sincronizar-medios')
            ->assertSuccessful()
            ->expectsOutputToContain('erro');

        $cuenta->refresh();
        $this->assertSame($guardado, $cuenta->configuracion_adicional['medios'] ?? null);
        $this->assertTrue($cuenta->configuracion_adicional['tem_meios'] ?? null);
    }
}
