<?php

namespace App\Services\Termos;

use App\Enums\TermoEstado;
use App\Enums\TermoTipo;
use App\Models\GestorUser;
use App\Models\Termo;
use App\Models\User;
use App\Models\UserSubsystemAccount;
use App\Models\ZapSignDocument;
use App\Services\Subsystems\AdagioService;
use App\Services\Subsystems\CartorialService;
use App\Services\Subsystems\GlpiMediosService;
use App\Services\ZapSign\ZapSignService;
use App\Support\EmpresasGrupo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Ciclo de vida de los termos de responsabilidad.
 *
 * El servicio concentra las reglas que no pueden quedar en la vista ni en el
 * controlador: que el medio siga siendo del usuario en GLPI, que no haya dos
 * termos vigentes del mismo equipo, qué estados permiten subir el firmado y
 * cómo se congela el snapshot que luego imprime el PDF.
 *
 * La fuente de los medios es GLPI, pero el termo vive aquí. No se escribe de
 * vuelta en GLPI: el plugin original guardaba en su propia tabla y esta
 * implementación hace lo mismo, en la base del gestor.
 */
class TermoService
{
    /**
     * Tipo de documento en Adagio para el termo firmado, según el tipo de
     * medio en GLPI. El catálogo de Adagio (config/cartorial_tipos_documento)
     * discrimina celular y notebook; el resto usa el genérico de entrega
     * de equipamiento.
     *
     * @var array<string, int>
     */
    private const TIPO_ADAGIO_POR_MEDIO = [
        'Phone' => 96,
        'Computer' => 98,
    ];

    private const TIPO_ADAGIO_TERMO = 666;

    /**
     * Tipo en Adagio del termo de devolución, sea cual sea el medio: el
     * catálogo solo tiene el genérico (765), sin variantes por equipo.
     */
    private const TIPO_ADAGIO_DEVOLUCAO = 765;

    public function __construct(
        private readonly GlpiMediosService $medios,
        private readonly TermoPdfService $pdf,
        private readonly AdagioService $adagio,
        private readonly CartorialService $cartorial,
        private readonly ZapSignService $zapSign,
    ) {}

    /**
     * La cuenta de GLPI del gestor, que es la que declara sus medios.
     */
    public function cuentaGlpi(GestorUser $gestorUser): ?UserSubsystemAccount
    {
        $cuentas = $gestorUser->relationLoaded('subsystemAccounts')
            ? $gestorUser->subsystemAccounts
            : $gestorUser->subsystemAccounts()->with('subsystem')->get();

        return $cuentas->first(
            fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'glpi',
        );
    }

    /**
     * La cuenta de Adagio del gestor, que es la que declara su cartorial.
     */
    public function cuentaAdagio(GestorUser $gestorUser): ?UserSubsystemAccount
    {
        $cuentas = $gestorUser->relationLoaded('subsystemAccounts')
            ? $gestorUser->subsystemAccounts
            : $gestorUser->subsystemAccounts()->with('subsystem')->get();

        return $cuentas->first(
            fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === 'adagio',
        );
    }

    /**
     * Los datos con los que se rellena el formulario de generación: usuario,
     * empresa y medio, ya resueltos desde GLPI.
     *
     * @return array{usuario: array<string, ?string>, empresa: array<string, ?string>, dispositivo: array<string, ?string>, tipos: list<array{valor: string, etiqueta: string}>, estado_conservacion: ?string, imagenes: list<array{id: int, nombre: ?string, mime: string, base64: string}>}
     *
     * @throws ValidationException si el gestor não tem conta de GLPI o el medio no le pertenece
     */
    public function formulario(GestorUser $gestorUser, string $itemType, int|string $itemId): array
    {
        $cuenta = $this->cuentaGlpi($gestorUser);
        $dispositivo = null;
        $pertenece = false;
        $snapshot = null;

        if ($cuenta !== null && $cuenta->subsystem !== null) {
            $pertenece = $this->medios->perteneceAlUsuario($cuenta->subsystem, $itemType, (string) $itemId, (string) $cuenta->external_account_id);

            if ($pertenece) {
                $dispositivo = $this->medios->detalleTermo($cuenta->subsystem, $itemType, (string) $itemId);
            }
        }

        // Sin medio en GLPI (ya no está asignado, o fue dado de baja del
        // inventario), la devolução se puede emitir desde el termo de
        // entrega local vigente: su snapshot congeló usuario, empresa,
        // dispositivo e imágenes tal como se entregaron, aunque la firma
        // de la entrega todavía esté en curso.
        if ($dispositivo === null) {
            $snapshot = $this->termoEntregaVigente($gestorUser, $itemType, $itemId);
            $dispositivo = $snapshot?->seccion('dispositivo') ?: null;
        }

        if ($dispositivo === null) {
            throw ValidationException::withMessages([
                'item_id' => $cuenta === null || $cuenta->subsystem === null
                    ? 'O gestor não tem conta no GLPI: não é possível consultar seus meios.'
                    : ($pertenece
                        ? 'Não foi possível ler o meio no inventário do GLPI.'
                        : 'O meio não está atribuído a este usuário no GLPI.'),
            ]);
        }

        $cartorial = $this->datosCartorial($gestorUser);
        $usuarioSnapshot = $snapshot?->seccion('usuario') ?? [];
        $empresaSnapshot = $snapshot?->seccion('empresa') ?? [];

        return [
            'usuario' => $usuarioSnapshot !== [] ? $usuarioSnapshot : [
                'nombre' => $this->titularizar($cartorial['nombre'] ?? $gestorUser->nombre_completo),
                'cpf' => $this->cpfFormateado($gestorUser->cpf),
                'email' => $gestorUser->email_personal,
                'empresa' => $gestorUser->empresa,
            ],
            'empresa' => $empresaSnapshot !== [] ? $empresaSnapshot : $this->empresa($gestorUser, $cartorial),
            'dispositivo' => $dispositivo,
            'tipos' => array_map(
                static fn (TermoTipo $tipo): array => [
                    'valor' => $tipo->value,
                    'etiqueta' => $tipo->etiqueta(),
                ],
                TermoTipo::cases(),
            ),
            'estado_conservacion' => $dispositivo['estado'] ?? null,
            // Las mismas imágenes que crear() congela en el snapshot: el
            // formulario las trae para previsualizar lo que irá al PDF. En
            // el respaldo por snapshot son las que ya venían congeladas.
            'imagenes' => $snapshot !== null && $dispositivo
                ? array_values(array_filter($snapshot->seccion('imagenes'), 'is_array'))
                : $this->medios->imagenesDocumentos($cuenta->subsystem, $itemType, (string) $itemId),
        ];
    }

    /**
     * El último termo de entrega vigente del medio en este sistema, si lo
     * hay: es la constancia local de que el equipo fue entregado a esta
     * persona, aunque GLPI ya no se lo atribuya. Vale generado, enviado o
     * firmado: el snapshot con los datos del equipo existe desde que se
     * generó el termo.
     */
    private function termoEntregaVigente(GestorUser $gestorUser, string $itemType, int|string $itemId): ?Termo
    {
        return Termo::query()
            ->where('gestor_user_id', $gestorUser->id)
            ->where('tipo', TermoTipo::Entrega->value)
            ->vigentes()
            ->delMedio($itemType, $itemId)
            ->latest('id')
            ->first();
    }

    /**
     * Emite un termo nuevo y su PDF.
     *
     * El snapshot se arma con lo que devolvió GLPI y con los ajustes que el
     * operador haya hecho en el formulario (CNPJ, procesador, color, RAM,
     * almacenamiento, MAC). Los datos de identidad del usuario y del medio no
     * se aceptan desde el formulario: son los que declara el inventario.
     *
     * @param  array<string, mixed>  $datos
     *
     * @throws ValidationException
     */
    public function crear(GestorUser $gestorUser, array $datos, User $actor): Termo
    {
        $itemType = (string) $datos['item_type'];
        $itemId = (int) $datos['item_id'];
        $tipo = TermoTipo::from((string) $datos['tipo']);

        $formulario = $this->formulario($gestorUser, $itemType, $itemId);

        $vigente = $this->vigentePara($gestorUser, $itemType, $itemId);

        // La devolução es el sucesor natural de la entrega vigente, no un
        // duplicado: con la entrega en manos del colaborador, emitir su
        // devolução es el paso siguiente del mismo equipo.
        if ($vigente !== null && ! ($tipo === TermoTipo::Devolucion && $vigente->tipo === TermoTipo::Entrega)) {
            throw ValidationException::withMessages([
                'item_id' => 'Este meio já tem um termo vigente. Anule-o antes de emitir outro.',
            ]);
        }

        $dispositivo = $formulario['dispositivo'];
        $empresa = $formulario['empresa'];

        foreach (['procesador', 'color', 'ram', 'almacenamiento', 'mac'] as $campo) {
            if (isset($datos[$campo]) && trim((string) $datos[$campo]) !== '') {
                $dispositivo[$campo] = trim((string) $datos[$campo]);
            }
        }

        if (isset($datos['estado_conservacion']) && trim((string) $datos['estado_conservacion']) !== '') {
            $dispositivo['estado'] = trim((string) $datos['estado_conservacion']);
        }

        if (isset($datos['cnpj']) && trim((string) $datos['cnpj']) !== '') {
            $empresa['cnpj'] = $this->cnpjFormateado(trim((string) $datos['cnpj']));
        }

        $cuenta = $this->cuentaGlpi($gestorUser);

        // Las fotos del equipo se congelan con el resto del snapshot: el PDF
        // debe seguir mostrando lo que se vio al emitirlo aunque después se
        // borren los documentos en GLPI. El formulario ya las trajo (de
        // GLPI o del snapshot de la entrega, en el respaldo).
        $imagenes = $formulario['imagenes'] ?? [];

        $termo = Termo::create([
            'gestor_user_id' => $gestorUser->id,
            'user_subsystem_account_id' => $cuenta?->id,
            'item_type' => $itemType,
            'item_id' => $itemId,
            'item_name' => $dispositivo['nombre'] ?? null,
            'item_serial' => $dispositivo['serial'] ?? null,
            'tipo' => $tipo,
            'estado' => TermoEstado::Generado,
            'datos' => [
                'empresa' => $empresa,
                'usuario' => $formulario['usuario'],
                'dispositivo' => $dispositivo,
                'imagenes' => $imagenes,
                'termo' => [
                    'observaciones' => isset($datos['observaciones']) ? trim((string) $datos['observaciones']) : null,
                ],
            ],
            'generado_at' => now(),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        try {
            $ruta = $this->pdf->generar($termo);
        } catch (Throwable $exception) {
            // Sin PDF no hay termo: el registro a medias dejaría un documento
            // que se puede listar pero no abrir.
            $termo->delete();

            throw $exception;
        }

        $termo->update(['pdf_generado' => $ruta]);

        return $termo->refresh();
    }

    /**
     * Manda el PDF generado a ZapSign para que el colaborador lo firme.
     *
     * El firmante es el colaborador del snapshot del termo (nombre y correo
     * congelados al generar): ZapSign le avisa por correo y, cuando firma
     * del todo, el job de sincronización guarda ese PDF como el firmado
     * del termo. El termo queda `Enviado` con el token de ZapSign anotado
     * en su snapshot.
     *
     * @throws ValidationException si el termo no está generado, no tiene PDF o el colaborador no tiene correo
     * @throws RuntimeException si ZapSign rechaza el envío
     */
    public function enviarAZapSign(GestorUser $gestorUser, Termo $termo, User $actor): Termo
    {
        if ($termo->estado !== TermoEstado::Generado) {
            throw ValidationException::withMessages([
                'estado' => 'Apenas um termo gerado pode ser enviado para assinatura.',
            ]);
        }

        if (blank($termo->pdf_generado) || ! Storage::disk('local')->exists($termo->pdf_generado)) {
            throw ValidationException::withMessages([
                'pdf_generado' => 'O PDF do termo não está disponível para envio.',
            ]);
        }

        $usuario = $termo->datos['usuario'] ?? [];
        $email = trim((string) ($usuario['email'] ?? $gestorUser->email_personal ?? ''));

        if ($email === '') {
            throw ValidationException::withMessages([
                'email' => 'O gestor não tem e-mail para assinar o termo.',
            ]);
        }

        $nombreFirmante = trim((string) ($usuario['nombre'] ?? $gestorUser->nombre_completo));
        $nombreDocumento = Str::limit('Termo de entrega - '.($termo->item_name ?: $termo->item_type.' #'.$termo->item_id), 255, '');

        $creado = $this->zapSign->createDocument(
            Storage::disk('local')->path($termo->pdf_generado),
            $nombreDocumento,
            [[
                'name' => $nombreFirmante !== '' ? $nombreFirmante : $gestorUser->nombre_completo,
                'email' => $email,
            ]],
        );

        $token = $creado['token'] ?? null;

        if (! is_string($token) || $token === '') {
            throw new RuntimeException('O ZapSign não devolveu o token do documento.');
        }

        ZapSignDocument::updateOrCreate(
            ['token' => $token],
            [
                'nombre' => $nombreDocumento,
                'entorno' => (string) config('services.zapsign.env', 'sandbox'),
                'status' => $creado['status'] ?? null,
                'signers' => $creado['signers'] ?? [[
                    'name' => $nombreFirmante,
                    'email' => $email,
                ]],
                'termo_id' => $termo->id,
            ],
        );

        $datos = $termo->datos ?? [];
        $datos['zapsign'] = [
            'token' => $token,
            'enviado_at' => now()->toDateTimeString(),
        ];

        $termo->forceFill([
            'estado' => TermoEstado::Enviado,
            'enviado_at' => now(),
            'updated_by' => $actor->id,
            'datos' => $datos,
        ])->save();

        return $termo->refresh();
    }

    /**
     * Guarda el PDF firmado que devuelve el colaborador.
     */
    public function subirFirmado(Termo $termo, UploadedFile $archivo, User $actor): Termo
    {
        if (! $termo->permiteSubirFirmado()) {
            throw ValidationException::withMessages([
                'pdf_firmado' => 'Um termo firmado ou anulado não aceita um novo PDF assinado.',
            ]);
        }

        $directorio = trim((string) config('termos.directorio', 'termos'), '/')
            ."/{$termo->gestor_user_id}";

        $nombre = "firmado-{$termo->id}-".now()->format('YmdHis').'.pdf';

        $ruta = Storage::disk('local')->putFileAs($directorio, $archivo, $nombre);

        if ($ruta === false) {
            throw ValidationException::withMessages([
                'pdf_firmado' => 'Não foi possível salvar o PDF assinado.',
            ]);
        }

        $anterior = $termo->pdf_firmado;

        $termo->update([
            'estado' => TermoEstado::Firmado,
            'pdf_firmado' => $ruta,
            'firmado_at' => now(),
            'updated_by' => $actor->id,
        ]);

        if (is_string($anterior) && $anterior !== '' && $anterior !== $ruta) {
            Storage::disk('local')->delete($anterior);
        }

        return $termo->refresh();
    }

    /**
     * Lo que se va a enviar al cartorial, para confirmar antes de enviar.
     *
     * Indica si el envío es posible, con qué tipo de documento de Adagio
     * subiría el PDF firmado (según el tipo de medio) y si ya hay otro
     * documento de ese mismo tipo en el cartorial —en ese caso Adagio lo
     * reemplaza por el nuevo y hay que avisar al operador antes de enviar—.
     *
     * @return array{tipo_adagio: int, tipo_nombre: ?string, puede_enviar: bool, mensaje: ?string, documento_existente: ?array{id: mixed, data_vencimento: mixed}, id_cartorial_dado: ?string}
     */
    public function previewEnvioCartorial(GestorUser $gestorUser, Termo $termo): array
    {
        // La devolución no se archiva como entrega: lleva su propio tipo
        // en el catálogo, sin distinguir el medio.
        $tipoAdagio = $termo->tipo === TermoTipo::Devolucion
            ? self::TIPO_ADAGIO_DEVOLUCAO
            : (self::TIPO_ADAGIO_POR_MEDIO[$termo->item_type] ?? self::TIPO_ADAGIO_TERMO);

        $preview = [
            'tipo_adagio' => $tipoAdagio,
            'tipo_nombre' => config('cartorial_tipos_documento')[$tipoAdagio] ?? null,
            'puede_enviar' => false,
            'mensaje' => null,
            'documento_existente' => null,
            'id_cartorial_dado' => null,
        ];

        if ($termo->estado !== TermoEstado::Firmado || ! filled($termo->pdf_firmado)) {
            $preview['mensaje'] = 'Este termo ainda não tem PDF assinado.';

            return $preview;
        }

        $cuenta = $this->cuentaAdagio($gestorUser);
        $idCartorialDado = $cuenta?->configuracion_adicional['id_cartorial_dado'] ?? null;

        if ($cuenta === null || $cuenta->subsystem === null || blank($idCartorialDado)) {
            $preview['mensaje'] = 'O gestor não tem cartorial no Adagio.';

            return $preview;
        }

        $preview['id_cartorial_dado'] = (string) $idCartorialDado;

        $resultado = $this->cartorial->obtenerDocumentos($idCartorialDado, $cuenta->subsystem);

        if (! $resultado->success) {
            $preview['mensaje'] = 'Não foi possível consultar o cartorial no Adagio.';

            return $preview;
        }

        $preview['puede_enviar'] = true;

        foreach ($resultado->raw['arquivos'] ?? [] as $archivo) {
            if (($archivo['arquivo_type'] ?? null) === $tipoAdagio) {
                $preview['documento_existente'] = [
                    'id' => $archivo['id'] ?? null,
                    'data_vencimento' => $archivo['pivot']['data_vencimento'] ?? null,
                ];

                break;
            }
        }

        return $preview;
    }

    /**
     * Sube el PDF firmado del termo al cartorial del gestor en Adagio,
     * con el tipo que le corresponde al medio.
     *
     * @return array{mensaje: string, tipo_adagio: int, reemplazado: bool}
     *
     * @throws ValidationException si el termo no se puede enviar (sin firmar, sin cartorial)
     * @throws RuntimeException si Adagio rechaza el envío
     */
    public function enviarCartorial(GestorUser $gestorUser, Termo $termo): array
    {
        $preview = $this->previewEnvioCartorial($gestorUser, $termo);

        if (! $preview['puede_enviar']) {
            throw ValidationException::withMessages([
                'termo' => $preview['mensaje'] ?? 'Não é possível enviar este termo ao cartorial.',
            ]);
        }

        $contenido = Storage::disk('local')->get($termo->pdf_firmado);

        if (! is_string($contenido) || $contenido === '') {
            throw ValidationException::withMessages([
                'pdf_firmado' => 'Não foi possível ler o PDF assinado.',
            ]);
        }

        $cuenta = $this->cuentaAdagio($gestorUser);
        $usuarioId = $cuenta->external_account_id ?: $gestorUser->id;

        $resultado = $this->cartorial->enviarDocumento($preview['id_cartorial_dado'], $usuarioId, [[
            'tipo' => $preview['tipo_adagio'],
            // La descripción dice qué va: tipo de termo, tipo de medio y
            // el equipo (con su serial), no solo el código del tipo.
            'descricao' => sprintf(
                '%s - %s - %s%s',
                $termo->tipo->etiqueta(),
                $termo->item_type,
                $termo->item_name ?: 'Equipamento sem nome',
                $termo->item_serial ? ' ('.$termo->item_serial.')' : '',
            ),
            'base64' => base64_encode($contenido),
            'data_vencimento' => null,
        ]], $cuenta->subsystem);

        if (! $resultado->success) {
            throw new RuntimeException($resultado->mensaje ?? 'O cartorial recusou o envio do termo.');
        }

        return [
            'mensaje' => 'Termo enviado ao cartorial.',
            'tipo_adagio' => $preview['tipo_adagio'],
            'reemplazado' => $preview['documento_existente'] !== null,
        ];
    }

    /**
     * Anula un termo vigente sin borrar sus archivos ni su snapshot.
     */
    public function anular(Termo $termo, string $motivo, User $actor): Termo
    {
        if (! $termo->permiteAnular()) {
            throw ValidationException::withMessages([
                'motivo_anulacion' => 'Este termo já não pode ser anulado.',
            ]);
        }

        $termo->update([
            'estado' => TermoEstado::Anulado,
            'anulado_at' => now(),
            'motivo_anulacion' => $motivo,
            'updated_by' => $actor->id,
        ]);

        return $termo->refresh();
    }

    /**
     * El termo vigente de un medio, si lo hay.
     */
    public function vigentePara(GestorUser $gestorUser, string $itemType, int|string $itemId): ?Termo
    {
        return Termo::query()
            ->where('gestor_user_id', $gestorUser->id)
            ->delMedio($itemType, $itemId)
            ->vigentes()
            ->latest('id')
            ->first();
    }

    /**
     * El último termo de cada medio, indexado por "Tipo:id".
     *
     * Se lee de una vez todo el historial del gestor: la ficha puede tener
     * pocos medios y así el listado no hace una consulta por fila.
     *
     * @return array<string, Termo>
     */
    public function ultimosPorMedio(GestorUser $gestorUser): array
    {
        $ultimos = [];

        foreach ($this->historial($gestorUser) as $termo) {
            $clave = $termo->item_type.':'.$termo->item_id;

            if (! isset($ultimos[$clave])) {
                $ultimos[$clave] = $termo;
            }
        }

        return $ultimos;
    }

    /**
     * Todos los termos del gestor, del más reciente al más antiguo.
     *
     * @return Collection<int, Termo>
     */
    public function historial(GestorUser $gestorUser): Collection
    {
        // El listado no pinta el snapshot, y el snapshot lleva las fotos del
        // medio en base64. Traerlo para cada termo del historial cargaría en
        // memoria varios megas por fila sin que la vista los use.
        return Termo::query()
            ->select([
                'id',
                'gestor_user_id',
                'user_subsystem_account_id',
                'item_type',
                'item_id',
                'item_name',
                'item_serial',
                'tipo',
                'estado',
                'pdf_generado',
                'pdf_firmado',
                'generado_at',
                'enviado_at',
                'firmado_at',
                'anulado_at',
                'motivo_anulacion',
                'created_by',
                'updated_by',
                'created_at',
                'updated_at',
            ])
            ->where('gestor_user_id', $gestorUser->id)
            ->with('creadoPor')
            ->latest('id')
            ->get();
    }

    /**
     * Los datos legales de la empresa del gestor, con la empresa por defecto
     * como respaldo.
     *
     * Si el cartorial del gestor trae CNPJ, ese manda: el nombre completo
     * sale del catálogo del grupo a partir de ese CNPJ (el mismo mapeo de
     * la ficha del cartorial) y el CNPJ es el del cartorial tal cual. La
     * clave y el logo siguen siendo los de la entidad configurada.
     *
     * @param  array{nombre?: string, cnpj?: string}  $cartorial
     * @return array{clave: string, nombre: string, cnpj: string, ciudad: string, logo: string}
     */
    private function empresa(GestorUser $gestorUser, array $cartorial = []): array
    {
        $clave = strtolower(trim((string) $gestorUser->empresa));
        $empresas = (array) config('termos.empresas', []);
        $defecto = (string) config('termos.empresa_por_defecto', 'klios');

        $configurada = $empresas[$clave] ?? $empresas[$defecto] ?? [];

        $empresa = [
            'clave' => $clave !== '' ? $clave : $defecto,
            'nombre' => (string) ($configurada['nombre'] ?? $defecto),
            'cnpj' => (string) ($configurada['cnpj'] ?? ''),
            'ciudad' => (string) ($configurada['ciudad'] ?? 'Goiânia/GO'),
            'logo' => (string) ($configurada['logo'] ?? ''),
        ];

        $cnpjCartorial = $cartorial['cnpj'] ?? null;

        if (filled($cnpjCartorial)) {
            $empresa['cnpj'] = $cnpjCartorial;
            $empresa['nombre'] = EmpresasGrupo::nombrePorCnpj($cnpjCartorial) ?? $empresa['nombre'];
        }

        $empresa['nombre'] = $this->titularizar($empresa['nombre']);
        $empresa['cnpj'] = $this->cnpjFormateado($empresa['cnpj']);

        return $empresa;
    }

    /**
     * Nombre y CNPJ desde el cartorial del gestor en Adagio, si los tiene.
     *
     * El cartorial es la constancia documental de la persona: su nombre de
     * conductor y el CNPJ de la empresa donde está contratado prevalecen
     * sobre los datos de GLPI/configuración porque son los que van al
     * termo firmado. Si Adagio no responde o no hay cartorial, no hay nada
     * que preferir y el llamador usa sus respaldos.
     *
     * @return array{nombre?: string, cnpj?: string}
     */
    private function datosCartorial(GestorUser $gestorUser): array
    {
        try {
            $usuario = $this->adagio->obtenerPropietarioPorDocumento($gestorUser->cpf);
        } catch (Throwable) {
            return [];
        }

        $cartorial = $usuario['cartorial'] ?? null;

        if (! is_array($cartorial)) {
            return [];
        }

        $nombre = trim((string) ($cartorial['nome_condutor'] ?? ''));
        $cnpj = trim((string) ($cartorial['cnpj'] ?? ''));

        return array_filter([
            'nombre' => $nombre !== '' ? $nombre : null,
            'cnpj' => $cnpj !== '' ? $cnpj : null,
        ]);
    }

    /**
     * El texto en formato título (primera letra de cada palabra en
     * mayúscula): los nombres vienen en mayúsculas desde GLPI/cartorial
     * y en el termo se leen en su forma habitual.
     */
    private function titularizar(string $texto): string
    {
        $texto = trim($texto);

        return $texto === '' ? $texto : mb_convert_case($texto, MB_CASE_TITLE, 'UTF-8');
    }

    private function cpfFormateado(mixed $valor): string
    {
        $digitos = preg_replace('/\D/', '', (string) ($valor ?? '')) ?? '';

        if (strlen($digitos) !== 11) {
            return trim((string) ($valor ?? ''));
        }

        return substr($digitos, 0, 3).'.'.substr($digitos, 3, 3).'.'.substr($digitos, 6, 3).'-'.substr($digitos, 9, 2);
    }

    private function cnpjFormateado(mixed $valor): string
    {
        $digitos = preg_replace('/\D/', '', (string) ($valor ?? '')) ?? '';

        if (strlen($digitos) !== 14) {
            return trim((string) ($valor ?? ''));
        }

        return substr($digitos, 0, 2).'.'.substr($digitos, 2, 3).'.'.substr($digitos, 5, 3).'/'.substr($digitos, 8, 4).'-'.substr($digitos, 12, 2);
    }
}
