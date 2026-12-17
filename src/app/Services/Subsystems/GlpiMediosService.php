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
     * De cada medio se guarda solo su referencia —tipo e id—, que es lo
     * que permite volver a pedir su detalle a GLPI; el resto de la fila
     * (descripción, serial, estado…) vive en GLPI y se consulta al mostrar.
     *
     * Si la consulta falló (ver falloEnUltimaConsulta()), no se toca lo
     * guardado y se devuelve la lista ya guardada, si la hay: un fallo de
     * GLPI no debe borrar el inventario conocido. Con $persistir=false
     * (dry-run) la lista calculada queda solo en la instancia recibida.
     *
     * @return list<array{tipo: ?string, id: ?string}>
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
        ], $filas));

        $configuracion = $cuenta->configuracion_adicional ?? [];
        $configuracion['medios'] = $medios;
        $configuracion['tem_meios'] = $medios !== [];

        if ($configuracion !== ($cuenta->configuracion_adicional ?? [])) {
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
