<?php

namespace Tests\Feature\Console;

use App\Enums\CartorialDocumentoEstado;
use App\Enums\IngresoStatus;
use App\Jobs\EnviarDocumentoCartorialJob;
use App\Models\CartorialDocumento;
use App\Models\GestorUser;
use App\Models\Ingreso;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SendCartorialDocumentsCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<int, array<string, mixed>>
     */
    private function documentos(): array
    {
        return [
            [
                'tipo' => 'aso',
                'nombre' => 'aso.pdf',
                'sha256' => hash('sha256', 'aso'),
                'tipo_id' => 5,
                'tipo_codigo' => 'aso',
                'archivo_path' => 'ingresos/11/aso.pdf',
                'data_vencimiento' => '2031-01-01',
            ],
            [
                'tipo' => 'comprovante-de-residencia',
                'nombre' => 'comprovante.pdf',
                'sha256' => hash('sha256', 'comprovante'),
                'tipo_id' => 77,
                'tipo_codigo' => 'comprovante_endereco',
                'archivo_path' => 'ingresos/11/comprovante.pdf',
            ],
            [
                // Sem tipo_id resolvido: não deve ser enviado.
                'tipo' => 'contrato',
                'nombre' => 'contrato.pdf',
                'sha256' => hash('sha256', 'contrato'),
                'tipo_id' => null,
                'archivo_path' => 'ingresos/11/contrato.pdf',
            ],
        ];
    }

    /**
     * @return array{0: Ingreso, 1: UserSubsystemAccount}
     */
    private function crearIngreso(array $meta = ['id_cartorial_dado' => '58358']): array
    {
        $gestor = GestorUser::create([
            'nombre_completo' => 'Henrique Yago',
            'cpf' => '52998224725',
            'password_general' => 'secret',
            'usuario' => 'henrique.yago',
            'empresa' => 'Klios',
        ]);

        $subsystem = Subsystem::create([
            'nombre' => 'Adagio',
            'slug' => 'adagio',
            'api_url' => 'https://adagio.test/api',
            'api_config' => ['email' => 'a@b.com', 'password' => 'secret'],
            'activo' => true,
            'es_proveedor_identidad' => true,
        ]);

        $cuenta = UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id,
            'subsystem_id' => $subsystem->id,
            'credencial_usuario' => 'henrique.yago',
            'external_account_id' => '14418',
            'estado' => 'activo',
            'meta' => $meta,
        ]);

        $ingreso = Ingreso::create([
            'candidatura_id' => '11',
            'gestor_user_id' => $gestor->id,
            'estado' => IngresoStatus::TicketCreado,
            'documentos' => $this->documentos(),
        ]);

        return [$ingreso, $cuenta];
    }

    public function test_encola_todos_los_documentos_clasificados(): void
    {
        Queue::fake([EnviarDocumentoCartorialJob::class]);
        [$ingreso, $cuenta] = $this->crearIngreso();

        $this->artisan('ingresos:enviar-documentos', ['ingreso' => $ingreso->id])
            ->assertSuccessful();

        $documentos = CartorialDocumento::query()->orderBy('tipo')->get();

        $this->assertCount(2, $documentos);
        $this->assertSame([5, 77], $documentos->pluck('tipo')->all());
        $this->assertSame('2031-01-01', $documentos->first()->data_vencimiento?->format('Y-m-d'));
        $this->assertNull($documentos->last()->data_vencimiento);
        $this->assertTrue($documentos->every(
            fn (CartorialDocumento $documento): bool => $documento->estado === CartorialDocumentoEstado::Pendiente,
        ));
        $this->assertTrue($documentos->every(
            fn (CartorialDocumento $documento): bool => $documento->user_subsystem_account_id === $cuenta->id,
        ));

        Queue::assertPushed(EnviarDocumentoCartorialJob::class, 2);
    }

    public function test_reenviar_no_duplica_ni_reencola_pendientes(): void
    {
        Queue::fake([EnviarDocumentoCartorialJob::class]);
        [$ingreso] = $this->crearIngreso();

        $this->artisan('ingresos:enviar-documentos', ['ingreso' => $ingreso->id])->assertSuccessful();
        $this->artisan('ingresos:enviar-documentos', ['ingreso' => $ingreso->uuid])->assertSuccessful();

        $this->assertSame(2, CartorialDocumento::query()->count());
        Queue::assertPushed(EnviarDocumentoCartorialJob::class, 2);
    }

    public function test_reenvia_documentos_en_error(): void
    {
        Queue::fake([EnviarDocumentoCartorialJob::class]);
        [$ingreso] = $this->crearIngreso();

        $this->artisan('ingresos:enviar-documentos', ['ingreso' => $ingreso->id])->assertSuccessful();

        $documento = CartorialDocumento::query()->where('tipo', 5)->firstOrFail();
        $documento->forceFill(['estado' => CartorialDocumentoEstado::Error])->save();

        $this->artisan('ingresos:enviar-documentos', ['ingreso' => $ingreso->id])->assertSuccessful();

        $this->assertSame(CartorialDocumentoEstado::Pendiente, $documento->fresh()->estado);
        Queue::assertPushed(EnviarDocumentoCartorialJob::class, 3);
    }

    public function test_dry_run_no_crea_ni_encola(): void
    {
        Queue::fake([EnviarDocumentoCartorialJob::class]);
        [$ingreso] = $this->crearIngreso();

        $this->artisan('ingresos:enviar-documentos', [
            'ingreso' => $ingreso->id,
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(0, CartorialDocumento::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_falla_si_la_cuenta_no_tiene_id_cartorial_dado(): void
    {
        Http::fake([
            'https://adagio.test/api/kliosAnalise/login' => Http::response(['token' => 'fake-token'], 200),
            'https://adagio.test/*' => Http::response(['usuario' => []], 200),
        ]);
        [$ingreso] = $this->crearIngreso(meta: []);

        $this->artisan('ingresos:enviar-documentos', ['ingreso' => $ingreso->id])
            ->assertFailed();

        $this->assertSame(0, CartorialDocumento::query()->count());
    }
}
