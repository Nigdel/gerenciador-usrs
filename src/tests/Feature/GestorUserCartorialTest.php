<?php

namespace Tests\Feature;

use App\Models\GestorUser;
use App\Models\Subsystem;
use App\Models\Termo;
use App\Models\User;
use App\Models\UserSubsystemAccount;
use App\Services\Subsystems\GlpiMediosService;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Cartorial del gestor: la sección de la ficha que documenta a la persona.
 *
 * Lo que se comprueba es que el bloque de la cuenta en Adagio dice la verdad
 * sobre lo que hay guardado: si no hay cuenta, que lo diga, y si la hay, que
 * muestre la credencial y el estado reales. Un bloque que se rellena con datos
 * inventados es peor que uno vacío: el operador lo leería como verdad.
 */
class GestorUserCartorialTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Los equipos que GLPI devuelve. Vacío por defecto: cada test que
     * necesite equipos los pone aquí.
     *
     * @var list<array<string, mixed>>
     */
    private array $equipos = [];

    /**
     * Los archivos que Adagio devuelve para el cartorial en las pruebas del
     * endpoint de documentos.
     *
     * @var list<array<string, mixed>>
     */
    private array $documentosAdagio = [];

    /**
     * Los documentos enlazados a un medio en GLPI (Document_Item), por id
     * de documento, y el contenido que la descarga devuelve por id.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $documentosMedio = [];

    /** @var array<int, string> */
    private array $archivosMedio = [];

    /** @var list<array<string, mixed>> Enlaces Document_Item creados por la subida */
    private array $enlacesMedio = [];

    /** @var array<string, mixed>|null Última subida multipart recibida por el fake */
    private ?array $ultimaSubidaMedio = null;

    private int $proximoDocumentoMedio = 100;

    /** @var list<array{tipo: string, id: int, input: array<string, mixed>}> PUTs a medios capturados por el fake */
    private array $actualizacionesMedio = [];

    private bool $busquedaMediosFalla = false;

    private int $consultasDocumentosAdagio = 0;

    private bool $documentosAdagioNoEncontrado = false;

    /**
     * El propietario que Adagio devuelve por documento, con su `cartorial`.
     *
     * @var ?array<string, mixed>
     */
    private ?array $propietarioAdagio = null;

    private bool $adagioPropietarioFalla = false;

    private bool $adagioPropietarioTimeout = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->operador()->create());

        // La caché de medios sobrevive entre pruebas (el store es de array y
        // vive en el proceso): sin limpiarla, los equipos de una prueba se
        // verían en la siguiente.
        Cache::flush();

        $this->fakeGlpi();
    }

    /**
     * GLPI responde.
     *
     * Un solo falso para toda la clase: Http::fake() acumula stubs en vez de
     * reemplazarlos, así que registrar otro después dejaría el primero
     * ganar siempre.
     */
    private function fakeGlpi(): void
    {
        Http::preventStrayRequests();

        Http::fake(function (Request $peticion) {
            if (str_contains($peticion->url(), '/initSession')) {
                return Http::response(['session_token' => 'session-token']);
            }

            if (str_contains($peticion->url(), '/listSearchOptions/')) {
                // Con la numeración real de GLPI: 1 = nombre, 2 = id,
                // 5 = serial, 70 = usuario, 24 = técnico responsable.
                return Http::response([
                    '1' => ['name' => 'Nome', 'table' => 'glpi_computers', 'field' => 'name', 'linkfield' => 'name'],
                    '2' => ['name' => 'ID', 'table' => 'glpi_computers', 'field' => 'id', 'linkfield' => 'id'],
                    '5' => ['name' => 'Serial', 'table' => 'glpi_computers', 'field' => 'serial', 'linkfield' => 'serial'],
                    '24' => ['name' => 'Técnico encarregado', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id_tech'],
                    '70' => ['name' => 'Usuário', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id'],
                ]);
            }

            if (str_contains($peticion->url(), '/search/')) {
                if ($this->busquedaMediosFalla) {
                    return Http::response(['errors' => ['server' => 'boom']], 500);
                }

                // Solo hay equipos de tipo Computer: los demás tipos se
                // consultan también, pero no devuelven nada.
                if (! str_contains($peticion->url(), '/search/Computer')) {
                    return Http::response(['totalcount' => 0, 'count' => 0, 'data' => []]);
                }

                // Los criterios de disponibles (usuario/técnico en 0 y
                // texto en nombre/serial) sí se filtran; el resto de las
                // búsquedas devuelve todo el equipo como hasta ahora.
                parse_str((string) parse_url($peticion->url(), PHP_URL_QUERY), $consulta);
                $criterios = is_array($consulta['criteria'] ?? null) ? $consulta['criteria'] : [];
                $equipos = $this->equipos;

                $buscaDisponibles = collect($criterios)->contains(
                    fn (array $criterio): bool => in_array((string) ($criterio['field'] ?? ''), ['70', '24'], true)
                        && (string) ($criterio['value'] ?? '') === '0',
                );

                if ($buscaDisponibles) {
                    $equipos = array_filter($equipos, fn (array $equipo): bool => (int) ($equipo['users_id'] ?? 0) === 0
                        && (int) ($equipo['users_id_tech'] ?? 0) === 0);
                }

                foreach ($criterios as $criterio) {
                    if (($criterio['searchtype'] ?? null) !== 'contains') {
                        continue;
                    }

                    $texto = (string) ($criterio['value'] ?? '');

                    $equipos = array_filter($equipos, fn (array $equipo): bool => match ((string) ($criterio['field'] ?? '')) {
                        '1' => stripos((string) ($equipo['name'] ?? ''), $texto) !== false,
                        '5' => stripos((string) ($equipo['serial'] ?? $equipo['otherserial'] ?? ''), $texto) !== false,
                        default => true,
                    });
                }

                $data = [];

                foreach ($equipos as $equipo) {
                    // La columna 2 es el id del equipo (la 1 es el nombre).
                    $data[(string) $equipo['id']] = [
                        '2' => (string) $equipo['id'],
                        '1' => (string) ($equipo['name'] ?? ''),
                        '5' => (string) ($equipo['serial'] ?? $equipo['otherserial'] ?? ''),
                    ];
                }

                return Http::response(['totalcount' => count($data), 'count' => count($data), 'data' => $data]);
            }

            if ($peticion->method() === 'POST' && preg_match('#/Document/?($|\?)#', $peticion->url())) {
                // En multipart, el fake entrega las partes tal cual: se
                // indexan por nombre para leer manifiesto y archivo.
                $partes = collect(is_array($peticion->data()) ? $peticion->data() : [])
                    ->keyBy(fn (mixed $parte): string => is_array($parte) && isset($parte['name']) ? (string) $parte['name'] : '');
                $archivoParte = $partes->get('filename[0]') ?? [];

                $this->ultimaSubidaMedio = [
                    'uploadManifest' => (string) ($partes->get('uploadManifest')['contents'] ?? ''),
                ];

                $nombre = (string) ($archivoParte['filename'] ?? 'foto.png');
                $mime = match (strtolower(pathinfo($nombre, PATHINFO_EXTENSION))) {
                    'jpg', 'jpeg' => 'image/jpeg',
                    'gif' => 'image/gif',
                    'webp' => 'image/webp',
                    default => 'image/png',
                };
                $contenido = (string) ($archivoParte['contents'] ?? '');

                $id = $this->proximoDocumentoMedio++;
                $this->documentosMedio[$id] = [
                    'id' => $id,
                    'filename' => $nombre,
                    'mime' => $mime,
                    'is_deleted' => 0,
                ];
                $this->archivosMedio[$id] = $contenido;

                return Http::response(['id' => $id, 'message' => 'Document move succeeded.'], 201);
            }

            if (str_contains($peticion->url(), '/Document_Item')) {
                if ($peticion->method() === 'POST') {
                    $this->enlacesMedio[] = is_array($peticion->data()['input'] ?? null)
                        ? $peticion->data()['input']
                        : [];

                    return Http::response(['id' => count($this->enlacesMedio)], 201);
                }

                $ids = array_values(array_unique([
                    ...array_keys($this->documentosMedio),
                    ...array_column($this->enlacesMedio, 'documents_id'),
                ]));

                return Http::response(array_map(
                    static fn (int $id): array => ['documents_id' => $id],
                    $ids,
                ));
            }

            if (preg_match('#/Document/(\d+)\?alt=media#', $peticion->url(), $coincidencias)) {
                $id = (int) $coincidencias[1];

                return isset($this->archivosMedio[$id])
                    ? Http::response($this->archivosMedio[$id], 200, ['Content-Type' => $this->documentosMedio[$id]['mime'] ?? 'application/octet-stream'])
                    : Http::response([], 404);
            }

            if (preg_match('#/Document/(\d+)$#', $peticion->url(), $coincidencias)) {
                $id = (int) $coincidencias[1];

                return isset($this->documentosMedio[$id])
                    ? Http::response($this->documentosMedio[$id])
                    : Http::response([], 404);
            }

            if ($peticion->method() === 'PUT'
                && preg_match('#/(Computer|Peripheral|Phone|Monitor|Printer|NetworkEquipment)/(\d+)$#', (string) parse_url($peticion->url(), PHP_URL_PATH), $coincidencias)) {
                $input = is_array($peticion->data()['input'] ?? null) ? $peticion->data()['input'] : [];
                $this->actualizacionesMedio[] = [
                    'tipo' => $coincidencias[1],
                    'id' => (int) $coincidencias[2],
                    'input' => $input,
                ];

                foreach ($this->equipos as &$equipo) {
                    if ((string) ($equipo['id'] ?? '') === $coincidencias[2]) {
                        foreach (['users_id', 'users_id_tech'] as $campo) {
                            if (array_key_exists($campo, $input)) {
                                $equipo[$campo] = $input[$campo];
                            }
                        }
                    }
                }
                unset($equipo);

                return Http::response([[(string) $coincidencias[2] => true, 'message' => '']]);
            }

            if (preg_match('#/(Computer|Peripheral|Phone|Monitor|Printer)/(\d+)#', $peticion->url(), $coincidencias)) {
                // El equipo pedido: si no existe, GLPI devuelve un error.
                $pedido = null;

                foreach ($this->equipos as $equipo) {
                    if ((string) $equipo['id'] === $coincidencias[2]) {
                        $pedido = $equipo;

                        break;
                    }
                }

                if ($pedido === null) {
                    return Http::response(['status' => 'ERROR_ITEM_NOT_FOUND'], 404);
                }

                return Http::response($pedido);
            }

            // Adagio (cartorial): login y documentos. Van en este mismo fake
            // porque Http::fake() acumula stubs y el primero registrado gana.
            if (str_contains($peticion->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($peticion->method() === 'GET' && str_contains($peticion->url(), '/documentos')) {
                $this->consultasDocumentosAdagio++;

                return $this->documentosAdagioNoEncontrado
                    ? Http::response(['msg' => 'Cartorial não encontrado!'], 404)
                    : Http::response(['arquivos' => $this->documentosAdagio]);
            }

            if ($peticion->method() === 'GET' && str_contains($peticion->url(), 'proprietarios/internos') && ! str_contains($peticion->url(), '/documentos')) {
                if ($this->adagioPropietarioTimeout) {
                    throw new ConnectionException('cURL error 28: Connection timed out');
                }

                if ($this->adagioPropietarioFalla) {
                    return Http::response(['errors' => ['server' => 'boom']], 500);
                }

                return Http::response(['usuario' => $this->propietarioAdagio ?? []]);
            }

            return Http::response([], 404);
        });
    }

    private function gestor(): GestorUser
    {
        return GestorUser::create([
            'nombre_completo' => 'Ana Silva',
            'cpf' => '12345678909',
            'password_general' => 'Password123!',
            'usuario' => 'ana.silva',
            'empresa' => 'Klios',
            'email_personal' => 'ana.silva@gmail.com',
        ]);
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

    /**
     * Cuenta en GLPI, que es la que declara los medios atribuidos.
     */
    private function cuentaGlpi(GestorUser $gestor, ?array $configuracionAdicional = null): UserSubsystemAccount
    {
        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id,
            'subsystem_id' => $this->glpi()->id,
            'credencial_usuario' => 'ana.silva',
            'external_account_id' => '621',
            'estado' => 'activo',
            'configuracion_adicional' => $configuracionAdicional,
            'meta' => [
                'id' => 621,
                'name' => 'ana.silva',
                'realname' => 'Ana Silva',
            ],
        ]);
    }

    /**
     * Cuenta en Adagio, con el id cartorial guardado en su configuración.
     */
    private function cuentaAdagio(GestorUser $gestor, ?array $configuracionAdicional = null): UserSubsystemAccount
    {
        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id,
            'subsystem_id' => $this->adagio()->id,
            'credencial_usuario' => 'ana.silva@klios.com.br',
            'external_account_id' => '15040',
            'estado' => 'activo',
            'configuracion_adicional' => $configuracionAdicional,
        ]);
    }

    /**
     * Un propietario de Adagio con su cartorial, ya con datos de mentira.
     *
     * @param  array<string, mixed>  $cartorialExtra
     * @return array<string, mixed>
     */
    private function propietarioAdagioCompleto(array $cartorialExtra = []): array
    {
        return [
            'id' => 15040,
            'nome' => 'ANA SILVA',
            'documento' => '12345678909',
            'email' => 'ana.silva@klios.com.br',
            'deleted_at' => null,
            'cartorial' => array_merge([
                'id_cartorial_dado' => 58361,
                'nome_condutor' => 'Ana Silva Souza',
                'nome_social' => 'Ana Souza',
                'cpf_condutor_mascara' => '123.456.789-09',
                'rg_condutor' => '12.345.678',
                'nascimento_condutor' => '1990-05-20',
                'celular' => '11999998888',
                'telefone' => '1133334444',
                'email_empresarial' => 'ana.silva@klios.com.br',
                'codigo' => 'ana.silva@klios.com.br',
                'contratacao' => '2026-01-15',
                'colaborador_situacao_empresa' => 1,
                'vinculo' => 3,
                'departamento' => 'Operações',
                'uf' => 11,
                'cnpj' => '02.608.213/0001-26',
                'funcao' => 'Analista  ',
                'status' => true,
                'colaborador_afastamento_data_inicial' => null,
                'colaborador_afastamento_data_final' => null,
                'created_at' => '2026-01-15 10:30:00',
                'updated_at' => '2026-06-01 09:05:00',
            ], $cartorialExtra),
        ];
    }

    private function ficha(GestorUser $gestor): string
    {
        return (string) $this->get(route('gestor-users.show', $gestor))->assertOk()->getContent();
    }

    /**
     * El HTML de un panel concreto de la ficha.
     *
     * Se recorta por el DOM y no por una cadena: buscar "Histórico" en la
     * página entera no dice si está en la pestaña General o en la del
     * cartorial, que es justo lo que se quiere comprobar.
     */
    private function panel(string $html, string $id): string
    {
        $dom = $this->dom($html);

        $panel = (new DOMXPath($dom))->query("//div[@id=\"{$id}\"]")->item(0);

        $this->assertNotNull($panel, "No se encontró el panel {$id} en la ficha.");

        return (string) $dom->saveHTML($panel);
    }

    /**
     * El HTML del panel del cartorial que lleva este título.
     *
     * Los paneles del cartorial no tienen id: se localizan por su encabezado
     * (`h3`), que es como los ve el operador.
     */
    private function panelDeTitulo(string $html, string $titulo): ?string
    {
        $dom = $this->dom($html);

        $xpath = new DOMXPath($dom);

        foreach ($xpath->query('//h3') as $encabezado) {
            if (trim($encabezado->textContent) !== $titulo) {
                continue;
            }

            // El h3 vive en la cabecera del panel; el panel es su abuelo.
            $panel = $xpath->query('../..', $encabezado)->item(0);

            if ($panel !== null) {
                return (string) $dom->saveHTML($panel);
            }
        }

        return null;
    }

    /**
     * El HTML como DOM.
     *
     * El charset se fija a UTF-8 antes de parsear: sin eso, DOMDocument
     * interpreta la página como Latin-1 y los acentos llegan movidos, lo que
     * hace que una comparación de texto falle sin motivo aparente.
     */
    private function dom(string $html): DOMDocument
    {
        $dom = new DOMDocument;

        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);

        return $dom;
    }

    public function test_la_ficha_tiene_la_seccion_cartorial(): void
    {
        $html = $this->ficha($this->gestor());

        $this->assertStringContainsString('id="cartorial"', $html);
        $this->assertStringContainsString('Cartorial', $html);
    }

    public function test_el_cartorial_esta_en_una_pestaña_al_nivel_de_los_datos_generales(): void
    {
        $html = $this->ficha($this->gestor());

        // La pestaña del cartorial y la de datos generales son hermanas: las
        // dos cuelgan del mismo tablist, no una dentro de la otra.
        $this->assertStringContainsString('role="tablist"', $html);
        $this->assertStringContainsString('id="tab-general"', $html);
        $this->assertStringContainsString('id="tab-cartorial"', $html);
        $this->assertStringContainsString('aria-controls="panel-general"', $html);
        $this->assertStringContainsString('aria-controls="panel-cartorial"', $html);

        // El panel del cartorial se muestra y se oculta con Alpine, no se
        // descarga del HTML: el contenido sigue estando en la respuesta.
        $this->assertStringContainsString("x-show=\"pestana === 'cartorial'\"", $html);
        $this->assertStringContainsString("x-show=\"pestana === 'general'\"", $html);
        $this->assertStringContainsString('id="tab-termos"', $html);
        $this->assertStringContainsString('aria-controls="panel-termos"', $html);
        $this->assertStringContainsString("x-show=\"pestana === 'termos'\"", $html);
    }

    public function test_el_panel_general_conserva_los_datos_del_gestor(): void
    {
        $html = $this->ficha($this->gestor());

        $this->assertStringContainsString('id="panel-general"', $html);
        $this->assertStringContainsString('Ana Silva', $html);
    }

    public function test_la_pestana_general_contiene_toda_la_ficha(): void
    {
        // "General" es la ficha de antes: datos, cuentas en subsistemas,
        // operaciones e histórico. El cartorial es lo único que se muda a su
        // propia pestaña.
        $html = $this->ficha($this->gestor());

        $this->assertStringContainsString('Contas em subsistemas', $html);
        $this->assertStringContainsString('Operações', $html);
        $this->assertStringContainsString('Histórico', $html);
    }

    public function test_la_pestana_cartorial_no_contiene_la_ficha(): void
    {
        // Al revés del anterior: el cartorial no arrastra las secciones de la
        // ficha. Si aparecieran aquí, la pestaña General y la del cartorial
        // estarían mostrando lo mismo.
        $html = $this->ficha($this->gestor());

        $panel = $this->panel($html, 'panel-cartorial');

        $this->assertStringNotContainsString('Identificação', $panel);
        $this->assertStringNotContainsString('Contas em subsistemas', $panel);
        $this->assertStringNotContainsString('Histórico', $panel);
        // La cuenta de GLPI y los termos viven en la pestaña Termos.
        $this->assertStringNotContainsString('Conta em GLPI', $panel);
        $this->assertStringNotContainsString('Termos de responsabilidade', $panel);
    }

    public function test_los_modales_no_quedan_dentro_de_los_paneles(): void
    {
        // Los modales son overlays (position: fixed). Dentro de un panel
        // oculto por Alpine no se verían: se quedarían ocultos al cambiar de
        // pestaña, y el operador no vería el formulario que acaba de abrir.
        $html = $this->ficha($this->gestor());

        $general = $this->panel($html, 'panel-general');

        $this->assertStringNotContainsString('x-show="showManagerSuspension"', $general);
        $this->assertStringNotContainsString('x-show="showSuspension"', $general);
        $this->assertStringNotContainsString('x-show="showCreateAccount"', $general);
    }

    public function test_la_pestana_cartorial_carga_los_documentos_bajo_demanda(): void
    {
        $gestor = $this->gestor();
        $html = $this->ficha($gestor);

        $panel = $this->panel($html, 'panel-cartorial');
        $this->assertStringContainsString('Documentos', $panel);
        $this->assertStringContainsString('cargarDocumentosCartorial', $panel);
        // El selector de tipo del modal busca/filtra al escribir (estilo select2).
        $this->assertStringContainsString('documento_tipo_busqueda', $panel);
        $this->assertStringContainsString('Digite para filtrar os tipos', $panel);
        $this->assertStringContainsString('tiposFiltrados', $panel);
        // La lista desplegable no debe quedar cortada por la tarjeta del modal.
        $this->assertStringNotContainsString('overflow-hidden rounded-2xl', $panel);
        // Y muestra unas 8 opciones con scroll interno para el resto.
        $this->assertStringContainsString('max-h-80 overflow-y-auto', $panel);

        // Los documentos no vienen en la ficha: van a Adagio al activar la
        // pestaña, así que la URL de la consulta ya está en el HTML (con las
        // barras escapadas como las emite @js).
        $urlConsulta = str_replace('/', '\\/', route('gestor-users.cartorial-documentos', $gestor));
        $this->assertStringContainsString($urlConsulta, $html);

        // El listado va en columnas (se lee bajando la primera y siguiendo
        // en la siguiente), no en cuadrícula por filas.
        $this->assertStringContainsString('lg:columns-3', $panel);
        $this->assertStringNotContainsString('lg:grid-cols-3', $panel);
        // El nombre del documento es el enlace, con el efecto de línea
        // propio de la sección (sin underline clásico).
        $this->assertStringContainsString('cartorial-documento-link', $panel);
        $this->assertStringNotContainsString('hover:underline', $panel);

        // Y los ficticios ya no están: el listado se llena desde Adagio.
        $this->assertStringNotContainsString('Marina Duarte', $html);
        $this->assertStringNotContainsString('Rafael Nogueira', $html);

        // La clave del listado incluye el tipo (un mismo archivo puede venir
        // enlazado con dos) y el envío desde Termos invalida la carga.
        $this->assertStringContainsString("doc.id + '-' + doc.arquivo_type", $html);
        $this->assertStringContainsString('cartorial-documento-enviado', $html);
    }

    public function test_los_documentos_del_cartorial_devuelven_los_archivos_de_adagio(): void
    {
        $gestor = $this->gestor();
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);

        $this->documentosAdagio = [
            ['id' => 9843014, 'tamanho' => '63.8', 'sha256' => 'abc', 'url' => 'https://adagio.test/storage/abc', 'pivot' => ['arquivo_type' => 114, 'data_vencimento' => null, 'aprovado' => 1]],
            ['id' => 9843009, 'tamanho' => '483.1', 'sha256' => 'def', 'url' => 'https://adagio.test/storage/def', 'pivot' => ['arquivo_type' => 5, 'data_vencimento' => '2027-01-01', 'aprovado' => 1]],
            ['id' => 9843100, 'tamanho' => '1.0', 'sha256' => 'ghi', 'url' => 'https://adagio.test/storage/ghi', 'pivot' => ['arquivo_type' => 9999, 'data_vencimento' => null, 'aprovado' => 1]],
        ];

        $documentos = $this->get(route('gestor-users.cartorial-documentos', $gestor))
            ->assertOk()
            ->json('documentos');

        // Orden alfabético por tipo; el de tipo desconocido va al final.
        $this->assertCount(3, $documentos);
        $this->assertSame('ASO', $documentos[0]['tipo_nombre']);
        $this->assertSame('2027-01-01', $documentos[0]['data_vencimento']);
        $this->assertSame(114, $documentos[1]['arquivo_type']);
        $this->assertSame('FOTO 3X4', $documentos[1]['tipo_nombre']);
        $this->assertSame('https://adagio.test/storage/abc', $documentos[1]['url']);
        $this->assertNull($documentos[2]['tipo_nombre']);
        $this->assertSame(1, $this->consultasDocumentosAdagio);
    }

    public function test_sin_id_cartorial_guardado_no_se_consulta_adagio(): void
    {
        $gestor = $this->gestor();
        $this->cuentaAdagio($gestor, ['tem_cartorial' => false]);

        $this->get(route('gestor-users.cartorial-documentos', $gestor))
            ->assertOk()
            ->assertJsonPath('documentos', []);

        $this->assertSame(0, $this->consultasDocumentosAdagio);
    }

    public function test_si_adagio_no_encuentra_el_cartorial_el_endpoint_devuelve_502(): void
    {
        $gestor = $this->gestor();
        $this->cuentaAdagio($gestor, ['id_cartorial_dado' => '501', 'tem_cartorial' => true]);
        $this->documentosAdagioNoEncontrado = true;

        $this->get(route('gestor-users.cartorial-documentos', $gestor))
            ->assertStatus(502)
            ->assertJsonStructure(['message']);
    }

    public function test_la_pestana_termos_incluye_el_listado_de_medios(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor, ['medios' => [['tipo' => 'Computer', 'id' => '71', 'nombre' => 'Notebook Dell Latitude 5440', 'serial' => 'DL5440-88421']], 'tem_meios' => true]);

        $panel = $this->panel($this->ficha($gestor), 'panel-termos');

        $this->assertStringContainsString('Meios', $panel);

        foreach (['Descrição', 'Termo'] as $columna) {
            $this->assertStringContainsString($columna, $panel, "Falta la columna {$columna}.");
        }
        $this->assertStringNotContainsString('>Tipo<', $panel);

        // La tabla sale de lo guardado: el icono del tipo va junto al
        // nombre (su rótulo va en el tooltip, no como texto visible) y el
        // nombre es el enlace que abre la ficha —sin botón «Abrir»—; el
        // resto del detalle se consulta al abrirlo.
        $this->assertStringContainsString('Notebook Dell Latitude 5440', $panel);
        $this->assertStringNotContainsString('>Abrir<', $panel);
        $this->assertStringContainsString('<svg', $panel);
        // El termo sin generar se muestra/genera con un icono + «Gerar».
        $this->assertStringContainsString('title="Gerar termo"', $panel);
        $this->assertStringContainsString('>Gerar<', $panel);
        $this->assertStringContainsString('cursor-pointer', $panel);
        $this->assertStringNotContainsString('DL5440-88421', $panel);
    }

    public function test_cada_tipo_de_medio_tiene_su_icono(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor, [
            'medios' => [
                ['tipo' => 'Computer', 'id' => '1'],
                ['tipo' => 'Phone', 'id' => '2'],
                ['tipo' => 'Monitor', 'id' => '3'],
                ['tipo' => 'Printer', 'id' => '4'],
                ['tipo' => 'Peripheral', 'id' => '5'],
                ['tipo' => 'NetworkEquipment', 'id' => '6'],
                ['tipo' => 'OtroTipo', 'id' => '7'],
            ],
            'tem_meios' => true,
        ]);

        $panel = $this->panel($this->ficha($gestor), 'panel-termos');
        $glpi = $this->panelDeTitulo($panel, 'Meios no GLPI');

        $this->assertNotNull($glpi);

        // Un icono vectorial de tipo por fila, incluido el genérico para
        // tipos que no están en el catálogo (aparte del icono del termo).
        $this->assertSame(7, substr_count($glpi, 'h-8 w-8 shrink-0 text-slate-600'));

        foreach (['Computador', 'Celular', 'Monitor', 'Impressora', 'Periférico', 'Equipamento de rede', 'OtroTipo'] as $etiqueta) {
            $this->assertStringContainsString($etiqueta, $glpi);
        }
    }

    public function test_el_nombre_del_medio_es_un_enlace_que_abre_su_ficha(): void
    {
        // El nombre del medio abre su ficha con los datos que GLPI tiene de
        // ese equipo: es un enlace (botón con estilo de enlace), porque al
        // pulsarlo se pide el detalle al servidor.
        //
        // Se busca en el HTML crudo y no en el recortado con DOMDocument: el
        // parser de HTML4 que usa DOMDocument descarta los atributos que
        // empiezan por @, que es como Alpine marca sus acciones.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor, ['medios' => [['tipo' => 'Computer', 'id' => '91']], 'tem_meios' => true]);

        $html = $this->ficha($gestor);

        // El tipo y el id del medio viajan al botón para que la consulta al
        // servidor sepa qué equipo pedir.
        $this->assertStringContainsString("@click=\"abrir('Computer', '91')\"", $html);
    }

    public function test_solo_el_nombre_del_medio_es_pulsable(): void
    {
        // El resto de la fila (icono del tipo, termo…) son datos o su
        // propio icono de acción: solo el nombre abre la ficha del medio.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor, ['medios' => [['tipo' => 'Computer', 'id' => '91']], 'tem_meios' => true]);

        $html = $this->ficha($gestor);

        $this->assertSame(
            1,
            substr_count($html, '@click="abrir('),
            'Solo la acción del medio debe abrir su ficha.',
        );
    }

    public function test_la_ficha_de_un_medio_devuelve_sus_datos_de_glpi(): void
    {
        // Es lo que se abre al pulsar el nombre del medio en el listado.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->equipos = [[
            'id' => 91,
            'name' => 'Notebook Dell Latitude 5440',
            'serial' => 'DL5440-88421',
            'states_id' => 'Ativo',
            'locations_id' => 'Sede — Sala 3',
            'date_creation' => '2026-04-15 10:00:00',
        ]];

        $respuesta = $this->get(route('gestor-users.medios.show', [$gestor, 'Computer', '91']))
            ->assertOk();

        $datos = $respuesta->json('datos');

        $this->assertSame('Notebook Dell Latitude 5440', $datos['Nome'] ?? null);
        $this->assertSame('DL5440-88421', $datos['Número de série'] ?? null);
        $this->assertSame('Ativo', $datos['Status'] ?? null);
        $this->assertSame('Sede — Sala 3', $datos['Localização'] ?? null);

        // Y el enlace a la ficha del equipo en el inventario de GLPI.
        $this->assertStringContainsString('/front/computer.form.php?id=91', (string) $respuesta->json('url_inventario'));
    }

    public function test_la_ficha_de_un_medio_devuelve_sus_tres_ultimos_adjuntos(): void
    {
        // Al final del modal van los últimos adjuntos del medio (fotos o
        // documentos): solo el icono, y al pulsarlo se abre el archivo. El
        // contenido lo sirve esta aplicación, no GLPI directamente.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->equipos = [[
            'id' => 91,
            'name' => 'Notebook Dell Latitude 5440',
            'serial' => 'DL5440-88421',
        ]];

        $this->documentosMedio = [
            5 => ['id' => 5, 'filename' => 'foto-frontal.png', 'mime' => 'image/png', 'is_deleted' => 0],
            7 => ['id' => 7, 'filename' => 'manual.pdf', 'mime' => 'application/pdf', 'is_deleted' => 0],
            9 => ['id' => 9, 'filename' => 'foto-trasera.jpg', 'mime' => 'image/jpeg', 'is_deleted' => 0],
            11 => ['id' => 11, 'filename' => 'foto-borrada.png', 'mime' => 'image/png', 'is_deleted' => 1],
        ];
        $this->archivosMedio = [
            5 => 'png-bytes',
            7 => '%PDF-falso',
            9 => 'jpg-bytes',
            11 => 'png-borrado',
        ];

        $adjuntos = $this->get(route('gestor-users.medios.show', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->json('adjuntos');

        // Los tres últimos no borrados, del más reciente al más antiguo.
        $this->assertSame([9, 7, 5], array_column($adjuntos, 'id'));
        $this->assertTrue($adjuntos[0]['es_imagen']);
        $this->assertFalse($adjuntos[1]['es_imagen']);
        $this->assertStringContainsString(
            '/medios/Computer/91/documentos/9',
            (string) $adjuntos[0]['url'],
        );

        // La descarga sirve el archivo en línea, listo para pestaña nueva.
        $documento = $this->get(route('gestor-users.medios.documento', [$gestor, 'Computer', '91', 7]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', 'inline; filename="manual.pdf"');

        $this->assertSame('%PDF-falso', $documento->getContent());

        // Un documento no enlazado a este medio no se sirve.
        $this->get(route('gestor-users.medios.documento', [$gestor, 'Computer', '91', 999]))
            ->assertNotFound();

        // Y el modal pinta los adjuntos solo como icono/miniatura.
        $html = $this->ficha($gestor);
        $this->assertStringContainsString('medio.adjuntos', $html);
        $this->assertStringContainsString('adjunto.es_imagen', $html);
    }

    public function test_sin_adjuntos_se_puede_subir_una_foto_al_medio_en_glpi(): void
    {
        // Sin documentos vinculados, el modal ofrece el formulario de
        // subida; la foto entra como documento de GLPI enlazado al medio
        // (Document_Item) y el modal la muestra ya como adjunto.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->equipos = [[
            'id' => 91,
            'name' => 'Notebook Dell Latitude 5440',
            'serial' => 'DL5440-88421',
        ]];

        $this->post(route('gestor-users.medios.documentos.store', [$gestor, 'Computer', '91']), [
            'fotos' => [UploadedFile::fake()->image('foto-frontal.png', 600, 400)],
        ])
            ->assertOk()
            ->assertJsonPath('subidas', 1)
            ->assertJsonPath('errores', [])
            ->assertJsonPath('adjuntos.0.id', 100)
            ->assertJsonPath('adjuntos.0.es_imagen', true);

        // La subida fue multipart con su manifiesto, y el enlace apunta al medio.
        $manifiesto = json_decode((string) ($this->ultimaSubidaMedio['uploadManifest'] ?? ''), true);
        $this->assertSame(['foto-frontal.png'], $manifiesto['input']['_filename'] ?? null);
        $this->assertSame(100, $this->enlacesMedio[0]['documents_id'] ?? null);
        $this->assertSame('Computer', $this->enlacesMedio[0]['itemtype'] ?? null);
        $this->assertSame(91, $this->enlacesMedio[0]['items_id'] ?? null);

        // Y la ficha del medio ya lo devuelve como adjunto.
        $this->get(route('gestor-users.medios.show', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->assertJsonPath('adjuntos.0.id', 100);

        // El modal trae el formulario de subida, restringido en la UI a
        // imágenes raster y validado decodificando cada archivo.
        $html = $this->ficha($gestor);
        $this->assertStringContainsString('subirFotosMedio', $html);
        $this->assertStringContainsString('accept="image/png,image/jpeg,image/gif,image/webp,image/bmp', $html);
        $this->assertStringContainsString('createImageBitmap', $html);

        // El auditor solo lee: no puede subir nada.
        $this->actingAs(User::factory()->auditor()->create());

        $this->post(route('gestor-users.medios.documentos.store', [$gestor, 'Computer', '91']), [
            'fotos' => [UploadedFile::fake()->image('foto-frontal.png', 600, 400)],
        ])->assertForbidden();
    }

    public function test_un_archivo_que_no_es_imagen_real_no_se_sube_al_glpi(): void
    {
        // Ni la extensión .png ni el MIME declarado bastan: sin imagen
        // real detrás, el request se rechaza y GLPI no recibe nada.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        // Un archivo real que no es imagen (aunque se llame .png y declare
        // image/png) lo caza la validación por contenido del request.
        $temporal = tempnam(sys_get_temp_dir(), 'foto');
        file_put_contents($temporal, 'esto no es una imagen');

        try {
            $this->postJson(route('gestor-users.medios.documentos.store', [$gestor, 'Computer', '91']), [
                'fotos' => [new UploadedFile($temporal, 'foto-falsa.png', 'image/png', true)],
            ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('fotos.0');
        } finally {
            @unlink($temporal);
        }

        // Y un SVG tampoco pasa: no está entre los raster admitidos.
        $this->postJson(route('gestor-users.medios.documentos.store', [$gestor, 'Computer', '91']), [
            'fotos' => [UploadedFile::fake()->create('foto.svg', 12, 'image/svg+xml')],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('fotos.0');

        $this->assertNull($this->ultimaSubidaMedio);
        $this->assertSame([], $this->enlacesMedio);
    }

    public function test_el_servicio_rechaza_un_contenido_que_no_es_imagen_antes_de_enviarlo_a_glpi(): void
    {
        // Aunque el llamante declare un MIME de imagen, el servicio
        // comprueba la firma real del contenido antes de llamar a GLPI.
        $resultado = app(GlpiMediosService::class)
            ->subirDocumentoMedio($this->glpi(), 'Computer', '91', 'esto no es una imagen', 'foto.png', 'image/png');

        $this->assertFalse($resultado['ok']);
        $this->assertNull($resultado['documento_id']);
        $this->assertSame('O arquivo não é uma imagem válida.', $resultado['mensaje']);
        $this->assertNull($this->ultimaSubidaMedio);
    }

    public function test_se_puede_buscar_y_asignar_un_medio_disponible_al_usuario(): void
    {
        // El botón «+» abre el modal con el Select2 de medios sin asignar;
        // al elegir uno se atribuye al usuario en GLPI (users_id) y la
        // card lo muestra ya en su lista.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->equipos = [
            ['id' => 91, 'tipo' => 'Computer', 'name' => 'Notebook Dell', 'serial' => 'DL91', 'users_id' => 0, 'users_id_tech' => 0],
            ['id' => 92, 'tipo' => 'Computer', 'name' => 'Notebook Ya Asignado', 'serial' => 'YA92', 'users_id' => 621, 'users_id_tech' => 0],
            ['id' => 93, 'tipo' => 'Computer', 'name' => 'Desktop Reserva', 'serial' => 'DR93', 'users_id' => 0, 'users_id_tech' => 0],
        ];

        $disponibles = $this->getJson(route('gestor-users.medios.disponibles', $gestor))
            ->assertOk()
            ->json('results');

        $this->assertSame(['Computer:93', 'Computer:91'], array_column($disponibles, 'id'));

        // La búsqueda del Select2 filtra por serial y por nombre.
        $this->assertSame(
            ['Computer:91'],
            array_column($this->getJson(route('gestor-users.medios.disponibles', $gestor).'?q=DL91')->assertOk()->json('results'), 'id'),
        );
        $this->assertSame(
            ['Computer:93'],
            array_column($this->getJson(route('gestor-users.medios.disponibles', $gestor).'?q=Reserva')->assertOk()->json('results'), 'id'),
        );

        $this->postJson(route('gestor-users.medios.asignar', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->assertJsonPath('mensaje', 'Meio atribuído ao usuário no GLPI.');

        $this->assertSame('Computer', $this->actualizacionesMedio[0]['tipo'] ?? null);
        $this->assertSame(91, $this->actualizacionesMedio[0]['id'] ?? null);
        $this->assertSame(621, $this->actualizacionesMedio[0]['input']['users_id'] ?? null);
        $this->assertSame(621, $this->equipos[0]['users_id'] ?? null);

        $this->assertSame(
            ['Computer:93'],
            array_column($this->getJson(route('gestor-users.medios.disponibles', $gestor))->assertOk()->json('results'), 'id'),
        );

        // La card trae el botón y el modal con el selector.
        $html = $this->ficha($gestor);
        $this->assertStringContainsString('abrirAsignacionMedio', $html);
        $this->assertStringContainsString('asignacion-medio-busqueda', $html);

        // El auditor no ve el selector ni puede asignar.
        $this->actingAs(User::factory()->auditor()->create());

        $this->getJson(route('gestor-users.medios.disponibles', $gestor))->assertForbidden();
        $this->postJson(route('gestor-users.medios.asignar', [$gestor, 'Computer', '93']))->assertForbidden();
    }

    public function test_si_glpi_no_responde_el_selector_de_disponibles_lo_dice(): void
    {
        // Sin conexión con GLPI (p. ej. VPN caída) el endpoint responde
        // 502 con mensaje, en vez de una lista vacía que parece que no
        // hay medios disponibles.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->busquedaMediosFalla = true;

        $this->getJson(route('gestor-users.medios.disponibles', $gestor))
            ->assertStatus(502)
            ->assertJsonPath('message', 'Não foi possível consultar os meios no GLPI.');
    }

    public function test_sin_entrega_firmada_se_puede_desasignar_el_medio(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor, ['medios' => [['tipo' => 'Computer', 'id' => '91', 'nombre' => 'Notebook Dell']], 'tem_meios' => true]);

        $this->equipos = [[
            'id' => 91, 'tipo' => 'Computer', 'name' => 'Notebook Dell', 'serial' => 'DL91', 'users_id' => 621,
        ]];

        $this->postJson(route('gestor-users.medios.desasignar', [$gestor, 'Computer', '91']), [
            'destino' => 'Almoxarifado',
        ])
            ->assertOk()
            ->assertJsonPath('mensaje', 'Meio desatribuído do usuário no GLPI.')
            ->assertJsonPath('estado.puede_desasignar', true);

        $this->assertSame(0, $this->actualizacionesMedio[0]['input']['users_id'] ?? null);
        $this->assertSame(0, $this->equipos[0]['users_id'] ?? null);

        // La fila trae la cruz final y el modal pregunta el destino.
        $html = $this->ficha($gestor);
        $this->assertStringContainsString('solicitarDesasignacionMedio', $html);
        $this->assertStringContainsString('desasignacion-destino', $html);
    }

    public function test_con_entrega_firmada_no_se_puede_desasignar_sin_devolucion(): void
    {
        $gestor = $this->gestor();
        $cuenta = $this->cuentaGlpi($gestor, ['medios' => [['tipo' => 'Computer', 'id' => '91', 'nombre' => 'Notebook Dell']], 'tem_meios' => true]);

        $this->equipos = [[
            'id' => 91, 'tipo' => 'Computer', 'name' => 'Notebook Dell', 'serial' => 'DL91', 'users_id' => 621,
        ]];

        Termo::create([
            'gestor_user_id' => $gestor->id,
            'user_subsystem_account_id' => $cuenta->id,
            'item_type' => 'Computer',
            'item_id' => 91,
            'item_name' => 'Notebook Dell',
            'item_serial' => 'DL91',
            'tipo' => 'entrega',
            'estado' => 'firmado',
            'datos' => [],
            'pdf_generado' => 'termos/x.pdf',
            'pdf_firmado' => 'termos/firmado.pdf',
            'generado_at' => now(),
            'firmado_at' => now(),
        ]);

        $this->getJson(route('gestor-users.medios.estado-entrega', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->assertJsonPath('puede_desasignar', false)
            ->assertJsonPath('accion', 'criar_devolucao');

        $this->postJson(route('gestor-users.medios.desasignar', [$gestor, 'Computer', '91']), [
            'destino' => 'Almoxarifado',
        ])
            ->assertUnprocessable()
            ->assertJsonPath('estado.puede_desasignar', false);

        // GLPI no recibió ninguna actualización.
        $this->assertSame([], $this->actualizacionesMedio);
    }

    public function test_desasignar_invalida_la_cache_de_medios_para_que_la_lista_se_actualice(): void
    {
        // El listado de medios se sirve desde una caché de GLPI: si no se
        // invalida tras desasignar, el medio sigue apareciendo aunque en
        // GLPI ya no esté atribuido.
        $gestor = $this->gestor();
        $cuenta = $this->cuentaGlpi($gestor, ['medios' => [['tipo' => 'Computer', 'id' => '91', 'nombre' => 'Notebook Dell']], 'tem_meios' => true]);

        $this->equipos = [[
            'id' => 91, 'tipo' => 'Computer', 'name' => 'Notebook Dell', 'serial' => 'DL91', 'users_id' => 621,
        ]];

        $clave = "glpi:medios:{$cuenta->subsystem_id}:621";
        Cache::put($clave, [[
            'Descrição' => 'STALE',
            'medio' => ['tipo' => 'Computer', 'id' => '91'],
        ]], now()->addMinutes(5));

        $this->postJson(route('gestor-users.medios.desasignar', [$gestor, 'Computer', '91']), [
            'destino' => 'Almoxarifado',
        ])->assertOk();

        $descripciones = array_column(Cache::get($clave) ?? [], 'Descrição');
        $this->assertNotContains('STALE', $descripciones);
        $this->assertContains('Notebook Dell', $descripciones);
    }

    public function test_desasignar_tambien_limpia_al_usuario_si_es_el_tecnico(): void
    {
        // El medio puede aparecer en la lista por users_id_tech: desasignar
        // limpia el campo en el que el usuario esté.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->equipos = [[
            'id' => 91, 'tipo' => 'Computer', 'name' => 'Notebook Dell', 'serial' => 'DL91',
            'users_id' => 0, 'users_id_tech' => 621,
        ]];

        $this->postJson(route('gestor-users.medios.desasignar', [$gestor, 'Computer', '91']), [
            'destino' => 'Almoxarifado',
        ])->assertOk();

        $this->assertSame(0, $this->actualizacionesMedio[0]['input']['users_id_tech'] ?? null);
        $this->assertArrayNotHasKey('users_id', $this->actualizacionesMedio[0]['input'] ?? []);
        $this->assertSame(0, $this->equipos[0]['users_id_tech'] ?? null);
    }

    public function test_un_medio_que_no_existe_devuelve_404(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->get(route('gestor-users.medios.show', [$gestor, 'Computer', '999']))
            ->assertNotFound();
    }

    public function test_no_se_puede_ver_el_medio_de_otro_gestor(): void
    {
        // El medio se pide siempre dentro de una persona: comprobarlo aquí es
        // lo que impide leer el inventario de un equipo de otro gestor.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $this->equipos = [[
            'id' => 91,
            'name' => 'Notebook Dell Latitude 5440',
            'serial' => 'DL5440-88421',
        ]];

        $this->get(route('gestor-users.medios.show', [$gestor, 'Computer', '91']))
            ->assertOk();

        $otro = GestorUser::create([
            'nombre_completo' => 'Bruno Costa',
            'cpf' => '98765432100',
            'password_general' => 'Password123!',
            'usuario' => 'bruno.costa',
            'empresa' => 'Klios',
        ]);

        // Sin cuenta en GLPI no hay medio que mostrar.
        $this->get(route('gestor-users.medios.show', [$otro, 'Computer', '91']))
            ->assertNotFound();
    }

    public function test_sin_medios_atribuidos_el_listado_lo_dice(): void
    {
        // Sincronizado pero sin medios guardados: el panel dice que no hay
        // medios, en vez de mostrar una tabla vacía que parece un fallo.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor, ['medios' => [], 'tem_meios' => false]);

        $panel = $this->panel($this->ficha($gestor), 'panel-termos');

        $this->assertStringContainsString('Nenhum meio atribuído', $panel);
    }

    public function test_sin_sincronizar_el_panel_avisa_que_faltan_sincronizar(): void
    {
        // Nunca se sincronizó la cuenta: no hay tipo/id guardados que
        // mostrar, y el panel lo dice en vez de fingir un usuario sin medios.
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $panel = $this->panel($this->ficha($gestor), 'panel-termos');

        $this->assertStringContainsString('Meios ainda não sincronizados', $panel);
    }

    public function test_al_cargar_la_ficha_se_sincronizan_los_medios_del_gestor(): void
    {
        $gestor = $this->gestor();
        $cuenta = $this->cuentaGlpi($gestor, ['medios' => [], 'tem_meios' => false]);

        $this->equipos = [[
            'id' => 91,
            'name' => 'Notebook Dell Latitude 5440',
            'serial' => 'DL5440-88421',
            'states_id' => 'Ativo',
            'locations_id' => 'Sede — Sala 3',
            'date_creation' => '2026-04-15 10:00:00',
        ]];

        // La página trae el disparo en segundo plano y el contenedor a repintar.
        $html = $this->ficha($gestor);
        $this->assertStringContainsString('medios-tabla-contenido', $html);
        $this->assertStringContainsString('sincronizarMedios()', $html);

        $respuesta = $this->postJson(route('gestor-users.medios.sincronizar', $gestor))
            ->assertOk();

        $this->assertStringContainsString('Notebook Dell Latitude 5440', (string) $respuesta->json('html'));
        $this->assertStringNotContainsString('>Abrir<', (string) $respuesta->json('html'));
        $this->assertSame([['tipo' => 'Computer', 'id' => '91', 'nombre' => 'Notebook Dell Latitude 5440', 'serial' => 'DL5440-88421']], $cuenta->refresh()->configuracion_adicional['medios'] ?? null);
    }

    public function test_dp_puede_ver_y_sincronizar_los_medios_sin_ver_la_ficha_completa(): void
    {
        // `dp` trabaja los medios desde la pestaña Termos: detalle y
        // sincronización van con `viewCartorial`, no con `view`, para que
        // no necesite la ficha completa (donde no puede entrar).
        $gestor = $this->gestor();
        $cuenta = $this->cuentaGlpi($gestor, ['medios' => [], 'tem_meios' => false]);

        $this->equipos = [[
            'id' => 91,
            'name' => 'Notebook Dell Latitude 5440',
            'serial' => 'DL5440-88421',
            'states_id' => 'Ativo',
            'locations_id' => 'Sede — Sala 3',
            'date_creation' => '2026-04-15 10:00:00',
        ]];

        $this->actingAs(User::factory()->dp()->create());

        $this->get(route('gestor-users.medios.show', [$gestor, 'Computer', '91']))
            ->assertOk()
            ->assertJsonPath('datos.Nome', 'Notebook Dell Latitude 5440');

        $respuesta = $this->postJson(route('gestor-users.medios.sincronizar', $gestor))
            ->assertOk();

        $this->assertStringContainsString('Notebook Dell Latitude 5440', (string) $respuesta->json('html'));
        $this->assertSame([['tipo' => 'Computer', 'id' => '91', 'nombre' => 'Notebook Dell Latitude 5440', 'serial' => 'DL5440-88421']], $cuenta->refresh()->configuracion_adicional['medios'] ?? null);

        // Pero el polling de operaciones sigue siendo de la ficha completa.
        $this->get(route('gestor-users.operaciones.show', [$gestor, 'uuid-inexistente']))
            ->assertForbidden();
    }

    public function test_la_pestana_termos_muestra_medios_y_entregas_en_dos_cards(): void
    {
        // Dos cards lado a lado: los medios atribuidos en GLPI (sin la fila
        // de login/id externo de la cuenta) y los termos de entrega
        // vinculados. La segunda se carga al activar la pestaña, sin
        // persistir nada (mismo cruce que las pendencias).
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);

        $html = $this->ficha($gestor);
        $panel = $this->panel($html, 'panel-termos');

        $this->assertStringContainsString('Meios no GLPI', $panel);
        $this->assertStringContainsString('Termos de entrega vinculados', $panel);
        $this->assertStringContainsString('lg:grid-cols-2', $panel);
        $this->assertStringNotContainsString('Conta em GLPI', $panel);
        $this->assertStringNotContainsString('ID externo', $panel);
        $this->assertStringNotContainsString('Login', $panel);

        $glpi = $this->panelDeTitulo($panel, 'Meios no GLPI');

        $this->assertNotNull($glpi, 'No se encontró la card de medios no GLPI.');
        $this->assertStringContainsString('Meios ainda não sincronizados', $glpi);

        $this->assertStringContainsString('cargarEntregasVinculadas', $panel);
        $urlEntregas = str_replace('/', '\\/', route('gestor-users.termos.entregas-vinculadas', $gestor));
        $this->assertStringContainsString($urlEntregas, $html);

        // La card lleva la máscara de presencia por lugar (GLPI/Local/Cartorial).
        $this->assertStringContainsString('item.glpi', $html);
        $this->assertStringContainsString('item.cartorial', $html);
    }

    public function test_sin_cuenta_en_glpi_no_hay_medios_que_atribuir(): void
    {
        // Sin cuenta en GLPI no hay "itens" atribuidos: el listado no puede
        // aparecer, porque un medio sin cuenta que lo declare no significa nada.
        $panel = $this->panel($this->ficha($this->gestor()), 'panel-termos');

        $this->assertStringContainsString('Sem conta em GLPI', $panel);
    }

    public function test_la_ficha_cartorial_ocupa_la_fila_entera_sin_identificacion(): void
    {
        // La pestaña Cartorial ya no lleva Identificação ni los medios de
        // GLPI: la ficha ocupa su fila entera, y en Termos los medios van
        // en su card junto a los termos de entrega vinculados.
        $html = $this->ficha($this->gestor());
        $panel = $this->panel($html, 'panel-cartorial');
        $panelTermos = $this->panel($html, 'panel-termos');

        $glpi = $this->panelDeTitulo($panelTermos, 'Meios no GLPI');

        $this->assertNotNull($glpi);
        $this->assertNull($this->panelDeTitulo($panel, 'Identificação'));
        $this->assertNull($this->panelDeTitulo($panel, 'Conta em Adagio'));
        $this->assertNull($this->panelDeTitulo($panel, 'Meios no GLPI'));
        $this->assertStringNotContainsString('Conta em GLPI', $panelTermos);

        $this->assertStringContainsString('lg:grid-cols-2', $panelTermos);
        $this->assertGreaterThanOrEqual(1, substr_count($panel, 'lg:col-span-12'));
    }

    public function test_la_pestana_cartorial_ya_no_muestra_identificacion(): void
    {
        $panel = $this->panel($this->ficha($this->gestor()), 'panel-cartorial');

        $this->assertStringNotContainsString('Identificação', $panel);
    }

    public function test_la_ficha_del_cartorial_se_carga_al_activar_la_pestana(): void
    {
        $this->adagio();
        $this->propietarioAdagio = $this->propietarioAdagioCompleto();
        $gestor = $this->gestor();

        $html = $this->ficha($gestor);
        $panel = $this->panel($html, 'panel-cartorial');

        // La ficha no viene en el HTML: se pide al activar la pestaña, así
        // que la página carga sin consultar a Adagio.
        $this->assertStringContainsString('cargarFichaCartorial', $panel);
        $this->assertStringContainsString('datos.empresa', $panel);
        $this->assertStringContainsString('grid-cols-3', $panel);
        $urlConsulta = str_replace('/', '\\/', route('gestor-users.cartorial-ficha', $gestor));
        $this->assertStringContainsString($urlConsulta, $html);
        $this->assertStringNotContainsString('Ana Silva Souza', $html);
        $this->assertStringNotContainsString('Conta em Adagio', $html);
    }

    public function test_el_endpoint_de_ficha_devuelve_los_datos_de_adagio(): void
    {
        $this->adagio();
        $this->propietarioAdagio = $this->propietarioAdagioCompleto();

        $datos = $this->get(route('gestor-users.cartorial-ficha', $this->gestor()))
            ->assertOk()
            ->json();

        // Cabecera: iniciales, nombre, función sin espacios finales y desde.
        $this->assertSame('AS', $datos['iniciais'] ?? null);
        $this->assertSame('Ana Silva Souza', $datos['nome'] ?? null);
        $this->assertSame('Analista', $datos['funcao'] ?? null);
        // El nombre de la empresa se deriva del CNPJ del cartorial.
        $this->assertSame('KLIOS TRATAMENTO DE DADOS E GESTAO EM TRANSPORTES LTDA', $datos['empresa'] ?? null);
        $this->assertSame('15/01/2026', $datos['desde'] ?? null);
        $this->assertTrue($datos['cadastro_ativo'] ?? null);

        // Columnas: personales, de contacto y de vínculo, con fechas en d/m/Y
        // y los códigos traducidos (3 = CLT, 11 = MT).
        $this->assertSame('Ana Souza', $datos['columnas'][0]['filas'][0]['valor'] ?? null);
        $this->assertSame('123.456.789-09', $datos['columnas'][0]['filas'][1]['valor'] ?? null);
        $this->assertSame('20/05/1990', $datos['columnas'][0]['filas'][3]['valor'] ?? null);
        $this->assertSame('CLT', $datos['columnas'][2]['filas'][2]['valor'] ?? null);
        $this->assertSame('MT', $datos['columnas'][2]['filas'][4]['valor'] ?? null);

        // Pie con id y fechas de alta y actualización.
        $this->assertSame('Cartorial nº 58361 · criado em 15/01/2026 10:30 · atualizado em 01/06/2026 09:05', $datos['pie'] ?? null);
    }

    public function test_sin_cartorial_el_endpoint_lo_indica(): void
    {
        $this->adagio();
        $this->propietarioAdagio = [
            'id' => 15040,
            'nome' => 'ANA SILVA',
            'documento' => '12345678909',
            'email' => 'ana.silva@klios.com.br',
            'deleted_at' => null,
            'cartorial' => null,
        ];

        $this->get(route('gestor-users.cartorial-ficha', $this->gestor()))
            ->assertOk()
            ->assertJsonPath('sem_cartorial', true);
    }

    public function test_campos_sin_valor_no_se_devuelven_y_el_cero_se_conserva(): void
    {
        $this->adagio();
        $this->propietarioAdagio = $this->propietarioAdagioCompleto([
            'nome_social' => null,
            'rg_condutor' => '   ',
            'celular' => null,
            'telefone' => '',
            'email_empresarial' => null,
            'codigo' => null,
            'departamento' => 0,
        ]);

        $datos = $this->get(route('gestor-users.cartorial-ficha', $this->gestor()))
            ->assertOk()
            ->json();

        $titulos = array_column($datos['columnas'] ?? [], 'titulo');
        $etiquetas = array_merge(...array_map(fn (array $c): array => array_column($c['filas'], 'etiqueta'), $datos['columnas'] ?? []));

        // Filas sin valor no vienen, y la columna Contato queda vacía y se omite.
        $this->assertNotContains('Nome social', $etiquetas);
        $this->assertNotContains('Contato', $titulos);

        // El 0 sí es un valor: el departamento se devuelve como 0.
        $this->assertContains('0', array_column($datos['columnas'][1]['filas'] ?? [], 'valor'));
    }

    public function test_error_de_adagio_el_endpoint_devuelve_aviso(): void
    {
        $this->adagio();
        $this->adagioPropietarioFalla = true;
        $gestor = $this->gestor();

        // La ficha abre igual (200): el aviso viene en el JSON de la ficha.
        $this->ficha($gestor);

        $this->get(route('gestor-users.cartorial-ficha', $gestor))
            ->assertOk()
            ->assertJsonPath('aviso', 'Não foi possível consultar o cartorial no Adagio.');
    }

    public function test_timeout_de_adagio_el_endpoint_devuelve_aviso(): void
    {
        $this->adagio();
        $this->adagioPropietarioTimeout = true;

        $this->get(route('gestor-users.cartorial-ficha', $this->gestor()))
            ->assertOk()
            ->assertJsonPath('aviso', 'Não foi possível consultar o cartorial no Adagio.');
    }

    public function test_afastamento_solo_es_visible_entre_inicio_y_fin_inclusive(): void
    {
        $this->adagio();
        $this->propietarioAdagio = $this->propietarioAdagioCompleto([
            'colaborador_afastamento_data_inicial' => '2026-06-10',
            'colaborador_afastamento_data_final' => '2026-06-20',
        ]);

        $gestor = $this->gestor();

        foreach ([
            ['2026-06-09', false],
            ['2026-06-10', true],
            ['2026-06-15', true],
            ['2026-06-20', true],
            ['2026-06-21', false],
        ] as [$hoy, $visible]) {
            $this->travelTo($hoy.' 12:00:00');

            $datos = $this->get(route('gestor-users.cartorial-ficha', $gestor))->assertOk()->json();

            if ($visible) {
                $this->assertSame('Afastado 10/06 a 20/06/2026', $datos['afastamento'] ?? null, "El {$hoy} debería mostrar el afastamento.");
            } else {
                $this->assertEmpty($datos['afastamento'] ?? null, "El {$hoy} no debería mostrar el afastamento.");
            }
        }

        $this->travelBack();
    }

    public function test_conta_excluida_y_cadastro_inativo_vienen_en_la_ficha(): void
    {
        $this->adagio();
        $propietario = $this->propietarioAdagioCompleto(['status' => false]);
        $propietario['deleted_at'] = '2026-01-01 00:00:00';
        $this->propietarioAdagio = $propietario;

        $datos = $this->get(route('gestor-users.cartorial-ficha', $this->gestor()))
            ->assertOk()
            ->json();

        $this->assertFalse($datos['cadastro_ativo'] ?? null);
        $this->assertTrue($datos['conta_excluida'] ?? null);
    }

    public function test_el_panel_de_termos_no_muestra_login_ni_id_externo_de_glpi(): void
    {
        // La card de Termos muestra los medios, no las credenciales de la
        // cuenta de GLPI: ni el login ni el id externo llegan a esa pestaña.
        $gestor = $this->gestor();
        $cuenta = $this->cuentaGlpi($gestor);

        $panel = $this->panel($this->ficha($gestor), 'panel-termos');

        $this->assertStringContainsString('Meios no GLPI', $panel);
        $this->assertStringNotContainsString('Login', $panel);
        $this->assertStringNotContainsString('ID externo', $panel);
        $this->assertStringNotContainsString((string) $cuenta->credencial_usuario, $panel);
        $this->assertStringNotContainsString((string) $cuenta->external_account_id, $panel);
    }

    public function test_sin_cuenta_en_glpi_se_lo_dice_en_lugar_de_dejar_huecos(): void
    {
        $html = $this->ficha($this->gestor());

        $this->assertStringContainsString('Meios no GLPI', $html);
        $this->assertStringContainsString('Sem conta em GLPI', $html);
    }
}
