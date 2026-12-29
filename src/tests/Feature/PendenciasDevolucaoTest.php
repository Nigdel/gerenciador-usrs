<?php

namespace Tests\Feature;

use App\Enums\TermoEstado;
use App\Enums\TermoTipo;
use App\Models\GestorUser;
use App\Models\PendenciaDevolucao;
use App\Models\Subsystem;
use App\Models\Termo;
use App\Models\User;
use App\Models\UserSubsystemAccount;
use App\Services\Termos\PendenciasDevolucaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Pendencias de devolução: el cruce GLPI + termos locales + cartorial.
 *
 * Los documentos del cartorial no identifican el medio (solo su tipo), así
 * que nunca cierran una pendencia: o se adjuntan a la entrada que ya
 * existe, o quedan marcados para que DP revise el pareo abriendo los
 * documentos.
 */
class PendenciasDevolucaoTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $equiposGlpi = [];

    /** @var list<array<string, mixed>> */
    private array $documentosAdagio = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->fakeExternos();
    }

    private function fakeExternos(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $url = $request->url();

            if (str_contains($url, 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if (str_contains($url, '/initSession')) {
                return Http::response(['session_token' => 'session-token']);
            }

            if (str_contains($url, '/listSearchOptions/')) {
                return Http::response([
                    '1' => ['name' => 'Nome', 'table' => 't', 'field' => 'name', 'linkfield' => 'name'],
                    '2' => ['name' => 'ID', 'table' => 't', 'field' => 'id', 'linkfield' => 'id'],
                    '24' => ['name' => 'Técnico', 'table' => 'glpi_users', 'field' => 'users_id_tech', 'linkfield' => 'users_id_tech'],
                    '70' => ['name' => 'Usuário', 'table' => 'glpi_users', 'field' => 'users_id', 'linkfield' => 'users_id'],
                ]);
            }

            if (preg_match('#/search/(\w+)#', $url, $coincidencias)) {
                $tipo = $coincidencias[1];
                $data = [];

                foreach ($this->equiposGlpi as $equipo) {
                    if ($equipo['tipo'] === $tipo) {
                        $data[(string) $equipo['id']] = ['2' => (string) $equipo['id']];
                    }
                }

                return Http::response(['totalcount' => count($data), 'count' => count($data), 'data' => $data]);
            }

            if (preg_match('#/(Computer|Phone|Monitor|Printer|Peripheral)/(\d+)#', $url, $coincidencias)) {
                foreach ($this->equiposGlpi as $equipo) {
                    if ($equipo['tipo'] === $coincidencias[1] && (string) $equipo['id'] === $coincidencias[2]) {
                        return Http::response($equipo);
                    }
                }

                return Http::response([], 404);
            }

            if ($request->method() === 'GET' && str_contains($url, '/documentos')) {
                return Http::response(['arquivos' => $this->documentosAdagio]);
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
        ]);
    }

    private function cuentaGlpi(GestorUser $gestor): UserSubsystemAccount
    {
        $subsystem = Subsystem::create([
            'nombre' => 'GLPI', 'slug' => 'glpi', 'api_url' => 'https://glpi.test/apirest.php',
            'api_config' => ['token' => 't', 'headers' => ['App-Token' => 'a']], 'activo' => true,
        ]);

        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id, 'subsystem_id' => $subsystem->id,
            'credencial_usuario' => 'ana.silva', 'external_account_id' => '621', 'estado' => 'activo',
            'configuracion_adicional' => ['medios' => []],
            'meta' => ['id' => 621],
        ]);
    }

    private function cuentaAdagio(GestorUser $gestor, ?array $configuracionAdicional = ['id_cartorial_dado' => '501'], ?array $meta = null): UserSubsystemAccount
    {
        $subsystem = Subsystem::create([
            'nombre' => 'Adagio', 'slug' => 'adagio', 'api_url' => 'https://adagio.test/api',
            'api_config' => ['email' => 'a@b.com', 'password' => 'secret'], 'activo' => true, 'es_proveedor_identidad' => true,
        ]);

        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestor->id, 'subsystem_id' => $subsystem->id,
            'credencial_usuario' => 'ana@klios.com.br', 'external_account_id' => '77', 'estado' => 'activo',
            'configuracion_adicional' => $configuracionAdicional,
            'meta' => $meta,
        ]);
    }

    private function documentoCartorial(int $id, int $tipo): array
    {
        return [
            'id' => $id,
            'url' => 'https://adagio.test/doc/'.$id,
            'pivot' => ['arquivo_type' => $tipo, 'data_vencimento' => null, 'aprovado' => 1],
        ];
    }

    private function termoLocal(GestorUser $gestor, UserSubsystemAccount $cuentaGlpi, array $datos): Termo
    {
        return Termo::create(array_merge([
            'gestor_user_id' => $gestor->id,
            'user_subsystem_account_id' => $cuentaGlpi->id,
            'item_type' => 'Computer',
            'item_id' => 91,
            'item_name' => 'Notebook Dell',
            'item_serial' => 'DL91',
            'tipo' => TermoTipo::Entrega,
            'estado' => TermoEstado::Firmado,
            'datos' => [],
            'pdf_generado' => 'termos/x.pdf',
            'pdf_firmado' => 'termos/firmado.pdf',
            'generado_at' => now(),
            'firmado_at' => now(),
        ], $datos));
    }

    public function test_glpi_con_notebook_y_cartorial_con_celular_genera_dos_pendencias(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        // En GLPI solo el notebook; en el cartorial, entrega de notebook
        // y de celular. Ningún termo local registrado.
        $this->equiposGlpi = [[
            'tipo' => 'Computer', 'id' => 91, 'name' => 'Notebook Dell', 'serial' => 'DL91',
            'users_id' => '621', 'is_deleted' => 0,
        ]];
        $this->documentosAdagio = [
            $this->documentoCartorial(1, 98),
            $this->documentoCartorial(2, 96),
        ];

        $resultado = app(PendenciasDevolucaoService::class)->generarPendencias($gestor->id);

        $this->assertCount(2, $resultado['pendencias']);

        $porClave = collect($resultado['pendencias'])->keyBy('clave');

        // El notebook de GLPI: pendencia de devolução, con el documento de
        // entrega del cartorial ya adjunto.
        $notebook = $porClave['Computer:91'];
        $this->assertSame('criar_devolucao', $notebook['accion']);
        $this->assertSame('Notebook Dell', $notebook['nombre']);
        $this->assertSame('DL91', $notebook['serial']);
        $this->assertContains('GLPI', $notebook['fuentes']);
        $this->assertContains('Cartorial', $notebook['fuentes']);
        $this->assertCount(1, $notebook['documentos_cartorial']);
        $this->assertSame('entrega', $notebook['documentos_cartorial'][0]['papel']);

        // El celular solo está en el cartorial: segunda pendencia.
        $celular = $porClave->firstWhere('item_type', 'Phone');
        $this->assertNotNull($celular);
        $this->assertSame('criar_devolucao', $celular['accion']);
        $this->assertNull($celular['item_id']);
        $this->assertSame('TERMOS DE ENTREGA CELULAR', $celular['nombre']);
    }

    public function test_las_entregas_vinculadas_siguen_el_pareo_de_las_pendencias(): void
    {
        $gestor = $this->gestor();
        $cuentaGlpi = $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        $this->equiposGlpi = [
            ['tipo' => 'Computer', 'id' => 91, 'name' => 'Notebook Dell', 'serial' => 'DL91', 'users_id' => '621', 'is_deleted' => 0],
            ['tipo' => 'Phone', 'id' => 92, 'name' => 'Celular X', 'serial' => 'PX92', 'users_id' => '621', 'is_deleted' => 0],
            ['tipo' => 'Monitor', 'id' => 93, 'name' => 'Monitor Y', 'serial' => 'MY93', 'users_id' => '621', 'is_deleted' => 0],
        ];

        // Notebook: entrega local firmada. Celular: entrega local aún no
        // firmada, que no cuenta como vínculo local.
        $this->termoLocal($gestor, $cuentaGlpi, []);
        $this->termoLocal($gestor, $cuentaGlpi, [
            'item_type' => 'Phone',
            'item_id' => 92,
            'item_name' => 'Celular X',
            'item_serial' => 'PX92',
            'estado' => TermoEstado::Enviado,
            'pdf_firmado' => null,
            'firmado_at' => null,
        ]);

        $this->documentosAdagio = [
            // Representa la entrega firmada del notebook: no duplica.
            $this->documentoCartorial(1, 98),
            // Entrega del celular en el cartorial: vínculo solo cartorial.
            $this->documentoCartorial(2, 96),
            // Segunda entrega de notebook en el cartorial: sobra.
            $this->documentoCartorial(3, 98),
            // Devolução en el cartorial: no es una entrega vinculada.
            $this->documentoCartorial(4, 765),
        ];

        $resultado = app(PendenciasDevolucaoService::class)->entregasVinculadas($gestor->id);

        $this->assertSame([], $resultado['avisos']);
        $porClave = collect($resultado['entregas'])->keyBy('clave');

        // El monitor está en GLPI pero sin entrega en ninguna fuente.
        $this->assertCount(3, $resultado['entregas']);
        $this->assertArrayNotHasKey('Monitor:93', $porClave->all());

        // La máscara de presencia: el notebook está en los tres lugares
        // (medio en GLPI, termo local firmado y documento en el cartorial,
        // aunque este último esté representado por el local).
        $notebook = $porClave['Computer:91'];
        $this->assertTrue($notebook['glpi']);
        $this->assertTrue($notebook['local']);
        $this->assertTrue($notebook['cartorial']);
        $this->assertSame('firmado', $notebook['estado']);
        $this->assertSame('Assinado', $notebook['estado_etiqueta']);
        $this->assertCount(1, $notebook['documentos_cartorial']);
        $this->assertSame(98, $notebook['documentos_cartorial'][0]['tipo']);
        $this->assertSame(1, $notebook['documentos_cartorial'][0]['id']);

        $celular = $porClave['Phone:92'];
        $this->assertTrue($celular['glpi']);
        $this->assertFalse($celular['local']);
        $this->assertTrue($celular['cartorial']);
        $this->assertCount(1, $celular['documentos_cartorial']);
        $this->assertSame(96, $celular['documentos_cartorial'][0]['tipo']);

        $suelto = $porClave['cartorial:98:3'];
        $this->assertFalse($suelto['glpi']);
        $this->assertFalse($suelto['local']);
        $this->assertTrue($suelto['cartorial']);
        $this->assertNull($suelto['item_id']);
        $this->assertCount(1, $suelto['documentos_cartorial']);
        $this->assertSame(3, $suelto['documentos_cartorial'][0]['id']);

        // El endpoint de la card responde lo mismo, también para `dp`.
        $this->actingAs(User::factory()->dp()->create());

        $this->getJson(route('gestor-users.termos.entregas-vinculadas', $gestor))
            ->assertOk()
            ->assertJsonCount(3, 'entregas')
            ->assertJsonPath('entregas.0.clave', 'Phone:92')
            ->assertJsonPath('avisos', []);
    }

    public function test_un_medio_sin_entrega_firmada_ni_cartorial_puede_desasignarse(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        $this->equiposGlpi = [[
            'tipo' => 'Computer', 'id' => 91, 'name' => 'Notebook Dell', 'serial' => 'DL91',
            'users_id' => '621', 'is_deleted' => 0,
        ]];

        $estado = app(PendenciasDevolucaoService::class)->estadoEntregaMedio($gestor->id, 'Computer', '91');

        $this->assertFalse($estado['vinculada']);
        $this->assertTrue($estado['puede_desasignar']);
        $this->assertSame('desasignar', $estado['accion']);
    }

    public function test_un_medio_con_entrega_firmada_y_sin_devolucion_no_puede_desasignarse(): void
    {
        $gestor = $this->gestor();
        $cuentaGlpi = $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        $this->equiposGlpi = [[
            'tipo' => 'Computer', 'id' => 91, 'name' => 'Notebook Dell', 'serial' => 'DL91',
            'users_id' => '621', 'is_deleted' => 0,
        ]];
        $this->termoLocal($gestor, $cuentaGlpi, []);

        $estado = app(PendenciasDevolucaoService::class)->estadoEntregaMedio($gestor->id, 'Computer', '91');

        $this->assertTrue($estado['vinculada']);
        $this->assertTrue($estado['entrega_local']);
        $this->assertFalse($estado['puede_desasignar']);
        $this->assertSame('criar_devolucao', $estado['accion']);

        // Firmada también la devolução, ya puede desasignarse.
        $this->termoLocal($gestor, $cuentaGlpi, [
            'tipo' => TermoTipo::Devolucion,
            'pdf_firmado' => 'termos/devolucao.pdf',
        ]);

        $estado = app(PendenciasDevolucaoService::class)->estadoEntregaMedio($gestor->id, 'Computer', '91');

        $this->assertTrue($estado['devolucao_firmada']);
        $this->assertTrue($estado['puede_desasignar']);
    }

    public function test_un_medio_solo_en_el_cartorial_tampoco_puede_desasignarse(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        $this->equiposGlpi = [[
            'tipo' => 'Computer', 'id' => 91, 'name' => 'Notebook Dell', 'serial' => 'DL91',
            'users_id' => '621', 'is_deleted' => 0,
        ]];
        $this->documentosAdagio = [$this->documentoCartorial(1, 98)];

        $estado = app(PendenciasDevolucaoService::class)->estadoEntregaMedio($gestor->id, 'Computer', '91');

        $this->assertTrue($estado['vinculada']);
        $this->assertTrue($estado['entrega_cartorial']);
        $this->assertFalse($estado['puede_desasignar']);
        $this->assertSame('criar_devolucao', $estado['accion']);
    }

    public function test_sin_medios_en_glpi_pero_con_entrega_y_devolucao_en_cartorial_queda_para_revisar(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        $this->equiposGlpi = [];
        $this->documentosAdagio = [
            $this->documentoCartorial(1, 98),
            $this->documentoCartorial(2, 765),
        ];

        $resultado = app(PendenciasDevolucaoService::class)->generarPendencias($gestor->id);

        $this->assertCount(1, $resultado['pendencias']);

        $pendencia = $resultado['pendencias'][0];
        $this->assertSame('revisar_pareo', $pendencia['accion']);
        $this->assertSame('Computer', $pendencia['item_type']);
        $this->assertCount(2, $pendencia['documentos_cartorial']);
        $this->assertSame(
            ['entrega', 'devolucao'],
            array_column($pendencia['documentos_cartorial'], 'papel'),
        );
    }

    public function test_un_medio_con_devolucao_firmada_no_genera_pendencia(): void
    {
        $gestor = $this->gestor();
        $cuentaGlpi = $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        $this->equiposGlpi = [[
            'tipo' => 'Computer', 'id' => 91, 'name' => 'Notebook Dell', 'serial' => 'DL91',
            'users_id' => '621', 'is_deleted' => 0,
        ]];
        $this->documentosAdagio = [
            $this->documentoCartorial(1, 98),
            $this->documentoCartorial(2, 765),
        ];

        $this->termoLocal($gestor, $cuentaGlpi, []);
        $this->termoLocal($gestor, $cuentaGlpi, [
            'tipo' => TermoTipo::Devolucion,
            'pdf_firmado' => 'termos/devolucao.pdf',
        ]);

        $resultado = app(PendenciasDevolucaoService::class)->generarPendencias($gestor->id);

        $this->assertSame([], $resultado['pendencias']);
    }

    public function test_el_id_solo_en_meta_tambien_se_consulta_en_el_cartorial(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        // Sin id en la configuración, solo en el meta legado: la devolução
        // (tipo 765) del cartorial debe aparecer igualmente como pareo a
        // revisar, no perderse por no haber mirado el cartorial.
        $this->cuentaAdagio($gestor, configuracionAdicional: ['tem_cartorial' => true], meta: ['id_cartorial_dado' => '501']);

        $this->equiposGlpi = [];
        $this->documentosAdagio = [
            $this->documentoCartorial(1, 98),
            $this->documentoCartorial(2, 765),
        ];

        $resultado = app(PendenciasDevolucaoService::class)->generarPendencias($gestor->id);

        $this->assertCount(1, $resultado['pendencias']);
        $this->assertSame('revisar_pareo', $resultado['pendencias'][0]['accion']);
    }

    public function test_dar_por_revisado_saca_la_pendencia_y_no_vuelve_hasta_que_cambian_los_documentos(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        $this->equiposGlpi = [];
        $this->documentosAdagio = [
            $this->documentoCartorial(1, 98),
            $this->documentoCartorial(2, 765),
        ];

        $item = app(PendenciasDevolucaoService::class)->generarPendencias($gestor->id)['pendencias'][0];
        $this->assertSame('revisar_pareo', $item['accion']);

        // El auditor ve a lista pero no puede darla por revisada.
        $this->actingAs(User::factory()->auditor()->create());
        $this->postJson(route('gestor-users.termos.pendencias-devolucao.revisar', $gestor), [
            'clave' => $item['clave'],
            'firma_documentos' => $item['documentos_firma'],
            'accion' => $item['accion'],
        ])->assertForbidden();

        $this->actingAs(User::factory()->dp()->create());

        $this->postJson(route('gestor-users.termos.pendencias-devolucao.revisar', $gestor), [
            'clave' => $item['clave'],
            'firma_documentos' => $item['documentos_firma'],
            'accion' => $item['accion'],
        ])->assertOk()->assertJsonCount(0, 'pendencias');

        $this->assertDatabaseHas('pendencia_devolucao_revisions', [
            'gestor_user_id' => $gestor->id,
            'clave' => $item['clave'],
            'firma_documentos' => $item['documentos_firma'],
        ]);

        // Sigue fuera en la siguiente generación…
        $this->assertSame([], app(PendenciasDevolucaoService::class)->generarPendencias($gestor->id)['pendencias']);

        // …hasta que aparece otra entrega en el cartorial.
        $this->documentosAdagio[] = $this->documentoCartorial(3, 98);
        $this->assertCount(1, app(PendenciasDevolucaoService::class)->generarPendencias($gestor->id)['pendencias']);
    }

    public function test_la_ficha_trae_el_modal_con_devolucao_preseleccionada_y_boton_de_revision(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        $this->actingAs(User::factory()->dp()->create());

        $this->get(route('gestor-users.show', $gestor).'?tab=termos')
            ->assertOk()
            ->assertSee("abrirTermo(item.item_type, item.item_id, 'devolucion')", false)
            ->assertSee('Dar por revisado');
    }

    public function test_generar_y_guardar_adiciona_sin_duplicar_y_elimina_lo_que_desaparece(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);
        $actor = User::factory()->dp()->create();

        $this->equiposGlpi = [[
            'tipo' => 'Computer', 'id' => 91, 'name' => 'Notebook Dell', 'serial' => 'DL91',
            'users_id' => '621', 'is_deleted' => 0,
        ]];
        $this->documentosAdagio = [
            $this->documentoCartorial(1, 98),
            $this->documentoCartorial(2, 96),
        ];

        $primera = app(PendenciasDevolucaoService::class)->generarYGuardar($gestor->id, $actor);
        $this->assertSame(2, $primera['agregadas']);
        $this->assertSame(0, $primera['eliminadas']);
        $this->assertCount(2, $primera['pendencias']);
        $this->assertDatabaseHas('pendencias_devolucao', [
            'gestor_user_id' => $gestor->id,
            'clave' => 'Computer:91',
            'estado' => 'pendiente',
            'origen' => 'generada',
            'solicitada_por' => $actor->id,
        ]);

        // Generar de nuevo no duplica lo que ya está abierto.
        $segunda = app(PendenciasDevolucaoService::class)->generarYGuardar($gestor->id, $actor);
        $this->assertSame(0, $segunda['agregadas']);
        $this->assertSame(2, PendenciaDevolucao::query()->where('gestor_user_id', $gestor->id)->count());

        // Una manual no se auto-elimina al regenerar.
        $manual = app(PendenciasDevolucaoService::class)->adicionarManual($gestor->id, [
            'nombre' => 'Telefone antigo',
            'accion' => 'criar_devolucao',
        ], $actor);

        // El notebook ya no está en GLPI (ni su entrega tenía termo local):
        // su fila generada pasa a eliminada; la manual sigue pendiente.
        $this->equiposGlpi = [];
        Cache::flush();

        $tercera = app(PendenciasDevolucaoService::class)->generarYGuardar($gestor->id, $actor);

        $this->assertSame('eliminada', PendenciaDevolucao::query()
            ->where('gestor_user_id', $gestor->id)->where('clave', 'Computer:91')->firstOrFail()->estado);
        $this->assertSame('pendiente', $manual->fresh()->estado);
        $this->assertGreaterThanOrEqual(1, $tercera['eliminadas']);
    }

    public function test_manual_resolver_y_quitar_quedan_en_el_historial(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);
        $actor = User::factory()->dp()->create();
        $servicio = app(PendenciasDevolucaoService::class);

        $primera = $servicio->adicionarManual($gestor->id, [
            'nombre' => 'Telefone antigo',
            'item_type' => 'Phone',
            'item_id' => '55',
            'accion' => 'criar_devolucao',
        ], $actor);
        $segunda = $servicio->adicionarManual($gestor->id, [
            'nombre' => 'Monitor antigo',
            'item_type' => 'Monitor',
            'item_id' => '56',
            'accion' => 'criar_devolucao',
        ], $actor);

        // La misma clave abierta no se duplica a mano.
        try {
            $servicio->adicionarManual($gestor->id, [
                'nombre' => 'Telefone antigo',
                'item_type' => 'Phone',
                'item_id' => '55',
                'accion' => 'criar_devolucao',
            ], $actor);
            $this->fail('Se esperaba la validación de duplicado.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('item_id', $exception->errors());
        }

        $servicio->resolverPendencia($primera->id, $gestor->id, $actor, 'Equipamento já devolvido.');
        $servicio->quitarPendencia($segunda->id, $gestor->id, $actor);

        $this->assertSame('resuelta', $primera->fresh()->estado);
        $this->assertSame($actor->id, $primera->fresh()->cerrada_por);
        $this->assertSame('eliminada', $segunda->fresh()->estado);

        $historial = $servicio->listarPersistidas($gestor->id, incluirCerradas: true);
        $this->assertCount(2, $historial['pendencias']);
        $this->assertSame([], $servicio->listarPersistidas($gestor->id)['pendencias']);
    }

    public function test_una_entrega_sin_firmar_no_crea_pendencia_pero_el_medio_en_glpi_si(): void
    {
        $gestor = $this->gestor();
        $cuentaGlpi = $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        // Entrega apenas enviada (não assinada) e nenhum meio no GLPI:
        // não é constância de entrega, logo não há pendência.
        $this->termoLocal($gestor, $cuentaGlpi, [
            'item_type' => 'Monitor',
            'item_id' => 222,
            'item_name' => '24B1W1G5',
            'item_serial' => 'PUINCXA002427',
            'estado' => TermoEstado::Enviado,
            'pdf_firmado' => null,
        ]);

        $this->equiposGlpi = [];
        $this->documentosAdagio = [];

        $servicio = app(PendenciasDevolucaoService::class);
        $this->assertSame([], $servicio->generarPendencias($gestor->id)['pendencias']);

        // O mesmo meio atribuído no GLPI sí gera pendência (a fonte é o
        // GLPI, não o termo sem firma).
        $this->equiposGlpi = [[
            'tipo' => 'Computer', 'id' => 91, 'name' => 'Notebook Dell', 'serial' => 'DL91',
            'users_id' => '621', 'is_deleted' => 0,
        ]];
        Cache::flush();

        $pendencias = $servicio->generarPendencias($gestor->id)['pendencias'];
        $this->assertCount(1, $pendencias);
        $this->assertSame('Computer:91', $pendencias[0]['clave']);
    }

    public function test_el_endpoint_exige_ver_termos_y_devuelve_las_pendencias(): void
    {
        $gestor = $this->gestor();
        $this->cuentaGlpi($gestor);
        $this->cuentaAdagio($gestor);

        $this->equiposGlpi = [[
            'tipo' => 'Computer', 'id' => 91, 'name' => 'Notebook Dell', 'serial' => 'DL91',
            'users_id' => '621', 'is_deleted' => 0,
        ]];
        $this->documentosAdagio = [
            $this->documentoCartorial(1, 98),
        ];

        // DP lo puede generar; un usuario sin viewTermos no existe en los
        // roles actuales, así que se comprueba el camino feliz con dp.
        $this->actingAs(User::factory()->dp()->create());

        $this->postJson(route('gestor-users.termos.pendencias-devolucao.generar', $gestor))
            ->assertOk()
            ->assertJsonPath('agregadas', 1);

        $this->getJson(route('gestor-users.termos.pendencias-devolucao', $gestor))
            ->assertOk()
            ->assertJsonPath('gestor_id', $gestor->id)
            ->assertJsonCount(1, 'pendencias')
            ->assertJsonPath('pendencias.0.clave', 'Computer:91')
            ->assertJsonPath('pendencias.0.accion', 'criar_devolucao');
    }
}
