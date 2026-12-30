<?php

namespace App\Services\Subsystems;

use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Lee los medios (equipos y dispositivos) atribuidos a un usuario en GLPI.
 *
 * En GLPI los medios son los "itens" de tipo Computer, Peripheral, Phone,
 * Monitor o Printer, y el vínculo con la persona son las columnas `users_id`
 * (usuarios asignados) y `users_id_tech` (usuarios técnicos) de cada tipo de
 * equipo. La API no expone un endpoint único para "los equipos de este
 * usuario", así que el camino es el que usa el propio GLPI en su pestaña
 * "Ítens utilizados": buscar por criterio de usuario y leer cada equipo.
 *
 * Dos detalles de la API que condicionan cómo se busca, y que se comprobaron
 * contra la instancia real:
 *
 *  - El criterio de búsqueda de un dropdown (el usuario) sí acepta el id del
 *    usuario con `equals`, que es lo preciso: con `contains` el mismo
 *    criterio trae homónimos ("ana" trae "alana.barbosa") y obliga a filtrar
 *    el resultado a posteriori.
 *  - El número de la opción de búsqueda de cada columna es distinto en cada
 *    tipo de equipo, así que se lee de `listSearchOptions` en vez de fijarlo.
 *    Y hace falta pedirlo con `raw`, porque sin ese parámetro la API no
 *    devuelve el `linkfield`, que es por donde se reconoce cada columna.
 *
 * Extiende GlpiService para reutilizar su sesión (initSession + Session-Token
 * cacheado): es la misma autenticación que la de escritura, y el token que
 * GLPI ya tiene cacheado.
 */
class GlpiMediosService extends GlpiService
{
    /**
     * Tipos de equipo que se consultan si el subsistema no dice lo contrario.
     *
     * @var list<string>
     */
    private const TIPOS_PADRAO = ['Computer', 'Peripheral', 'Phone', 'Monitor', 'Printer'];

    /**
     * Etiquetas en portugués de cada tipo de equipo.
     *
     * @var array<string, string>
     */
    private const TIPOS = [
        'Computer' => 'Computador',
        'Peripheral' => 'Periférico',
        'Phone' => 'Celular',
        'Monitor' => 'Monitor',
        'Printer' => 'Impressora',
        'NetworkEquipment' => 'Equipamento de rede',
    ];

    /**
     * Fallos de GLPI durante la última consulta del listado.
     *
     * Sirve para no confundir "este usuario no tiene medios" con "GLPI no
     * respondió": un listado vacío causado por un fallo de red no se cachea,
     * porque si no el inventario aparecería vacío durante los minutos que
     * dure la caché aunque GLPI ya esté de vuelta.
     */
    private int $fallos = 0;

    /**
     * Formatos que GD puede leer para componer las fotos del termo.
     *
     * @var list<string>
     */
    private const MIMES_IMAGEN = [
        'image/png',
        'image/jpeg',
        'image/gif',
        'image/webp',
        'image/bmp',
    ];

    /**
     * Los medios atribuidos a la persona, listos para pintarse.
     *
     * @return list<array<string, ?string>>
     */
    public function medios(UserSubsystemAccount $cuenta): array
    {
        $subsistema = $cuenta->subsystem;
        $usuario = trim((string) $cuenta->external_account_id);

        if ($subsistema === null || $usuario === '') {
            return [];
        }

        // La atribución de equipos cambia poco y la ficha se abre en cada
        // consulta: sin caché, cada visita pagaría varias llamadas a GLPI.
        $cacheKey = "glpi:medios:{$subsistema->id}:{$usuario}";
        $cacheados = Cache::get($cacheKey);

        if (is_array($cacheados)) {
            return $cacheados;
        }

        $this->fallos = 0;

        $filas = $this->consultarMedios($subsistema, $usuario);

        // Solo se cachea lo que GLPI ha confirmado. Si alguna llamada falló,
        // el listado está incompleto y se vuelve a intentarlo en la siguiente
        // visita en vez de dejar un vacío en la caché.
        if ($this->fallos === 0) {
            Cache::put($cacheKey, $filas, now()->addMinutes(5));
        }

        return $filas;
    }

    /**
     * Consulta los medios del usuario en GLPI y los deja en
     * `configuracion_adicional` de su cuenta (`medios` + `tem_meios`).
     *
     * De cada medio se guarda su referencia —tipo e id—, que es lo que
     * permite volver a pedir su detalle a GLPI, más el nombre y el serial
     * tal como vinieron en el listado: con eso la ficha los muestra sin
     * consultar a GLPI en cada visita. El resto del detalle (estado,
     * ubicación…) se consulta al abrir el medio.
     *
     * Si la consulta falló (ver falloEnUltimaConsulta()), no se toca lo
     * guardado y se devuelve la lista ya guardada, si la hay: un fallo de
     * GLPI no debe borrar el inventario conocido. Con $persistir=false
     * (dry-run) la lista calculada queda solo en la instancia recibida.
     *
     * @return list<array{tipo: ?string, id: ?string, nombre: ?string, serial: ?string}>
     */
    public function sincronizarMedios(UserSubsystemAccount $cuenta, bool $persistir = true): array
    {
        // medios() solo reinicia el contador en el camino sin caché; sin
        // esto, un fallo de la cuenta anterior contaminaría a esta si su
        // listado viene de la caché.
        $this->fallos = 0;

        $filas = $this->medios($cuenta);

        if ($this->falloEnUltimaConsulta()) {
            return $cuenta->configuracion_adicional['medios'] ?? [];
        }

        $medios = array_values(array_map(fn (array $fila): array => [
            'tipo' => $fila['medio']['tipo'] ?? null,
            'id' => $fila['medio']['id'] ?? null,
            'nombre' => $fila['Descrição'] ?? null,
            'serial' => $fila['Nº de Série'] ?? null,
        ], $filas));

        $configuracion = $cuenta->configuracion_adicional ?? [];
        $configuracion['medios'] = $medios;
        $configuracion['tem_meios'] = $medios !== [];

        // Comparación laxa (`!=`) a propósito: el orden de las claves de un
        // JSON guardado no es el de este array (MySQL lo devuelve canonizado,
        // p. ej. `id` antes que `tipo`), y un !== vería «cambio» en cada
        // sincronización periódica, reescribiendo lo ya guardado y llenando
        // el histórico de entradas sin contenido.
        if ($configuracion != ($cuenta->configuracion_adicional ?? [])) {
            $cuenta->forceFill(['configuracion_adicional' => $configuracion]);

            if ($persistir) {
                $cuenta->save();
            }
        }

        return $medios;
    }

    /**
     * Si la última consulta del listado falló por cualquier motivo.
     *
     * Sirve para distinguir "este usuario no tiene medios" de "no se pudo
     * consultar el inventario": en el segundo caso el listado vacío es una
     * falta de información, no una información.
     */
    public function falloEnUltimaConsulta(): bool
    {
        return $this->fallos > 0;
    }

    /**
     * Las columnas del listado de medios.
     *
     * @return list<string>
     */
    public function columnas(): array
    {
        return [
            'Tipo',
            'Descrição',
            'Nº de Série',
            'Status',
            'Localização',
            'Atribuído em',
        ];
    }

    /**
     * @return list<array<string, ?string>>
     */
    private function consultarMedios(Subsystem $subsistema, string $usuario): array
    {
        $filas = [];

        foreach ($this->tipos($subsistema) as $tipo) {
            foreach ($this->itemsDelUsuario($subsistema, $tipo, $usuario) as $item) {
                $filas[] = $this->fila($tipo, $item, $subsistema);
            }

            if ($this->fallos > 0) {
                // GLPI no respondió: los demás tipos de equipo fallarán igual
                // y solo harían esperar al operador (una espera por tipo).
                break;
            }
        }

        return $filas;
    }

    /**
     * El detalle de un medio, tal como está en el inventario de GLPI.
     *
     * @return array{datos: array<string, ?string>, url_inventario: ?string}|null
     */
    public function medio(Subsystem $subsistema, string $tipo, string $id): ?array
    {
        if (! $this->esTipoValido($subsistema, $tipo) || ! ctype_digit($id)) {
            return null;
        }

        $item = $this->item($subsistema, $tipo, $id);

        if ($item === null) {
            return null;
        }

        return [
            'datos' => $this->datos($tipo, $item),
            'url_inventario' => $this->urlInventario($subsistema, $tipo, $id),
        ];
    }

    /**
     * Asigna el medio al usuario de GLPI indicado (`users_id` numérico).
     *
     * @return array{ok: bool, mensaje: ?string}
     */
    public function asignarUsuario(Subsystem $subsistema, string $tipo, string $id, int $glpiUserId): array
    {
        if ($glpiUserId <= 0) {
            return ['ok' => false, 'mensaje' => 'Não foi possível atribuir o meio ao usuário.'];
        }

        return $this->fijarUsuarioMedio(
            $subsistema,
            $tipo,
            $id,
            ['users_id' => $glpiUserId],
            ['users_id' => $glpiUserId],
            [$glpiUserId],
        );
    }

    /**
     * Desasigna el medio del usuario de GLPI indicado: limpia el campo —
     * `users_id` o `users_id_tech`— en el que ese usuario aparezca.
     *
     * @return array{ok: bool, mensaje: ?string}
     */
    public function desasignarUsuario(Subsystem $subsistema, string $tipo, string $id, int $glpiUserId): array
    {
        if ($glpiUserId <= 0) {
            return ['ok' => false, 'mensaje' => 'Não foi possível desatribuir o meio do usuário.'];
        }

        // Sin expand_dropdowns, users_id/users_id_tech vienen numéricos.
        try {
            $actual = $this->http($subsistema)->get('/'.$tipo.'/'.$id);
        } catch (Throwable) {
            $actual = null;
        }

        if ($actual === null || $actual->failed()) {
            return ['ok' => false, 'mensaje' => 'Não foi possível consultar o meio no GLPI.'];
        }

        $input = [];
        $esperado = [];

        foreach (['users_id', 'users_id_tech'] as $campo) {
            if ((string) ($actual->json($campo) ?? '') === (string) $glpiUserId) {
                $input[$campo] = 0;
                $esperado[$campo] = 0;
            }
        }

        if ($input === []) {
            $input = ['users_id' => 0];
            $esperado = ['users_id' => 0];
        }

        return $this->fijarUsuarioMedio($subsistema, $tipo, $id, $input, $esperado, [$glpiUserId]);
    }

    /**
     * Fija los campos de usuario del medio vía `PUT /{itemtype}/{id}` de
     * la API legacy, lo verifica leyendo el medio después (GLPI puede
     * responder 200 sin aplicar el cambio si el usuario no está en la
     * entidad) e invalida la caché de medios de los usuarios afectados:
     * sin eso, el listado seguiría mostrando el estado anterior.
     *
     * @param  array<string, int>  $input  Campos a fijar (users_id/users_id_tech).
     * @param  array<string, int>  $esperado  Valores esperados tras el PUT, por campo.
     * @param  list<int>  $usuariosCache  Usuarios GLPI cuya caché de medios se invalida.
     * @return array{ok: bool, mensaje: ?string}
     */
    private function fijarUsuarioMedio(
        Subsystem $subsistema,
        string $tipo,
        string $id,
        array $input,
        array $esperado,
        array $usuariosCache,
    ): array {
        if (! $this->esTipoValido($subsistema, $tipo) || ! ctype_digit($id) || $input === []
            || collect($esperado)->contains(fn (int $valor): bool => $valor < 0)) {
            return ['ok' => false, 'mensaje' => 'Não foi possível atualizar o usuário do meio.'];
        }

        try {
            $respuesta = $this->http($subsistema)->put('/'.$tipo.'/'.$id, [
                'input' => $input,
            ]);
        } catch (Throwable $exception) {
            $this->log('Não foi possível atualizar o usuário de um meio no GLPI', [
                'tipo' => $tipo,
                'id' => $id,
                'error' => $exception->getMessage(),
            ]);

            return ['ok' => false, 'mensaje' => 'Não foi possível atualizar o usuário do meio.'];
        }

        if ($respuesta->failed()) {
            $this->log('GLPI recusou atualizar o usuário de um meio', [
                'tipo' => $tipo,
                'id' => $id,
                'http_status' => $respuesta->status(),
                'respuesta' => $respuesta->body(),
            ]);

            return ['ok' => false, 'mensaje' => 'O GLPI recusou atualizar o usuário do meio.'];
        }

        // Sin expand_dropdowns, los ids de usuario vienen numéricos.
        try {
            $verificacion = $this->http($subsistema)->get('/'.$tipo.'/'.$id);
        } catch (Throwable) {
            $verificacion = null;
        }

        $verificado = $verificacion !== null && ! $verificacion->failed();

        if ($verificado) {
            foreach ($esperado as $campo => $valorEsperado) {
                $valorActual = (string) ($verificacion->json($campo) ?? '');

                if ($valorEsperado === 0 ? ! in_array($valorActual, ['', '0'], true) : $valorActual !== (string) $valorEsperado) {
                    $verificado = false;
                    break;
                }
            }
        }

        if (! $verificado) {
            return ['ok' => false, 'mensaje' => 'O GLPI não atualizou o usuário do meio; confira a entidade e as permissões.'];
        }

        foreach ($usuariosCache as $usuarioId) {
            Cache::forget("glpi:medios:{$subsistema->id}:{$usuarioId}");
        }

        return ['ok' => true, 'mensaje' => null];
    }

    /**
     * Los medios todavía sin asignar en GLPI (ni usuario asignado ni
     * técnico), para ofrecerlos en el selector de atribución.
     *
     * @return list<array{tipo: string, id: string, nombre: ?string, serial: ?string, texto: string}>
     */
    public function buscarMediosDisponibles(Subsystem $subsistema, ?string $busqueda = null, int $limitePorTipo = 20): array
    {
        $this->fallos = 0;

        $texto = trim((string) $busqueda);
        $resultados = [];
        $vistos = [];

        foreach ($this->tipos($subsistema) as $tipo) {
            $opciones = $this->searchOptions($subsistema, $tipo);

            if (! isset($opciones['id'])) {
                continue;
            }

            $campos = $texto === ''
                ? [null]
                : array_values(array_filter(['name', 'serial'], fn (string $campo): bool => isset($opciones[$campo])));

            $porTipo = 0;

            foreach ($campos as $campo) {
                if ($porTipo >= $limitePorTipo) {
                    break;
                }

                foreach ($this->buscarMediosDisponiblesPorTipo($subsistema, $tipo, $opciones, $campo, $texto === '' ? null : $texto, $limitePorTipo) as $medio) {
                    $clave = $medio['tipo'].':'.$medio['id'];

                    if (isset($vistos[$clave]) || $porTipo >= $limitePorTipo) {
                        continue;
                    }

                    $vistos[$clave] = true;
                    $resultados[] = $medio;
                    $porTipo++;
                }
            }
        }

        usort($resultados, fn (array $a, array $b): int => strcmp($a['texto'], $b['texto']));

        return $resultados;
    }

    /**
     * Una búsqueda de medios disponibles de un tipo, con el texto dado en
     * un campo (nombre o serial) o sin texto si el campo es null.
     *
     * @param  array<string, int>  $opciones
     * @return list<array{tipo: string, id: string, nombre: ?string, serial: ?string, texto: string}>
     */
    private function buscarMediosDisponiblesPorTipo(
        Subsystem $subsistema,
        string $tipo,
        array $opciones,
        ?string $campoTexto,
        ?string $texto,
        int $limite,
    ): array {
        $criterios = [];
        $indice = 0;

        foreach (['users_id', 'users_id_tech'] as $campoUsuario) {
            if (isset($opciones[$campoUsuario])) {
                $criterios["criteria[{$indice}][field]"] = $opciones[$campoUsuario];
                $criterios["criteria[{$indice}][searchtype]"] = 'equals';
                $criterios["criteria[{$indice}][value]"] = '0';
                $indice++;
            }
        }

        if ($campoTexto !== null && $texto !== null && $texto !== '') {
            $criterios["criteria[{$indice}][field]"] = $opciones[$campoTexto];
            $criterios["criteria[{$indice}][searchtype]"] = 'contains';
            $criterios["criteria[{$indice}][value]"] = $texto;
            $indice++;
        }

        $columnas = array_values(array_filter([
            $opciones['id'] ?? null,
            $opciones['name'] ?? null,
            $opciones['serial'] ?? null,
        ]));

        foreach ($columnas as $columnaIndice => $columna) {
            $criterios["forcedisplay[{$columnaIndice}]"] = $columna;
        }

        $criterios['range'] = '0-'.max(0, $limite - 1);

        try {
            $response = $this->http($subsistema)->get('/search/'.$tipo, $criterios);
        } catch (Throwable $exception) {
            $this->log('Não foi possível buscar os meios disponíveis no GLPI', [
                'tipo' => $tipo,
                'error' => $exception->getMessage(),
            ]);
            $this->fallos++;

            return [];
        }

        if ($response->failed()) {
            $this->log('GLPI recusou a busca de meios disponíveis', [
                'tipo' => $tipo,
                'http_status' => $response->status(),
            ]);
            $this->fallos++;

            return [];
        }

        $data = $response->json('data');

        if (! is_array($data)) {
            return [];
        }

        $medios = [];

        foreach ($data as $idFila => $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $id = (string) ($fila[$opciones['id']] ?? $idFila);

            if ($id === '') {
                continue;
            }

            $nombre = isset($opciones['name']) ? $this->texto($fila[$opciones['name']] ?? null) : null;
            $serial = isset($opciones['serial']) ? $this->texto($fila[$opciones['serial']] ?? null) : null;
            $etiqueta = $this->etiquetaTipo($tipo).' · '.($nombre ?: $tipo.' #'.$id).($serial ? ' ('.$serial.')' : '');

            $medios[] = [
                'tipo' => $tipo,
                'id' => $id,
                'nombre' => $nombre,
                'serial' => $serial,
                'texto' => $etiqueta,
            ];
        }

        return $medios;
    }

    /**
     * Etiqueta legible de un tipo de equipo de GLPI.
     */
    public function etiquetaTipo(string $tipo): string
    {
        return self::TIPOS[$tipo] ?? $tipo;
    }

    /**
     * Los datos de un medio que necesita un termo, incluidos los componentes
     * que el inventario guarda en tablas aparte (procesador, memoria, disco y
     * MAC). Se piden solo al generar el termo: traerlos para todos los equipos
     * del listado multiplicaría las llamadas a GLPI sin que la tabla los use.
     *
     * @return array<string, ?string>|null
     */
    public function detalleTermo(Subsystem $subsistema, string $tipo, string $id): ?array
    {
        if (! $this->esTipoValido($subsistema, $tipo) || ! ctype_digit($id)) {
            return null;
        }

        $item = $this->item($subsistema, $tipo, $id);

        if ($item === null) {
            return null;
        }

        $procesadores = [];
        $ramMb = 0;
        $almacenamientoMb = 0;

        if ($tipo === 'Computer') {
            foreach ($this->coleccion($subsistema, $tipo, $id, 'Item_DeviceProcessor') as $componente) {
                $nombre = $this->texto($componente['deviceprocessors_id'] ?? null);

                if ($nombre !== null) {
                    $procesadores[$nombre] = true;
                }
            }

            foreach ($this->coleccion($subsistema, $tipo, $id, 'Item_DeviceMemory') as $componente) {
                $ramMb += (int) ($componente['size'] ?? 0);
            }
        }

        if (in_array($tipo, ['Computer', 'Phone'], true)) {
            foreach ($this->coleccion($subsistema, $tipo, $id, 'Item_DeviceHardDrive') as $componente) {
                $almacenamientoMb += (int) ($componente['capacity'] ?? 0);
            }
        }

        $mac = null;

        foreach (['Item_DeviceNetworkCard', 'NetworkPort'] as $recurso) {
            foreach ($this->coleccion($subsistema, $tipo, $id, $recurso) as $componente) {
                $mac = $this->texto($componente['mac'] ?? null);

                if ($mac !== null) {
                    break 2;
                }
            }
        }

        $serial = $this->texto($item['serial'] ?? null);

        return [
            'tipo' => $this->etiquetaTipo($tipo),
            'tipo_item' => $tipo,
            'nombre' => $this->texto($item['name'] ?? null),
            'serial' => $serial,
            'inventario' => $this->texto($item['otherserial'] ?? null),
            'modelo' => $this->desplegable($this->campoPorSufijo($item, 'models_id')),
            'fabricante' => $this->desplegable($item['manufacturers_id'] ?? null),
            'tipo_equipo' => $this->desplegable($this->campoPorSufijo($item, 'types_id')),
            'estado' => $this->desplegable($item['states_id'] ?? null),
            'localizacion' => $this->desplegable($item['locations_id'] ?? null),
            'fecha_asignacion' => $this->fecha($item['date_creation'] ?? null),
            'procesador' => $procesadores === [] ? null : implode(', ', array_keys($procesadores)),
            'ram' => $this->capacidad($ramMb),
            'almacenamiento' => $this->capacidad($almacenamientoMb),
            'mac' => $mac === null ? null : strtolower($mac),
            // En GLPI 12 un teléfono no tiene un campo IMEI propio: el
            // inventario usa el número de serie para identificarlo.
            'imei' => $tipo === 'Phone' ? $serial : null,
            'color' => $this->colorDelComentario($item['comment'] ?? null),
            'comentario' => $this->texto($item['comment'] ?? null),
        ];
    }

    /**
     * Las imágenes que GLPI tiene como documentos del medio.
     *
     * En GLPI una foto no es un campo del equipo: es un `Document` enlazado
     * por `Document_Item`. La API expone esos vínculos como sub-colección del
     * equipo y el archivo se descarga con `alt=media` sobre el documento.
     *
     * Se devuelven ya en base64 para que el snapshot del termo sea autónomo:
     * si el documento se borra de GLPI, el PDF emitido sigue teniendo la foto
     * que se vio al firmar. Solo se aceptan imágenes reales: el MIME del
     * documento no basta, porque un archivo renombrado rompería el PDF.
     *
     * @return list<array{id: int, nombre: ?string, mime: string, base64: string}>
     */
    public function imagenesDocumentos(Subsystem $subsistema, string $tipo, string $id): array
    {
        if (! $this->esTipoValido($subsistema, $tipo) || ! ctype_digit($id)) {
            return [];
        }

        $maximo = max(1, (int) config('termos.imagenes_max', 8));
        $maximoKb = max(1, (int) config('termos.imagen_max_kb', 4096));
        $totalKb = max($maximoKb, (int) config('termos.imagenes_total_kb', 12288));

        $imagenes = [];
        $total = 0;

        $vinculos = $this->documentosDelMedio($subsistema, $tipo, $id);

        // Solo las más recientes: el id del vínculo (o del documento)
        // crece con el tiempo, así que el orden descendente deja primero
        // las últimas fotos subidas. Con el máximo de imágenes bajo, las
        // viejas quedan fuera sin necesidad de traerlas todas.
        usort($vinculos, fn (array $a, array $b): int => ((int) ($b['id'] ?? $b['documents_id'] ?? 0)) <=> ((int) ($a['id'] ?? $a['documents_id'] ?? 0)));

        foreach ($vinculos as $vinculo) {
            if (count($imagenes) >= $maximo || $total >= $totalKb * 1024) {
                break;
            }

            $documentoId = (int) ($vinculo['documents_id'] ?? 0);

            if ($documentoId <= 0) {
                continue;
            }

            $documento = $this->documento($subsistema, $documentoId);

            if ($documento === null || (int) ($documento['is_deleted'] ?? 0) === 1) {
                continue;
            }

            if (! in_array(strtolower((string) ($documento['mime'] ?? '')), self::MIMES_IMAGEN, true)) {
                continue;
            }

            try {
                $response = $this->http($subsistema)
                    ->withHeaders(['Accept' => '*/*'])
                    ->get("/Document/{$documentoId}", ['alt' => 'media']);
            } catch (Throwable $exception) {
                $this->log('Não foi possível descargar un documento de GLPI', [
                    'documento' => $documentoId,
                    'error' => $exception->getMessage(),
                ]);

                continue;
            }

            if ($response->failed()) {
                $this->log('GLPI recusou o download de um documento', [
                    'documento' => $documentoId,
                    'http_status' => $response->status(),
                ]);

                continue;
            }

            $contenido = $response->body();
            $bytes = strlen($contenido);

            if ($bytes === 0 || $bytes > $maximoKb * 1024 || $total + $bytes > $totalKb * 1024) {
                continue;
            }

            // El MIME que declara GLPI puede no coincidir con el contenido.
            // getimagesizefromstring() valida la firma del archivo y, de paso,
            // confirma que GD podrá leerlo al componer el collage del termo.
            $info = @getimagesizefromstring($contenido);
            $mime = is_array($info) ? strtolower((string) ($info['mime'] ?? '')) : '';

            if (! in_array($mime, self::MIMES_IMAGEN, true)) {
                continue;
            }

            $imagenes[] = [
                'id' => $documentoId,
                'nombre' => $this->texto($documento['filename'] ?? $documento['name'] ?? null),
                'mime' => $mime,
                'base64' => base64_encode($contenido),
            ];

            $total += $bytes;
        }

        return $imagenes;
    }

    /**
     * Los adjuntos más recientes del medio (fotos y documentos), sin su
     * contenido: solo el detalle necesario para pintarlos como iconos en
     * la ficha y abrirlos bajo demanda. A diferencia de
     * imagenesDocumentos(), aquí entra cualquier tipo de archivo.
     *
     * @return list<array{id: int, nombre: ?string, mime: ?string, es_imagen: bool}>
     */
    public function adjuntosRecientes(Subsystem $subsistema, string $tipo, string $id, int $limite = 3): array
    {
        if (! $this->esTipoValido($subsistema, $tipo) || ! ctype_digit($id)) {
            return [];
        }

        $vinculos = $this->documentosDelMedio($subsistema, $tipo, $id);

        usort($vinculos, fn (array $a, array $b): int => ((int) ($b['id'] ?? $b['documents_id'] ?? 0)) <=> ((int) ($a['id'] ?? $a['documents_id'] ?? 0)));

        $adjuntos = [];

        foreach ($vinculos as $vinculo) {
            if (count($adjuntos) >= max(1, $limite)) {
                break;
            }

            $documentoId = (int) ($vinculo['documents_id'] ?? 0);

            if ($documentoId <= 0) {
                continue;
            }

            $documento = $this->documento($subsistema, $documentoId);

            if ($documento === null || (int) ($documento['is_deleted'] ?? 0) === 1) {
                continue;
            }

            $mime = $this->texto($documento['mime'] ?? null);
            $mime = $mime !== null ? strtolower($mime) : null;

            $adjuntos[] = [
                'id' => $documentoId,
                'nombre' => $this->texto($documento['filename'] ?? $documento['name'] ?? null),
                'mime' => $mime,
                'es_imagen' => in_array($mime, self::MIMES_IMAGEN, true),
            ];
        }

        return $adjuntos;
    }

    /**
     * El contenido de un documento enlazado al medio, para servirlo tal
     * cual (miniatura de foto o archivo abierto en una pestaña nueva).
     * Solo se entrega si el vínculo Document_Item existe de verdad.
     *
     * @return ?array{contenido: string, mime: string, nombre: ?string}
     */
    public function contenidoDocumentoMedio(Subsystem $subsistema, string $tipo, string $id, int $documentoId): ?array
    {
        if (! $this->esTipoValido($subsistema, $tipo) || ! ctype_digit($id) || $documentoId <= 0) {
            return null;
        }

        $vinculado = collect($this->documentosDelMedio($subsistema, $tipo, $id))
            ->contains(fn (array $vinculo): bool => (int) ($vinculo['documents_id'] ?? 0) === $documentoId);

        if (! $vinculado) {
            return null;
        }

        $documento = $this->documento($subsistema, $documentoId);

        if ($documento === null || (int) ($documento['is_deleted'] ?? 0) === 1) {
            return null;
        }

        try {
            $response = $this->http($subsistema)
                ->withHeaders(['Accept' => '*/*'])
                ->get("/Document/{$documentoId}", ['alt' => 'media']);
        } catch (Throwable $exception) {
            $this->log('Não foi possível descargar un documento de GLPI', [
                'documento' => $documentoId,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($response->failed() || $response->body() === '') {
            return null;
        }

        $mime = $this->texto($documento['mime'] ?? null)
            ?? trim((string) strtok((string) $response->header('Content-Type'), ';'));

        return [
            'contenido' => $response->body(),
            'mime' => $mime !== '' ? strtolower($mime) : 'application/octet-stream',
            'nombre' => $this->texto($documento['filename'] ?? $documento['name'] ?? null),
        ];
    }

    /**
     * Sube un archivo como documento de GLPI y lo enlaza al medio.
     *
     * La subida de binarios solo existe en la API legacy (`apirest.php`):
     * `POST /Document/` en multipart con `uploadManifest`, y después el
     * enlace `POST /Document_Item/` con el medio. Es el mismo vínculo que
     * se lee para listar las fotos del medio.
     *
     * @return array{ok: bool, documento_id: ?int, mensaje: ?string}
     */
    public function subirDocumentoMedio(
        Subsystem $subsistema,
        string $tipo,
        string $id,
        string $contenido,
        string $nombre,
        ?string $mime = null,
    ): array {
        if (! $this->esTipoValido($subsistema, $tipo) || ! ctype_digit($id) || $contenido === '') {
            return ['ok' => false, 'documento_id' => null, 'mensaje' => 'Não foi possível enviar o arquivo ao GLPI.'];
        }

        // Antes de enviar nada a GLPI: la firma real del contenido tiene
        // que ser una imagen raster de las válidas (no basta la extensión
        // ni el MIME declarado por el cliente).
        $info = @getimagesizefromstring($contenido);
        $mimeReal = is_array($info) ? strtolower((string) ($info['mime'] ?? '')) : '';

        if (! in_array($mimeReal, self::MIMES_IMAGEN, true)) {
            return ['ok' => false, 'documento_id' => null, 'mensaje' => 'O arquivo não é uma imagem válida.'];
        }

        $nombre = basename(trim($nombre)) !== '' ? basename(trim($nombre)) : 'documento';

        try {
            $respuesta = $this->http($subsistema)
                ->attach('filename[0]', $contenido, $nombre)
                ->post('/Document/', [
                    'uploadManifest' => json_encode([
                        'input' => [
                            'name' => pathinfo($nombre, PATHINFO_FILENAME),
                            '_filename' => [$nombre],
                        ],
                    ]),
                ]);
        } catch (Throwable $exception) {
            $this->log('Não foi possível subir um documento ao GLPI', [
                'documento' => $nombre,
                'error' => $exception->getMessage(),
            ]);

            return ['ok' => false, 'documento_id' => null, 'mensaje' => 'Não foi possível enviar o arquivo ao GLPI.'];
        }

        $documentoId = (int) ($respuesta->json('id') ?? 0);

        if ($respuesta->failed() || $documentoId <= 0) {
            $this->log('GLPI recusou a subida de um documento', [
                'documento' => $nombre,
                'status' => $respuesta->status(),
                'respuesta' => $respuesta->body(),
            ]);

            return ['ok' => false, 'documento_id' => null, 'mensaje' => 'O GLPI recusou o envio do arquivo.'];
        }

        $input = [
            'documents_id' => $documentoId,
            'itemtype' => $tipo,
            'items_id' => (int) $id,
        ];

        $item = $this->item($subsistema, $tipo, $id);
        $entidadId = isset($item['entities_id']) && ctype_digit((string) $item['entities_id'])
            ? (int) $item['entities_id']
            : null;

        if ($entidadId !== null) {
            $input['entities_id'] = $entidadId;
        }

        try {
            $enlace = $this->http($subsistema)->post('/Document_Item/', ['input' => $input]);
        } catch (Throwable $exception) {
            $this->log('Não foi possível ligar um documento ao meio no GLPI', [
                'documento' => $documentoId,
                'error' => $exception->getMessage(),
            ]);

            return ['ok' => false, 'documento_id' => $documentoId, 'mensaje' => 'O arquivo foi enviado, mas não foi possível ligá-lo ao meio.'];
        }

        if ($enlace->failed()) {
            $this->log('GLPI recusou ligar um documento ao meio', [
                'documento' => $documentoId,
                'status' => $enlace->status(),
                'respuesta' => $enlace->body(),
            ]);

            return ['ok' => false, 'documento_id' => $documentoId, 'mensaje' => 'O arquivo foi enviado, mas não foi possível ligá-lo ao meio.'];
        }

        return ['ok' => true, 'documento_id' => $documentoId, 'mensaje' => null];
    }

    /**
     * Los vínculos Document_Item del equipo.
     *
     * @return list<array<string, mixed>>
     */
    private function documentosDelMedio(Subsystem $subsistema, string $tipo, string $id): array
    {
        try {
            $response = $this->http($subsistema)->get("/{$tipo}/{$id}/Document_Item", [
                'range' => '0-99',
            ]);
        } catch (Throwable $exception) {
            $this->log('Não foi possível ler os documentos de um meio no GLPI', [
                'tipo' => $tipo,
                'id' => $id,
                'error' => $exception->getMessage(),
            ]);

            return [];
        }

        if ($response->failed()) {
            return [];
        }

        $datos = $response->json();

        if (! is_array($datos) || ! array_is_list($datos)) {
            return [];
        }

        return array_values(array_filter($datos, 'is_array'));
    }

    /**
     * El detalle de un documento de GLPI, sin su contenido.
     *
     * @return array<string, mixed>|null
     */
    private function documento(Subsystem $subsistema, int $id): ?array
    {
        try {
            $response = $this->http($subsistema)->get('/Document/'.$id);
        } catch (Throwable $exception) {
            $this->log('Não foi possível leer un documento de GLPI', [
                'documento' => $id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($response->failed()) {
            return null;
        }

        $documento = $response->json();

        return is_array($documento) ? $documento : null;
    }

    /**
     * Comprueba que el medio sigue atribuido al usuario de GLPI.
     *
     * Es la condición que impide emitir un termo de un equipo de otra persona:
     * el id del medio llega por la URL, así que la pertenencia no se puede
     * dar por hecha. Se consulta sin `expand_dropdowns` porque aquí hacen
     * falta los ids de users_id/users_id_tech, no sus nombres.
     */
    public function perteneceAlUsuario(Subsystem $subsistema, string $tipo, string $id, string $usuario): bool
    {
        if (! $this->esTipoValido($subsistema, $tipo) || ! ctype_digit($id) || trim($usuario) === '') {
            return false;
        }

        try {
            $response = $this->http($subsistema)->get('/'.$tipo.'/'.$id);
        } catch (Throwable $exception) {
            $this->log('Não foi possível verificar a atribuição de um meio no GLPI', [
                'tipo' => $tipo,
                'id' => $id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }

        if ($response->failed()) {
            return false;
        }

        $item = $response->json();

        if (! is_array($item) || (int) ($item['is_deleted'] ?? 0) === 1) {
            return false;
        }

        foreach (['users_id', 'users_id_tech'] as $campo) {
            if ((string) ($item[$campo] ?? '') === trim($usuario)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Los componentes de un medio (procesador, memoria, disco, tarjeta de
     * red). GLPI los expone como sub-colecciones del equipo; un tipo que no
     * tiene ese componente devuelve 404 y se trata como lista vacía.
     *
     * @return list<array<string, mixed>>
     */
    private function coleccion(Subsystem $subsistema, string $tipo, string $id, string $recurso): array
    {
        try {
            $response = $this->http($subsistema)->get("/{$tipo}/{$id}/{$recurso}", [
                'expand_dropdowns' => 'true',
            ]);
        } catch (Throwable) {
            return [];
        }

        if ($response->failed()) {
            return [];
        }

        $datos = $response->json();

        // La API devuelve una lista; un objeto suelto sería el detalle del
        // equipo (lo que ocurre con algunos dobles de prueba) y no una
        // colección de componentes.
        if (! is_array($datos) || ! array_is_list($datos)) {
            return [];
        }

        return array_values(array_filter($datos, 'is_array'));
    }

    /**
     * Una capacidad en MB, como la guarda GLPI, en el formato que se imprime.
     */
    private function capacidad(int $megabytes): ?string
    {
        if ($megabytes <= 0) {
            return null;
        }

        if ($megabytes >= 1024) {
            $gigabytes = $megabytes / 1024;

            return rtrim(rtrim(number_format($gigabytes, 2, ',', '.'), '0'), ',').' GB';
        }

        return $megabytes.' MB';
    }

    /**
     * Los campos del medio, con su rótulo y sin los que vienen vacíos.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, ?string>
     */
    private function datos(string $tipo, array $item): array
    {
        $campos = [
            'id' => 'ID',
            'name' => 'Nome',
            'serial' => 'Número de série',
            'otherserial' => 'Número de inventário',
            'states_id' => 'Status',
            'locations_id' => 'Localização',
            'entities_id' => 'Entidade',
            'brand' => 'Marca',
            'users_id' => 'Usuário',
            'users_id_tech' => 'Técnico responsável',
            'contact' => 'Contacto',
            'contact_num' => 'Telefone',
            'comment' => 'Comentários',
            'date_creation' => 'Cadastro',
            'date_mod' => 'Última alteração',
            'uuid' => 'UUID',
        ];

        $datos = [];

        foreach ($campos as $campo => $rotulo) {
            $valor = $this->desplegable($item[$campo] ?? null);

            if ($valor !== null) {
                $datos[$rotulo] = $valor;
            }
        }

        // El tipo, el modelo y el fabricante tienen un nombre distinto en cada
        // tipo de equipo (computertypes_id, peripheraltypes_id, phonetypes_id…),
        // así que se localizan por el sufijo en vez de por nombre exacto.
        foreach (['types_id' => 'Tipo', 'models_id' => 'Modelo', 'manufacturers_id' => 'Fabricante'] as $sufijo => $rotulo) {
            $valor = $this->desplegable($this->campoPorSufijo($item, $sufijo));

            if ($valor !== null) {
                $datos[$rotulo] = $valor;
            }
        }

        return $datos;
    }

    /**
     * El primer campo de la respuesta que acaba en el sufijo dado.
     *
     * @param  array<string, mixed>  $item
     */
    private function campoPorSufijo(array $item, string $sufijo): mixed
    {
        foreach ($item as $campo => $valor) {
            if (str_ends_with((string) $campo, $sufijo)) {
                return $valor;
            }
        }

        return null;
    }

    /**
     * La página del medio en el inventario de GLPI.
     *
     * La URL web no es la de la API: apirest.php vive en la raíz del GLPI, y
     * la ficha de un equipo está en front/{tipo}.form.php?id={id}.
     */
    public function urlInventario(Subsystem $subsistema, string $tipo, string $id): ?string
    {
        $config = $subsistema->api_config ?? [];

        $base = trim((string) ($config['url'] ?? ''));

        if ($base === '') {
            $base = (string) $subsistema->api_url;
        }

        // Si lo configurado es la ruta de la API, la raíz web es lo que queda
        // antes de apirest.php.
        $raiz = preg_replace('#/apirest\.php.*$#', '', $base) ?: $base;

        if ($raiz === '') {
            return null;
        }

        return rtrim($raiz, '/').'/front/'.strtolower($tipo).'.form.php?id='.urlencode($id);
    }

    /**
     * Si el tipo de equipo es de los que se consultan.
     */
    private function esTipoValido(Subsystem $subsistema, string $tipo): bool
    {
        return in_array($tipo, $this->tipos($subsistema), true);
    }

    /**
     * Los equipos de un tipo que están atribuidos al usuario.
     *
     * @return list<array<string, mixed>>
     */
    private function itemsDelUsuario(Subsystem $subsistema, string $tipo, string $usuario): array
    {
        $opciones = $this->searchOptions($subsistema, $tipo);

        if ($opciones === []) {
            return [];
        }

        $criterios = [];
        $enunciados = array_values(array_filter([
            $opciones['users_id'] ?? null,
            $opciones['users_id_tech'] ?? null,
        ]));

        foreach ($enunciados as $indice => $opcion) {
            if ($indice > 0) {
                $criterios["criteria[{$indice}][link]"] = 'OR';
            }

            $criterios["criteria[{$indice}][field]"] = $opcion;
            $criterios["criteria[{$indice}][searchtype]"] = 'equals';
            $criterios["criteria[{$indice}][value]"] = $usuario;
        }

        if ($criterios === []) {
            return [];
        }

        // Se piden explícitamente las columnas que hacen falta: sin esto GLPI
        // devuelve las que el usuario tiene en sus preferencias de pantalla.
        $columnas = array_values(array_filter([
            $opciones['id'] ?? null,
            $opciones['name'] ?? null,
        ]));

        foreach ($columnas as $indice => $opcion) {
            $criterios["forcedisplay[{$indice}]"] = $opcion;
        }

        $criterios['range'] = '0-99';

        try {
            $response = $this->http($subsistema)->get('/search/'.$tipo, $criterios);
        } catch (Throwable $exception) {
            $this->log('Não foi possível buscar os meios no GLPI', [
                'tipo' => $tipo,
                'usuario' => $usuario,
                'error' => $exception->getMessage(),
            ]);

            $this->fallos++;

            return [];
        }

        if ($response->failed()) {
            $this->log('GLPI recusou a busca de meios', [
                'tipo' => $tipo,
                'usuario' => $usuario,
                'http_status' => $response->status(),
            ]);

            $this->fallos++;

            return [];
        }

        $data = $response->json('data');

        if (! is_array($data)) {
            return [];
        }

        $columnaId = (string) ($opciones['id'] ?? '');
        $items = [];

        foreach ($data as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $id = $fila[$columnaId] ?? null;

            if ($id === null || $id === '') {
                continue;
            }

            $item = $this->item($subsistema, $tipo, (string) $id);

            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * El detalle de un equipo, con los desplegables resueltos a nombre.
     *
     * @return array<string, mixed>|null
     */
    private function item(Subsystem $subsistema, string $tipo, string $id): ?array
    {
        try {
            $response = $this->http($subsistema)->get('/'.$tipo.'/'.$id, [
                'expand_dropdowns' => 'true',
            ]);
        } catch (Throwable $exception) {
            $this->log('Não foi possível ler o detalhe de um meio no GLPI', [
                'tipo' => $tipo,
                'id' => $id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($response->failed()) {
            $this->log('GLPI recusou a leitura de um meio', [
                'tipo' => $tipo,
                'id' => $id,
                'http_status' => $response->status(),
            ]);

            return null;
        }

        $item = $response->json();

        return is_array($item) ? $item : null;
    }

    /**
     * Una fila del listado de medios, con los rótulos del cartorial.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, ?string>
     */
    private function fila(string $tipo, array $item, Subsystem $subsistema): array
    {
        $id = (string) ($item['id'] ?? '');

        return [
            'Tipo' => self::TIPOS[$tipo] ?? $tipo,
            'Descrição' => $this->texto($item['name'] ?? null),
            'Nº de Série' => $this->texto($item['serial'] ?? null) ?? $this->texto($item['otherserial'] ?? null),
            'Status' => $this->desplegable($item['states_id'] ?? null),
            'Localização' => $this->desplegable($item['locations_id'] ?? null),
            'Atribuído em' => $this->fecha($item['date_creation'] ?? null),
            // La fila lleva la referencia al medio: es lo que permite que su
            // nombre sea un enlace y que al pulsarlo se abra su ficha con los
            // datos que GLPI tiene de ese equipo.
            'enlace' => $this->urlInventario($subsistema, $tipo, $id),
            'medio' => [
                'tipo' => $tipo,
                'id' => $id,
            ],
        ];
    }

    /**
     * Un valor que viene de un desplegable de GLPI.
     *
     * Con `expand_dropdowns` GLPI devuelve el nombre del estado o de la
     * ubicación, pero 0 cuando el equipo no tiene ninguno asignado: es un id
     * sin desplegable, no un estado que se llame "0".
     */
    private function desplegable(mixed $valor): ?string
    {
        if ($valor === 0 || $valor === '0') {
            return null;
        }

        return $this->texto($valor);
    }

    /**
     * Las opciones de búsqueda de un tipo de equipo, con la opción que
     * corresponde a cada columna que nos interesa.
     *
     * GLPI numera las opciones de búsqueda de cada tipo de equipo de forma
     * distinta, así que el número se busca por el campo al que apuntan en vez
     * de estar escrito a mano: un número cambiado en una actualización de GLPI
     * traería los equipos de otra columna, o directamente ninguno.
     *
     * @return array<string, int>
     */
    private function searchOptions(Subsystem $subsistema, string $tipo): array
    {
        $cacheKey = "glpi:searchoptions:{$subsistema->id}:{$tipo}";
        $cacheadas = Cache::get($cacheKey);

        if (is_array($cacheadas) && $cacheadas !== []) {
            return $cacheadas;
        }

        try {
            // Sin `raw` la API no devuelve el `linkfield`, que es
            // justamente por donde se reconoce cada columna.
            $response = $this->http($subsistema)->get('/listSearchOptions/'.$tipo, ['raw' => 'true']);
        } catch (Throwable $exception) {
            $this->log('Não foi possível ler as opções de busca do GLPI', [
                'tipo' => $tipo,
                'error' => $exception->getMessage(),
            ]);

            $this->fallos++;

            return [];
        }

        if ($response->failed()) {
            $this->log('GLPI recusou a leitura das opções de busca', [
                'tipo' => $tipo,
                'http_status' => $response->status(),
            ]);

            $this->fallos++;

            return [];
        }

        $opciones = $response->json();
        $mapa = is_array($opciones) ? $this->indexarOpciones($opciones, $tipo) : [];

        // Solo se cachea un mapa de opciones completo. Un fallo transitorio de
        // GLPI dejaría el mapa vacío cacheado durante horas y el inventario
        // aparecería sin medios sin que nadie pudiera entender por qué.
        if ($mapa !== []) {
            Cache::put($cacheKey, $mapa, now()->addHours(6));
        }

        return $mapa;
    }

    /**
     * Traduce el listado de opciones de GLPI al mapa de columnas que se usan.
     *
     * Cada opción trae la columna que se muestra ('field') y la columna por la
     * que se enlaza con el equipo ('linkfield'). Las columnas del propio tipo
     * de equipo se distinguen porque su `linkfield` no lleva sufijo `_id`: el
     * id y el nombre son los únicos que apuntan a sí mismos.
     *
     * @param  array<string, mixed>  $opciones
     * @return array<string, int>
     */
    private function indexarOpciones(array $opciones, string $tipo): array
    {
        $mapa = [];

        foreach ($opciones as $id => $opcion) {
            if (! is_array($opcion)) {
                continue;
            }

            $id = (int) $id;
            $campo = $opcion['linkfield'] ?? null;
            $propio = ($opcion['field'] ?? null) === $campo;

            // El id y el nombre del propio equipo: son las únicas columnas que
            // se enlazan consigo mismas.
            if ($propio && $campo === 'id') {
                $mapa['id'] = $id;
            }

            if ($propio && $campo === 'name') {
                $mapa['name'] = $id;
            }

            if ($propio && $campo === 'serial') {
                $mapa['serial'] = $id;
            }

            // El usuario tiene varias opciones que apuntan a `users_id`: la
            // del propio equipo, la del autor de una nota y la de un
            // appliance. Solo la primera enlaza con la tabla del equipo, y es
            // la que no arrastra joinparams.
            if (($campo ?? null) === 'users_id'
                && ($opcion['table'] ?? null) === 'glpi_users'
                && empty($opcion['joinparams'])) {
                $mapa['users_id'] = $id;
            }

            if (($campo ?? null) === 'users_id_tech' && ($opcion['table'] ?? null) === 'glpi_users') {
                $mapa['users_id_tech'] = $id;
            }
        }

        return $mapa;
    }

    /**
     * Los tipos de equipo a consultar, los que diga el subsistema o los
     * habituales.
     *
     * @return list<string>
     */
    private function tipos(Subsystem $subsistema): array
    {
        $configurados = $subsistema->api_config['itemtypes'] ?? null;

        if (is_array($configurados) && $configurados !== []) {
            return array_values(array_filter($configurados, 'is_string'));
        }

        return self::TIPOS_PADRAO;
    }

    /**
     * El color del equipo cuando viene anotado en el comentario de GLPI
     * con el formato `cor:{valor}` (p. ej. "cor:Prata").
     */
    private function colorDelComentario(mixed $valor): ?string
    {
        $comentario = $this->texto($valor);

        if ($comentario === null || ! preg_match('/\bcor:([^\s,;.]+)/i', $comentario, $coincidencias)) {
            return null;
        }

        return trim($coincidencias[1]);
    }

    /**
     * Normaliza un valor de la respuesta de GLPI a texto.
     */
    private function texto(mixed $valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        if (is_bool($valor)) {
            return $valor ? 'Sim' : 'Não';
        }

        if (is_array($valor)) {
            return null;
        }

        return (string) $valor;
    }

    /**
     * Formatea la fecha de GLPI en el formato que usa el resto de la web.
     */
    private function fecha(mixed $valor): ?string
    {
        $texto = $this->texto($valor);

        if ($texto === null) {
            return null;
        }

        try {
            return Carbon::parse($texto)->format('d/m/Y');
        } catch (Throwable) {
            return $texto;
        }
    }
}
