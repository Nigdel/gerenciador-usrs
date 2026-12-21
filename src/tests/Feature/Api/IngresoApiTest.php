<?php

namespace Tests\Feature\Api;

use App\Contracts\DestinoDocumentosInterface;
use App\Enums\ApiAbility;
use App\Enums\CartorialDocumentoEstado;
use App\Enums\GestorUserStatus;
use App\Enums\IngresoStatus;
use App\Enums\OperationAccountStatus;
use App\Jobs\EnviarDocumentoCartorialJob;
use App\Jobs\ProcessIngresoGlpiTicket;
use App\Jobs\ProcessOperationAccount;
use App\Models\CartorialDocumento;
use App\Models\GestorUser;
use App\Models\Ingreso;
use App\Models\ProvisioningOperationAccount;
use App\Models\Subsystem;
use App\Models\User;
use App\Models\UserSubsystemAccount;
use App\Services\Ingresos\NullDestinoDocumentos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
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

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), 'proprietarios/internos')
            && $request['cartorial']['vinculo'] === 3
            && $request['cartorial']['uf'] === 24
            && $request['cartorial']['email'] === 'maria@example.com'
            && $request['cartorial']['email_empresarial'] === $request['email']);

        Queue::assertPushed(ProcessIngresoGlpiTicket::class);
        $this->assertDirectoryDoesNotExist(storage_path('app/tmp/ingresos'));
        $files = Storage::disk('local')->allFiles();
        $this->assertCount(1, $files);
        $this->assertStringStartsWith('ingresos/ATS-1234/', $files[0]);
    }

    public function test_el_alta_por_ingreso_genera_y_propaga_password_general_al_payload(): void
    {
        $this->ingresarConBloque([['slug' => 'email', 'nome' => 'Email']])->assertStatus(202);

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $operacion = $ingreso->provisioningOperation()->firstOrFail();

        $password = $operacion->payload['password_general'] ?? null;
        $this->assertNotEmpty($password);

        $gestor = GestorUser::query()->where('cpf', '12345678909')->firstOrFail();
        $this->assertTrue(
            Hash::check($password, $gestor->password_general),
            'La contraseña generada debe ser la misma que quedó persistida en el gestor.'
        );
    }

    public function test_normaliza_operacao_entera_del_cartorial(): void
    {
        $payload = $this->candidaturaPayload();
        $payload['cartorial']['operacao'] = 1136;

        $response = $this->ingresarDocumentos(
            $payload['documentos'],
            ['documentos/contrato.pdf' => '%PDF-1.4 contrato'],
            $payload,
        );

        $response->assertStatus(202);

        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && str_contains($request->url(), 'proprietarios/internos')
            && $request['cartorial']['operacao'] === '1136'
            && $request['cartorial']['telefone'] === '11999990000');
    }

    public function test_envia_documentos_del_zip_al_cartorial_tras_crear_usuario(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessIngresoGlpiTicket::class, EnviarDocumentoCartorialJob::class]);
        $this->fakeAdagioQueCreaConCartorial();

        $this->crearSubsistemaAdagio();
        $this->crearSubsistemaGlpi();
        $this->tokenConAbility(ApiAbility::RegistrarIngreso, ApiAbility::Consultar);

        $payload = $this->candidaturaPayload();
        $payload['documentos'] = [[
            'tipo' => 'aso',
            'tipo_codigo' => 'aso',
            'archivo' => 'documentos/aso.pdf',
            'sha256' => hash('sha256', '%PDF-1.4 aso'),
            'data_vencimiento' => '2031-01-01',
        ]];

        $zip = $this->crearZip([
            'candidatura.json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'documentos/aso.pdf' => '%PDF-1.4 aso',
        ]);

        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(202);

        $cuenta = UserSubsystemAccount::query()->firstOrFail();
        $this->assertSame('900', $cuenta->external_account_id);
        $this->assertSame('58357', $cuenta->configuracion_adicional['id_cartorial_dado'] ?? null);

        $documento = CartorialDocumento::query()->firstOrFail();
        $this->assertSame(5, $documento->tipo);
        $this->assertSame('2031-01-01', $documento->data_vencimiento?->format('Y-m-d'));
        $this->assertSame(CartorialDocumentoEstado::Pendiente, $documento->estado);
        $this->assertSame($cuenta->id, $documento->user_subsystem_account_id);

        Queue::assertPushed(EnviarDocumentoCartorialJob::class, 1);
    }

    public function test_envia_todos_los_documentos_clasificados_uno_por_uno(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessIngresoGlpiTicket::class, EnviarDocumentoCartorialJob::class]);
        $this->fakeAdagioQueCreaConCartorial();

        $this->crearSubsistemaAdagio();
        $this->crearSubsistemaGlpi();
        $this->tokenConAbility(ApiAbility::RegistrarIngreso, ApiAbility::Consultar);

        $payload = $this->candidaturaPayload();
        $payload['documentos'] = [
            [
                'tipo' => 'aso',
                'tipo_codigo' => 'aso',
                'archivo' => 'documentos/aso.pdf',
                'sha256' => hash('sha256', '%PDF-1.4 aso'),
                'data_vencimiento' => '2031-01-01',
            ],
            [
                'tipo' => 'comprovante_endereco',
                'tipo_codigo' => 'comprovante_endereco',
                'archivo' => 'documentos/comprovante.pdf',
                'sha256' => hash('sha256', '%PDF-1.4 comprovante'),
            ],
            [
                // Sem tipo_id resolvido: fica pendente de classificação e não
                // deve ser enviado ao cartorial.
                'tipo' => 'contrato',
                'archivo' => 'documentos/contrato.pdf',
                'sha256' => hash('sha256', '%PDF-1.4 contrato'),
            ],
        ];

        $zip = $this->crearZip([
            'candidatura.json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'documentos/aso.pdf' => '%PDF-1.4 aso',
            'documentos/comprovante.pdf' => '%PDF-1.4 comprovante',
            'documentos/contrato.pdf' => '%PDF-1.4 contrato',
        ]);

        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(202);

        $documentos = CartorialDocumento::query()->orderBy('tipo')->get();

        $this->assertCount(2, $documentos);
        $this->assertSame([5, 77], $documentos->pluck('tipo')->all());
        $this->assertSame('2031-01-01', $documentos->first()->data_vencimiento?->format('Y-m-d'));
        $this->assertNull($documentos->last()->data_vencimiento);
        $this->assertTrue($documentos->every(
            fn (CartorialDocumento $documento): bool => $documento->estado === CartorialDocumentoEstado::Pendiente,
        ));

        Queue::assertPushed(EnviarDocumentoCartorialJob::class, 2);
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
            ->assertStatus(422)
            ->assertJsonPath('message', 'O zip contém um caminho não permitido.');

        $this->assertDatabaseMissing('ingresos', ['candidatura_id' => 'ATS-1234']);
    }

    public function test_documento_faltante(): void
    {
        $this->tokenConAbility(ApiAbility::RegistrarIngreso);
        $zip = $this->crearZip([
            'candidatura.json' => json_encode($this->candidaturaPayload(), JSON_UNESCAPED_UNICODE),
        ]);

        $this->post('/api/ingresos', ['archivo' => $zip], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Um documento declarado no manifesto não está presente no zip.');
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
            ->assertStatus(422)
            ->assertJsonPath('message', 'O hash SHA-256 do documento não confere com o manifesto.');
    }

    public function test_persiste_codigo_e_nome_dos_doce_tipos_de_documento(): void
    {
        $codigos = [
            'aso',
            'atestado_pcd',
            'cpf_filho',
            'cartao_vacina_filho',
            'cartao_vacinacao',
            'certidao_casamento',
            'certidao_nascimento_filho',
            'reservista',
            'comprovante_endereco',
            'declaracao_escolar_filho',
            'foto_3x4',
            'outro',
        ];
        $documentos = [];
        $arquivos = [];

        foreach ($codigos as $indice => $codigo) {
            $nomeArquivo = "documentos/arquivo-{$indice}.pdf";
            $conteudo = "%PDF-1.4 arquivo {$indice}";
            $documentos[] = [
                'tipo' => "tipo-legado-{$indice}",
                'tipo_codigo' => $codigo,
                'tipo_nome' => "Nome original {$codigo}",
                'archivo' => $nomeArquivo,
                'sha256' => hash('sha256', $conteudo),
            ];
            $arquivos[$nomeArquivo] = $conteudo;
        }

        $response = $this->ingresarDocumentos($documentos, $arquivos);
        $response->assertStatus(202);

        $recibidos = $response->json('documentos');
        $this->assertCount(12, $recibidos);
        $this->assertSame($codigos, array_column($recibidos, 'tipo_codigo'));
        $tipoIds = [5, null, null, 93, 291, 91, 86, 85, 77, null, 114, null];
        $this->assertSame($tipoIds, array_column($recibidos, 'tipo_id'));
        $this->assertSame(
            array_map(
                static fn (?int $tipoId): string => $tipoId === null ? 'pendente_de_classificacao' : 'classificado',
                $tipoIds,
            ),
            array_column($recibidos, 'status_classificacao'),
        );
        $this->assertSame(
            array_column($documentos, 'tipo_nome'),
            array_column($recibidos, 'tipo_nome'),
        );
        $this->assertSame(
            array_column($documentos, 'tipo'),
            array_column($recibidos, 'tipo'),
        );
    }

    public function test_resuelve_slugs_legacy_duplica_tipos_y_desconocidos_sin_error(): void
    {
        Log::spy();
        $documentos = [
            ['tipo' => 'exame-aso-admissional', 'archivo' => 'documentos/aso-1.pdf'],
            ['tipo' => 'aso-atestado-de-saude-ocupacional', 'archivo' => 'documentos/aso-2.pdf'],
            ['tipo' => 'comprovante-de-residencia', 'archivo' => 'documentos/endereco.pdf'],
            [
                'tipo' => 'slug-desconhecido',
                'tipo_codigo' => 'codigo_desconhecido',
                'tipo_nome' => 'Nome recebido do ATS',
                'archivo' => 'documentos/desconhecido-codigo.pdf',
            ],
            ['tipo' => 'tipo-que-nao-existe', 'archivo' => 'documentos/desconhecido-slug.pdf'],
        ];
        $arquivos = [];
        foreach ($documentos as $indice => &$documento) {
            $conteudo = "%PDF-1.4 documento {$indice}";
            $documento['sha256'] = hash('sha256', $conteudo);
            $arquivos[$documento['archivo']] = $conteudo;
        }
        unset($documento);

        $response = $this->ingresarDocumentos($documentos, $arquivos);
        $response->assertStatus(202);

        $recibidos = $response->json('documentos');
        $this->assertSame(
            ['aso', 'aso', 'comprovante_endereco', 'outro', 'outro'],
            array_column($recibidos, 'tipo_codigo'),
        );
        $this->assertSame([5, 5, 77, null, null], array_column($recibidos, 'tipo_id'));
        $this->assertSame(5, count($recibidos));
        $this->assertSame('Nome recebido do ATS', $recibidos[3]['tipo_nome']);
        $this->assertSame('tipo-que-nao-existe', $recibidos[4]['tipo']);
        $this->assertSame('pendente_de_classificacao', $recibidos[3]['status_classificacao']);
        $this->assertSame('outro', $recibidos[3]['tipo_codigo']);
        Log::shouldHaveReceived('warning')
            ->with('O ingresso recebeu documentos, mas faltam tipos obrigatórios.', [
                'tipos_ausentes' => ['cartao_vacinacao', 'foto_3x4'],
            ]);
        Log::shouldHaveReceived('warning')
            ->with('Documento de ingresso pendente de classificação.', [
                'indice_documento' => 3,
                'motivo' => 'tipo_codigo_desconhecido',
            ]);
        Log::shouldHaveReceived('warning')
            ->with('Documento de ingresso pendente de classificação.', [
                'indice_documento' => 4,
                'motivo' => 'tipo_slug_desconhecido',
            ]);
    }

    public function test_tipo_id_prevalece_sobre_codigo_e_codigo_prevalece_sobre_slug(): void
    {
        Log::spy();
        $documentos = [
            [
                'tipo' => 'foto-3x4',
                'tipo_id' => 5,
                'tipo_codigo' => 'foto_3x4',
                'tipo_nome' => 'Nome enviado pelo ATS',
                'archivo' => 'documentos/id-prevalece.pdf',
            ],
            [
                'tipo' => 'foto-3x4',
                'tipo_id' => 999,
                'tipo_codigo' => 'cnh',
                'tipo_nome' => 'CNH original',
                'archivo' => 'documentos/codigo-prevalece.pdf',
            ],
        ];
        $arquivos = [];
        foreach ($documentos as $indice => &$documento) {
            $conteudo = "%PDF-1.4 documento {$indice}";
            $documento['sha256'] = hash('sha256', $conteudo);
            $arquivos[$documento['archivo']] = $conteudo;
        }
        unset($documento);

        $response = $this->ingresarDocumentos($documentos, $arquivos);
        $response->assertStatus(202);

        $recibidos = $response->json('documentos');
        $this->assertSame([5, 74], array_column($recibidos, 'tipo_id'));
        $this->assertSame(['aso', 'cnh'], array_column($recibidos, 'tipo_codigo'));
        $this->assertSame('Nome enviado pelo ATS', $recibidos[0]['tipo_nome']);
        Log::shouldHaveReceived('warning')
            ->with('O ID e o código do tipo de documento divergem; o ID informado será priorizado.', [
                'indice_documento' => 0,
                'tipo_id' => 5,
                'tipo_codigo' => 'foto_3x4',
            ]);
    }

    public function test_mapeia_codigos_adicionais_para_ids_de_documento(): void
    {
        $mapa = [
            'curriculo' => 89,
            'cpf' => 76,
            'rg' => 75,
            'cnh' => 74,
            'carteira_trabalho' => 72,
            'titulo_eleitor' => 90,
            'comprovante_escolaridade' => 81,
            'extrato_pis' => 87,
        ];
        $documentos = [];
        $arquivos = [];

        foreach ($mapa as $codigo => $tipoId) {
            $nomeArquivo = "documentos/{$codigo}.pdf";
            $conteudo = "%PDF-1.4 {$codigo}";
            $documentos[] = [
                'tipo' => $codigo,
                'tipo_codigo' => $codigo,
                'tipo_nome' => $codigo,
                'archivo' => $nomeArquivo,
                'sha256' => hash('sha256', $conteudo),
            ];
            $arquivos[$nomeArquivo] = $conteudo;
        }

        $response = $this->ingresarDocumentos($documentos, $arquivos);
        $response->assertStatus(202);
        $this->assertSame(array_values($mapa), array_column($response->json('documentos'), 'tipo_id'));
    }

    public function test_rejeita_extensao_nao_permitida(): void
    {
        $documento = [
            'tipo' => 'aso',
            'archivo' => 'documentos/aso.exe',
            'sha256' => hash('sha256', 'arquivo'),
        ];
        $respostaExtensao = $this->ingresarDocumentos([$documento], ['documentos/aso.exe' => 'arquivo']);
        $respostaExtensao->assertStatus(422)
            ->assertJsonPath('message', 'O zip contém um documento com extensão não permitida.');
    }

    public function test_rejeita_arquivos_nao_declarados_no_manifesto(): void
    {
        $conteudo = '%PDF-1.4 declarado';
        $documento = [
            'tipo' => 'aso',
            'archivo' => 'documentos/aso.pdf',
            'sha256' => hash('sha256', $conteudo),
        ];
        $this->ingresarDocumentos(
            [$documento],
            ['documentos/aso.pdf' => $conteudo, 'documentos/extra.pdf' => '%PDF-1.4 extra'],
        )
            ->assertStatus(422)
            ->assertJsonPath('message', 'O manifesto deve corresponder exatamente aos arquivos da pasta documentos/.');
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

    public function test_solo_se_crean_cuentas_en_los_subsistemas_pedidos_y_get_los_reporta(): void
    {
        $response = $this->ingresarConBloque([
            ['slug' => 'glpi', 'nome' => 'Glpi'],
            ['slug' => 'email', 'nome' => 'Email'],
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('subsistemas.0.slug', 'glpi')
            ->assertJsonPath('subsistemas.0.estado', 'pendiente')
            ->assertJsonPath('subsistemas.1.slug', 'email');

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $this->assertEqualsCanonicalizing(
            ['glpi', 'email'],
            ProvisioningOperationAccount::query()
                ->where('provisioning_operation_id', $ingreso->provisioning_operation_id)
                ->orderBy('id')
                ->pluck('subsistema')
                ->all(),
        );
        Queue::assertPushed(ProcessOperationAccount::class, 2);

        $this->getJson('/api/ingresos/'.$ingreso->uuid)
            ->assertOk()
            ->assertJsonStructure([
                'uuid', 'candidatura_id', 'gestor_user_id', 'operacion_id',
                'glpi_ticket_id', 'estado', 'estado_ticket', 'error',
                'documentos', 'created_at', 'updated_at',
                'subsistemas' => [['slug', 'estado', 'mensagem']],
            ])
            ->assertJsonPath('subsistemas.0.slug', 'glpi')
            ->assertJsonPath('subsistemas.1.slug', 'email');
    }

    public function test_bloque_vacio_no_invoca_subsistemas_y_queda_registrado(): void
    {
        Log::spy();

        $response = $this->ingresarConBloque([]);

        $response->assertStatus(202)
            ->assertJsonPath('subsistemas', []);

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $this->assertSame([], $ingreso->subsistemas);
        $this->assertSame(
            0,
            ProvisioningOperationAccount::query()
                ->where('provisioning_operation_id', $ingreso->provisioning_operation_id)
                ->count(),
        );
        Queue::assertNotPushed(ProcessOperationAccount::class);
        Queue::assertPushed(ProcessIngresoGlpiTicket::class);
        Log::shouldHaveReceived('info')
            ->once()
            ->with(
                'Nenhum subsistema solicitado no ingresso.',
                Mockery::on(fn ($contexto): bool => ($contexto['candidatura_id'] ?? null) === 'ATS-1234'),
            );
    }

    public function test_slug_desconocido_se_ignora_con_warning_y_el_resto_se_procesa(): void
    {
        Log::spy();

        $response = $this->ingresarConBloque([
            ['slug' => 'desconhecido'],
            ['slug' => 'glpi'],
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('subsistemas.0.slug', 'desconhecido')
            ->assertJsonPath('subsistemas.0.estado', 'ignorado')
            ->assertJsonPath('subsistemas.0.mensagem', 'Subsistema desconhecido e ignorado.')
            ->assertJsonPath('subsistemas.1.slug', 'glpi')
            ->assertJsonPath('subsistemas.1.estado', 'pendiente');

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $this->assertSame(
            ['glpi'],
            ProvisioningOperationAccount::query()
                ->where('provisioning_operation_id', $ingreso->provisioning_operation_id)
                ->pluck('subsistema')
                ->all(),
        );
        Log::shouldHaveReceived('warning')
            ->with(
                'Subsistema desconhecido ignorado no ingresso.',
                Mockery::on(fn ($contexto): bool => ($contexto['subsistema'] ?? null) === 'desconhecido'),
            );
    }

    public function test_slug_malformado_es_rechazado_422(): void
    {
        $response = $this->ingresarConBloque([
            ['slug' => 'GL PI'],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'subsistemas.0.slug' => 'O slug de cada subsistema deve conter apenas letras minúsculas, números, hífen ou sublinhado.',
            ]);
        $this->assertDatabaseMissing('ingresos', ['candidatura_id' => 'ATS-1234']);
    }

    public function test_subsistema_sin_slug_es_rechazado_422(): void
    {
        $response = $this->ingresarConBloque([
            ['nome' => 'Glpi'],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'subsistemas.0.slug' => 'Cada subsistema deve informar o slug.',
            ]);
        $this->assertDatabaseMissing('ingresos', ['candidatura_id' => 'ATS-1234']);
    }

    public function test_slugs_duplicados_se_normalizan_y_deduplican(): void
    {
        $response = $this->ingresarConBloque([
            ['slug' => ' GLPI '],
            ['slug' => 'glpi', 'nome' => 'Duplicado'],
        ]);

        $response->assertStatus(202);

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $this->assertSame(
            ['glpi'],
            ProvisioningOperationAccount::query()
                ->where('provisioning_operation_id', $ingreso->provisioning_operation_id)
                ->pluck('subsistema')
                ->all(),
        );
        $this->assertCount(1, $response->json('subsistemas'));
    }

    public function test_sin_bloque_get_deriva_subsistemas_de_la_operacion(): void
    {
        $response = $this->ingresarConBloque(null);

        $response->assertStatus(202)
            ->assertJsonPath('subsistemas.0.slug', 'adagio');

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $this->assertNull($ingreso->subsistemas);
    }

    public function test_ingreso_devuelve_el_email_corporativo_derivado_del_gestor(): void
    {
        $response = $this->ingresarConBloque(null);

        $response->assertStatus(202);

        $gestor = GestorUser::query()->where('cpf', '12345678909')->firstOrFail();
        $this->assertNotNull($gestor->email_corporativo);
        $response->assertJsonPath('email_corporativo', $gestor->email_corporativo);

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $this->getJson('/api/ingresos/'.$ingreso->uuid)
            ->assertOk()
            ->assertJsonPath('email_corporativo', $gestor->email_corporativo);
    }

    public function test_fallo_en_un_subsistema_no_detiene_los_demas_y_el_reenvio_solo_reintenta_el_fallido(): void
    {
        Storage::fake('local');
        Queue::fake([ProcessIngresoGlpiTicket::class, EnviarDocumentoCartorialJob::class]);

        $emailDisponible = false;
        Http::fake(function ($request) use (&$emailDisponible) {
            $url = $request->url();

            if (str_contains($url, 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token'], 200);
            }

            if (str_contains($url, 'email.test')) {
                if ($request->method() === 'POST' && str_contains($url, '/mailboxes')) {
                    return $emailDisponible
                        ? Http::response(['id' => 'mb-1'], 201)
                        : Http::response(['message' => 'indisponível'], 500);
                }

                return Http::response(null, 404);
            }

            if (str_contains($url, 'glpi.test')) {
                if ($request->method() === 'POST' && str_ends_with(parse_url($url, PHP_URL_PATH) ?? '', '/User')) {
                    return Http::response(['id' => 77], 201);
                }

                if (str_contains($url, '/search/User')) {
                    return Http::response(['data' => [], 'totalcount' => 0], 200);
                }

                return Http::response(null, 404);
            }

            return Http::response(null, 404);
        });

        $this->crearSubsistemaAdagio();
        $this->crearSubsistemaGlpi();
        $this->crearSubsistemaEmail();
        $this->tokenConAbility(ApiAbility::RegistrarIngreso, ApiAbility::Consultar);

        $payload = $this->candidaturaPayload();
        $payload['subsistemas'] = [
            ['slug' => 'glpi'],
            ['slug' => 'email'],
        ];

        $primera = $this->post('/api/ingresos', [
            'archivo' => $this->crearZip([
                'candidatura.json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'documentos/contrato.pdf' => '%PDF-1.4 contrato',
            ]),
        ], ['Accept' => 'application/json']);
        $primera->assertStatus(202);

        $ingreso = Ingreso::query()->where('candidatura_id', 'ATS-1234')->firstOrFail();
        $filas = ProvisioningOperationAccount::query()
            ->where('provisioning_operation_id', $ingreso->provisioning_operation_id)
            ->orderBy('id')
            ->get()
            ->keyBy('subsistema');
        $this->assertSame(OperationAccountStatus::Ok, $filas['glpi']->estado);
        $this->assertSame(OperationAccountStatus::Error, $filas['email']->estado);

        $this->getJson('/api/ingresos/'.$ingreso->uuid)
            ->assertOk()
            ->assertJsonPath('subsistemas.0.estado', 'concluído')
            ->assertJsonPath('subsistemas.1.estado', 'erro')
            ->assertJsonPath('subsistemas.1.mensagem', 'Não foi possível criar a caixa de correio');

        $emailDisponible = true;

        $segunda = $this->post('/api/ingresos', [
            'archivo' => $this->crearZip([
                'candidatura.json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'documentos/contrato.pdf' => '%PDF-1.4 contrato',
            ]),
        ], ['Accept' => 'application/json']);
        $segunda->assertStatus(200)
            ->assertJsonPath('subsistemas.0.estado', 'concluído')
            ->assertJsonPath('subsistemas.1.estado', 'concluído');

        $filas = ProvisioningOperationAccount::query()
            ->where('provisioning_operation_id', $ingreso->provisioning_operation_id)
            ->get()
            ->keyBy('subsistema');
        $this->assertSame(OperationAccountStatus::Ok, $filas['glpi']->estado);
        $this->assertSame(1, (int) $filas['glpi']->intentos);
        $this->assertSame(OperationAccountStatus::Ok, $filas['email']->estado);
        $this->assertSame(2, (int) $filas['email']->intentos);

        $altasGlpi = collect(Http::recorded())
            ->filter(fn ($par): bool => $par[0]->method() === 'POST'
                && str_contains($par[0]->url(), 'glpi.test')
                && str_ends_with(parse_url($par[0]->url(), PHP_URL_PATH) ?? '', '/User'))
            ->count();
        $this->assertSame(1, $altasGlpi);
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
                'uf' => 'SC',
                'celular' => '11999990000',
                'telefone' => '11999990000',
                'nome_social' => 'maria.silva',
                'vinculo' => 'CLT',
                'cnpj' => '1234',
                'colaborador_situacao_empresa' => 1,
            ],
        ];
    }

    /**
     * @param  array<int, array{tipo: string, tipo_codigo?: string, tipo_nome?: string, archivo: string, sha256: string}>  $documentos
     * @param  array<string, string>  $arquivos
     * @param  array<string, mixed>|null  $payload
     */
    private function ingresarDocumentos(array $documentos, array $arquivos, ?array $payload = null)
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

        $payload ??= $this->candidaturaPayload();
        $payload['documentos'] = $documentos;
        $arquivos['candidatura.json'] = json_encode($payload, JSON_UNESCAPED_UNICODE);

        return $this->post(
            '/api/ingresos',
            ['archivo' => $this->crearZip($arquivos)],
            ['Accept' => 'application/json'],
        );
    }

    /**
     * Ingreso con el bloque `subsistemas` dado (null = sin bloque, el ZIP
     * heredado), con los jobs de operación en cola falsa para poder
     * inspeccionar qué filas y jobs se crearon sin salir a la red.
     *
     * @param  array<int, mixed>|null  $subsistemas
     */
    private function ingresarConBloque(?array $subsistemas)
    {
        Storage::fake('local');
        Queue::fake([ProcessOperationAccount::class, ProcessIngresoGlpiTicket::class, EnviarDocumentoCartorialJob::class]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token'], 200);
            }

            return Http::response(null, 404);
        });

        $this->crearSubsistemaAdagio();
        $this->crearSubsistemaGlpi();
        $this->crearSubsistemaEmail();
        $this->tokenConAbility(ApiAbility::RegistrarIngreso, ApiAbility::Consultar);

        $payload = $this->candidaturaPayload();
        if ($subsistemas !== null) {
            $payload['subsistemas'] = $subsistemas;
        }

        return $this->post('/api/ingresos', [
            'archivo' => $this->crearZip([
                'candidatura.json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'documentos/contrato.pdf' => '%PDF-1.4 contrato',
            ]),
        ], ['Accept' => 'application/json']);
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

    /**
     * Finge Adagio: el primer GET por documento no encuentra al propietario y
     * el POST lo crea; la consulta posterior devuelve el cartorial ya creado.
     */
    private function fakeAdagioQueCreaConCartorial(int $usuarioId = 900, int $idCartorialDado = 58357): void
    {
        $creado = false;

        Http::fake(function ($request) use (&$creado, $usuarioId, $idCartorialDado) {
            if (str_contains($request->url(), 'kliosAnalise/login')) {
                return Http::response(['token' => 'fake-token'], 200);
            }

            if ($request->method() === 'GET' && str_contains($request->url(), 'proprietarios/internos')) {
                return $creado
                    ? Http::response([
                        'usuario' => [
                            'id' => $usuarioId,
                            'email' => 'maria@klios.com.br',
                            'cartorial' => ['id_cartorial_dado' => $idCartorialDado],
                        ],
                    ], 200)
                    : Http::response(['usuario' => []], 200);
            }

            if ($request->method() === 'POST' && str_contains($request->url(), 'proprietarios/internos')) {
                $creado = true;

                return Http::response(['usuario' => ['id' => $usuarioId, 'email' => 'maria@klios.com.br']], 201);
            }

            return Http::response(null, 404);
        });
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

    private function crearSubsistemaEmail(): Subsystem
    {
        return Subsystem::query()->create([
            'nombre' => 'Email',
            'slug' => 'email',
            'activo' => true,
            'api_url' => 'https://email.test/api',
            'api_config' => [],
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
