<?php

namespace Tests\Feature\Api;

use App\Contracts\DestinoDocumentosInterface;
use App\Enums\ApiAbility;
use App\Enums\GestorUserStatus;
use App\Enums\IngresoStatus;
use App\Jobs\EnviarDocumentoCartorialJob;
use App\Jobs\ProcessIngresoGlpiTicket;
use App\Models\GestorUser;
use App\Models\Ingreso;
use App\Models\Subsystem;
use App\Models\User;
use App\Services\Ingresos\NullDestinoDocumentos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class IngresoApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_caso_feliz_crea_ingreso_provisiona_adagio_y_encola_ticket_glpi(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessIngresoGlpiTicket::class, EnviarDocumentoCartorialJob::class]);
        Http::fake([
            'https://adagio.test/api/kliosAnalise/login' => Http::response(['token' => 'fake-token'], 200),
            'https://adagio.test/*' => Http::response(null, 404),
            'https://glpi.test/apirest.php/initSession' => Http::response(['session_token' => 'sess'], 200),
            'https://glpi.test/apirest.php/Ticket' => Http::response(['id' => 555], 201),
        ]);

        $this->crearSubsistemaAdagio();
        $this->crearSubsistemaGlpi();
        $this->tokenConAbility(ApiAbility::RegistrarIngreso, ApiAbility::Consultar);

        $zip = $this->crearZip([
            'candidatura.json' => json_encode($this->candidaturaPayload(), JSON_UNESCAPED_UNICODE),
            'documentos/contrato.pdf' => '%PDF-1.4 contrato',
        ]);

        $response = $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json']);
        $response->assertStatus(202)
            ->assertJsonPath('candidatura_id', 'ATS-1234')
            ->assertJsonPath('estado_ticket', IngresoStatus::TicketPendiente->value)
            ->assertJsonStructure(['uuid', 'candidatura_id', 'operacion_id', 'estado_ticket']);

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $this->assertNotNull($ingreso->operacion_id ?? $ingreso->provisioning_operation_id);
        $this->assertDatabaseHas('ingresos', ['candidatura_id' => 'ATS-1234']);
        $this->assertDatabaseHas('gestor_users', ['cpf' => '12345678909']);

        Queue::assertPushed(ProcessIngresoGlpiTicket::class);
        $this->assertDirectoryDoesNotExist(storage_path('app/tmp/ingresos'));
        $files = Storage::disk('local')->allFiles();
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('ingresos/ATS-1234/', $files[0]);
    }

    public function test_sin_token_o_sin_ability(): void
    {
        $zip = $this->crearZip([
            'candidatura.json' => json_encode($this->candidaturaPayload(), JSON_UNESCAPED_UNICODE),
            'documentos/contrato.pdf' => '%PDF-1.4 contrato',
        ]);

        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(401);

        $this->tokenConAbility(ApiAbility::Consultar);
        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(403);
    }

    public function test_zip_invalido(): void
    {
        $this->tokenConAbility(ApiAbility::RegistrarIngreso);
        $archivo = UploadedFile::fake()->createWithContent('archivo.zip', 'no-es-un-zip');

        $this->post('/api/ingresos', ['archivo' => $archivo], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_zip_slip_es_rechazado(): void
    {
        $this->tokenConAbility(ApiAbility::RegistrarIngreso);
        $zip = $this->crearZip([
            '../evil.txt' => 'malicioso',
            'candidatura.json' => json_encode($this->candidaturaPayload(), JSON_UNESCAPED_UNICODE),
        ]);

        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->assertDatabaseMissing('ingresos', ['candidatura_id' => 'ATS-1234']);
    }

    public function test_documento_faltante(): void
    {
        $this->tokenConAbility(ApiAbility::RegistrarIngreso);
        $zip = $this->crearZip([
            'candidatura.json' => json_encode($this->candidaturaPayload(), JSON_UNESCAPED_UNICODE),
        ]);

        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_sha256_incorrecto(): void
    {
        $this->tokenConAbility(ApiAbility::RegistrarIngreso);
        $payload = $this->candidaturaPayload();
        $payload['documentos'][0]['sha256'] = hash('sha256', 'otro-contenido');

        $zip = $this->crearZip([
            'candidatura.json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'documentos/contrato.pdf' => '%PDF-1.4 contrato',
        ]);

        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_reenvio_idempotente_no_duplica(): void
    {
        Http::fake([
            'https://adagio.test/api/kliosAnalise/login' => Http::response(['token' => 'fake-token'], 200),
            'https://adagio.test/*' => Http::response(null, 404),
            'https://glpi.test/apirest.php/initSession' => Http::response(['session_token' => 'sess'], 200),
            'https://glpi.test/apirest.php/Ticket' => Http::response(['id' => 555], 201),
        ]);

        $this->crearSubsistemaAdagio();
        $this->crearSubsistemaGlpi();
        $this->tokenConAbility(ApiAbility::RegistrarIngreso);

        $zip = $this->crearZip([
            'candidatura.json' => json_encode($this->candidaturaPayload(), JSON_UNESCAPED_UNICODE),
            'documentos/contrato.pdf' => '%PDF-1.4 contrato',
        ]);

        $primera = $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json']);
        $primera->assertStatus(202);

        $segunda = $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json']);
        $segunda->assertStatus(200);
        $this->assertSame($primera->json('uuid'), $segunda->json('uuid'));
        $this->assertSame(1, Ingreso::query()->count());
    }

    public function test_usuario_inactivo_retorna_422_antes_de_hacer_nada(): void
    {
        $this->crearSubsistemaAdagio();
        $this->crearSubsistemaGlpi();
        $this->tokenConAbility(ApiAbility::RegistrarIngreso);

        GestorUser::create([
            'cpf' => '12345678909',
            'nombre_completo' => 'Usuario Inativo',
            'empresa' => 'Klios',
            'password_general' => 'password123',
            'usuario' => 'usuario.inativo',
            'estado' => GestorUserStatus::Baja,
        ]);

        $zip = $this->crearZip([
            'candidatura.json' => json_encode($this->candidaturaPayload(), JSON_UNESCAPED_UNICODE),
            'documentos/contrato.pdf' => '%PDF-1.4 contrato',
        ]);

        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(422);

        $this->assertDatabaseMissing('ingresos', ['candidatura_id' => 'ATS-1234']);
    }

    public function test_fallo_de_glpi_no_afecta_al_alta(): void
    {
        Http::fake([
            'https://adagio.test/api/kliosAnalise/login' => Http::response(['token' => 'fake-token'], 200),
            'https://adagio.test/*' => Http::response(null, 404),
            'https://glpi.test/apirest.php/initSession' => Http::response(['session_token' => 'sess'], 200),
            'https://glpi.test/apirest.php/Ticket' => Http::response(['message' => 'erro'], 500),
        ]);

        $this->crearSubsistemaAdagio();
        $this->crearSubsistemaGlpi();
        $this->tokenConAbility(ApiAbility::RegistrarIngreso);

        $zip = $this->crearZip([
            'candidatura.json' => json_encode($this->candidaturaPayload(), JSON_UNESCAPED_UNICODE),
            'documentos/contrato.pdf' => '%PDF-1.4 contrato',
        ]);

        $response = $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json']);
        $response->assertStatus(202);

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $this->assertDatabaseHas('gestor_users', ['cpf' => '12345678909']);
        $this->assertSame(IngresoStatus::TicketFallido, $ingreso->fresh()->estado);
    }

    public function test_destino_nulo_es_invocado_y_no_quedan_archivos_temporales(): void
    {
        Storage::fake('local');
        Http::fake([
            'https://adagio.test/api/kliosAnalise/login' => Http::response(['token' => 'fake-token'], 200),
            'https://adagio.test/*' => Http::response(null, 404),
            'https://glpi.test/apirest.php/initSession' => Http::response(['session_token' => 'sess'], 200),
            'https://glpi.test/apirest.php/Ticket' => Http::response(['id' => 555], 201),
        ]);

        $this->crearSubsistemaAdagio();
        $this->crearSubsistemaGlpi();
        $this->tokenConAbility(ApiAbility::RegistrarIngreso);

        $spy = $this->spy(NullDestinoDocumentos::class);
        $this->app->bind(DestinoDocumentosInterface::class, fn () => $spy);

        $zip = $this->crearZip([
            'candidatura.json' => json_encode($this->candidaturaPayload(), JSON_UNESCAPED_UNICODE),
            'documentos/contrato.pdf' => '%PDF-1.4 contrato',
        ]);

        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(202);

        $spy->shouldHaveReceived('enviar')
            ->once()
            ->withArgs(function (array $documentos, array $contexto): bool {
                return count($documentos) === 1
                    && ($documentos[0]['tipo'] ?? null) === 'contrato'
                    && ($documentos[0]['nombre'] ?? null) === 'contrato.pdf'
                    && is_string($documentos[0]['ruta_temporal'] ?? null)
                    && ($contexto['candidatura_id'] ?? null) === 'ATS-1234';
            });

        $this->assertDirectoryDoesNotExist(storage_path('app/tmp/ingresos'));
        $files = Storage::disk('local')->allFiles();
        $this->assertNotEmpty($files);
        $this->assertTrue(collect($files)->every(fn ($f) => str_starts_with($f, 'ingresos/')));
    }

    private function candidaturaPayload(): array
    {
        return [
            'candidatura' => [
                'id' => 'ATS-1234',
                'puesto' => 'Analista',
                'finalizada_at' => '2026-11-30T09:00:00-03:00',
                'observaciones' => 'Obs',
            ],
            'candidato' => [
                'cpf' => '123.456.789-09',
                'nombre_completo' => 'Maria Silva',
                'email_personal' => 'maria@example.com',
                'telefono_personal' => '11999990000',
                'telefono_trabajo' => null,
                'direccion_particular' => 'Rua A, 1',
            ],
            'empresa' => [
                'nombre' => 'Klios',
                'entidad' => 'klios',
            ],
            'documentos' => [
                [
                    'tipo' => 'contrato',
                    'archivo' => 'documentos/contrato.pdf',
                    'sha256' => hash('sha256', '%PDF-1.4 contrato'),
                ],
            ],
            'cartorial' => [
                'operacao' => 'inclusao',
                'contratacao' => '2026-12-02',
                'nome_condutor' => 'Maria Silva',
                'rg_condutor' => '1234567',
                'cpf_condutor' => '123.456.789-09',
                'nascimento_condutor' => '1990-01-01',
                'funcao' => 'Analista',
                'uf' => 9,
                'celular' => '11999990000',
                'telefono' => '11999990000',
            ],
        ];
    }

    /**
     * @param  array<string, string>  $archivos
     */
    private function crearZip(array $archivos): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'ingreso-');
        $zipRuta = $ruta.'.zip';
        @unlink($ruta);

        $zip = new ZipArchive;
        $zip->open($zipRuta, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($archivos as $nombre => $contenido) {
            $zip->addFromString($nombre, $contenido);
        }
        $zip->close();

        return new UploadedFile($zipRuta, 'ingreso.zip', 'application/zip', null, true);
    }

    private function crearSubsistemaAdagio(): Subsystem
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

    private function crearSubsistemaGlpi(): Subsystem
    {
        return Subsystem::query()->create([
            'nombre' => 'GLPI',
            'slug' => 'glpi',
            'activo' => true,
            'api_url' => 'https://glpi.test/apirest.php',
            'api_config' => ['headers' => ['App-Token' => 'app', 'Authorization' => 'user_token tok']],
        ]);
    }

    private function tokenConAbility(ApiAbility ...$abilities): self
    {
        $plain = User::factory()->operador()->create()
            ->createToken('test', array_map(fn (ApiAbility $a) => $a->value, $abilities))
            ->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer '.$plain);
    }
}
