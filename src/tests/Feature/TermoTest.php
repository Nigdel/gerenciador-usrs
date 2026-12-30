<?php

namespace Tests\Feature;

use App\Enums\TermoEstado;
use App\Enums\TermoTipo;
use App\Jobs\SyncZapSignDocument;
use App\Models\AuditLog;
use App\Models\GestorUser;
use App\Models\Subsystem;
use App\Models\Termo;
use App\Models\User;
use App\Models\UserSubsystemAccount;
use App\Services\AuditService;
use App\Services\ZapSign\ZapSignService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Termos de responsabilidad.
 *
 * Lo que se prueba es el ciclo de vida completo: emitir un termo de un medio
 * que GLPI atribuye al gestor, impedir que se emita para un equipo ajeno o
 * duplicado, marcarlo enviado, guardar el firmado y anularlo para poder emitir
 * otro. Los PDF se generan de verdad contra el disco falso.
 */
class TermoTest extends TestCase
{
    use RefreshDatabase;

    /**
     * El equipo que GLPI devuelve. Cada prueba puede cambiarlo antes de pedir
     * la ficha.
     *
     * @var array<string, mixed>
     */
    private array $equipo = [
        'id' => 91,
        'name' => 'Notebook Dell Latitude 5440',
        'serial' => 'DL5440-88421',
        'otherserial' => 'INV-91',
        'users_id' => '621',
        'users_id_tech' => '0',
        'is_deleted' => 0,
        'states_id' => 'Bom',
        'locations_id' => 'Sede',
        'manufacturers_id' => 'Dell',
        'computermodels_id' => 'Latitude 5440',
        'computertypes_id' => 'Notebook',
        'date_creation' => '2026-04-15 10:00:00',
    ];

    /**
     * Documentos de GLPI enlazados al equipo, indexados por id.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $documentosGlpi = [];

    /**
     * El propietario que Adagio devuelve por documento, con su `cartorial`.
     *
     * @var ?array<string, mixed>
     */
    private ?array $propietarioAdagio = null;

    /**
     * El detalle que ZapSign devuelve para el documento de prueba.
     *
     * @var array<string, mixed>
     */
    private array $detalleZapSign = [
        'token' => 'doc-token-123',
        'status' => 'pending',
        'signers' => [['name' => 'Ana Silva', 'email' => 'ana.silva@gmail.com']],
        'signed_file' => null,
    ];

    /**
     * El payload que recibió el fake al crear el documento en ZapSign.
     *
     * @var ?array<string, mixed>
     */
    private ?array $creacionZapSign = null;

    private int $descargasZapSign = 0;

    /**
     * Los archivos que Adagio devuelve en el cartorial, para el preview de envío.
     *
     * @var list<array<string, mixed>>
     */
    private array $documentosCartorialAdagio = [];

    /**
     * El último envío al cartorial capturado por el fake.
     *
     * @var ?array<string, mixed>
     */
    private ?array $envioCartorialRecibido = null;

    private ?string $envioCartorialUrl = null;

    /**
     * Contenido binario de cada documento, indexado por id.
     *
     * @var array<int, string>
     */
    private array $archivosGlpi = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->operador()->create());

        Cache::flush();
        config(['services.zapsign.token' => 'test-token']);
        Storage::fake('local');

        $this->fakeGlpi();
    }

    /**
     * GLPI responde lo justo para leer un equipo con sus componentes.
     */
    private function fakeGlpi(): void
    {
        Http::preventStrayRequests();

        Http::fake(function (Request $peticion) {
            $url = $peticion->url();

            if (str_contains($url, '/initSession')) {
                return Http::response(['session_token' => 'session-token']);
            }

            if (str_contains($url, '/listSearchOptions/')) {
                return Http::response([
                    '1' => ['name' => 'Nome', 'table' => 'glpi_computers', 'field' => 'name', 'linkfield' => 'name'],
                    '2' => ['name' => 'ID', 'table' => 'glpi_computers', 'field' => 'id', 'linkfield' => 'id'],
                    '24' => ['name' => 'Técnico encarregado', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id_tech'],
                    '70' => ['name' => 'Usuário', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id'],
                ]);
            }

            if (str_contains($url, '/search/Computer')) {
                return Http::response([
                    'totalcount' => 1,
                    'count' => 1,
                    'data' => [(string) $this->equipo['id'] => ['2' => (string) $this->equipo['id']]],
                ]);
            }

            if (str_contains($url, '/search/')) {
                return Http::response(['totalcount' => 0, 'count' => 0, 'data' => []]);
            }

            if (str_contains($url, '/Document_Item')) {
                return Http::response(array_map(
                    static fn (int $id): array => ['documents_id' => $id],
                    array_keys($this->documentosGlpi),
                ));
            }

            if (preg_match('#/Document/(\d+)\?alt=media#', $url, $coincidencias)) {
                $id = (int) $coincidencias[1];

                if (! isset($this->archivosGlpi[$id])) {
                    return Http::response([], 404);
                }

                return Http::response($this->archivosGlpi[$id], 200, ['Content-Type' => 'image/png']);
            }

            if (preg_match('#/Document/(\d+)$#', $url, $coincidencias)) {
                $id = (int) $coincidencias[1];

                return isset($this->documentosGlpi[$id])
                    ? Http::response($this->documentosGlpi[$id])
                    : Http::response([], 404);
            }

            if (str_contains($url, '/Item_DeviceProcessor')) {
                return Http::response([['deviceprocessors_id' => 'Intel Core i5-1335U']]);
            }

            if (str_contains($url, '/Item_DeviceMemory')) {
                return Http::response([['size' => 8192]]);
            }

            if (str_contains($url, '/Item_DeviceHardDrive')) {
                return Http::response([['capacity' => 256000]]);
            }

            if (str_contains($url, '/Item_DeviceNetworkCard')) {
                return Http::response([['mac' => 'AA:BB:CC:DD:EE:FF']]);
            }

            if (str_contains($url, '/NetworkPort')) {
                return Http::response([]);
            }

            if (preg_match('#/(Computer|Peripheral|Phone|Monitor|Printer)/(\d+)#', $url, $coincidencias)) {
                if ((string) $this->equipo['id'] !== $coincidencias[2]) {
                    return Http::response(['status' => 'ERROR_ITEM_NOT_FOUND'], 404);
                }

                return Http::response($this->equipo);
            }

            if (str_contains($url, 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($peticion->method() === 'GET' && str_contains($url, '/documentos')) {
                return Http::response(['arquivos' => $this->documentosCartorialAdagio]);
            }

            if ($peticion->method() === 'POST' && str_contains($url, '/enviarDocumento')) {
                $this->envioCartorialRecibido = $peticion->data();
                $this->envioCartorialUrl = $url;

                return Http::response(['msg' => 'Documento enviado com sucesso']);
            }

            if ($this->propietarioAdagio !== null && $peticion->method() === 'GET' && str_contains($url, 'proprietarios/internos') && ! str_contains($url, '/documentos')) {
                return Http::response(['usuario' => $this->propietarioAdagio]);
            }

            if ($peticion->method() === 'POST' && str_ends_with(rtrim((string) parse_url($url, PHP_URL_PATH), '/'), '/docs')) {
                $this->creacionZapSign = $peticion->data();

                return Http::response(['token' => 'doc-token-123', 'status' => 'pending', 'signers' => $this->detalleZapSign['signers'] ?? []], 201);
            }

            if ($peticion->method() === 'GET' && str_contains($url, '/signed.pdf')) {
                $this->descargasZapSign++;

                return Http::response("%PDF-1.4\nfirmado por ZapSign");
            }

            if ($peticion->method() === 'GET' && str_contains($url, '/docs/')) {
                return Http::response($this->detalleZapSign);
            }

            return Http::response([], 404);
        });
    }

    private function gestor(array $datos = []): GestorUser
    {
        return GestorUser::create(array_merge([
            'nombre_completo' => 'Ana Silva',
            'cpf' => '12345678909',
            'password_general' => 'Password123!',
            'usuario' => 'ana.silva',
            'empresa' => 'Klios',
            'email_personal' => 'ana.silva@gmail.com',
        ], $datos));
    }

    private function adagio(): Subsystem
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

    private function glpi(): Subsystem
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

    private function cuentaGlpi(GestorUser $gestor, string $usuario = '621'): UserSubsystemAccount
    {
        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id,
            'subsystem_id' => $this->glpi()->id,
            'credencial_usuario' => 'ana.silva',
            'external_account_id' => $usuario,
            'estado' => 'activo',
            'meta' => ['id' => (int) $usuario, 'name' => 'ana.silva'],
        ]);
    }

    private function cuentaAdagio(GestorUser $gestor, ?array $configuracionAdicional = null): UserSubsystemAccount
    {
        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id,
            'subsystem_id' => $this->adagio()->id,
            'credencial_usuario' => 'ana.silva@klios.com.br',
            'external_account_id' => '14418',
            'estado' => 'activo',
            'configuracion_adicional' => $configuracionAdicional,
        ]);
    }

    /**
     * Emite un termo y le adjunta el PDF firmado, listo para enviar al cartorial.
     *
     * @param  array<string, mixed>  $datosExtra
     */
    private function termoFirmado(GestorUser $gestor, array $datosExtra = []): Termo
    {
        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo($datosExtra))
            ->assertSessionHasNoErrors();

        $termo = Termo::query()->latest('id')->firstOrFail();

        $this->post(route('gestor-users.termos.firmado', [$gestor, $termo]), [
            'pdf_firmado' => UploadedFile::fake()->createWithContent('firmado.pdf', "%PDF-1.4\ncontenido firmado de prueba"),
        ])->assertSessionHasNoErrors();

        return $termo->refresh();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function datosTermo(array $extra = []): array
    {
        return array_merge([
            'item_type' => 'Computer',
            'item_id' => 91,
            'tipo' => 'entrega',
            'cnpj' => '12.345.678/0001-99',
            'color' => 'Prata',
            'observaciones' => 'Equipo entregado en la sede.',
        ], $extra);
    }

    /**
     * Un PNG 1x1 válido, suficiente para comprobar que la imagen llega al PDF.
     */
    private function png(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
    }

    public function test_un_operador_genera_un_termo_para_un_medio_propio(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertRedirect(route('gestor-users.show', $gestor))
            ->assertSessionHasNoErrors();

        $termo = Termo::firstOrFail();

        $this->assertSame($gestor->id, $termo->gestor_user_id);
        $this->assertSame('Computer', $termo->item_type);
        $this->assertSame(91, $termo->item_id);
        $this->assertSame('Notebook Dell Latitude 5440', $termo->item_name);
        $this->assertSame(TermoEstado::Generado, $termo->estado);
        $this->assertSame('12.345.678/0001-99', $termo->valor('empresa', 'cnpj'));

        // Los componentes salen de GLPI y quedan congelados en el snapshot.
        $this->assertSame('Intel Core i5-1335U', $termo->valor('dispositivo', 'procesador'));
        $this->assertSame('8 GB', $termo->valor('dispositivo', 'ram'));
        $this->assertSame('250 GB', $termo->valor('dispositivo', 'almacenamiento'));
        $this->assertSame('aa:bb:cc:dd:ee:ff', $termo->valor('dispositivo', 'mac'));

        $this->assertNotNull($termo->pdf_generado);
        $this->assertTrue(Storage::disk('local')->exists($termo->pdf_generado));
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($termo->pdf_generado));
    }

    public function test_el_termo_congela_e_imprime_las_imagenes_de_los_documentos_del_medio(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->documentosGlpi = [
            5 => [
                'id' => 5,
                'name' => 'Foto frontal',
                'filename' => 'foto-frontal.png',
                'mime' => 'image/png',
                'is_deleted' => 0,
            ],
        ];
        $this->archivosGlpi = [5 => $this->png()];

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasNoErrors();

        $termo = Termo::firstOrFail();
        $imagenes = $termo->seccion('imagenes');

        $this->assertCount(1, $imagenes);
        $this->assertSame(5, $imagenes[0]['id']);
        $this->assertSame('foto-frontal.png', $imagenes[0]['nombre']);
        $this->assertSame('image/png', $imagenes[0]['mime']);
        $this->assertSame(base64_encode($this->png()), $imagenes[0]['base64']);

        // LibreOffice incrusta el collage como objeto del PDF, no como una
        // ruta externa que dependa de GLPI o del disco público.
        $pdf = Storage::disk('local')->get($termo->pdf_generado);
        $this->assertMatchesRegularExpression('#/Subtype\s*/Image#', $pdf);
    }

    public function test_los_documentos_que_no_son_imagenes_no_entran_en_el_termo(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->documentosGlpi = [
            6 => [
                'id' => 6,
                'name' => 'Manual del equipo',
                'filename' => 'manual.pdf',
                'mime' => 'application/pdf',
                'is_deleted' => 0,
            ],
        ];

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasNoErrors();

        $termo = Termo::firstOrFail();

        $this->assertSame([], $termo->seccion('imagenes'));
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($termo->pdf_generado));
    }

    public function test_no_se_emite_un_termo_de_un_medio_de_otro_usuario(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->equipo['users_id'] = '999';

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasErrors('item_id');

        $this->assertDatabaseCount('termos', 0);
    }

    public function test_un_medio_no_admite_dos_termos_vigentes(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasNoErrors();

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasErrors('item_id');

        $this->assertDatabaseCount('termos', 1);
    }

    public function test_un_termo_anulado_deja_emitir_otro_para_el_mismo_medio(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo());
        $primero = Termo::firstOrFail();

        $this->post(route('gestor-users.termos.anular', [$gestor, $primero]), [
            'motivo_anulacion' => 'Equipo devuelto antes de la firma.',
        ])->assertSessionHasNoErrors();

        $this->assertSame(TermoEstado::Anulado, $primero->refresh()->estado);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('termos', 2);
        $this->assertSame(TermoEstado::Generado, Termo::latest('id')->firstOrFail()->estado);
    }

    public function test_el_termo_se_marca_enviado_y_guarda_el_pdf_firmado(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo());
        $termo = Termo::firstOrFail();

        $this->post(route('gestor-users.termos.enviado', [$gestor, $termo]))
            ->assertSessionHasNoErrors();
        $this->assertSame(TermoEstado::Enviado, $termo->refresh()->estado);

        // El envío creó el documento en ZapSign (pt-br, firmante el
        // colaborador con su correo del snapshot) y quedó vinculado.
        $this->assertDatabaseHas('zap_sign_documents', ['token' => 'doc-token-123', 'termo_id' => $termo->id]);
        $this->assertSame('pt-br', $this->creacionZapSign['lang'] ?? null);
        $this->assertSame('ana.silva@gmail.com', $this->creacionZapSign['signers'][0]['email'] ?? null);
        $this->assertStringStartsWith('%PDF', base64_decode((string) ($this->creacionZapSign['base64_pdf'] ?? '')));

        $this->post(route('gestor-users.termos.firmado', [$gestor, $termo]), [
            'pdf_firmado' => UploadedFile::fake()->create('termo-firmado.pdf', 120, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $termo->refresh();
        $this->assertSame(TermoEstado::Firmado, $termo->estado);
        $this->assertNotNull($termo->pdf_firmado);
        $this->assertTrue(Storage::disk('local')->exists($termo->pdf_firmado));

        $this->get(route('gestor-users.termos.pdf', [$gestor, $termo]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->get(route('gestor-users.termos.firmado.pdf', [$gestor, $termo]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_la_firma_en_zapsign_marca_el_termo_como_firmado(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasNoErrors();
        $termo = Termo::firstOrFail();

        $this->post(route('gestor-users.termos.enviado', [$gestor, $termo]))
            ->assertSessionHasNoErrors();
        $this->assertSame(TermoEstado::Enviado, $termo->refresh()->estado);

        // ZapSign declara el documento firmado del todo y el job lo sincroniza.
        $this->detalleZapSign = [
            'token' => 'doc-token-123',
            'status' => 'signed',
            'signers' => [['name' => 'Ana Silva', 'email' => 'ana.silva@gmail.com', 'status' => 'signed']],
            'signed_file' => 'https://zapsign.test/signed.pdf',
        ];

        (new SyncZapSignDocument('doc-token-123'))->handle(app(ZapSignService::class));
        (new SyncZapSignDocument('doc-token-123'))->handle(app(ZapSignService::class));

        $termo->refresh();

        $this->assertSame(TermoEstado::Firmado, $termo->estado);
        $this->assertNotNull($termo->firmado_at);
        $this->assertNotNull($termo->pdf_firmado);
        $this->assertSame("%PDF-1.4\nfirmado por ZapSign", Storage::disk('local')->get($termo->pdf_firmado));
        $this->assertSame(1, $this->descargasZapSign);
    }

    public function test_enviar_a_zapsign_sin_email_del_colaborador_no_marca_enviado(): void
    {
        $gestor = $this->gestor(['email_personal' => null]);
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasNoErrors();
        $termo = Termo::firstOrFail();

        $this->post(route('gestor-users.termos.enviado', [$gestor, $termo]))
            ->assertSessionHas('error');

        $this->assertSame(TermoEstado::Generado, $termo->refresh()->estado);
        $this->assertDatabaseCount('zap_sign_documents', 0);
        $this->assertNull($this->creacionZapSign);
    }

    public function test_un_termo_firmado_no_admite_otro_pdf_pero_si_anulacion(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo());
        $termo = Termo::firstOrFail();

        $this->post(route('gestor-users.termos.firmado', [$gestor, $termo]), [
            'pdf_firmado' => UploadedFile::fake()->create('firmado.pdf', 120, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->post(route('gestor-users.termos.firmado', [$gestor, $termo]), [
            'pdf_firmado' => UploadedFile::fake()->create('otro.pdf', 120, 'application/pdf'),
        ])->assertSessionHasErrors('pdf_firmado');

        // Anular sí se permite: el PDF firmado no se borra, pero el termo
        // deja de bloquear la emisión de uno nuevo.
        $this->post(route('gestor-users.termos.anular', [$gestor, $termo]), [
            'motivo_anulacion' => 'El colaborador firmó el equipo equivocado.',
        ])->assertSessionHasNoErrors();

        $this->assertSame(TermoEstado::Anulado, $termo->refresh()->estado);
        $this->assertNotNull($termo->pdf_firmado);
        $this->assertTrue(Storage::disk('local')->exists($termo->pdf_firmado));
    }

    public function test_el_formulario_devuelve_los_datos_del_medio_y_de_la_empresa(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->getJson(route('gestor-users.termos.formulario', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->assertJsonPath('usuario.nombre', 'Ana Silva')
            ->assertJsonPath('usuario.cpf', '123.456.789-09')
            ->assertJsonPath('empresa.nombre', 'Klios')
            ->assertJsonPath('dispositivo.tipo', 'Computador')
            ->assertJsonPath('dispositivo.procesador', 'Intel Core i5-1335U')
            ->assertJsonPath('dispositivo.ram', '8 GB')
            ->assertJsonPath('dispositivo.almacenamiento', '250 GB')
            ->assertJsonPath('dispositivo.mac', 'aa:bb:cc:dd:ee:ff')
            ->assertJsonPath('estado_conservacion', 'Bom')
            ->assertJsonCount(3, 'tipos');
    }

    /**
     * El propietario de Adagio con el cartorial que debe mandar en el termo.
     *
     * @return array<string, mixed>
     */
    private function propietarioAdagioConCartorial(): array
    {
        return [
            'id' => 15040,
            'nome' => 'ANA SILVA',
            'documento' => '12345678909',
            'email' => 'ana.silva@klios.com.br',
            'deleted_at' => null,
            'cartorial' => [
                'id_cartorial_dado' => 58361,
                'nome_condutor' => 'Ana Silva Souza',
                'cnpj' => '02.608.213/0001-26',
            ],
        ];
    }

    public function test_el_formulario_usa_nombre_y_cnpj_del_cartorial(): void
    {
        $this->adagio();
        $this->propietarioAdagio = $this->propietarioAdagioConCartorial();

        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        // El nombre del colaborador y la empresa (nombre completo desde el
        // CNPJ del cartorial, y el CNPJ mismo) vienen del cartorial, no de
        // GLPI ni de la configuración de termos.
        $this->getJson(route('gestor-users.termos.formulario', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->assertJsonPath('usuario.nombre', 'Ana Silva Souza')
            ->assertJsonPath('usuario.cpf', '123.456.789-09')
            ->assertJsonPath('empresa.nombre', 'Klios Tratamento De Dados E Gestao Em Transportes Ltda')
            ->assertJsonPath('empresa.cnpj', '02.608.213/0001-26');
    }

    public function test_el_formulario_incluye_las_imagenes_del_equipo_para_previsualizarlas(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->documentosGlpi = [
            5 => [
                'id' => 5,
                'name' => 'Foto frontal',
                'filename' => 'foto-frontal.png',
                'mime' => 'image/png',
                'is_deleted' => 0,
            ],
        ];
        $this->archivosGlpi = [5 => $this->png()];

        $respuesta = $this->getJson(route('gestor-users.termos.formulario', [$gestor, 'Computer', '91']))
            ->assertOk();

        $this->assertSame(5, $respuesta->json('imagenes.0.id'));
        $this->assertSame('foto-frontal.png', $respuesta->json('imagenes.0.nombre'));
        $this->assertSame('image/png', $respuesta->json('imagenes.0.mime'));
        $this->assertSame(base64_encode($this->png()), $respuesta->json('imagenes.0.base64'));

        // Y el modal las previsualiza antes de las observaciones.
        $this->get(route('gestor-users.show', $gestor))
            ->assertOk()
            ->assertSee('Imagens do equipamento');

        // El color precargado desde GLPI no debe ser pisado por un duplicado.
        $html = $this->get(route('gestor-users.show', $gestor))->assertOk()->getContent();
        $this->assertStringContainsString('datos.dispositivo?.color', $html);
        $this->assertSame(2, substr_count($html, "color: ''"));
    }

    public function test_el_formulario_trae_solo_las_tres_imagenes_mas_recientes(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->documentosGlpi = [];
        $this->archivosGlpi = [];

        foreach ([5, 6, 7, 8, 9] as $id) {
            $this->documentosGlpi[$id] = [
                'id' => $id,
                'name' => "Foto {$id}",
                'filename' => "foto-{$id}.png",
                'mime' => 'image/png',
                'is_deleted' => 0,
            ];
            $this->archivosGlpi[$id] = $this->png();
        }

        $imagenes = $this->getJson(route('gestor-users.termos.formulario', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->json('imagenes');

        $this->assertSame([9, 8, 7], array_column($imagenes, 'id'));
    }

    public function test_el_color_del_termo_sale_del_comentario_del_medio_en_glpi(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->equipo['comment'] = 'Equipo entregado en la sede. cor:Cinza. Revisado por TI.';

        // El formulario trae el color anotado en el comentario de GLPI.
        $this->getJson(route('gestor-users.termos.formulario', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->assertJsonPath('dispositivo.color', 'Cinza');

        // Y el snapshot lo conserva aunque el operador no escriba ninguno
        // (el del formulario por defecto es Prata: si mandara el formulario
        // y no el comentario, aquí se vería Prata).
        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo(['color' => '']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Cinza', Termo::firstOrFail()->datos['dispositivo']['color'] ?? null);
    }

    public function test_preview_de_envio_detecta_documento_existente_del_mismo_tipo(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);
        $termo = $this->termoFirmado($gestor);

        $this->documentosCartorialAdagio = [
            ['id' => 55, 'pivot' => ['arquivo_type' => 98, 'data_vencimento' => null]],
        ];

        $this->getJson(route('gestor-users.termos.cartorial.preview', [$gestor, $termo]))
            ->assertOk()
            ->assertJsonPath('puede_enviar', true)
            ->assertJsonPath('tipo_adagio', 98)
            ->assertJsonPath('documento_existente.id', 55);
    }

    public function test_enviar_cartorial_sube_el_pdf_firmado_con_el_tipo_del_medio(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);
        $termo = $this->termoFirmado($gestor);

        $this->postJson(route('gestor-users.termos.cartorial.store', [$gestor, $termo]))
            ->assertOk()
            ->assertJsonPath('mensaje', 'Termo enviado ao cartorial.')
            ->assertJsonPath('tipo_adagio', 98)
            ->assertJsonPath('reemplazado', false);

        $this->assertStringContainsString('/proprietarios/internos/501/enviarDocumento', (string) $this->envioCartorialUrl);
        $this->assertSame(98, $this->envioCartorialRecibido['documentos'][0]['tipo'] ?? null);
        $this->assertSame(
            'Entrega - Computer - Notebook Dell Latitude 5440 (DL5440-88421)',
            $this->envioCartorialRecibido['documentos'][0]['descricao'] ?? null,
        );
        $this->assertSame(
            ['tipo', 'descricao', 'base64'],
            array_keys($this->envioCartorialRecibido['documentos'][0] ?? []),
        );
        $this->assertSame('14418', (string) ($this->envioCartorialRecibido['usuario_id'] ?? ''));
        $this->assertSame(
            Storage::disk('local')->get($termo->pdf_firmado),
            base64_decode((string) ($this->envioCartorialRecibido['documentos'][0]['base64'] ?? ''))
        );
    }

    public function test_el_termo_de_devolucao_se_envia_al_cartorial_con_el_tipo_765(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);

        // Un termo de devolução de un computador: no va como entrega (98).
        $termo = $this->termoFirmado($gestor, ['tipo' => 'devolucion']);

        $this->getJson(route('gestor-users.termos.cartorial.preview', [$gestor, $termo]))
            ->assertOk()
            ->assertJsonPath('tipo_adagio', 765)
            ->assertJsonPath('tipo_nombre', 'TERMO DE DEVOLUÇÃO');

        $this->postJson(route('gestor-users.termos.cartorial.store', [$gestor, $termo]))
            ->assertOk()
            ->assertJsonPath('tipo_adagio', 765);

        $this->assertSame(765, $this->envioCartorialRecibido['documentos'][0]['tipo'] ?? null);
        $this->assertSame(
            'Devolução - Computer - Notebook Dell Latitude 5440 (DL5440-88421)',
            $this->envioCartorialRecibido['documentos'][0]['descricao'] ?? null,
        );
    }

    public function test_devolucao_desde_el_snapshot_de_una_entrega_firmada_aunque_el_medio_ya_no_este_en_glpi(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);

        // Entrega firmada del notebook, estando asignado en GLPI.
        $entrega = $this->termoFirmado($gestor);
        $this->assertSame(TermoEstado::Firmado, $entrega->estado);

        // El equipo sale del inventario del usuario (otro users_id): el
        // formulario ya no lo encuentra como suyo en GLPI.
        $this->equipo['users_id'] = '999';
        Cache::flush();

        $this->actingAs(User::factory()->dp()->create());

        // El formulario se arma desde el snapshot del termo firmado.
        $this->getJson(route('gestor-users.termos.formulario', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->assertJsonPath('dispositivo.nombre', 'Notebook Dell Latitude 5440')
            ->assertJsonPath('dispositivo.serial', 'DL5440-88421');

        // Y la devolução se emite con esos datos, sin GLPI.
        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo(['tipo' => 'devolucion']))
            ->assertSessionHasNoErrors();

        $devolucao = Termo::query()->latest('id')->firstOrFail();
        $this->assertSame(TermoTipo::Devolucion, $devolucao->tipo);
        $this->assertSame('Notebook Dell Latitude 5440', $devolucao->item_name);
        $this->assertSame('DL5440-88421', $devolucao->item_serial);
        $this->assertSame(TermoEstado::Generado, $devolucao->estado);
    }

    public function test_una_entrega_apenas_enviada_no_habilita_la_devolucao_por_snapshot(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        // Entrega apenas enviada para assinatura (ainda não assinada): sem
        // firma, não é constância de entrega nem habilita o snapshot.
        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasNoErrors();
        $entrega = Termo::firstOrFail();

        $this->post(route('gestor-users.termos.enviado', [$gestor, $entrega]))
            ->assertSessionHasNoErrors();
        $this->assertSame(TermoEstado::Enviado, $entrega->refresh()->estado);

        $this->equipo['users_id'] = '999';
        Cache::flush();

        $this->actingAs(User::factory()->dp()->create());

        $this->getJson(route('gestor-users.termos.formulario', [$gestor, 'Computer', '91']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('item_id');

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo(['tipo' => 'devolucion']))
            ->assertSessionHasErrors('item_id');

        $this->assertDatabaseCount('termos', 1);
    }

    public function test_el_tipo_en_adagio_difiere_segun_el_medio(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);

        $deCelular = $this->termoFirmado($gestor, ['item_type' => 'Phone']);
        $this->getJson(route('gestor-users.termos.cartorial.preview', [$gestor, $deCelular]))
            ->assertOk()
            ->assertJsonPath('tipo_adagio', 96);

        $deMonitor = $this->termoFirmado($gestor, ['item_type' => 'Monitor']);
        $this->getJson(route('gestor-users.termos.cartorial.preview', [$gestor, $deMonitor]))
            ->assertOk()
            ->assertJsonPath('tipo_adagio', 666);
    }

    public function test_sin_pdf_firmado_no_se_puede_enviar_al_cartorial(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasNoErrors();

        $termo = Termo::firstOrFail();

        $this->getJson(route('gestor-users.termos.cartorial.preview', [$gestor, $termo]))
            ->assertOk()
            ->assertJsonPath('puede_enviar', false);

        $this->postJson(route('gestor-users.termos.cartorial.store', [$gestor, $termo]))
            ->assertStatus(422);
    }

    public function test_el_termo_guarda_nombre_y_cnpj_del_cartorial(): void
    {
        $this->adagio();
        $this->propietarioAdagio = $this->propietarioAdagioConCartorial();

        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        // Sin que el operador complete el CNPJ: manda el del cartorial.
        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo(['cnpj' => '']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Termo gerado corretamente. Já pode ser baixado na aba Termos.');

        $termo = Termo::firstOrFail();

        $this->assertSame('Ana Silva Souza', $termo->datos['usuario']['nombre'] ?? null);
        $this->assertSame('123.456.789-09', $termo->datos['usuario']['cpf'] ?? null);

        // El modal de adjuntar el firmado habla portugués: nada de
        // «No file chosen» del navegador ni textos en español.
        $this->get(route('gestor-users.show', $gestor))
            ->assertOk()
            ->assertSee('Selecionar PDF')
            ->assertSee('Nenhum arquivo escolhido')
            ->assertSee('Salvar PDF')
            ->assertDontSee('Guardar PDF');
        $this->assertSame('Klios Tratamento De Dados E Gestao Em Transportes Ltda', $termo->datos['empresa']['nombre'] ?? null);
        $this->assertSame('02.608.213/0001-26', $termo->datos['empresa']['cnpj'] ?? null);
    }

    public function test_el_formulario_de_un_medio_ajeno_devuelve_error(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->equipo['users_id'] = '999';

        $this->getJson(route('gestor-users.termos.formulario', [$gestor, 'Computer', '91']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('item_id');
    }

    public function test_un_termo_de_otro_gestor_no_se_puede_descargar_ni_anular(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo());
        $termo = Termo::firstOrFail();

        $otro = $this->gestor([
            'nombre_completo' => 'Bruno Costa',
            'cpf' => '98765432100',
            'usuario' => 'bruno.costa',
            'email_personal' => 'bruno.costa@gmail.com',
        ]);

        $this->get(route('gestor-users.termos.pdf', [$otro, $termo]))->assertNotFound();

        $this->post(route('gestor-users.termos.anular', [$otro, $termo]), [
            'motivo_anulacion' => 'No es mi termo.',
        ])->assertNotFound();

        $this->assertSame(TermoEstado::Generado, $termo->refresh()->estado);
    }

    public function test_el_auditor_puede_ver_termos_pero_no_emitirlos(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo());
        $termo = Termo::firstOrFail();

        $this->actingAs(User::factory()->auditor()->create());

        $this->get(route('gestor-users.show', $gestor))
            ->assertOk()
            ->assertSee('Termos de responsabilidade')
            ->assertSee('Notebook Dell Latitude 5440');

        $this->get(route('gestor-users.termos.pdf', [$gestor, $termo]))->assertOk();

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertForbidden();
    }

    public function test_dp_puede_generar_enviar_a_zapsign_subir_firmado_y_enviar_al_cartorial_pero_no_anular(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);

        $this->actingAs(User::factory()->dp()->create());

        // El ciclo completo de un termo, como lo haría un operador.
        $this->getJson(route('gestor-users.termos.formulario', [$gestor, 'Computer', '91']))
            ->assertOk();

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo())
            ->assertSessionHasNoErrors();

        $termo = Termo::firstOrFail();

        $this->post(route('gestor-users.termos.enviado', [$gestor, $termo]))
            ->assertSessionHasNoErrors();

        $this->assertSame(TermoEstado::Enviado, $termo->refresh()->estado);
        $this->assertDatabaseHas('zap_sign_documents', ['token' => 'doc-token-123', 'termo_id' => $termo->id]);
        $this->assertSame('pt-br', $this->creacionZapSign['lang'] ?? null);

        $this->post(route('gestor-users.termos.firmado', [$gestor, $termo]), [
            'pdf_firmado' => UploadedFile::fake()->createWithContent('firmado.pdf', "%PDF-1.4\ncontenido firmado de prueba"),
        ])->assertSessionHasNoErrors();

        $this->assertSame(TermoEstado::Firmado, $termo->refresh()->estado);

        $this->get(route('gestor-users.termos.pdf', [$gestor, $termo]))->assertOk();
        $this->get(route('gestor-users.termos.firmado.pdf', [$gestor, $termo]))->assertOk();

        $this->getJson(route('gestor-users.termos.cartorial.preview', [$gestor, $termo]))
            ->assertOk()
            ->assertJsonPath('puede_enviar', true)
            ->assertJsonPath('tipo_adagio', 98);

        $this->postJson(route('gestor-users.termos.cartorial.store', [$gestor, $termo]))
            ->assertOk()
            ->assertJsonPath('mensaje', 'Termo enviado ao cartorial.');

        $this->assertSame(98, $this->envioCartorialRecibido['documentos'][0]['tipo'] ?? null);

        // Anular sigue fuera de su alcance.
        $this->post(route('gestor-users.termos.anular', [$gestor, $termo]), [
            'motivo_anulacion' => 'Equipo devuelto antes de la firma.',
        ])->assertForbidden();

        $this->assertSame(TermoEstado::Firmado, $termo->refresh()->estado);
    }

    public function test_el_cartorial_muestra_el_estado_del_termo_del_medio(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->post(route('gestor-users.termos.store', $gestor), $this->datosTermo());
        $termo = Termo::firstOrFail();

        $html = (string) $this->get(route('gestor-users.show', $gestor))->assertOk()->getContent();

        $this->assertStringContainsString('Termos de responsabilidade', $html);
        // Sin el texto «PDF»: icono + fecha de geração junto al enlace.
        $this->assertStringContainsString($termo->generado_at?->format('d/m/Y') ?? '', $html);
        $this->assertStringContainsString('Gerado', $html);
        $this->assertStringContainsString(route('gestor-users.termos.pdf', [$gestor, $termo]), $html);
    }

    public function test_el_termo_ya_enviado_al_cartorial_muestra_el_icono_de_reenvio(): void
    {
        // «Enviar ao cartorial» es ahora un icono de subida; si el termo
        // ya viajó (consta en auditoría), el icono es de reenvio.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);
        $termo = $this->termoFirmado($gestor);

        AuditLog::create([
            'user_id' => User::factory()->admin()->create()->id,
            'action' => AuditService::TERMO_ENVIADO_CARTORIAL,
            'origen' => 'web',
            'payload' => ['gestor_user_id' => $gestor->id, 'termo_id' => $termo->id],
            'performed_at' => now(),
        ]);

        $html = (string) $this->get(route('gestor-users.show', $gestor))->assertOk()->getContent();

        $this->assertStringContainsString('Já enviado ao cartorial — enviar novamente', $html);
        $this->assertStringContainsString('Anular', $html);
    }
}
