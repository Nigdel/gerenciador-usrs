<?php

namespace Tests\Feature;

use App\Models\GestorUser;
use App\Models\Subsystem;
use App\Services\UserProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmailCorporativoTest extends TestCase
{
    use RefreshDatabase;

    private function crearAdagio(): Subsystem
    {
        return Subsystem::query()->create([
            'nombre' => 'Adagio',
            'slug' => 'adagio',
            'activo' => true,
            'es_proveedor_identidad' => true,
            'api_url' => 'https://adagio.test/api',
            'api_config' => ['email' => 'a@b.com', 'password' => 'secret', 'entidad_default' => 'klios'],
        ]);
    }

    private function gestor(array $extra = []): GestorUser
    {
        return GestorUser::create(array_merge([
            'nombre_completo' => 'Ana Silva',
            'cpf' => '12345678909',
            'password_general' => 'Password123!',
            'usuario' => 'ana.silva',
            'empresa' => 'Klios',
            'email_personal' => 'ana.pessoal@example.test',
        ], $extra));
    }

    public function test_provisionar_reutiliza_el_email_del_propietario_como_corporativo_y_conserva_el_personal(): void
    {
        $this->crearAdagio();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token'], 200);
            }

            return Http::response([
                'id' => 42,
                'nome' => 'Ana Silva',
                'email' => 'ana.silva@klios.com.br',
                'documento' => '12345678909',
            ], 200);
        });

        $resultado = app(UserProvisioningService::class)->provisionar([
            'cpf' => '12345678909',
            'nombre_completo' => 'Ana Silva',
            'email_personal' => 'ana.pessoal@example.test',
            'empresa' => 'Klios',
            'subsistemas' => ['adagio'],
        ]);

        $gestor = $resultado['gestor_user'];
        $this->assertSame('ana.silva@klios.com.br', $gestor->email_corporativo);
        $this->assertSame('ana.pessoal@example.test', $gestor->email_personal);
        // El snapshot que reciben los jobs ya trae el corporativo: se
        // determina y persiste antes de que corra cualquier subsistema.
        $this->assertSame('ana.silva@klios.com.br', $resultado['datos']['email_corporativo']);
    }

    public function test_provisionar_deriva_el_corporativo_del_usuario_y_el_dominio_cuando_no_existe_en_adagio(): void
    {
        $this->crearAdagio();
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token'], 200);
            }

            return Http::response(null, 404);
        });

        $resultado = app(UserProvisioningService::class)->provisionar([
            'cpf' => '12345678909',
            'nombre_completo' => 'Maria Silva',
            'email_personal' => 'maria.pessoal@example.test',
            'empresa' => 'Klios',
            'subsistemas' => ['adagio'],
        ]);

        $gestor = $resultado['gestor_user'];
        $this->assertSame($gestor->usuario.'@klios.com.br', $gestor->email_corporativo);
        $this->assertSame($gestor->email_corporativo, $resultado['datos']['email_corporativo']);
    }

    public function test_sin_corporativo_la_creacion_falla_claro_y_no_usa_el_personal(): void
    {
        $gestor = $this->gestor();
        $glpi = Subsystem::create([
            'nombre' => 'GLPI',
            'slug' => 'glpi',
            'activo' => true,
            'api_url' => 'https://glpi.test/apirest.php',
            'api_config' => [],
        ]);
        Http::preventStrayRequests();
        Http::fake();

        $resultado = app(UserProvisioningService::class)->crearEnSubsistema($gestor, $glpi, [
            'nombre_completo' => 'Ana Silva',
            'usuario' => 'ana.silva',
            'email_personal' => 'ana.pessoal@example.test',
        ]);

        $this->assertFalse($resultado['exito']);
        $this->assertSame('E-mail corporativo não definido.', $resultado['mensaje']);
        Http::assertNothingSent();
    }

    public function test_con_el_flag_de_fallback_se_usa_el_personal_como_antes(): void
    {
        config(['gestor.email_fallback_pessoal' => true]);

        $gestor = $this->gestor();
        $this->assertSame('ana.pessoal@example.test', $gestor->emailParaContas());

        $glpi = Subsystem::create([
            'nombre' => 'GLPI',
            'slug' => 'glpi',
            'activo' => true,
            'api_url' => 'https://glpi.test/apirest.php',
            'api_config' => [],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://glpi.test/apirest.php/search/User*' => Http::response(['data' => []]),
            'https://glpi.test/apirest.php/User' => Http::response(['id' => 42]),
        ]);

        $resultado = app(UserProvisioningService::class)->crearEnSubsistema($gestor, $glpi, [
            'nombre_completo' => 'Ana Silva',
            'usuario' => 'ana.silva',
            'email_personal' => 'ana.pessoal@example.test',
        ]);

        $this->assertTrue($resultado['exito']);
        Http::assertSent(fn ($request) => ($request->data()['input']['_useremails'] ?? null) === ['ana.pessoal@example.test']);
    }

    public function test_varios_usuarios_pueden_tener_el_corporativo_nulo_y_se_normaliza_al_guardar(): void
    {
        $uno = $this->gestor(['cpf' => '11144477735']);
        $dos = $this->gestor(['cpf' => '93541134780', 'usuario' => 'bruno.silva']);
        $tres = $this->gestor([
            'cpf' => '39053344705',
            'usuario' => 'carla.silva',
            'email_corporativo' => '  CARLA.SILVA@KLIOS.COM.BR ',
        ]);

        $this->assertNull($uno->email_corporativo);
        $this->assertNull($dos->email_corporativo);
        $this->assertSame('carla.silva@klios.com.br', $tres->fresh()->email_corporativo);
    }

    public function test_la_busqueda_encuentra_por_personal_y_por_corporativo(): void
    {
        $gestor = $this->gestor(['email_corporativo' => 'ana.silva@klios.com.br']);

        $this->assertTrue(GestorUser::buscar('ana.silva@klios.com.br')->whereKey($gestor->id)->exists());
        $this->assertTrue(GestorUser::buscar('ana.pessoal@example.test')->whereKey($gestor->id)->exists());
    }

    public function test_rellenar_copia_el_personal_de_las_cuentas_antiguas_solo_cuando_el_corporativo_es_nulo(): void
    {
        $antiguo = $this->gestor(['email_personal' => 'ANA.SILVA@KLIOS.COM.BR']);
        $yaDeterminado = $this->gestor([
            'cpf' => '93541134780',
            'usuario' => 'bruno.silva',
            'email_personal' => 'bruno.pessoal@example.test',
            'email_corporativo' => 'bruno.silva@klios.com.br',
        ]);
        $sinPersonal = $this->gestor([
            'cpf' => '39053344705',
            'usuario' => 'carla.silva',
            'email_personal' => null,
        ]);

        $this->artisan('gestor-users:rellenar-email-corporativo')->assertSuccessful();

        $this->assertSame('ana.silva@klios.com.br', $antiguo->fresh()->email_corporativo);
        $this->assertSame('bruno.silva@klios.com.br', $yaDeterminado->fresh()->email_corporativo);
        $this->assertNull($sinPersonal->fresh()->email_corporativo);
        $this->assertSame('ana.silva@klios.com.br', $antiguo->fresh()->emailParaContas());

        // Idempotente: la segunda pasada no toca a nadie.
        $this->artisan('gestor-users:rellenar-email-corporativo')->assertSuccessful();
        $this->assertSame('ana.silva@klios.com.br', $antiguo->fresh()->email_corporativo);
    }

    public function test_rellenar_con_dry_run_no_persiste_y_omite_duplicados(): void
    {
        $primero = $this->gestor(['email_personal' => 'ana@klios.com.br']);
        $duplicado = $this->gestor([
            'cpf' => '93541134780',
            'usuario' => 'otra.ana',
            'email_personal' => 'ANA@klios.com.br',
        ]);

        $this->artisan('gestor-users:rellenar-email-corporativo', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull($primero->fresh()->email_corporativo);

        $this->artisan('gestor-users:rellenar-email-corporativo')->assertSuccessful();
        $this->assertSame('ana@klios.com.br', $primero->fresh()->email_corporativo);
        $this->assertNull($duplicado->fresh()->email_corporativo);
    }
}
