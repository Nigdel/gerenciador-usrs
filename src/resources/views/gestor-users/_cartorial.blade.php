{{--
    Cartorial del gestor.

    Los bloques los arma GestorUserCartorialService: esta plantilla solo los
    pinta. Añadir un bloque nuevo (un proceso, un documento) es añadir una
    entrada a la lista del servicio, no tocar aquí.

    No lleva título propio: el panel ya está etiquetado por su pestaña
    (aria-labelledby), y repetir el nombre "Cartorial" dentro del panel solo
    añadiría ruido.

    El x-data de la raíz carga los documentos del cartorial al activar la
    pestaña; los modales de medios y termos viven en la pestaña Termos.
--}}
<div id="cartorial"
    class="pt-6"
    x-data="{
                documentosCartorial: { cargando: false, cargado: false, error: null, items: [], envios: [] },
                fichaCartorial: { cargando: false, cargado: false, error: null, datos: null },
                nuevoDocumento: { abierto: false, tipo: '', archivo: '', busqueda: '', abiertoDesplegable: false, resaltado: 0 },
                documentoTipoExistente() {
                    // El aviso previo al envío: si el tipo elegido ya está en
                    // el cartorial, Adagio reemplaza el documento anterior,
                    // igual que en el envío del termo firmado.
                    if (! this.nuevoDocumento.tipo) {
                        return false;
                    }

                    return this.documentosCartorial.items.some(
                        (doc) => String(doc.arquivo_type) === String(this.nuevoDocumento.tipo)
                    );
                },
                tiposDisponibles() {
                    // Lista del servidor (ordenada por nombre), como array
                    // para que el orden no se pierda al pasar a JS.
                    return @js(collect($tiposDocumentosCartorial ?? [])->map(fn ($nombre, $id) => ['id' => (string) $id, 'etiqueta' => $nombre.' (nº '.$id.')'])->values()->all());
                },
                normalizarTexto(texto) {
                    return (texto ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
                },
                tiposFiltrados() {
                    const consulta = this.normalizarTexto(this.nuevoDocumento.busqueda);
                    const todos = this.tiposDisponibles();

                    return consulta === ''
                        ? todos
                        : todos.filter((item) => this.normalizarTexto(item.etiqueta).includes(consulta));
                },
                seleccionarTipo(item) {
                    this.nuevoDocumento.tipo = String(item.id);
                    this.nuevoDocumento.busqueda = item.etiqueta;
                    this.nuevoDocumento.abiertoDesplegable = false;
                },
                sincronizarBusquedaTipo() {
                    const seleccionado = this.tiposDisponibles().find(
                        (item) => String(item.id) === String(this.nuevoDocumento.tipo)
                    );

                    if (seleccionado && this.nuevoDocumento.busqueda !== seleccionado.etiqueta) {
                        this.nuevoDocumento.tipo = '';
                    }
                },
                resaltarMovimiento(direccion) {
                    const total = this.tiposFiltrados().length;

                    if (total === 0) {
                        return;
                    }

                    this.nuevoDocumento.abiertoDesplegable = true;
                    this.nuevoDocumento.resaltado = Math.min(
                        Math.max(this.nuevoDocumento.resaltado + direccion, 0),
                        total - 1,
                    );
                },
                seleccionarTipoResaltado() {
                    const item = this.tiposFiltrados()[this.nuevoDocumento.resaltado];

                    if (item) {
                        this.seleccionarTipo(item);
                    }
                },
                validarEnvioDocumento(evento) {
                    // Sin tipo elegido no se envía: se reabre la lista y se
                    // devuelve el foco al buscador, en vez de recargar con
                    // el error de validación del servidor.
                    if (this.nuevoDocumento.tipo) {
                        return;
                    }

                    evento.preventDefault();
                    this.nuevoDocumento.abiertoDesplegable = true;
                    setTimeout(() => document.getElementById('documento_tipo_busqueda')?.focus(), 50);
                },
                async cargarDocumentosCartorial() {
                    // Una sola carga por visita a la ficha: si ya cargó (o se
                    // está cargando) no se vuelve a preguntar a Adagio. Si
                    // falló, `cargado` queda en false y el próximo cambio a
                    // esta pestaña lo reintenta.
                    if (this.documentosCartorial.cargado || this.documentosCartorial.cargando) {
                        return;
                    }

                    this.documentosCartorial.cargando = true;
                    this.documentosCartorial.error = null;

                    try {
                        const respuesta = await fetch(@js(route('gestor-users.cartorial-documentos', $gestorUser)), {
                            headers: { 'Accept': 'application/json' },
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.documentosCartorial.items = datos.documentos ?? [];
                        this.documentosCartorial.envios = datos.envios ?? [];
                        this.documentosCartorial.cargado = true;
                    } catch (e) {
                        this.documentosCartorial.error = e.message || 'Não foi possível consultar os documentos no cartorial.';
                    } finally {
                        this.documentosCartorial.cargando = false;
                    }
                },
                async cargarFichaCartorial() {
                    // Igual que los documentos: una sola carga por visita a
                    // la ficha, y solo al activar esta pestaña. La consulta
                    // a Adagio (con su caché breve) ocurre en el servidor.
                    if (this.fichaCartorial.cargado || this.fichaCartorial.cargando) {
                        return;
                    }

                    this.fichaCartorial.cargando = true;
                    this.fichaCartorial.error = null;

                    try {
                        const respuesta = await fetch(@js(route('gestor-users.cartorial-ficha', $gestorUser)), {
                            headers: { 'Accept': 'application/json' },
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.fichaCartorial.datos = datos;
                        this.fichaCartorial.cargado = true;
                    } catch (e) {
                        this.fichaCartorial.error = e.message || 'Não foi possível consultar o cartorial no Adagio.';
                    } finally {
                        this.fichaCartorial.cargando = false;
                    }
                },
            }"
    x-effect="if (pestana === 'cartorial') { cargarDocumentosCartorial(); cargarFichaCartorial(); }"
    @keydown.escape.window="nuevoDocumento.abierto = false"
    @cartorial-documento-enviado.window="documentosCartorial.cargado = false">

    <p class="mb-4 text-sm text-[#68756d]">
        Segunda comprovação documental do gestor: quem é, com qual conta foi cadastrado
        e, à medida que forem incorporados, os processos e documentos associados.
    </p>

    @if (empty($cartorial))
    <div class="rounded-lg border border-dashed border-[#d9e2dc] bg-[#f7faf8] px-5 py-8 text-center text-sm text-[#68756d]">
        Ainda não há nada registrado no cartorial deste gestor.
    </div>
    @else
    <div class="space-y-6">
        @foreach (array_filter($cartorial, fn (array $seccion): bool => ($seccion['clave'] ?? null) === 'cartorial') as $seccion)
        {{-- Los paneles de una misma sección van uno al lado del otro. La
             grid es de 12 columnas para que un panel pueda ocupar la fila
             entera, como la ficha del cartorial y el de GLPI, que lleva
             dentro el listado de medios. --}}
        <div class="grid items-start gap-6 lg:grid-cols-12">
            @foreach ($seccion['paneles'] as $panel)
            <div class="rounded-xl border border-[#d9e2dc] bg-white {{ ($panel['ancho'] ?? 'mitad') === 'completo' ? 'lg:col-span-12' : 'lg:col-span-6' }}">
                @include('gestor-users._cartorial-panel', ['panel' => $panel])
            </div>
            @endforeach
        </div>
        @endforeach
    </div>
    @endif

    {{--
        Documentos del cartorial.

        A diferencia de los bloques (que salen de lo ya guardado), estos
        documentos viven en Adagio: se piden al activar esta pestaña y cada
        uno enlaza al archivo en el almacenamiento de Adagio. El estado de
        la consulta (cargando, error, vacío, lista) vive en Alpine.
    --}}
    <div class="mt-6 overflow-hidden rounded-xl border border-[#d9e2dc] bg-white">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
            <div>
                <h3 class="font-bold text-[#17211b]">Documentos</h3>
                <p class="mt-0.5 text-xs text-[#68756d]">
                    Arquivos enviados ao cartorial deste gestor no Adagio.
                </p>
            </div>
            @can('subirDocumentoCartorial', $gestorUser)
            <button type="button"
                @click="nuevoDocumento = { abierto: true, tipo: '', archivo: '', busqueda: '', abiertoDesplegable: false, resaltado: 0 }"
                class="inline-flex items-center gap-2 rounded-lg bg-emerald-700 px-3 py-1.5 text-sm font-bold text-white transition hover:bg-emerald-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                Enviar documento
            </button>
            @endcan
        </div>

        <p x-show="documentosCartorial.cargando" x-cloak class="px-4 py-4 text-sm text-[#68756d]">Consultando o cartorial…</p>

        <p x-show="documentosCartorial.error !== null" x-cloak class="px-4 py-4 text-sm font-bold text-red-700" x-text="documentosCartorial.error"></p>

        <p x-show="documentosCartorial.cargado && documentosCartorial.items.length === 0 && documentosCartorial.error === null"
            x-cloak
            class="px-4 py-4 text-sm text-[#68756d]">
            Nenhum documento encontrado no cartorial.
        </p>

        {{-- Columnas CSS, no cuadrícula: el listado baja por la primera
             columna y continúa en la siguiente (no por filas). --}}
        <ul x-show="documentosCartorial.items.length > 0" x-cloak class="columns-1 gap-x-8 px-4 py-3 sm:columns-2 lg:columns-3">
            {{-- La clave lleva el tipo: Adagio puede devolver el mismo archivo
                 enlazado con dos tipos (el mismo PDF como celular y como
                 notebook), y con el id solo Alpine pintaría una sola fila.
                 El nombre del documento es el enlace al archivo; sin URL se
                 muestra como texto plano. --}}
            <template x-for="doc in documentosCartorial.items" :key="doc.id + '-' + doc.arquivo_type">
                <li class="mb-3 flex flex-col gap-1 break-inside-avoid">
                    <a x-show="doc.url"
                        :href="doc.url"
                        target="_blank"
                        rel="noopener"
                        class="cartorial-documento-link self-start text-sm font-bold break-words text-emerald-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600"
                        x-text="doc.tipo_nombre ?? ('Documento ' + doc.arquivo_type)"></a>
                    <span x-show="!doc.url"
                        x-cloak
                        class="text-sm font-bold break-words text-[#17211b]"
                        x-text="doc.tipo_nombre ?? ('Documento ' + doc.arquivo_type)"></span>
                    <span x-show="doc.data_vencimento" x-cloak class="text-xs text-[#68756d]" x-text="'Vence ' + doc.data_vencimento"></span>
                </li>
            </template>
        </ul>
    </div>

    {{--
        Envíos registrados en esta aplicación.

        Son los documentos subidos desde aquí (o llegados por los ingresos)
        que el job está enviando o ya envió al cartorial. Viven en la base
        local —no en Adagio— y por eso tienen estado propio: pendiente,
        enviado o error, con sus intentos y el último error. El que falló
        se puede reintentar desde esta misma lista.
    --}}
    <div class="mt-6 overflow-hidden rounded-xl border border-[#d9e2dc] bg-white">
        <div class="border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
            <h3 class="font-bold text-[#17211b]">Envios de documentos</h3>
            <p class="mt-0.5 text-xs text-[#68756d]">
                Documentos enfileirados para envio ao cartorial por esta aplicação.
            </p>
        </div>

        <p x-show="documentosCartorial.cargado && documentosCartorial.envios.length === 0 && documentosCartorial.error === null"
            x-cloak
            class="px-4 py-4 text-sm text-[#68756d]">
            Nenhum envio registrado.
        </p>

        <ul x-show="documentosCartorial.envios.length > 0" x-cloak class="divide-y divide-[#e8eee9]">
            <template x-for="envio in documentosCartorial.envios" :key="envio.id">
                <li class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                    <span class="text-sm font-bold text-[#17211b]" x-text="envio.tipo_nombre ?? ('Documento ' + envio.tipo)"></span>
                    <span x-show="envio.data_vencimento" x-cloak class="text-xs text-[#68756d]" x-text="'Vence ' + envio.data_vencimento"></span>
                    <span class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-bold"
                        :class="envio.estado === 'enviado' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : (envio.estado === 'error' ? 'border-red-200 bg-red-50 text-red-700' : 'border-amber-200 bg-amber-50 text-amber-700')"
                        x-text="envio.estado_etiqueta"></span>
                    <span x-show="envio.intentos > 0" x-cloak class="text-xs text-[#68756d]" x-text="'Tentativas: ' + envio.intentos"></span>
                    <span x-show="envio.created_at" x-cloak class="text-xs text-[#68756d]" x-text="envio.created_at"></span>
                    <span x-show="envio.error" x-cloak class="w-full text-xs font-bold text-red-700" x-text="envio.error"></span>
                    @can('subirDocumentoCartorial', $gestorUser)
                    <form x-show="envio.estado === 'error'"
                        x-cloak
                        method="POST"
                        :action="@js(route('gestor-users.cartorial-documentos.reintentar', [$gestorUser, 'DOCUMENTO'])).replace('DOCUMENTO', encodeURIComponent(envio.id))"
                        class="ml-auto">
                        @csrf
                        <button type="submit" class="rounded-md border border-[#d9e2dc] bg-white px-2.5 py-1 text-xs font-bold text-[#17211b] transition hover:bg-[#f7faf8] focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                            Tentar novamente
                        </button>
                    </form>
                    @endcan
                </li>
            </template>
        </ul>
    </div>

    @can('subirDocumentoCartorial', $gestorUser)
    {{--
        Subida de un documento al cartorial.

        El tipo sale del catálogo de Adagio y el vencimiento es opcional.
        Si ya hay un documento de ese tipo en el cartorial, se avisa antes
        de enviar porque Adagio lo reemplaza —el mismo aviso que en el
        envío del termo firmado—.
    --}}
    <div x-show="nuevoDocumento.abierto"
        x-cloak
        x-transition
        class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto p-4 sm:p-6">
        <div class="fixed inset-0 bg-[#17211b]/60 backdrop-blur-sm" @click="nuevoDocumento.abierto = false"></div>

        {{-- Sin overflow-hidden: la lista desplegable del tipo de documento
             se muestra por encima del resto del formulario y no debe
             quedar cortada por la tarjeta. Las esquinas van en los hijos. --}}
        <div class="relative my-8 w-full max-w-lg rounded-2xl border border-[#d9e2dc] bg-white shadow-2xl">
            <div class="flex items-center justify-between rounded-t-2xl border-b border-[#d9e2dc] bg-[#f7faf8] px-6 py-4">
                <h2 class="text-xl font-bold text-[#17211b]">Enviar documento ao cartorial</h2>
                <button type="button" @click="nuevoDocumento.abierto = false" class="text-[#68756d] hover:text-[#17211b]" aria-label="Fechar">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>

            <form action="{{ route('gestor-users.cartorial-documentos.store', $gestorUser) }}" method="POST" enctype="multipart/form-data" class="rounded-b-2xl bg-white p-6" @submit="validarEnvioDocumento($event)">
                @csrf

                <div class="mb-4">
                    <label class="mb-1 block text-sm font-bold text-[#17211b]" for="documento_tipo_busqueda">Tipo de documento*</label>
                    {{-- Buscador con filtro (estilo select2, en Alpine): se
                         escribe y la lista se filtra sin acentos; el valor
                         que viaja en el formulario es el hidden `tipo`. --}}
                    <div class="relative" @click.outside="nuevoDocumento.abiertoDesplegable = false">
                        <input id="documento_tipo_busqueda"
                            type="text"
                            autocomplete="off"
                            role="combobox"
                            aria-controls="documento_tipo_lista"
                            :aria-expanded="nuevoDocumento.abiertoDesplegable"
                            placeholder="Digite para filtrar os tipos…"
                            x-model="nuevoDocumento.busqueda"
                            @focus="nuevoDocumento.abiertoDesplegable = true"
                            @input="nuevoDocumento.abiertoDesplegable = true; nuevoDocumento.resaltado = 0; sincronizarBusquedaTipo()"
                            @keydown.down.prevent="resaltarMovimiento(1)"
                            @keydown.up.prevent="resaltarMovimiento(-1)"
                            @keydown.enter.prevent="seleccionarTipoResaltado()"
                            @keydown.escape.stop="nuevoDocumento.abiertoDesplegable = false"
                            class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] placeholder:text-[#a3b0a8] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        <input type="hidden" name="tipo" :value="nuevoDocumento.tipo">

                        <ul id="documento_tipo_lista"
                            role="listbox"
                            x-show="nuevoDocumento.abiertoDesplegable"
                            x-cloak
                            class="absolute left-0 right-0 top-full z-20 mt-1 max-h-80 overflow-y-auto rounded-lg border border-[#d9e2dc] bg-white py-1 shadow-xl">
                            <template x-for="(item, indice) in tiposFiltrados()" :key="item.id">
                                <li>
                                    <button type="button"
                                        @click="seleccionarTipo(item)"
                                        @mouseenter="nuevoDocumento.resaltado = indice"
                                        :class="indice === nuevoDocumento.resaltado ? 'bg-emerald-50 text-emerald-900' : 'text-[#17211b]'"
                                        class="block w-full px-3.5 py-2 text-left text-sm hover:bg-emerald-50"
                                        x-text="item.etiqueta"></button>
                                </li>
                            </template>
                            <li x-show="tiposFiltrados().length === 0" x-cloak class="px-3.5 py-2 text-sm text-[#68756d]">Nenhum tipo encontrado.</li>
                        </ul>
                    </div>
                    @error('tipo')<small class="mt-1 block text-xs font-bold text-red-700">{{ $message }}</small>@enderror
                </div>

                <p x-show="nuevoDocumento.tipo && documentoTipoExistente()"
                    x-cloak
                    class="mb-4 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm font-bold text-amber-800">
                    Já existe um documento deste tipo no cartorial. Ele será substituído por este envio.
                </p>

                <div class="mb-4">
                    <span class="mb-1 block text-sm font-bold text-[#17211b]">Arquivo*</span>
                    <div class="flex flex-wrap items-center gap-3">
                        <label class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-emerald-700 px-3 py-2 text-sm font-bold text-white hover:bg-emerald-800">
                            Selecionar arquivo
                            <input type="file" name="archivo" accept=".pdf,.jpg,.jpeg,.png" required class="sr-only"
                                @change="nuevoDocumento.archivo = $event.target.files[0]?.name ?? ''">
                        </label>
                        <span x-show="nuevoDocumento.archivo" x-cloak x-text="nuevoDocumento.archivo" class="text-sm text-[#17211b]"></span>
                        <span x-show="!nuevoDocumento.archivo" x-cloak class="text-sm text-[#68756d]">Nenhum arquivo escolhido</span>
                    </div>
                    @error('archivo')<small class="mt-1 block text-xs font-bold text-red-700">{{ $message }}</small>@enderror
                </div>

                <div class="mb-4">
                    <label class="mb-1 block text-sm font-bold text-[#17211b]" for="documento_vencimento">Data de vencimento (opcional)</label>
                    <input id="documento_vencimento" name="data_vencimento" type="date"
                        class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                    @error('data_vencimiento')<small class="mt-1 block text-xs font-bold text-red-700">{{ $message }}</small>@enderror
                </div>

                <div class="mt-6 flex justify-end gap-3">
                    <button type="button" @click="nuevoDocumento.abierto = false" class="inline-flex items-center justify-center rounded-lg border border-[#d9e2dc] bg-white px-4 py-2 text-sm font-bold text-[#17211b] hover:bg-[#f7faf8]">Cancelar</button>
                    <button type="submit" class="inline-flex items-center justify-center rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-800">Enviar documento</button>
                </div>
            </form>
        </div>
    </div>
    @endcan

</div>
