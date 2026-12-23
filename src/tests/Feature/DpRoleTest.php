<?php

namespace Tests\Feature;

use App\Enums\ApiAbility;
use App\Enums\CartorialDocumentoEstado;
use App\Enums\GestorUserStatus;
use App\Enums\MotivoSuspensionGestor;
use App\Enums\OperationStatus;
use App\Enums\OperationType;
use App\Enums\TermoEstado;
use App\Enums\TermoTipo;
use App\Models\AuditLog;
use App\Models\CartorialDocumento;
use App\Models\GestorUser;
use App\Models\PendenciaDevolucao;
use App\Models\ProvisioningOperation;
use App\Models\Subsystem;
use App\Models\Termo;
use App\Models\User;
use App\Models\UserSubsystemAccount;
use App\Services\AuditService;
use App\Services\Subsystems\EmailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Rol `dp` (Departamento Pessoal): solo la parte cartorial y los termos de
 * cada gestor, más suspenderlo. Todo lo demás —subsistemas, cuentas,
 * operaciones, usuarios de la aplicación, contraseñas, altas,
 * bajas, reactivar, anular termos y la API— le devuelve 403 en el servidor,
 * no solo se le oculta en la interfaz.
 */
class DpRoleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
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

    private function subsystem(string $slug, string $nombre): Subsystem
    {
        return Subsystem::create([
            'nombre' => $nombre,
            'slug' => $slug,
            'api_url' => 'https://'.$slug.'.test',
            'api_config' => ['email' => 'a@b.com', 'password' => 'secret'],
            'activo' => true,
        ]);
    }

    private function cuenta(
        GestorUser $gestorUser,
        Subsystem $subsystem,
        string $credencial = 'ana.silva',
        ?string $externalId = 'ext-1',
        ?array $configuracionAdicional = null,
    ): UserSubsystemAccount {
        return UserSubsystemAccount::create([
            'gestor_user_id' => $gestorUser->id,
            'subsystem_id' => $subsystem->id,
            'credencial_usuario' => $credencial,
            'external_account_id' => $externalId,
            'estado' => 'activo',
            'configuracion_adicional' => $configuracionAdicional,
        ]);
    }

    private function fakeAdagio(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token']);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), '/documentos')) {
                return Http::response(['arquivos' => []]);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return Http::response(['usuario' => []]);
            }

            return Http::response([], 404);
        });
    }

    public function test_dp_tras_login_va_a_su_panel(): void
    {
        $dp = User::factory()->dp()->create();

        $this->post('/login', [
            'email' => $dp->email,
            'password' => 'password',
        ])->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($dp);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Painel do Departamento Pessoal');
    }

    public function test_dp_puede_listar_y_ver_la_ficha_reducida_sin_datos_de_sistemas(): void
    {
        $gestor = $this->gestor();
        $adagio = $this->subsystem('adagio', 'Adagio');
        $glpi = $this->subsystem('glpi', 'GLPI');
        $this->cuenta($gestor, $adagio, 'ana.adagio-secreta', 'adagio-501', ['id_cartorial_dado' => '501']);
        $this->cuenta($gestor, $glpi, 'ana.glpi-secreta', 'glpi-999');

        $dp = User::factory()->dp()->create();
        $this->actingAs($dp);

        $this->get(route('gestor-users.index'))
            ->assertOk()
            ->assertSee('Ana Silva')
            ->assertDontSee('id="filtro-subsistema"', false)
            ->assertDontSee('ana.glpi-secreta')
            ->assertDontSee('glpi-999');

        $this->get(route('gestor-users.index', ['q' => 'Ana']))
            ->assertOk()
            ->assertSee('Ana Silva');

        // La ficha reducida: datos básicos y las pestañas Cartorial y
        // Termos. Ni la pestaña General ni los datos de cuentas (credencial,
        // ID externo), operaciones o histórico llegan a la vista.
        $this->get(route('gestor-users.show', $gestor))
            ->assertOk()
            ->assertSee('Ana Silva')
            ->assertSee('ana.silva')
            ->assertSee('Cartorial')
            ->assertSee('Termos')
            ->assertSee('Enviar documento')
            ->assertDontSee('id="panel-general"', false)
            ->assertDontSee('id="tab-general"', false)
            ->assertDontSee('Contas em subsistemas')
            ->assertDontSee('ana.adagio-secreta')
            ->assertDontSee('ana.glpi-secreta')
            ->assertDontSee('adagio-501')
            ->assertDontSee('glpi-999');

        $this->fakeAdagio();

        $this->get(route('gestor-users.cartorial-documentos', $gestor))
            ->assertOk()
            ->assertJsonPath('documentos', [])
            ->assertJsonPath('envios', []);

        $this->get(route('gestor-users.cartorial-ficha', $gestor))->assertOk();

        // El polling de operaciones es de la ficha completa: 403 aunque la
        // operación no exista, porque la autorización va antes.
        $this->get(route('gestor-users.operaciones.show', [$gestor, 'uuid-inexistente']))
            ->assertForbidden();
    }

    public function test_dp_recibe_403_en_todo_lo_no_permitido(): void
    {
        $gestor = $this->gestor();
        $glpi = $this->subsystem('glpi', 'GLPI');
        $chatwoot = $this->subsystem('chatwoot', 'Chatwoot');
        $cuenta = $this->cuenta($gestor, $glpi, 'ana.glpi-secreta', 'glpi-999');

        $dp = User::factory()->dp()->create();
        $this->actingAs($dp);

        // Usuarios de la aplicación (el dashboard de dp es su panel, que se
        // comprueba en su propio test).
        $this->get(route('dashboard'))->assertOk();
        $this->get(route('users.index'))->assertForbidden();
        $this->get(route('users.create'))->assertForbidden();
        $this->get(route('users.show', $dp))->assertForbidden();
        $this->get(route('users.edit', $dp))->assertForbidden();
        $this->post(route('users.store'))->assertForbidden();
        $this->put(route('users.update', $dp), ['name' => 'Outro Nome'])->assertForbidden();
        $this->delete(route('users.destroy', $dp))->assertForbidden();

        // Altas, edición y borrado de gestores.
        $this->get(route('gestor-users.create'))->assertForbidden();
        $this->post(route('gestor-users.store'), [
            'nombre_completo' => 'Novo Gestor',
            'cpf' => '98765432100',
            'password_general' => 'Password123!',
            'usuario' => 'novo.gestor',
            'empresa' => 'Klios',
            'subsistemas' => ['glpi'],
        ])->assertForbidden();
        $this->get(route('gestor-users.edit', $gestor))->assertForbidden();
        $this->put(route('gestor-users.update', $gestor), [
            'nombre_completo' => 'Ana Silva',
            'cpf' => '12345678909',
            'empresa' => 'Klios',
        ])->assertForbidden();
        $this->delete(route('gestor-users.destroy', $gestor))->assertForbidden();
        $this->get(route('gestor-users.lookup-cpf', ['cpf' => '12345678909']))->assertForbidden();

        // Acciones de cuentas y de subsistemas del gestor.
        $this->post(route('gestor-users.suspend', $gestor))->assertForbidden();
        $this->post(route('gestor-users.reactivate-manager', $gestor))->assertForbidden();
        $this->post(route('gestor-users.reset-password', $gestor))->assertForbidden();
        $this->post(route('gestor-users.offboard', $gestor), [
            'motivo_baja' => 'Motivo válido de desligamento.',
        ])->assertForbidden();
        $this->post(route('gestor-users.reactivate', $gestor))->assertForbidden();
        $this->post(route('gestor-users.sync-subsystems', $gestor))->assertForbidden();
        $this->get(route('gestor-users.accounts.index', $gestor))->assertForbidden();
        $this->get(route('gestor-users.accounts.create', $gestor))->assertForbidden();
        $this->get(route('gestor-users.accounts.edit', [$gestor, $cuenta]))->assertForbidden();
        $this->delete(route('gestor-users.accounts.destroy', [$gestor, $cuenta]))->assertForbidden();
        $this->post(route('gestor-users.accounts.store-many', $gestor), [
            'subsystem_ids' => [$chatwoot->id],
        ])->assertForbidden();

        // Subsistemas y operaciones.
        $this->get(route('subsystems.index'))->assertForbidden();
        $this->get(route('subsystems.create'))->assertForbidden();
        $this->get(route('subsystems.show', $glpi))->assertForbidden();
        $this->get(route('subsystems.edit', $glpi))->assertForbidden();
        $this->post(route('subsystems.test-connection', $glpi))->assertForbidden();
        $this->post(route('subsystems.test-connections'))->assertForbidden();
        $this->get(route('subsystems.chatwoot.teams', $chatwoot).'?empresa=klios')->assertForbidden();
        $this->post(route('subsystems.accounts.action', [$glpi, $cuenta]), [
            'operation' => 'disable',
        ])->assertForbidden();
        $this->get(route('operaciones.index'))->assertForbidden();

        // Ni la contraseña propia ni borrar su cuenta de la aplicación.
        $this->put(route('password.update'), [
            'current_password' => 'password',
            'password' => 'NovaSenha123!',
            'password_confirmation' => 'NovaSenha123!',
        ])->assertForbidden();
        $this->delete(route('profile.destroy'), ['password' => 'password'])->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $dp->id]);
    }

    public function test_los_demas_roles_conservan_sus_permisos_y_dp_solo_los_documentales(): void
    {
        $gestor = $this->gestor();

        $admin = User::factory()->admin()->create();
        $operador = User::factory()->operador()->create();
        $auditor = User::factory()->auditor()->create();
        $dp = User::factory()->dp()->create();

        // Ficha completa: dp queda fuera; reducida (cartorial): entran todos.
        $this->assertTrue($admin->can('view', $gestor));
        $this->assertTrue($operador->can('view', $gestor));
        $this->assertTrue($auditor->can('view', $gestor));
        $this->assertFalse($dp->can('view', $gestor));

        foreach ([$admin, $operador, $auditor, $dp] as $usuario) {
            $this->assertTrue($usuario->can('viewAny', GestorUser::class));
            $this->assertTrue($usuario->can('viewCartorial', $gestor));
            $this->assertTrue($usuario->can('viewTermos', $gestor));
        }

        // Termos: generar y actualizar también para dp; anular, no.
        foreach (['generarTermo', 'actualizarTermo'] as $ability) {
            $this->assertTrue($admin->can($ability, $gestor), $ability);
            $this->assertTrue($operador->can($ability, $gestor), $ability);
            $this->assertFalse($auditor->can($ability, $gestor), $ability);
            $this->assertTrue($dp->can($ability, $gestor), $ability);
        }

        $this->assertTrue($operador->can('anularTermo', $gestor));
        $this->assertFalse($dp->can('anularTermo', $gestor));

        // Suspensión del gestor: admin y dp; reactivar, solo admin.
        $this->assertTrue($admin->can('suspendManager', $gestor));
        $this->assertTrue($dp->can('suspendManager', $gestor));
        $this->assertFalse($operador->can('suspendManager', $gestor));
        $this->assertFalse($auditor->can('suspendManager', $gestor));
        $this->assertTrue($admin->can('reactivateManager', $gestor));
        $this->assertFalse($dp->can('reactivateManager', $gestor));

        // Documentos del cartorial: el auditor es solo lectura.
        $this->assertTrue($dp->can('subirDocumentoCartorial', $gestor));
        $this->assertTrue($operador->can('subirDocumentoCartorial', $gestor));
        $this->assertFalse($auditor->can('subirDocumentoCartorial', $gestor));

        // Todo lo demás sigue sin abrirse para dp.
        foreach (['create', 'update', 'delete', 'suspend', 'resetPassword', 'offboard', 'createAccount'] as $ability) {
            $target = $ability === 'create' ? GestorUser::class : $gestor;
            $this->assertFalse($dp->can($ability, $target), $ability);
        }
    }

    public function test_solo_admin_puede_asignar_el_rol_dp(): void
    {
        $target = User::factory()->operador()->create(['name' => 'Objetivo']);

        $this->actingAs(User::factory()->operador()->create());
        $this->put(route('users.update', $target), [
            'name' => 'Objetivo',
            'role' => 'dp',
        ]);
        $this->assertSame('operador', $target->fresh()->role);

        $this->actingAs(User::factory()->admin()->create());
        $this->put(route('users.update', $target), [
            'name' => 'Objetivo',
            'role' => 'dp',
        ])->assertRedirect();
        $this->assertSame('dp', $target->fresh()->role);
    }

    public function test_dp_puede_suspender_al_gestor_sin_aprobacion_pero_no_reactivarlo(): void
    {
        config(['subsystems.drivers.email-1' => EmailService::class]);

        $gestor = $this->gestor();
        $subsystem = $this->subsystem('email-1', 'Email 1');
        $this->cuenta($gestor, $subsystem, 'ana.silva', 'account-1');

        Queue::fake();

        $dp = User::factory()->dp()->create();
        $this->actingAs($dp);

        $this->post(route('gestor-users.suspend-manager', $gestor), [
            'motivo_suspension_gestor' => MotivoSuspensionGestor::Atestado->value,
            'inicio_suspension_gestor' => now()->addDay()->toDateString(),
            'fin_suspension_gestor' => now()->addDays(5)->toDateString(),
        ])->assertRedirect(route('gestor-users.show', $gestor));

        $operacion = ProvisioningOperation::query()->latest('id')->sole();
        $this->assertSame(OperationStatus::Pendiente, $operacion->estado);
        $this->assertSame(1, $gestor->cuentasSuspendidasPorGestor()->count());
        Queue::assertNothingPushed();

        $this->post(route('gestor-users.reactivate-manager', $gestor))->assertForbidden();

        $this->actingAs(User::factory()->operador()->create());
        $this->post(route('gestor-users.suspend-manager', $gestor), [
            'motivo_suspension_gestor' => MotivoSuspensionGestor::Atestado->value,
        ])->assertForbidden();
    }

    public function test_dp_solo_edita_su_perfil(): void
    {
        $dp = User::factory()->dp()->create(['name' => 'DP Original']);
        $this->actingAs($dp);

        $this->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('DP Original')
            ->assertDontSee(route('password.update'), false);

        $this->patch(route('profile.update'), [
            'name' => 'DP Atualizado',
            'email' => $dp->email,
        ])->assertRedirect(route('profile.edit'));

        $this->assertSame('DP Atualizado', $dp->fresh()->name);

        $this->put(route('password.update'), [
            'current_password' => 'password',
            'password' => 'NovaSenha123!',
            'password_confirmation' => 'NovaSenha123!',
        ])->assertForbidden();

        $this->delete(route('profile.destroy'), ['password' => 'password'])->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $dp->id]);
    }

    public function test_la_api_con_tokens_tambien_rechaza_a_un_usuario_dp(): void
    {
        $dp = User::factory()->dp()->create();
        $plain = $dp->createToken('integracion', [ApiAbility::ConsultarUsuario->value])->plainTextToken;

        // Y sin token, la sesión web de dp tampoco autentica la API.
        $this->actingAs($dp)
            ->postJson('/api/usuarios/provisionar', [
                'cpf' => '12345678909',
                'nombre_completo' => 'Api Test',
                'empresa' => 'Test Company',
            ])
            ->assertUnauthorized();

        // Con un token real emitido para ese mismo usuario dp, la abilities
        // daría acceso a consultar; la guarda de rol lo bloquea con 403.
        $this->withHeader('Authorization', 'Bearer '.$plain)
            ->getJson('/api/usuarios/consultar?cpf=12345678909')
            ->assertForbidden();
    }

    public function test_el_indice_seguro_para_dp_ignora_el_filtro_de_subsistema(): void
    {
        $conCuenta = $this->gestor();
        $this->cuenta($conCuenta, $this->subsystem('glpi', 'GLPI'));

        $sinCuenta = $this->gestor([
            'nombre_completo' => 'Bruno Costa',
            'cpf' => '98765432100',
            'usuario' => 'bruno.costa',
        ]);

        $this->actingAs(User::factory()->dp()->create());

        // El criterio llega en la URL pero no se aplica: dp lista gestores,
        // no cuentas de subsistemas.
        $this->get(route('gestor-users.index', ['subsistema' => 'glpi']))
            ->assertOk()
            ->assertSee('Ana Silva')
            ->assertSee('Bruno Costa')
            ->assertDontSee('id="filtro-subsistema"', false);

        // Quien sí trabaja con subsistemas conserva el filtro.
        $this->actingAs(User::factory()->operador()->create());
        $this->get(route('gestor-users.index', ['subsistema' => 'glpi']))
            ->assertOk()
            ->assertSee('Ana Silva')
            ->assertDontSee('Bruno Costa');
    }

    public function test_dp_ve_su_panel_con_la_cola_de_trabajo_y_sin_metricas_de_operacion(): void
    {
        $gestor = $this->gestor();
        $adagio = $this->subsystem('adagio', 'Adagio');
        $glpi = $this->subsystem('glpi', 'GLPI');
        $cuentaAdagio = $this->cuenta($gestor, $adagio, 'ana@klios.com.br', '77', ['id_cartorial_dado' => '501']);
        $cuentaGlpi = $this->cuenta($gestor, $glpi, 'ana.silva', '621', [
            'medios' => [
                ['tipo' => 'Computer', 'id' => '91'],
                ['tipo' => 'Computer', 'id' => '92'],
                ['tipo' => 'Computer', 'id' => '93'],
            ],
        ]);

        $termo = fn (array $datos): Termo => Termo::create(array_merge([
            'gestor_user_id' => $gestor->id,
            'user_subsystem_account_id' => $cuentaGlpi->id,
            'item_type' => 'Computer',
            'tipo' => TermoTipo::Entrega,
            'estado' => TermoEstado::Generado,
            'datos' => [],
            'pdf_generado' => 'termos/x.pdf',
        ], $datos));

        // Tres pendencias reales y un termo ya enviado al cartorial (fuera).
        $termo(['item_id' => 91, 'item_name' => 'Notebook pendente de envio', 'generado_at' => now()->subDays(2)]);
        $termo(['item_id' => 92, 'item_name' => 'Notebook aguardando assinatura', 'estado' => TermoEstado::Enviado, 'generado_at' => now()->subDays(10), 'enviado_at' => now()->subDays(9)]);
        $termo(['item_id' => 94, 'item_name' => 'Notebook assinado para cartorial', 'estado' => TermoEstado::Firmado, 'firmado_at' => now()->subDays(3), 'pdf_firmado' => 'termos/firmado.pdf']);
        $yaEnviado = $termo(['item_id' => 95, 'item_name' => 'Notebook ja no cartorial', 'estado' => TermoEstado::Firmado, 'firmado_at' => now()->subDay(), 'pdf_firmado' => 'termos/firmado2.pdf']);

        AuditLog::create([
            'user_id' => User::factory()->admin()->create()->id,
            'action' => AuditService::TERMO_ENVIADO_CARTORIAL,
            'origen' => 'web',
            'payload' => ['termo_id' => $yaEnviado->id],
            'performed_at' => now(),
        ]);

        CartorialDocumento::create([
            'user_subsystem_account_id' => $cuentaAdagio->id,
            'tipo' => 5,
            'archivo_path' => 'cartorial/documentos/aso.pdf',
            'estado' => CartorialDocumentoEstado::Error,
            // Mensaje heredado en español, de antes de la traducción de la
            // interfaz: en pantalla debe verse en portugués.
            'respuesta' => ['error' => 'Aún no existe id_cartorial_dado para la cuenta; se reintentará cuando esté disponible.'],
            'intentos' => 5,
        ]);

        $sinCartorial = $this->gestor([
            'nombre_completo' => 'Bruno Costa',
            'cpf' => '98765432100',
            'usuario' => 'bruno.costa',
        ]);

        $suspenso = $this->gestor([
            'nombre_completo' => 'Carla Dias',
            'cpf' => '11144477735',
            'usuario' => 'carla.dias',
        ]);
        $suspenso->update([
            'estado' => GestorUserStatus::Suspendido,
            'motivo_suspension_gestor' => MotivoSuspensionGestor::Ferias,
            'suspendido_at' => now()->subDays(2),
        ]);

        ProvisioningOperation::create([
            'gestor_user_id' => $gestor->id,
            'tipo' => OperationType::SuspensionGestor,
            'estado' => OperationStatus::Pendiente,
            'payload' => [
                'motivo_suspension_gestor' => MotivoSuspensionGestor::Atestado->value,
                'inicio_suspension_gestor' => now()->addDay()->toIso8601String(),
                'fin_suspension_gestor' => now()->addDays(6)->toIso8601String(),
            ],
            'actor_nombre' => 'DP',
            'origen' => 'web',
        ]);

        $this->assertNotNull($sinCartorial);

        // Pendências persistidas: 2 abiertas de Ana y 1 de Bruno cuentan;
        // la resuelta de Ana no.
        foreach ([
            ['gestor_user_id' => $gestor->id, 'clave' => 'Computer:91', 'estado' => 'pendiente'],
            ['gestor_user_id' => $gestor->id, 'clave' => 'Computer:92', 'estado' => 'pendiente'],
            ['gestor_user_id' => $gestor->id, 'clave' => 'Computer:93', 'estado' => 'resuelta'],
            ['gestor_user_id' => $sinCartorial->id, 'clave' => 'Phone:55', 'estado' => 'pendiente'],
        ] as $datos) {
            PendenciaDevolucao::create(array_merge([
                'accion' => 'criar_devolucao',
                'origen' => 'generada',
                'solicitada_at' => now(),
            ], $datos));
        }

        $this->actingAs(User::factory()->dp()->create());

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Painel do Departamento Pessoal')
            // La cola de termos, con su próxima acción.
            ->assertSee('Notebook pendente de envio')
            ->assertSee('Enviar para assinatura')
            ->assertSee('Notebook aguardando assinatura')
            ->assertSee('há 9 dias')
            ->assertSee('Notebook assinado para cartorial')
            ->assertSee('Enviar ao cartorial')
            ->assertDontSee('Notebook ja no cartorial')
            // El documento en error, reintentable desde el panel, con el
            // mensaje heredado en español ya traducido al portugués.
            ->assertSee('Ainda não existe id_cartorial_dado para a conta; a tentativa será repetida quando estiver disponível.')
            ->assertDontSee('Aún no existe id_cartorial_dado')
            ->assertSee('Tentar novamente')
            // El medio 93 no tiene termo vigente; 91 y 92 sí.
            ->assertSee('Equipamentos sem termo vigente')
            ->assertSee('1 equipamento')
            // Resumen del panel: solo gestores con pendências guardadas
            // abiertas (2 de Ana + 1 de Bruno; la resuelta no cuenta).
            ->assertSee('Pendências de devolução')
            ->assertSee('3 pendência(s)')
            // Atenciones: sin cartorial y suspensiones.
            ->assertSee('Sem cartorial no Adagio')
            ->assertSee('Bruno Costa')
            ->assertSee('Programadas')
            ->assertSee('Carla Dias')
            ->assertSee('Férias')
            // Nada del panel de métricas de operaciones.
            ->assertDontSee('Painel de Métricas')
            ->assertDontSee('Usuários Totais')
            ->assertDontSee('Operações Falhas');
    }
}
