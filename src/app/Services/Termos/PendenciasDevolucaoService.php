<?php

namespace App\Services\Termos;

use App\Enums\TermoEstado;
use App\Enums\TermoTipo;
use App\Models\GestorUser;
use App\Models\PendenciaDevolucaoRevision;
use App\Models\Termo;
use App\Models\User;
use App\Models\UserSubsystemAccount;
use App\Services\Subsystems\AdagioService;
use App\Services\Subsystems\CartorialService;
use App\Services\Subsystems\GlpiMediosService;

/**
 * Pendencias de devolución de un gestor: los medios que todavía deben un
 * termo de devolução, para preparar una desligação/baja con todo conferido.
 *
 * Se cruzan tres fuentes, porque ninguna por sí sola dice la verdad:
 *
 *  - GLPI: los medios atribuidos hoy a la persona (se sincronizan igual que
 *    en la ficha, con su tipo, nombre y serial).
 *  - Los termos locales: entrega/devolução con su medio exacto
 *    (tipo+id), que es el pareo preciso.
 *  - El cartorial en Adagio: los documentos de entrega (96/97/98/275/666) y
 *    de devolução (765) que ya están registrados allí. Esos solo dicen el
 *    *tipo* del documento, no qué equipo es, así que nunca cierran una
 *    pendencia por sí solos: la marcan para revisión manual («revisar
 *    pareo») y DP abre los documentos antes de decidir.
 *
 * El resultado no crea termos: lista lo que falta y por qué, para que el
 * personal lo valore y emita las devoluciones que correspondan.
 */
class PendenciasDevolucaoService
{
    /** Tipos de documento en Adagio que son termos de entrega de equipo. */
    private const ENTREGAS_CARTORIAL = [
        96 => 'Phone',
        97 => 'chip',
        98 => 'Computer',
        275 => 'uniforme',
        666 => 'generico',
    ];

    private const DEVOLUCAO_CARTORIAL = 765;

    public function __construct(
        private readonly GlpiMediosService $mediosGlpi,
        private readonly CartorialService $cartorial,
        private readonly AdagioService $adagio,
    ) {}

    /**
     * Las pendencias de devolução del gestor indicado.
     *
     * @return array{gestor_id: int, pendencias: list<array<string, mixed>>, avisos: list<string>}
     */
    public function generarPendencias(int|string $gestorId): array
    {
        $gestor = GestorUser::query()->findOrFail($gestorId);
        $avisos = [];
        $entradas = []; // clave "Tipo:id" (o "cartorial:…") => datos de trabajo

        $cuentaGlpi = $this->cuentaDe($gestor, 'glpi');
        $cuentaAdagio = $this->cuentaDe($gestor, 'adagio');

        $this->cargarMediosGlpi($cuentaGlpi, $entradas, $avisos);
        $this->cargarTermosLocales($gestor, $entradas);
        $this->cruzarConCartorial($cuentaAdagio, $entradas, $avisos);

        $pendencias = [];

        foreach ($entradas as $entrada) {
            $pendencia = $this->entregaPendencia($entrada);

            if ($pendencia !== null) {
                $pendencias[] = $pendencia;
            }
        }

        usort($pendencias, function (array $a, array $b): int {
            $orden = ['criar_devolucao' => 0, 'acompanhar_devolucao' => 1, 'revisar_pareo' => 2];

            return (($orden[$a['accion']] ?? 9) <=> ($orden[$b['accion']] ?? 9))
                ?: strcmp((string) ($a['nombre'] ?? ''), (string) ($b['nombre'] ?? ''));
        });

        return [
            'gestor_id' => $gestor->id,
            'pendencias' => $this->sinRevisadas($gestor->id, $pendencias),
            'avisos' => $avisos,
        ];
    }

    /**
     * Marca una pendencia como revisada por DP y devuelve la lista fresca.
     *
     * La marca vale para esa firma de documentos: si el cartorial suma o
     * cambia un documento de la pendencia, la firma cambia y vuelve a
     * salir en la generación siguiente.
     *
     * @return array{gestor_id: int, pendencias: list<array<string, mixed>>, avisos: list<string>}
     */
    public function marcarRevisada(int|string $gestorId, string $clave, string $firmaDocumentos, string $accion, User $revisor): array
    {
        PendenciaDevolucaoRevision::query()->firstOrCreate([
            'gestor_user_id' => (int) $gestorId,
            'clave' => $clave,
            'firma_documentos' => $firmaDocumentos,
        ], [
            'accion' => $accion,
            'revisado_por' => $revisor->id,
        ]);

        return $this->generarPendencias($gestorId);
    }

    /**
     * @param  list<array<string, mixed>>  $pendencias
     * @return list<array<string, mixed>>
     */
    private function sinRevisadas(int $gestorId, array $pendencias): array
    {
        if ($pendencias === []) {
            return $pendencias;
        }

        $revisadas = PendenciaDevolucaoRevision::query()
            ->where('gestor_user_id', $gestorId)
            ->get(['clave', 'firma_documentos'])
            ->mapWithKeys(fn (PendenciaDevolucaoRevision $revision): array => [
                $revision->clave.'|'.$revision->firma_documentos => true,
            ]);

        if ($revisadas->isEmpty()) {
            return $pendencias;
        }

        return array_values(array_filter($pendencias, fn (array $pendencia): bool => ! isset($revisadas[$pendencia['clave'].'|'.$pendencia['documentos_firma']])));
    }

    /**
     * Medios atribuidos hoy en GLPI (sincronizados como en la ficha).
     *
     * @param  array<string, array<string, mixed>>  $entradas
     * @param  list<string>  $avisos
     */
    private function cargarMediosGlpi(?UserSubsystemAccount $cuenta, array &$entradas, array &$avisos): void
    {
        if ($cuenta === null || $cuenta->subsystem === null) {
            return;
        }

        $this->mediosGlpi->sincronizarMedios($cuenta);

        if ($this->mediosGlpi->falloEnUltimaConsulta()) {
            $avisos[] = 'Não foi possível consultar os meios no GLPI; a lista pode estar incompleta.';
        }

        foreach ($this->mediosGlpi->medios($cuenta) as $fila) {
            $tipo = $fila['medio']['tipo'] ?? null;
            $id = $fila['medio']['id'] ?? null;

            if (! is_string($tipo) || $tipo === '' || $id === null || (string) $id === '') {
                continue;
            }

            $clave = $tipo.':'.(string) $id;
            $entradas[$clave] = array_merge($entradas[$clave] ?? [], [
                'clave' => $clave,
                'item_type' => $tipo,
                'item_id' => (string) $id,
                'nombre' => $fila['Descrição'] ?? null,
                'serial' => $fila['Nº de Série'] ?? null,
                'fuentes' => ['GLPI'],
                'documentos' => [],
            ]);
        }
    }

    /**
     * Termos locales de entrega/devolução, pareados por medio exacto.
     *
     * @param  array<string, array<string, mixed>>  $entradas
     */
    private function cargarTermosLocales(GestorUser $gestor, array &$entradas): void
    {
        // Solo las columnas del pareo: el snapshot `datos` trae las fotos
        // del equipo en base64 y cargarlas aquí dispara la memoria de
        // ordenación de MySQL en gestores con muchos termos (1038).
        $termos = Termo::query()
            ->select(['id', 'item_type', 'item_id', 'item_name', 'item_serial', 'tipo', 'estado'])
            ->where('gestor_user_id', $gestor->id)
            ->whereIn('tipo', [TermoTipo::Entrega->value, TermoTipo::Devolucion->value])
            ->vigentes()
            ->orderBy('id')
            ->get();

        foreach ($termos as $termo) {
            $clave = $termo->item_type.':'.(string) $termo->item_id;
            $entrada = $entradas[$clave] ?? [
                'clave' => $clave,
                'item_type' => $termo->item_type,
                'item_id' => (string) $termo->item_id,
                'nombre' => $termo->item_name,
                'serial' => $termo->item_serial,
                'fuentes' => [],
                'documentos' => [],
            ];

            if ($termo->tipo === TermoTipo::Entrega) {
                $entrada['nombre'] ??= $termo->item_name;
                $entrada['serial'] ??= $termo->item_serial;
                $entrada['termo_entrega_id'] = $termo->id;
                $entrada['fuentes'] = array_values(array_unique([...$entrada['fuentes'], 'Termo de entrega']));
            } elseif ($termo->estado === TermoEstado::Firmado) {
                $entrada['devolucao_firmada'] = true;
                $entrada['termo_devolucao_id'] = $termo->id;
                $entrada['fuentes'] = array_values(array_unique([...$entrada['fuentes'], 'Termo de devolução']));
            } else {
                // Gerado/enviado: la devolução existe pero aún no cierra.
                $entrada['devolucao_en_curso_id'] = $termo->id;
                $entrada['fuentes'] = array_values(array_unique([...$entrada['fuentes'], 'Termo de devolução']));
            }

            $entradas[$clave] = $entrada;
        }
    }

    /**
     * Documentos de entrega/devolução que ya están en el cartorial (Adagio).
     *
     * Esos documentos no identifican el medio: solo el tipo del documento.
     * Por eso se adjuntan a la entrada que ya existe cuando pueden ser el
     * mismo documento que el termo local (conteo por tipo), y lo que sobra
     * se presenta como posible pareo a revisar, nunca como cerrado.
     *
     * @param  array<string, array<string, mixed>>  $entradas
     * @param  list<string>  $avisos
     */
    private function cruzarConCartorial(?UserSubsystemAccount $cuenta, array &$entradas, array &$avisos): void
    {
        // El id se resuelve como en el job de envío (configuración, meta
        // legado y, si no está en ninguna, sincronizar desde Adagio): una
        // cuenta antigua puede tenerlo solo en `meta`, y ni así hay que
        // dejar de mirar su cartorial — ahí es donde viven los termos de
        // devolução (tipo 765), nunca como entrega.
        $idCartorialDado = null;

        if ($cuenta !== null && $cuenta->subsystem !== null) {
            try {
                $idCartorialDado = $this->adagio->resolverIdCartorialDado($cuenta);
            } catch (\Throwable) {
                $idCartorialDado = null;
            }
        }

        if (blank($idCartorialDado)) {
            $avisos[] = 'O gestor não tem cartorial no Adagio; a conferência usou apenas GLPI e os termos locais.';

            return;
        }

        $resultado = $this->cartorial->obtenerDocumentos(
            $idCartorialDado,
            $cuenta->subsystem,
        );

        if (! $resultado->success) {
            $avisos[] = 'Não foi possível consultar os documentos no cartorial.';

            return;
        }

        $entregas = [];
        $devoluciones = [];

        foreach ($resultado->raw['arquivos'] ?? [] as $archivo) {
            if (! is_array($archivo)) {
                continue;
            }

            $tipo = (int) ($archivo['arquivo_type'] ?? 0);
            $documento = [
                'id' => $archivo['id'] ?? null,
                'tipo' => $tipo,
                'tipo_nombre' => $archivo['tipo_nombre'] ?? null,
                'url' => $archivo['url'] ?? $archivo['src'] ?? null,
                'data_vencimento' => $archivo['pivot']['data_vencimento'] ?? null,
            ];

            if (isset(self::ENTREGAS_CARTORIAL[$tipo])) {
                $documento['papel'] = 'entrega';
                $documento['papel_etiqueta'] = 'Entrega';
                $categoria = self::ENTREGAS_CARTORIAL[$tipo];
                $entregas[$categoria][] = $documento;
            } elseif ($tipo === self::DEVOLUCAO_CARTORIAL) {
                $documento['papel'] = 'devolucao';
                $documento['papel_etiqueta'] = 'Devolução';
                $devoluciones[] = $documento;
            }
        }

        // Entrega del cartorial que ya representa un termo local no duplica:
        // se adjunta a su entrada y deja de contar como sobrante.
        $representadas = $this->entregasLocalesPorCategoria($entradas);
        $genericasRepresentadas = 0;

        foreach ($entradas as $entrada) {
            if (isset($entrada['termo_entrega_id'])) {
                $genericasRepresentadas++;
            }
        }

        foreach ($entregas as $categoria => $documentos) {
            $yaRepresentadas = $categoria === 'generico'
                ? $genericasRepresentadas
                : ($representadas[$categoria] ?? 0);

            foreach (array_slice($documentos, $yaRepresentadas) as $documento) {
                $this->adjuntarEntregaCartorial($entradas, $categoria, $documento);
            }
        }

        // Lo mismo con las devoluções del cartorial: las que ya cubre un
        // termo local firmado no son un pareo a revisar.
        $devolucionesRepresentadas = 0;

        foreach ($entradas as $entrada) {
            if (! empty($entrada['devolucao_firmada'])) {
                $devolucionesRepresentadas++;
            }
        }

        foreach (array_slice($devoluciones, $devolucionesRepresentadas) as $documento) {
            $this->adjuntarDevolucaoCartorial($entradas, $documento);
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $entradas
     * @return array<string, int> categoría de Adagio => termos locales de entrega
     */
    private function entregasLocalesPorCategoria(array $entradas): array
    {
        $conteo = [];

        foreach ($entradas as $entrada) {
            if (! isset($entrada['termo_entrega_id'])) {
                continue;
            }

            $categoria = $this->categoriaDe($entrada['item_type'] ?? null);
            $conteo[$categoria] = ($conteo[$categoria] ?? 0) + 1;
        }

        return $conteo;
    }

    /**
     * La categoría de Adagio que le toca a un medio de GLPI.
     */
    private function categoriaDe(?string $itemType): string
    {
        return match ($itemType) {
            'Phone' => 'Phone',
            'Computer' => 'Computer',
            default => 'generico',
        };
    }

    /**
     * Adjunta un documento de entrega del cartorial a la entrada del medio
     * si existe una sin entrega local de esa categoría; si no, crea una
     * entrada solo-cartorial para revisarla.
     *
     * @param  array<string, array<string, mixed>>  $entradas
     * @param  array<string, mixed>  $documento
     */
    private function adjuntarEntregaCartorial(array &$entradas, string $categoria, array $documento): void
    {
        foreach ($entradas as $clave => $entrada) {
            $mismaCategoria = $categoria === 'generico'
                || $this->categoriaDe($entrada['item_type'] ?? null) === $categoria;

            if ($mismaCategoria && ! isset($entrada['termo_entrega_id']) && empty($entrada['solo_cartorial'])) {
                $entradas[$clave]['documentos'][] = $documento;
                $entradas[$clave]['fuentes'] = array_values(array_unique([...$entradas[$clave]['fuentes'], 'Cartorial']));
                $entradas[$clave]['tiene_entrega_cartorial'] = true;

                return;
            }
        }

        $clave = 'cartorial:'.$documento['tipo'].':'.($documento['id'] ?? count($entradas));

        $entradas[$clave] = [
            'clave' => $clave,
            'item_type' => match ($categoria) {
                'Phone' => 'Phone',
                'Computer' => 'Computer',
                default => null,
            },
            'item_id' => null,
            'nombre' => $documento['tipo_nombre'],
            'serial' => null,
            'solo_cartorial' => true,
            'fuentes' => ['Cartorial'],
            'documentos' => [$documento],
            'tiene_entrega_cartorial' => true,
            'categoria_cartorial' => $categoria,
        ];
    }

    /**
     * Adjunta una devolução suelta del cartorial a la primera pendencia que
     * pueda ser suya (sin medio en GLPI primero; luego cualquier abierta
     * del mismo tipo). Queda marcada para revisión, no como cerrada.
     *
     * @param  array<string, array<string, mixed>>  $entradas
     * @param  array<string, mixed>  $documento
     */
    private function adjuntarDevolucaoCartorial(array &$entradas, array $documento): void
    {
        $candidatas = array_filter($entradas, fn (array $entrada): bool => empty($entrada['devolucao_firmada'])
            && ! isset($entrada['devolucao_en_curso_id'])
            && empty($entrada['devolucao_cartorial_adjunta']));

        $elegida = null;

        foreach ($candidatas as $clave => $entrada) {
            if (! empty($entrada['solo_cartorial'])) {
                $elegida = $clave;

                break;
            }
        }

        $elegida ??= array_key_first($candidatas);

        if ($elegida === null) {
            return;
        }

        $entradas[$elegida]['documentos'][] = $documento;
        $entradas[$elegida]['fuentes'] = array_values(array_unique([...$entradas[$elegida]['fuentes'], 'Cartorial']));
        $entradas[$elegida]['devolucao_cartorial_adjunta'] = true;
    }

    /**
     * La pendencia de una entrada, o null si ya tiene su devolução firmada.
     *
     * @param  array<string, mixed>  $entrada
     * @return array<string, mixed>|null
     */
    private function entregaPendencia(array $entrada): ?array
    {
        if (! empty($entrada['devolucao_firmada'])) {
            return null;
        }

        $itemType = $entrada['item_type'] ?? null;

        if (isset($entrada['devolucao_en_curso_id'])) {
            $accion = 'acompanhar_devolucao';
            $accionEtiqueta = 'Acompanhar devolução';
            $motivo = 'Já existe um termo de devolução em andamento para este meio; falta concluí-lo.';
        } elseif (! empty($entrada['devolucao_cartorial_adjunta'])) {
            $accion = 'revisar_pareo';
            $accionEtiqueta = 'Revisar documentos';
            $motivo = 'Há um termo de devolução no cartorial que pode ser deste meio; confira os documentos antes de criar outro.';
        } else {
            $accion = 'criar_devolucao';
            $accionEtiqueta = 'Criar termo de devolução';
            $motivo = match (true) {
                in_array('GLPI', $entrada['fuentes'], true) => 'Meio atribuído no GLPI sem termo de devolução registrado.',
                ! empty($entrada['solo_cartorial']) => 'Termo de entrega registrado no cartorial sem devolução correspondente.',
                default => 'Termo de entrega registrado sem devolução correspondente.',
            };
        }

        return [
            'clave' => $entrada['clave'],
            'documentos_firma' => $this->firmaDocumentos($entrada['clave'], $accion, $entrada['documentos']),
            'item_type' => $itemType,
            'item_id' => $entrada['item_id'] ?? null,
            'item_tipo' => $itemType ? $this->mediosGlpi->etiquetaTipo($itemType) : null,
            'nombre' => $entrada['nombre'] ?: ($itemType ? $itemType.' #'.$entrada['item_id'] : 'Documento no cartorial'),
            'serial' => $entrada['serial'] ?? null,
            'accion' => $accion,
            'accion_etiqueta' => $accionEtiqueta,
            'motivo' => $motivo,
            'fuentes' => $entrada['fuentes'],
            'documentos_cartorial' => $entrada['documentos'],
            'termo_entrega_id' => $entrada['termo_entrega_id'] ?? null,
            'termo_devolucao_id' => $entrada['termo_devolucao_id'] ?? $entrada['devolucao_en_curso_id'] ?? null,
        ];
    }

    /**
     * Huella de la pendencia a efectos de revisión: medio, acción y los
     * documentos del cartorial que la componen (papel+id, ordenados).
     *
     * @param  list<array<string, mixed>>  $documentos
     */
    private function firmaDocumentos(string $clave, string $accion, array $documentos): string
    {
        $partes = array_map(
            fn (array $documento): string => ($documento['papel'] ?? '').':'.($documento['id'] ?? ''),
            $documentos,
        );
        sort($partes);

        return hash('sha256', $clave.'|'.$accion.'|'.implode('|', $partes));
    }

    private function cuentaDe(GestorUser $gestor, string $slug): ?UserSubsystemAccount
    {
        return $gestor->subsystemAccounts()
            ->whereHas('subsystem', fn ($query) => $query->where('slug', $slug))
            ->with('subsystem')
            ->first();
    }
}
