<?php

namespace Tests\Feature\Api;

use App\Enums\ApiAbility;
use App\Jobs\SyncZapSignDocument;
use App\Models\User;
use App\Models\ZapSignDocument;
use App\Services\ZapSign\ZapSignService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ZapSignDocumentTest extends TestCase
{
    use RefreshDatabase;

    /**
     * El detalle que ZapSign devuelve para el documento de prueba.
     *
     * @var array<string, mixed>
     */
    private array $detalleZapSign = [
        'token' => 'doc-token-123',
        'status' => 'pending',
        'signers' => [
            ['name' => 'Ana Silva', 'email' => 'ana@test.com', 'status' => 'pending'],
        ],
        'signed_file' => null,
    ];

    /**
     * El payload que recibió el fake al crear el documento.
     *
     * @var ?array<string, mixed>
     */
    private ?array $payloadCreacion = null;

    private int $descargas = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.zapsign.token' => 'test-token',
            'services.zapsign.webhook_secret' => 'test-secret',
            'services.zapsign.base_url' => 'https://zapsign.test/api/v1',
        ]);

        Storage::fake('local');
        $this->fakeZapSign();
    }

    private function fakeZapSign(): void
    {
        Http::preventStrayRequests();

        Http::fake(function (Request $request) {
            $url = $request->url();
            $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');

            if (str_contains($url, '/signed.pdf')) {
                $this->descargas++;

                return Http::response("%PDF-1.4\ncontenido firmado");
            }

            if ($request->method() === 'POST' && str_ends_with($path, '/docs')) {
                $this->payloadCreacion = $request->data();

                return Http::response([
                    'token' => 'doc-token-123',
                    'status' => 'pending',
                    'signers' => $this->detalleZapSign['signers'] ?? [],
                ], 201);
            }

            if ($request->method() === 'GET' && str_ends_with($path, '/docs/doc-token-123')) {
                return Http::response($this->detalleZapSign);
            }

            return Http::response([], 404);
        });
    }

    private function tokenConAbility(ApiAbility ...$abilities): self
    {
        $plain = User::factory()->operador()->create()
            ->createToken('test', array_map(fn (ApiAbility $a) => $a->value, $abilities))
            ->plainTextToken;

        return $this->withHeader('Authorization', 'Bearer '.$plain);
    }

    private function documentoGuardado(array $extra = []): ZapSignDocument
    {
        return ZapSignDocument::create(array_merge([
            'token' => 'doc-token-123',
            'nombre' => 'Contrato marco',
            'entorno' => 'sandbox',
            'status' => 'pending',
            'signers' => [['name' => 'Ana Silva', 'email' => 'ana@test.com']],
        ], $extra));
    }

    public function test_crea_el_documento_en_zapsign_y_lo_guarda(): void
    {
        $this->tokenConAbility(ApiAbility::CrearDocumentoZapSign);

        $this->post(route('api.zapsign.documentos.store'), [
            'pdf' => UploadedFile::fake()->createWithContent('contrato.pdf', "%PDF-1.4\ncontenido del contrato"),
            'name' => 'Contrato marco',
            'signers' => [
                ['name' => 'Ana Silva', 'email' => 'ana@test.com'],
            ],
        ])->assertStatus(201)
            ->assertJsonPath('token', 'doc-token-123')
            ->assertJsonPath('status', 'pending');

        $this->assertDatabaseHas('zap_sign_documents', ['token' => 'doc-token-123', 'nombre' => 'Contrato marco']);

        // El payload viaja en pt-br, con el PDF en base64 y el envío automático on.
        $this->assertSame('pt-br', $this->payloadCreacion['lang'] ?? null);
        $this->assertSame('Contrato marco', $this->payloadCreacion['name'] ?? null);
        $this->assertSame("%PDF-1.4\ncontenido del contrato", base64_decode((string) ($this->payloadCreacion['base64_pdf'] ?? '')));
        $this->assertTrue($this->payloadCreacion['signers'][0]['send_automatic_email'] ?? null);
    }

    public function test_rechaza_un_archivo_que_no_es_pdf(): void
    {
        $this->tokenConAbility(ApiAbility::CrearDocumentoZapSign);

        $this->post(route('api.zapsign.documentos.store'), [
            'pdf' => UploadedFile::fake()->createWithContent('contrato.pdf', 'esto no es un pdf'),
            'signers' => [
                ['name' => 'Ana Silva', 'email' => 'ana@test.com'],
            ],
        ])->assertStatus(422);

        $this->assertDatabaseCount('zap_sign_documents', 0);
    }

    public function test_firma_parcial_no_descarga_el_pdf(): void
    {
        $documento = $this->documentoGuardado();

        $this->detalleZapSign = [
            'token' => 'doc-token-123',
            'status' => 'pending',
            'signers' => [
                ['name' => 'Ana Silva', 'email' => 'ana@test.com', 'status' => 'signed'],
                ['name' => 'Bruno Costa', 'email' => 'bruno@test.com', 'status' => 'pending'],
            ],
            'signed_file' => null,
        ];

        (new SyncZapSignDocument('doc-token-123'))->handle(app(ZapSignService::class));

        $documento->refresh();

        // Aunque un firmante ya firmó, el documento no está firmado del
        // todo: estado y firmantes se actualizan, pero nada se descarga.
        $this->assertNull($documento->signed_path);
        $this->assertNull($documento->downloaded_at);
        $this->assertSame(0, $this->descargas);
        $this->assertSame('signed', $documento->signers[0]['status'] ?? null);
    }

    public function test_firma_completa_descarga_una_sola_vez(): void
    {
        $documento = $this->documentoGuardado();

        $this->detalleZapSign = [
            'token' => 'doc-token-123',
            'status' => 'signed',
            'signers' => [
                ['name' => 'Ana Silva', 'email' => 'ana@test.com', 'status' => 'signed'],
            ],
            'signed_file' => 'https://zapsign.test/signed.pdf',
        ];

        $job = new SyncZapSignDocument('doc-token-123');
        $job->handle(app(ZapSignService::class));
        $job->handle(app(ZapSignService::class));

        $documento->refresh();

        $this->assertSame(1, $this->descargas);
        $this->assertSame('zapsign/doc-token-123.pdf', $documento->signed_path);
        $this->assertNotNull($documento->downloaded_at);
        $this->assertNotNull($documento->signed_at);
        $this->assertSame("%PDF-1.4\ncontenido firmado", Storage::disk('local')->get($documento->signed_path));
    }

    public function test_descargar_sirve_el_pdf_firmado_ya_guardado(): void
    {
        $this->tokenConAbility(ApiAbility::ConsultarZapSign);

        $documento = $this->documentoGuardado([
            'status' => 'signed',
            'signed_path' => 'zapsign/doc-token-123.pdf',
            'downloaded_at' => now(),
        ]);
        Storage::disk('local')->put($documento->signed_path, "%PDF-1.4\nfirmado");

        $this->get(route('api.zapsign.documentos.descargar', $documento->token))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_webhook_con_secreto_incorrecto_es_rechazado(): void
    {
        Queue::fake([SyncZapSignDocument::class]);

        $this->postJson(route('api.webhooks.zapsign', 'secreto-equivocado'), [
            'token' => 'doc-token-123',
        ])->assertStatus(404);

        Queue::assertNothingPushed();
    }

    public function test_webhook_despacha_el_job_para_un_token_conocido(): void
    {
        Queue::fake([SyncZapSignDocument::class]);
        $this->documentoGuardado();

        $this->postJson(route('api.webhooks.zapsign', 'test-secret'), [
            'token' => 'doc-token-123',
            'status' => 'signed',
            'signed_file' => 'https://zapsign.test/signed.pdf',
        ])->assertOk();

        Queue::assertPushed(SyncZapSignDocument::class, fn (SyncZapSignDocument $job): bool => $job->token === 'doc-token-123');
    }

    public function test_webhook_ignora_tokens_desconocidos(): void
    {
        Queue::fake([SyncZapSignDocument::class]);

        $this->postJson(route('api.webhooks.zapsign', 'test-secret'), [
            'token' => 'token-que-no-existe',
        ])->assertOk();

        Queue::assertNothingPushed();
    }
}
