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
                documentosCartorial: { cargando: false, cargado: false, error: null, items: [] },
                fichaCartorial: { cargando: false, cargado: false, error: null, datos: null },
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
        <div class="border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
            <h3 class="font-bold text-[#17211b]">Documentos</h3>
            <p class="mt-0.5 text-xs text-[#68756d]">
                Arquivos enviados ao cartorial deste gestor no Adagio.
            </p>
        </div>

        <p x-show="documentosCartorial.cargando" x-cloak class="px-4 py-4 text-sm text-[#68756d]">Consultando o cartorial…</p>

        <p x-show="documentosCartorial.error !== null" x-cloak class="px-4 py-4 text-sm font-bold text-red-700" x-text="documentosCartorial.error"></p>

        <p x-show="documentosCartorial.cargado && documentosCartorial.items.length === 0 && documentosCartorial.error === null"
            x-cloak
            class="px-4 py-4 text-sm text-[#68756d]">
            Nenhum documento encontrado no cartorial.
        </p>

        <ul x-show="documentosCartorial.items.length > 0" x-cloak class="divide-y divide-[#e8eee9]">
            {{-- La clave lleva el tipo: Adagio puede devolver el mismo archivo
                 enlazado con dos tipos (el mismo PDF como celular y como
                 notebook), y con el id solo Alpine pintaría una sola fila. --}}
            <template x-for="doc in documentosCartorial.items" :key="doc.id + '-' + doc.arquivo_type">
                <li class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                    <span class="text-sm font-bold text-[#17211b]" x-text="doc.tipo_nombre ?? ('Documento ' + doc.arquivo_type)"></span>
                    <span x-show="doc.data_vencimento" x-cloak class="text-xs text-[#68756d]" x-text="'Vence ' + doc.data_vencimento"></span>
                    <a x-show="doc.url"
                        :href="doc.url"
                        target="_blank"
                        rel="noopener"
                        class="ml-auto inline-flex items-center gap-2 rounded-lg border border-[#d9e2dc] bg-white px-3 py-1.5 text-sm font-bold text-emerald-800 transition hover:bg-[#f7faf8] focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                        Abrir
                    </a>
                </li>
            </template>
        </ul>
    </div>

</div>
