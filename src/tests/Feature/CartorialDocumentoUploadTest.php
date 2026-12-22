<?php

namespace Tests\Feature;

use App\Enums\CartorialDocumentoEstado;
use App\Jobs\EnviarDocumentoCartorialJob;
use App\Models\AuditLog;
use App\Models\CartorialDocumento;
use App\Models\GestorUser;
use App\Models\Subsystem;
use App\Models\User;
use App\Models\UserSubsystemAccount;
use App\Services\Subsystems\AdagioService;
use App\Services\Subsystems\CartorialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Subida manual de documentos al cartorial desde la ficha del gestor.
 *
 * El archivo se guarda en el disco privado, queda un registro `pendiente`
 * y se encola `EnviarDocumentoCartorialJob` —el mismo camino que los
 * ingresos—, que es quien habla con Adagio. La pestaña muestra ese estado
 * y permite reintentar el envío que falló.
 */
class CartorialDocumentoUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    private function gestor(array $datos = []): GestorUser
    {
        return GestorUser::create(array_merge([
            'nombre_completo' => 'Ana Silva',
            'cpf' => '12345678909',
            'password_general' => 'Password123!',
            'usuario' => 'ana.silva',
            'empresa' => 'Klios',
        ], $datos));
    }

    private function cuentaAdagio(GestorUser $gestor, ?array $configuracionAdicional = ['id_cartorial_dado' => '501']): UserSubsystemAccount
    {
        $subsystem = Subsystem::create([
            'nombre' => 'Adagio',
            'slug' => 'adagio',
            'api_url' => 'https://adagio.test/api',
            'api_config' => ['email' => 'a@b.com', 'password' => 'secret'],
            'activo' => true,
            'es_proveedor_identidad' => true,
        ]);

        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id,
            'subsystem_id' => $subsystem->id,
            'credencial_usuario' => 'ana.silva@klios.com.br',
            'external_account_id' => '77',
            'estado' => 'activo',
            'configuracion_adicional' => $configuracionAdicional,
        ]);
    }

    private function fakeAdagioVacio(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), '/documentos')) {
                return Http::response(['arquivos' => []]);
            }

            return Http::response([], 404);
        });
    }

    public function test_dp_sube_un_documento_y_queda_encolado_para_el_cartorial(): void
    {
        $gestor = $this->gestor();
        $cuenta = $this->cuentaAdagio($gestor);

        Queue::fake([EnviarDocumentoCartorialJob::class]);
        $this->actingAs(User::factory()->dp()->create());

        $this->post(route('gestor-users.cartorial-documentos.store', $gestor), [
            'tipo' => 5,
            'archivo' => UploadedFile::fake()->createWithContent('aso.pdf', "%PDF-1.4\ncontenido de prueba"),
            // El formulario envía el vencimiento con el nombre que Adagio
            // espera; el registro local lo guarda con el suyo.
            'data_vencimento' => '2027-01-31',
        ])->assertRedirect(route('gestor-users.show', $gestor))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $documento = CartorialDocumento::query()->sole();

        $this->assertSame($cuenta->id, $documento->user_subsystem_account_id);
        $this->assertSame(5, $documento->tipo);
        $this->assertSame(CartorialDocumentoEstado::Pendiente, $documento->estado);
        $this->assertSame('2027-01-31', $documento->data_vencimiento->format('Y-m-d'));
        $this->assertTrue(Storage::disk('local')->exists($documento->archivo_path));

        Queue::assertPushedOn('cartorial-documentos', EnviarDocumentoCartorialJob::class);

        $auditoria = AuditLog::query()->where('action', 'cartorial_documento.subido')->latest('id')->firstOrFail();
        $this->assertSame($gestor->id, $auditoria->payload['gestor_user_id'] ?? null);
        $this->assertSame($documento->id, $auditoria->payload['cartorial_documento_id'] ?? null);
        $this->assertSame(5, $auditoria->payload['tipo'] ?? null);
        $this->assertSame('2027-01-31', $auditoria->payload['data_vencimiento'] ?? null);

        // Y la pestaña Cartorial muestra el envío con su estado.
        $this->fakeAdagioVacio();

        $this->get(route('gestor-users.cartorial-documentos', $gestor))
            ->assertOk()
            ->assertJsonPath('envios.0.id', $documento->id)
            ->assertJsonPath('envios.0.tipo_nombre', 'ASO')
            ->assertJsonPath('envios.0.estado', 'pendiente')
            ->assertJsonPath('envios.0.estado_etiqueta', 'Pendente')
            ->assertJsonPath('envios.0.data_vencimento', '2027-01-31');
    }

    public function test_el_vencimiento_tambien_se_acepta_con_el_nombre_local(): void
    {
        $gestor = $this->gestor();
        $this->cuentaAdagio($gestor);

        Queue::fake([EnviarDocumentoCartorialJob::class]);
        $this->actingAs(User::factory()->dp()->create());

        $this->post(route('gestor-users.cartorial-documentos.store', $gestor), [
            'tipo' => 4,
            'archivo' => UploadedFile::fake()->createWithContent('cnh.pdf', "%PDF-1.4\ncontenido"),
            'data_vencimiento' => '2028-05-01',
        ])->assertSessionHasNoErrors();

        $this->assertSame('2028-05-01', CartorialDocumento::query()->sole()->data_vencimiento->format('Y-m-d'));
    }

    public function test_el_auditor_no_puede_subir_documentos_pero_el_operador_si(): void
    {
        $gestor = $this->gestor();
        $this->cuentaAdagio($gestor);

        Queue::fake([EnviarDocumentoCartorialJob::class]);

        $payload = [
            'tipo' => 5,
            'archivo' => UploadedFile::fake()->createWithContent('aso.pdf', "%PDF-1.4\ncontenido"),
        ];

        $this->actingAs(User::factory()->auditor()->create());
        $this->post(route('gestor-users.cartorial-documentos.store', $gestor), $payload)
            ->assertForbidden();

        $this->assertDatabaseCount('cartorial_documentos', 0);
        Queue::assertNothingPushed();

        $this->actingAs(User::factory()->operador()->create());
        $this->post(route('gestor-users.cartorial-documentos.store', $gestor), [
            'tipo' => 5,
            'archivo' => UploadedFile::fake()->createWithContent('aso.pdf', "%PDF-1.4\ncontenido"),
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseCount('cartorial_documentos', 1);
    }

    public function test_un_tipo_que_no_esta_en_el_catalogo_no_se_encola(): void
    {
        $gestor = $this->gestor();
        $this->cuentaAdagio($gestor);

        Queue::fake([EnviarDocumentoCartorialJob::class]);
        $this->actingAs(User::factory()->dp()->create());

        $this->post(route('gestor-users.cartorial-documentos.store', $gestor), [
            'tipo' => 9999,
            'archivo' => UploadedFile::fake()->createWithContent('raro.pdf', "%PDF-1.4\ncontenido"),
        ])->assertSessionHasErrors('tipo');

        $this->assertDatabaseCount('cartorial_documentos', 0);
        Queue::assertNothingPushed();
    }

    public function test_sin_cartorial_en_adagio_no_se_encola_nada(): void
    {
        $gestor = $this->gestor();
        $this->cuentaAdagio($gestor, configuracionAdicional: ['tem_cartorial' => false]);

        Queue::fake([EnviarDocumentoCartorialJob::class]);
        $this->actingAs(User::factory()->dp()->create());

        $this->from(route('gestor-users.show', $gestor))
            ->post(route('gestor-users.cartorial-documentos.store', $gestor), [
                'tipo' => 5,
                'archivo' => UploadedFile::fake()->createWithContent('aso.pdf', "%PDF-1.4\ncontenido"),
            ])
            ->assertRedirect(route('gestor-users.show', $gestor))
            ->assertSessionHas('error', 'O gestor não tem cartorial no Adagio.');

        $this->assertDatabaseCount('cartorial_documentos', 0);
        Queue::assertNothingPushed();
    }

    public function test_un_documento_en_error_se_puede_reintentar_y_el_de_otro_gestor_no_existe(): void
    {
        $gestor = $this->gestor();
        $cuenta = $this->cuentaAdagio($gestor);

        Storage::put('cartorial/documentos/manual.pdf', 'contenido-pdf');

        $documento = CartorialDocumento::create([
            'user_subsystem_account_id' => $cuenta->id,
            'tipo' => 5,
            'data_vencimiento' => '2027-01-31',
            'archivo_path' => 'cartorial/documentos/manual.pdf',
            'estado' => CartorialDocumentoEstado::Error,
            'respuesta' => ['error' => 'Cartorial respondió HTTP 500 al enviar documento ao cartorial'],
            'intentos' => 5,
        ]);

        Queue::fake([EnviarDocumentoCartorialJob::class]);
        $this->actingAs(User::factory()->dp()->create());

        $this->from(route('gestor-users.show', $gestor))
            ->post(route('gestor-users.cartorial-documentos.reintentar', [$gestor, $documento]))
            ->assertRedirect(route('gestor-users.show', $gestor))
            ->assertSessionHas('success');

        $this->assertSame(CartorialDocumentoEstado::Pendiente, $documento->fresh()->estado);
        Queue::assertPushedOn('cartorial-documentos', EnviarDocumentoCartorialJob::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'cartorial_documento.reintentado']);

        // El documento de otra persona, por la URL de este gestor, es un 404.
        $otro = $this->gestor([
            'nombre_completo' => 'Bruno Costa',
            'cpf' => '98765432100',
            'usuario' => 'bruno.costa',
        ]);

        $this->post(route('gestor-users.cartorial-documentos.reintentar', [$otro, $documento]))
            ->assertNotFound();
    }

    public function test_si_el_cartorial_rechaza_el_envio_el_registro_queda_en_error_con_la_causa(): void
    {
        $gestor = $this->gestor();
        $this->cuentaAdagio($gestor);

        Queue::fake([EnviarDocumentoCartorialJob::class]);
        $this->actingAs(User::factory()->dp()->create());

        $this->post(route('gestor-users.cartorial-documentos.store', $gestor), [
            'tipo' => 5,
            'archivo' => UploadedFile::fake()->createWithContent('aso.pdf', "%PDF-1.4\ncontenido de prueba"),
            'data_vencimento' => '2027-01-31',
        ])->assertSessionHasNoErrors();

        $documento = CartorialDocumento::query()->sole();

        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if (str_contains($request->url(), '/enviarDocumento')) {
                // El vencimiento sale con el nombre que Adagio espera.
                $this->assertSame('2027-01-31', $request['documentos'][0]['data_vencimento'] ?? null);
                $this->assertArrayNotHasKey('data_vencimiento', $request['documentos'][0]);

                return Http::response(['error' => 'falha'], 500);
            }

            return Http::response(null, 404);
        });

        $job = new EnviarDocumentoCartorialJob($documento->id);

        try {
            $job->handle(app(AdagioService::class), app(CartorialService::class));
            $this->fail('Se esperaba la excepción del cartorial.');
        } catch (RuntimeException $exception) {
            $job->failed($exception);
        }

        $documento->refresh();

        $this->assertSame(CartorialDocumentoEstado::Error, $documento->estado);
        $this->assertStringContainsString('HTTP 500', (string) ($documento->respuesta['error'] ?? ''));
    }
}
