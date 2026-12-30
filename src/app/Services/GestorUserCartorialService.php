<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\GestorUser;
use App\Models\Termo;
use App\Models\UserSubsystemAccount;
use App\Services\Subsystems\AdagioService;
use App\Services\Subsystems\GlpiMediosService;
use App\Services\Termos\TermoService;
use App\Support\EmpresasGrupo;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Cartorial del gestor: su segunda constancia documental.
 *
 * El cartorial no es una vista más de los subsistemas: es el lugar donde queda
 * lo que se sabe de una persona —quién es, con qué cuenta fue dada de alta y,
 * más adelante, qué procesos se le abrieron y con qué documentos—. Por eso se
 * arma aquí y no en la vista: la vista solo pinta bloques, y cada bloque nuevo
 * es un método nuevo aquí.
 *
 * Los datos salen de lo que já está guardado (la ficha del gestor y la cuenta
 * en Adagio con su respuesta original en `meta`), no de una llamada a Adagio:
 * esta página se abre en cada consulta y preguntar al exterior en cada visita
 * la haría depender de un sistema de terceros para pintar una tabla.
 *
 * La ficha del cartorial es la excepción: el bloque `cartorial` vive en
 * Adagio, así que se consulta allí por el CPF al activar su pestaña (con un
 * timeout corto de 5 s y caché breve); si Adagio no responde, se muestra
 * un aviso en vez de romper la página.
 * Los medios son la otra excepción: salen de GLPI, que es donde están, y el
 * servicio de medios se encarga de la llamada y de su caché.
 */
class GestorUserCartorialService
{
    /**
     * Rótulos de colaborador_situacao_empresa: los mismos códigos que la
     * suspensión del gestor escribe en Adagio (ver AdagioService).
     *
     * @var array<int, string>
     */
    private const SITUACAO_CARTORIAL = [
        1 => 'Ativo',
        2 => 'Atestado',
        3 => 'Férias',
        4 => 'Afastamento',
    ];

    public function __construct(
        private readonly GlpiMediosService $mediosGlpi,
        private readonly TermoService $termos,
        private readonly AdagioService $adagio,
    ) {}

    /**
     * Secciones del cartorial, en el orden en que se muestran.
     *
     * Cada sección es una fila de paneles: los paneles de una misma sección se
     * pintan uno al lado del otro, y los de secciones distintas se apilan. Un
     * panel puede ocupar la fila entera (`ancho` => 'completo'), que es lo que
     * hace el de GLPI: lleva dentro el listado de medios y con la mitad del
     * ancho no cabía.
     *
     * Un panel puede llevar además un listado (`tabla`): es lo que hacen los
     * medios, que cuelgan de la cuenta de GLPI y por eso van dentro de su
     * panel en vez de en una sección aparte.
     *
     * @return list<array{clave: string, paneles: list<array{titulo: string, descripcion: string, ancho: string, campos: list<array{etiqueta: string, valor: ?string}>, tabla?: array{titulo: string, descripcion: string, columnas: list<string>, filas: list<array<string, mixed>>}, sin_cuenta?: bool}>}>}>
     */
    public function bloques(GestorUser $gestorUser): array
    {
        return [
            [
                // La ficha del cartorial ocupa la fila entera: trae cabecera,
                // tres columnas y pie, y no comparte fila con ningún panel.
                'clave' => 'cartorial',
                'paneles' => [
                    $this->panelCartorial($gestorUser),
                ],
            ],
            [
                // GLPI: el panel lleva solo el listado de medios (la fila de
                // login/id externo de la cuenta no se muestra en Termos).
                'clave' => 'glpi',
                'paneles' => [
                    $this->panelMediosGlpi($gestorUser),
                ],
            ],
        ];
    }

    /**
     * Las columnas del listado de medios.
     *
     * El listado se arma desde lo guardado en la cuenta (tipo, id, nombre
     * y serial de cada medio, que dejó la sincronización con GLPI): el
     * resto del detalle se ve al abrir el medio, que es cuando se le
     * pregunta a GLPI.
     *
     * @return list<string>
     */
    public function columnasMedios(): array
    {
        // Dos columnas de datos y la cruz final de desasignación: el icono
        // del tipo va junto al nombre del medio (el enlace que abre su
        // ficha), y "Termo" es la constancia documental que cuelga del
        // medio: así se ve de un vistazo qué equipos están cubiertos y
        // cuáles todavía no.
        return ['Descrição', 'Termo', ''];
    }

    /**
     * Los medios atribuidos a una cuenta de GLPI, con el último termo de cada
     * uno.
     *
     * Las filas salen de lo guardado en configuracion_adicional (tipo, id,
     * nombre y serial de cada medio, que dejó glpi:sincronizar-medios): la
     * ficha no consulta a GLPI al abrirse —aunque GLPI no responda, el
     * listado se muestra—. La consulta a GLPI ocurre en dos momentos
     * puntuales: al abrir la ficha de un medio y al generar su termo. El
     * estado del termo se toma del historial completo en una sola consulta
     * local.
     *
     * @return list<array<string, mixed>>
     */
    public function mediosDe(GestorUser $gestorUser, UserSubsystemAccount $cuenta): array
    {
        $ultimos = $this->termos->ultimosPorMedio($gestorUser);

        $guardados = $cuenta->configuracion_adicional['medios'] ?? [];

        if (! is_array($guardados)) {
            return [];
        }

        $filas = [];

        foreach ($guardados as $guardado) {
            if (! is_array($guardado)) {
                continue;
            }

            $tipo = trim((string) ($guardado['tipo'] ?? ''));
            $id = trim((string) ($guardado['id'] ?? ''));

            if ($tipo === '' || $id === '') {
                continue;
            }

            $termo = $ultimos[$tipo.':'.$id] ?? null;

            // El nombre guardado al sincronizar es el enlace que abre la
            // ficha; si el medio aún no se sincronizó con nombre, vale el
            // del último termo y, en última instancia, «Tipo #id».
            $nombre = trim((string) ($guardado['nombre'] ?? ''));
            $nombre = $nombre !== '' ? $nombre : ($termo?->item_name ?: $this->mediosGlpi->etiquetaTipo($tipo).' #'.$id);

            $filas[] = [
                'Tipo' => $this->mediosGlpi->etiquetaTipo($tipo),
                'Descrição' => $nombre,
                'Termo' => $termo?->estado->etiqueta() ?? 'Sem termo',
                'termo' => $termo instanceof Termo
                    ? [
                        'id' => (string) $termo->id,
                        'estado' => $termo->estado->value,
                        'etiqueta' => $termo->estado->etiqueta(),
                        'vigente' => $termo->esVigente(),
                        'pdf' => route('gestor-users.termos.pdf', [$gestorUser, $termo]),
                    ]
                    : null,
                'medio' => ['tipo' => $tipo, 'id' => $id],
            ];
        }

        return $filas;
    }

    /**
     * El listado de medios tal como se pinta en el panel de GLPI.
     *
     * Lo comparten la carga inicial de la ficha (desde lo guardado) y la
     * sincronización en segundo plano al cargar (que devuelve este mismo
     * listado ya actualizado para repintar la tabla sin recargar).
     *
     * @return array{titulo: string, descripcion: string, columnas: list<string>, filas: list<array<string, mixed>>, aviso: ?string}
     */
    public function tablaMedios(GestorUser $gestorUser, UserSubsystemAccount $cuenta): array
    {
        // El listado sale de lo guardado (lo sincronizó
        // glpi:sincronizar-medios o la sincronización al cargar la ficha):
        // si nunca se sincronizó, no hay filas que mostrar y se dice, en
        // vez de un vacío que parece un usuario sin equipos.
        return [
            'titulo' => 'Meios no GLPI',
            'descripcion' => 'Equipamentos e dispositivos atribuídos a este usuário no GLPI.',
            'columnas' => $this->columnasMedios(),
            'filas' => $this->mediosDe($gestorUser, $cuenta),
            'aviso' => array_key_exists('medios', $cuenta->configuracion_adicional ?? [])
                ? null
                : 'Meios ainda não sincronizados. Execute glpi:sincronizar-medios para carregá-los.',
        ];
    }

    /**
     * Todos los termos del gestor, del más reciente al más antiguo.
     *
     * @return Collection<int, Termo>
     */
    public function termosDe(GestorUser $gestorUser): Collection
    {
        return $this->termos->historial($gestorUser);
    }

    /**
     * Los ids de termos de este gestor que ya se enviaron al cartorial
     * (consta en auditoría, igual que en el panel de DP).
     *
     * @return list<int>
     */
    public function idsTermosEnviadosCartorial(GestorUser $gestorUser): array
    {
        return AuditLog::query()
            ->where('action', AuditService::TERMO_ENVIADO_CARTORIAL)
            ->get(['payload'])
            ->filter(fn (AuditLog $log): bool => (int) ($log->payload['gestor_user_id'] ?? 0) === $gestorUser->id)
            ->map(fn (AuditLog $log): int => (int) ($log->payload['termo_id'] ?? 0))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * La ficha del cartorial, ocupando la fila entera de su sección.
     *
     * El bloque `cartorial` del propietario vive en Adagio, así que estos
     * datos no salen de lo guardado: se consultan allí por el CPF al
     * activar la pestaña (ver fichaCartorial()), no al cargar la página.
     * El panel solo marca que la ficha se carga en diferido.
     *
     * @return array{titulo: string, descripcion: string, ancho: string, campos: list<array{etiqueta: string, valor: ?string}>, ficha: array<string, mixed>}
     */
    private function panelCartorial(GestorUser $gestorUser): array
    {
        return [
            'titulo' => 'Cartorial',
            'descripcion' => '',
            'ancho' => 'completo',
            'campos' => [],
            'ficha' => ['pendiente' => true],
        ];
    }

    /**
     * El bloque `cartorial` del propietario en Adagio, ya mapeado para la vista.
     *
     * Se pide bajo demanda (endpoint al activar la pestaña) y la respuesta
     * de Adagio se cachea unos minutos por documento: la consulta externa
     * es la parte lenta de la ficha y repetirla en cada visita no aporta.
     * Un fallo no se cachea, así que la siguiente visita lo reintenta.
     *
     * Los campos sin valor (null, vacío o solo espacios) no se incluyen;
     * el 0 sí es un valor y se conserva. Las fechas van en d/m/Y y la
     * fecha-hora en d/m/Y H:i.
     *
     * @return array<string, mixed>
     */
    public function fichaCartorial(GestorUser $gestorUser): array
    {
        try {
            $usuario = $this->adagio->obtenerPropietarioPorDocumento($gestorUser->cpf);
        } catch (\Throwable) {
            return ['aviso' => 'Não foi possível consultar o cartorial no Adagio.'];
        }

        $cartorial = $usuario['cartorial'] ?? null;

        if (! is_array($cartorial)) {
            return ['sem_cartorial' => true];
        }

        $status = $cartorial['status'] ?? null;

        return [
            'iniciais' => $this->iniciaisCartorial((string) ($cartorial['nome_condutor'] ?? '')),
            'nome' => $this->textoCartorial($cartorial['nome_condutor'] ?? null),
            'funcao' => $this->textoCartorial($cartorial['funcao'] ?? null),
            // El nombre completo de la empresa se deriva del CNPJ del propio
            // cartorial (el que se muestra en la columna Vínculo): si el
            // CNPJ no es de una empresa del grupo, no hay nombre que mostrar.
            'empresa' => EmpresasGrupo::nombrePorCnpj((string) ($cartorial['cnpj'] ?? '')),
            'desde' => $this->dataCartorial($cartorial['contratacao'] ?? null),
            'afastamento' => $this->afastamentoCartorial($cartorial),
            'cadastro_ativo' => $status === true || $status === 1 || $status === '1',
            'conta_excluida' => filled($usuario['deleted_at'] ?? null),
            'columnas' => array_values(array_filter([
                ['titulo' => 'Pessoal', 'filas' => array_values(array_filter([
                    $this->linhaCartorial($cartorial, 'nome_social', 'Nome social'),
                    $this->linhaCartorial($cartorial, 'cpf_condutor_mascara', 'CPF'),
                    $this->linhaCartorial($cartorial, 'rg_condutor', 'RG'),
                    $this->linhaDataCartorial($cartorial, 'nascimento_condutor', 'Nascimento'),
                ]))],
                ['titulo' => 'Contato', 'filas' => array_values(array_filter([
                    $this->linhaCartorial($cartorial, 'celular', 'Celular'),
                    $this->linhaCartorial($cartorial, 'telefone', 'Telefone'),
                    $this->linhaCartorial($cartorial, 'email_empresarial', 'E-mail empresarial'),
                    $this->linhaCartorial($cartorial, 'codigo', 'Código'),
                ]))],
                ['titulo' => 'Vínculo', 'filas' => array_values(array_filter([
                    $this->linhaDataCartorial($cartorial, 'contratacao', 'Contratação'),
                    $this->linhaSituacaoCartorial($cartorial),
                    $this->linhaVinculoCartorial($cartorial),
                    $this->linhaCartorial($cartorial, 'departamento', 'Departamento'),
                    $this->linhaUfCartorial($cartorial),
                    $this->linhaCartorial($cartorial, 'cnpj', 'CNPJ'),
                ]))],
            ], fn (array $coluna): bool => $coluna['filas'] !== [])),
            'pie' => $this->pieCartorial($cartorial),
        ];
    }

    /**
     * Una fila etiqueta/valor si el campo viene con valor; null si no.
     *
     * @return ?array{etiqueta: string, valor: string}
     */
    private function linhaCartorial(array $cartorial, string $campo, string $etiqueta): ?array
    {
        $valor = $this->textoCartorial($cartorial[$campo] ?? null);

        return $valor !== null ? ['etiqueta' => $etiqueta, 'valor' => $valor] : null;
    }

    /**
     * @return ?array{etiqueta: string, valor: string}
     */
    private function linhaDataCartorial(array $cartorial, string $campo, string $etiqueta): ?array
    {
        $valor = $this->dataCartorial($cartorial[$campo] ?? null);

        return $valor !== null ? ['etiqueta' => $etiqueta, 'valor' => $valor] : null;
    }

    /**
     * @return ?array{etiqueta: string, valor: string}
     */
    private function linhaSituacaoCartorial(array $cartorial): ?array
    {
        $valor = $cartorial['colaborador_situacao_empresa'] ?? null;

        if (blank($valor)) {
            return null;
        }

        $rotulo = is_numeric($valor)
            ? (self::SITUACAO_CARTORIAL[(int) $valor] ?? trim((string) $valor))
            : trim((string) $valor);

        return ['etiqueta' => 'Situação na empresa', 'valor' => $rotulo];
    }

    /**
     * @return ?array{etiqueta: string, valor: string}
     */
    private function linhaVinculoCartorial(array $cartorial): ?array
    {
        $valor = $cartorial['vinculo'] ?? null;

        if (blank($valor)) {
            return null;
        }

        $rotulo = is_numeric($valor)
            ? ($this->adagio->rotuloVinculo($valor) ?? trim((string) $valor))
            : trim((string) $valor);

        return ['etiqueta' => 'Vínculo', 'valor' => $rotulo];
    }

    /**
     * @return ?array{etiqueta: string, valor: string}
     */
    private function linhaUfCartorial(array $cartorial): ?array
    {
        $valor = $cartorial['uf'] ?? null;

        if (blank($valor)) {
            return null;
        }

        $rotulo = is_numeric($valor)
            ? ($this->adagio->rotuloUf($valor) ?? trim((string) $valor))
            : trim((string) $valor);

        return ['etiqueta' => 'UF', 'valor' => $rotulo];
    }

    /**
     * Texto listo para mostrar: null si no escalar o viene vacío (el 0 se conserva).
     */
    private function textoCartorial(mixed $valor): ?string
    {
        if (! is_scalar($valor)) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    private function dataCartorial(mixed $valor): ?string
    {
        $data = $this->fechaCartorial($valor);

        return $data?->format('d/m/Y');
    }

    private function dataHoraCartorial(mixed $valor): ?string
    {
        if (blank($valor) || ! is_scalar($valor)) {
            return null;
        }

        try {
            return Carbon::parse((string) $valor)->format('d/m/Y H:i');
        } catch (\Throwable) {
            return $this->textoCartorial($valor);
        }
    }

    private function fechaCartorial(mixed $valor): ?Carbon
    {
        if (blank($valor) || ! is_scalar($valor)) {
            return null;
        }

        try {
            return Carbon::parse((string) $valor)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * "Afastado dd/mm a dd/mm/aaaa" solo si hoy cae entre el inicio y el fin
     * del afastamiento, ambas inclusive; si no, null (sin etiqueta).
     */
    private function afastamentoCartorial(array $cartorial): ?string
    {
        $inicio = $this->fechaCartorial($cartorial['colaborador_afastamento_data_inicial'] ?? null);
        $fin = $this->fechaCartorial($cartorial['colaborador_afastamento_data_final'] ?? null);

        if ($inicio === null || $fin === null) {
            return null;
        }

        $hoy = now()->startOfDay();

        if ($hoy->lt($inicio) || $hoy->gt($fin)) {
            return null;
        }

        return 'Afastado '.$inicio->format('d/m').' a '.$fin->format('d/m/Y');
    }

    private function pieCartorial(array $cartorial): ?string
    {
        $partes = [];

        $id = $this->textoCartorial($cartorial['id_cartorial_dado'] ?? null);

        if ($id !== null) {
            $partes[] = 'Cartorial nº '.$id;
        }

        $creado = $this->dataHoraCartorial($cartorial['created_at'] ?? null);

        if ($creado !== null) {
            $partes[] = 'criado em '.$creado;
        }

        $actualizado = $this->dataHoraCartorial($cartorial['updated_at'] ?? null);

        if ($actualizado !== null) {
            $partes[] = 'atualizado em '.$actualizado;
        }

        return $partes !== [] ? implode(' · ', $partes) : null;
    }

    private function iniciaisCartorial(string $nome): string
    {
        $partes = array_values(array_filter(preg_split('/\s+/', trim($nome)) ?: []));

        if ($partes === []) {
            return '';
        }

        if (count($partes) === 1) {
            return Str::upper(mb_substr($partes[0], 0, 2));
        }

        return Str::upper(mb_substr($partes[0], 0, 1).mb_substr($partes[count($partes) - 1], 0, 1));
    }

    /**
     * Los medios atribuidos al usuario en GLPI.
     *
     * La pestaña Termos muestra los medios, no la cuenta que los declara:
     * la fila de login/id externo de GLPI no va en este panel. Sin cuenta en
     * GLPI no hay medios que atribuir y el panel lo dice con `sin_cuenta`.
     *
     * @return array{titulo: string, descripcion: string, ancho: string, campos: list<array{etiqueta: string, valor: ?string}>, tabla?: array{titulo: string, descripcion: string, columnas: list<string>, filas: list<array<string, mixed>>}, sin_cuenta: bool}
     */
    private function panelMediosGlpi(GestorUser $gestorUser): array
    {
        $cuenta = $this->cuentaDe($gestorUser, 'glpi');

        if ($cuenta === null) {
            return [
                'titulo' => 'Meios no GLPI',
                'descripcion' => 'Equipamentos e dispositivos atribuídos a este usuário no GLPI.',
                'ancho' => 'completo',
                'campos' => [],
                'sin_cuenta' => true,
            ];
        }

        return [
            'titulo' => 'Meios no GLPI',
            'descripcion' => 'Equipamentos e dispositivos atribuídos a este usuário no GLPI.',
            'ancho' => 'completo',
            'campos' => [],
            'sin_cuenta' => false,
            'tabla' => $this->tablaMedios($gestorUser, $cuenta),
        ];
    }

    /**
     * La cuenta de esta persona en un subsistema, si la tiene.
     */
    private function cuentaDe(GestorUser $gestorUser, string $slug): ?UserSubsystemAccount
    {
        return $gestorUser->subsystemAccounts->first(
            fn (UserSubsystemAccount $cuenta): bool => $cuenta->subsystem?->slug === $slug,
        );
    }
}
