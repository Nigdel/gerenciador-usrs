<?php

namespace Tests\Feature\Subsystems\Cartorial;

use App\Models\Subsystem;
use App\Models\User;
use App\Services\Subsystems\CartorialService;
use Database\Seeders\SubsystemSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\PreventRequestForgery;
use Tests\TestCase;

/**
 * Cartorial: presencia en catálogo y registro como extensión de Adagio.
 *
 * Cartorial no es un driver de SubsystemServiceInterface: es una extensión
 * del usuario de Adagio. Este test verifica que el seeder deja la fila y que
 * el servicio sigue siendo resoluble en el contenedor.
 */
class CartorialRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(PreventRequestForgery::class);
    }

    public function test_cartorial_no_es_un_driver_de_subsistema_sino_una_extension_de_adagio(): void
    {
        $drivers = config('subsystems.drivers', []);

        $this->assertArrayNotHasKey('cartorial', $drivers);
        $this->assertInstanceOf(CartorialService::class, app(CartorialService::class));
    }

    public function test_el_seeder_deja_creado_el_subsistema_cartorial(): void
    {
        $this->seed(SubsystemSeeder::class);

        $subsistema = Subsystem::where('slug', 'cartorial')->first();

        $this->assertNotNull($subsistema, 'El seeder debe crear el subsistema Cartorial.');
        $this->assertSame('Cartorial', $subsistema->nombre);
        $this->assertFalse($subsistema->es_proveedor_identidad, 'El proveedor de identidad sigue siendo Adagio.');

        // Inactivo a propósito: mientras el driver no sepa crear cuentas, un
        // subsistema activo entraría en el alta de todos los usuarios nuevos y
        // cada alta fallaría con "no implementada".
        $this->assertFalse($subsistema->activo);
    }

    public function test_el_listado_de_subsistemas_muestra_cartorial(): void
    {
        Subsystem::create([
            'nombre' => 'Cartorial',
            'slug' => 'cartorial',
            'api_url' => 'https://adagio.test/api',
            'api_config' => [],
            'activo' => true,
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('subsystems.index'))
            ->assertOk()
            ->assertSee('Cartorial');
    }
}
