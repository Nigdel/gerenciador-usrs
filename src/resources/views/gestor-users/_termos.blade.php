{{--
    Termos do gestor: conta em GLPI, meios e termos de responsabilidade.

    La sección de GLPI (con el listado de medios) y el bloque de termos
    viven aquí, en su propia pestaña: los medios son los "itens" vinculados
    en GLPI y los termos son la constancia documental de su entrega.

    El x-data de la raíz abre la ficha de un medio y los modales de termos:
    envuelve a los paneles y a los modales, para que los botones de los
    listados puedan llamarlo.
--}}
<div id="termos"
    class="pt-6"
    x-data="{
                medio: null,
                cargando: false,
                error: null,
                termoNuevo: {
                    abierto: false,
                    cargando: false,
                    error: null,
                    item_type: null,
                    item_id: null,
                    datos: null,
                    form: {
                        tipo: 'entrega',
                        cnpj: '',
                        procesador: '',
                        color: '',
                        ram: '',
                        almacenamiento: '',
                        mac: '',
                        estado_conservacion: '',
                        observaciones: '',
                    },
                },
                firmado: { abierto: false, termo: null, url: null, archivo: '' },
                anulacion: { abierto: false, termo: null, url: null, motivo: '' },
                envioCartorial: { abierto: false, termo: null, url: null, cargando: false, error: null, preview: null, enviando: false, mensaje: null },
                pendenciasDevolucao: {
                    cargando: false,
                    cargado: false,
                    error: null,
                    items: [],
                    avisos: [],
                    resumen: null,
                    historial: [],
                    mostrarHistorial: false,
                    manualAbierto: false,
                    guardandoManual: false,
                    manual: { nombre: '', item_type: '', item_id: '', serial: '', accion: 'criar_devolucao', motivo: '' },
                },
                async abrir(tipo, id) {
                    this.cargando = true;
                    this.error = null;

                    try {
                        const respuesta = await fetch(@js(route('gestor-users.medios.show', [$gestorUser, 'TIPO', 'ID']))
                            .replace('TIPO', encodeURIComponent(tipo))
                            .replace('ID', encodeURIComponent(id)), {
                            headers: { 'Accept': 'application/json' },
                        });

                        if (! respuesta.ok) {
                            throw new Error('HTTP ' + respuesta.status);
                        }

                        this.medio = await respuesta.json();
                    } catch (e) {
                        this.error = 'Não foi possível consultar o meio no GLPI.';
                    } finally {
                        this.cargando = false;
                    }
                },
                async abrirTermo(tipo, id, tipoTermo = 'entrega') {
                    this.termoNuevo = {
                        ...this.termoNuevo,
                        abierto: true,
                        cargando: true,
                        error: null,
                        datos: null,
                        item_type: tipo,
                        item_id: String(id),
                        form: {
                            tipo: tipoTermo,
                            cnpj: '',
                            procesador: '',
                            color: '',
                            ram: '',
                            almacenamiento: '',
                            mac: '',
                            estado_conservacion: '',
                            observaciones: '',
                        },
                    };

                    try {
                        const respuesta = await fetch(@js(route('gestor-users.termos.formulario', [$gestorUser, 'TIPO', 'ID']))
                            .replace('TIPO', encodeURIComponent(tipo))
                            .replace('ID', encodeURIComponent(id)), {
                            headers: { 'Accept': 'application/json' },
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.termoNuevo.datos = datos;
                        this.termoNuevo.form = {
                            tipo: tipoTermo,
                            cnpj: datos.empresa?.cnpj ?? '',
                            color: datos.dispositivo?.color ?? '',
                            procesador: datos.dispositivo?.procesador ?? '',
                            ram: datos.dispositivo?.ram ?? '',
                            almacenamiento: datos.dispositivo?.almacenamiento ?? '',
                            mac: datos.dispositivo?.mac ?? '',
                            estado_conservacion: datos.dispositivo?.estado ?? '',
                            observaciones: '',
                        };
                    } catch (e) {
                        this.termoNuevo.error = e.message || 'Não foi possível consultar o meio no GLPI.';
                    } finally {
                        this.termoNuevo.cargando = false;
                    }
                },
                async sincronizarMedios() {
                    // Al terminar de cargar la ficha: refrescar solo los
                    // medios de este gestor en segundo plano y repintar la
                    // tabla con lo que el servidor devuelve ya actualizado.
                    // Si falla, la tabla queda como estaba (lo guardado).
                    const contenedor = document.getElementById('medios-tabla-contenido');

                    if (! contenedor) {
                        return;
                    }

                    try {
                        const respuesta = await fetch(@js(route('gestor-users.medios.sincronizar', $gestorUser)), {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': @js(csrf_token()),
                            },
                        });

                        const datos = await respuesta.json();

                        if (respuesta.ok && datos.html) {
                            contenedor.outerHTML = datos.html;
                        }
                    } catch (e) {
                        // Silencioso a propósito: la sincronización en
                        // segundo plano nunca debe romper la ficha.
                    }
                },
                async cargarPendencias() {
                    // La lista guardada, al abrir la pestaña: sin cruzar
                    // GLPI/Adagio, eso solo pasa al generar.
                    try {
                        const respuesta = await fetch(@js(route('gestor-users.termos.pendencias-devolucao', $gestorUser)), {
                            headers: { 'Accept': 'application/json' },
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.pendenciasDevolucao.items = datos.pendencias ?? [];
                        this.pendenciasDevolucao.avisos = datos.avisos ?? [];
                        this.pendenciasDevolucao.cargado = true;
                    } catch (e) {
                        this.pendenciasDevolucao.error = e.message || 'Não foi possível carregar as pendências de devolução.';
                    }
                },
                async gerarPendencias() {
                    // Cruza GLPI y el cartorial en Adagio y ADICIONA lo nuevo
                    // a la lista guardada (lo que ya está no se duplica).
                    if (this.pendenciasDevolucao.cargando) {
                        return;
                    }

                    this.pendenciasDevolucao.cargando = true;
                    this.pendenciasDevolucao.error = null;

                    try {
                        const respuesta = await fetch(@js(route('gestor-users.termos.pendencias-devolucao.generar', $gestorUser)), {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': @js(csrf_token()),
                            },
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.pendenciasDevolucao.items = datos.pendencias ?? [];
                        this.pendenciasDevolucao.avisos = datos.avisos ?? [];
                        this.pendenciasDevolucao.resumen = `+${datos.agregadas ?? 0} adicionada(s) · -${datos.eliminadas ?? 0} eliminada(s) al regenerar`;
                        this.pendenciasDevolucao.cargado = true;
                    } catch (e) {
                        this.pendenciasDevolucao.error = e.message || 'Não foi possível gerar as pendências de devolução.';
                    } finally {
                        this.pendenciasDevolucao.cargando = false;
                    }
                },
                async adicionarManualPendencia() {
                    if (this.pendenciasDevolucao.guardandoManual) {
                        return;
                    }

                    this.pendenciasDevolucao.guardandoManual = true;
                    this.pendenciasDevolucao.error = null;

                    try {
                        const respuesta = await fetch(@js(route('gestor-users.termos.pendencias-devolucao.store', $gestorUser)), {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': @js(csrf_token()),
                            },
                            body: JSON.stringify(this.pendenciasDevolucao.manual),
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.pendenciasDevolucao.items = datos.pendencias ?? [];
                        this.pendenciasDevolucao.manualAbierto = false;
                        this.pendenciasDevolucao.manual = { nombre: '', item_type: '', item_id: '', serial: '', accion: 'criar_devolucao', motivo: '' };
                        this.pendenciasDevolucao.cargado = true;
                    } catch (e) {
                        this.pendenciasDevolucao.error = e.message || 'Não foi possível adicionar a pendência.';
                    } finally {
                        this.pendenciasDevolucao.guardandoManual = false;
                    }
                },
                async resolverPendencia(item) {
                    try {
                        const respuesta = await fetch(@js(route('gestor-users.termos.pendencias-devolucao.resolver', [$gestorUser, 'PENDENCIA'])).replace('PENDENCIA', encodeURIComponent(item.id)), {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': @js(csrf_token()),
                            },
                            body: JSON.stringify({}),
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.pendenciasDevolucao.items = datos.pendencias ?? [];
                        this.pendenciasDevolucao.error = null;
                    } catch (e) {
                        this.pendenciasDevolucao.error = e.message || 'Não foi possível marcar a pendência como resolvida.';
                    }
                },
                async quitarPendencia(item) {
                    if (! confirm('Quitar esta pendência da lista? Ela ficará registrada no histórico como eliminada.')) {
                        return;
                    }

                    try {
                        const respuesta = await fetch(@js(route('gestor-users.termos.pendencias-devolucao.eliminar', [$gestorUser, 'PENDENCIA'])).replace('PENDENCIA', encodeURIComponent(item.id)), {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': @js(csrf_token()),
                            },
                            body: JSON.stringify({}),
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.pendenciasDevolucao.items = datos.pendencias ?? [];
                        this.pendenciasDevolucao.error = null;
                    } catch (e) {
                        this.pendenciasDevolucao.error = e.message || 'Não foi possível quitar a pendência.';
                    }
                },
                async verHistorialPendencias() {
                    this.pendenciasDevolucao.mostrarHistorial = ! this.pendenciasDevolucao.mostrarHistorial;

                    if (! this.pendenciasDevolucao.mostrarHistorial || this.pendenciasDevolucao.historial.length > 0) {
                        return;
                    }

                    try {
                        const respuesta = await fetch(@js(route('gestor-users.termos.pendencias-devolucao.historial', $gestorUser)), {
                            headers: { 'Accept': 'application/json' },
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.pendenciasDevolucao.historial = datos.pendencias ?? [];
                    } catch (e) {
                        this.pendenciasDevolucao.error = e.message || 'Não foi possível carregar o histórico de pendências.';
                    }
                },
                async revisarPendencia(item) {
                    // «Dar por revisado»: el pareo queda marcado para esta
                    // firma de documentos; la lista vuelve del servidor ya
                    // sin esta pendencia.
                    try {
                        const respuesta = await fetch(@js(route('gestor-users.termos.pendencias-devolucao.revisar', $gestorUser)), {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': @js(csrf_token()),
                            },
                            body: JSON.stringify({
                                clave: item.clave,
                                firma_documentos: item.documentos_firma,
                                accion: item.accion,
                            }),
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.pendenciasDevolucao.items = datos.pendencias ?? [];
                        this.pendenciasDevolucao.avisos = datos.avisos ?? [];
                        this.pendenciasDevolucao.error = null;
                    } catch (e) {
                        this.pendenciasDevolucao.error = e.message || 'Não foi possível marcar a pendência como revisada.';
                    }
                },
                fecharTermo() {
                    this.termoNuevo.abierto = false;
                },
                abrirFirmado(id, url) {
                    this.firmado = { abierto: true, termo: id, url: url, archivo: '' };
                },
                abrirAnulacion(id, url) {
                    this.anulacion = { abierto: true, termo: id, url: url, motivo: '' };
                },
                async abrirEnvioCartorial(termoId, urlPreview, urlEnviar) {
                    this.envioCartorial = {
                        abierto: true,
                        termo: termoId,
                        url: urlEnviar,
                        cargando: true,
                        error: null,
                        preview: null,
                        enviando: false,
                        mensaje: null,
                    };

                    try {
                        const respuesta = await fetch(urlPreview, {
                            headers: { 'Accept': 'application/json' },
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.envioCartorial.preview = datos;
                    } catch (e) {
                        this.envioCartorial.error = e.message || 'Não foi possível consultar o cartorial no Adagio.';
                    } finally {
                        this.envioCartorial.cargando = false;
                    }
                },
                async enviarCartorial() {
                    if (this.envioCartorial.enviando || this.envioCartorial.cargando || this.envioCartorial.preview?.puede_enviar === false) {
                        return;
                    }

                    this.envioCartorial.enviando = true;
                    this.envioCartorial.error = null;

                    try {
                        const respuesta = await fetch(this.envioCartorial.url, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': @js(csrf_token()),
                            },
                        });

                        const datos = await respuesta.json();

                        if (! respuesta.ok) {
                            throw new Error(datos.message || 'HTTP ' + respuesta.status);
                        }

                        this.envioCartorial.abierto = false;
                        this.envioCartorial.mensaje = datos.mensaje || 'Termo enviado ao cartorial.';
                        window.dispatchEvent(new CustomEvent('cartorial-documento-enviado'));
                    } catch (e) {
                        this.envioCartorial.error = e.message || 'Não foi possível enviar o termo ao cartorial.';
                    } finally {
                        this.envioCartorial.enviando = false;
                    }
                },
            }"
    @keydown.escape.window="medio = null; termoNuevo.abierto = false; firmado.abierto = false; anulacion.abierto = false; envioCartorial.abierto = false"
    x-init="sincronizarMedios()">
    <p class="mb-4 text-sm text-[#68756d]">
        Conta no GLPI, meios atribuídos e termos de responsabilidade deste gestor.
    </p>

    <p x-show="envioCartorial.mensaje"
        x-cloak
        class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-2 text-sm font-bold text-emerald-800"
        x-text="envioCartorial.mensaje"></p>

    @if (empty($cartorial))
    <div class="rounded-lg border border-dashed border-[#d9e2dc] bg-[#f7faf8] px-5 py-8 text-center text-sm text-[#68756d]">
        Ainda não há nada registrado para os termos deste gestor.
    </div>
    @else
    <div class="space-y-6">
        @foreach (array_filter($cartorial, fn (array $seccion): bool => ($seccion['clave'] ?? null) === 'glpi') as $seccion)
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
        Termos de responsabilidade.

        Los termos son la constancia documental de la entrega de cada medio.
        Van después del panel de GLPI porque su origen es el equipo de GLPI,
        y son el documento que el cartorial produce, no uno que se reciba
        de fuera.
    --}}
    <div class="mt-6 overflow-hidden rounded-xl border border-[#d9e2dc] bg-white">
        <div class="border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
            <h3 class="font-bold text-[#17211b]">Termos de responsabilidade</h3>
            <p class="mt-0.5 text-xs text-[#68756d]">
                Termos emitidos para os equipamentos deste gestor e em que etapa do ciclo de vida estão.
            </p>
        </div>

        @if (($cartorialTermos ?? collect())->isEmpty())
        <p class="px-4 py-4 text-sm text-[#68756d]">
            Nenhum termo emitido. Gere um termo a partir da coluna «Termo» da lista de meios.
        </p>
        @else
        @include('gestor-users._cartorial-termos', [
            'termos' => $cartorialTermos,
            'gestorUser' => $gestorUser,
        ])
        @endif
    </div>

    {{--
        Pendencias de devolução.

        Se generan al pulsar el botón: cruzan los medios atribuidos hoy en
        GLPI con los termos de entrega y devolução ya registrados (aquí y
        en el cartorial). Lo que está en el cartorial sin identificar el
        medio exacto se marca para revisar, no se da por cerrado.
    --}}
    <div class="mt-6 overflow-hidden rounded-xl border border-[#d9e2dc] bg-white" x-init="cargarPendencias()">
        <div class="flex flex-wrap items-start justify-between gap-3 border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
            <div>
                <h3 class="font-bold text-[#17211b]">Pendências de devolução</h3>
                <p class="mt-0.5 text-xs text-[#68756d]">
                    Lista guardada por gestor: gere para adicionar o que falta, adicione manualmente ou resolva/quite itens. O histórico fica ao final.
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <button type="button"
                    @click="verHistorialPendencias()"
                    class="inline-flex items-center gap-2 rounded-lg border border-[#d9e2dc] bg-white px-3 py-1.5 text-sm font-bold text-[#17211b] transition hover:bg-[#f7faf8] focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                    <span x-show="! pendenciasDevolucao.mostrarHistorial">Ver histórico</span>
                    <span x-show="pendenciasDevolucao.mostrarHistorial" x-cloak>Ocultar histórico</span>
                </button>
                @can('gestionarPendencias', $gestorUser)
                <button type="button"
                    @click="pendenciasDevolucao.manualAbierto = ! pendenciasDevolucao.manualAbierto"
                    class="inline-flex items-center gap-2 rounded-lg border border-[#d9e2dc] bg-white px-3 py-1.5 text-sm font-bold text-[#17211b] transition hover:bg-[#f7faf8] focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                    Adicionar manualmente
                </button>
                <button type="button"
                    @click="gerarPendencias()"
                    :disabled="pendenciasDevolucao.cargando"
                    class="inline-flex items-center gap-2 rounded-lg bg-emerald-700 px-3 py-1.5 text-sm font-bold text-white transition hover:bg-emerald-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600 disabled:cursor-not-allowed disabled:opacity-50">
                    <span x-show="! pendenciasDevolucao.cargando">Gerar pendências de devolução</span>
                    <span x-show="pendenciasDevolucao.cargando" x-cloak>Gerando…</span>
                </button>
                @endcan
            </div>
        </div>

        @can('gestionarPendencias', $gestorUser)
        <div x-show="pendenciasDevolucao.manualAbierto" x-cloak class="border-b border-[#d9e2dc] px-4 py-4">
            <div class="grid gap-3 sm:grid-cols-2">
                <div>
                    <label class="mb-1 block text-sm font-bold text-[#17211b]" for="pendencia_manual_nombre">Equipamento*</label>
                    <input id="pendencia_manual_nombre" type="text" maxlength="255" x-model="pendenciasDevolucao.manual.nombre" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                </div>
                <div>
                    <label class="mb-1 block text-sm font-bold text-[#17211b]" for="pendencia_manual_tipo">Tipo de meio</label>
                    <select id="pendencia_manual_tipo" x-model="pendenciasDevolucao.manual.item_type" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        <option value="">Não informado</option>
                        <option value="Computer">Computador</option>
                        <option value="Phone">Celular</option>
                        <option value="Monitor">Monitor</option>
                        <option value="Printer">Impressora</option>
                        <option value="Peripheral">Periférico</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-bold text-[#17211b]" for="pendencia_manual_id">ID no GLPI (opcional)</label>
                    <input id="pendencia_manual_id" type="text" maxlength="50" x-model="pendenciasDevolucao.manual.item_id" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                </div>
                <div>
                    <label class="mb-1 block text-sm font-bold text-[#17211b]" for="pendencia_manual_serial">Número de série (opcional)</label>
                    <input id="pendencia_manual_serial" type="text" maxlength="100" x-model="pendenciasDevolucao.manual.serial" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                </div>
                <div>
                    <label class="mb-1 block text-sm font-bold text-[#17211b]" for="pendencia_manual_accion">Ação</label>
                    <select id="pendencia_manual_accion" x-model="pendenciasDevolucao.manual.accion" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        <option value="criar_devolucao">Criar termo de devolução</option>
                        <option value="revisar_pareo">Revisar documentos</option>
                        <option value="acompanhar_devolucao">Acompanhar devolução</option>
                    </select>
                </div>
                <div>
                    <label class="mb-1 block text-sm font-bold text-[#17211b]" for="pendencia_manual_motivo">Motivo (opcional)</label>
                    <input id="pendencia_manual_motivo" type="text" maxlength="500" x-model="pendenciasDevolucao.manual.motivo" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                </div>
            </div>
            <div class="mt-3 flex justify-end gap-2">
                <button type="button" @click="pendenciasDevolucao.manualAbierto = false" class="inline-flex items-center justify-center rounded-lg border border-[#d9e2dc] bg-white px-4 py-2 text-sm font-bold text-[#17211b] hover:bg-[#f7faf8]">Cancelar</button>
                <button type="button"
                    @click="adicionarManualPendencia()"
                    :disabled="pendenciasDevolucao.guardandoManual || ! pendenciasDevolucao.manual.nombre"
                    class="inline-flex items-center justify-center rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50">
                    Adicionar pendência
                </button>
            </div>
        </div>
        @endcan

        <template x-if="pendenciasDevolucao.avisos.length > 0">
            <div class="border-b border-[#d9e2dc] px-4 py-3">
                <template x-for="aviso in pendenciasDevolucao.avisos" :key="aviso">
                    <p class="text-sm font-bold text-amber-700" x-text="aviso"></p>
                </template>
            </div>
        </template>

        <p x-show="pendenciasDevolucao.cargando" x-cloak class="px-4 py-4 text-sm text-[#68756d]">Conferindo GLPI e o cartorial…</p>

        <p x-show="pendenciasDevolucao.error !== null" x-cloak class="px-4 py-4 text-sm font-bold text-red-700" x-text="pendenciasDevolucao.error"></p>

        <p x-show="pendenciasDevolucao.resumen !== null" x-cloak class="border-b border-[#d9e2dc] px-4 py-2 text-xs font-bold text-emerald-800" x-text="pendenciasDevolucao.resumen"></p>

        <p x-show="pendenciasDevolucao.cargado && pendenciasDevolucao.items.length === 0 && pendenciasDevolucao.error === null"
            x-cloak
            class="px-4 py-4 text-sm text-[#68756d]">
            Nenhuma pendência: todos os meios conferidos já têm sua devolução registrada.
        </p>

        <ul x-show="pendenciasDevolucao.items.length > 0" x-cloak class="divide-y divide-[#e8eee9]">
            <template x-for="item in pendenciasDevolucao.items" :key="item.id ?? item.clave">
                <li class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                    <div class="min-w-0">
                        <span class="block text-sm font-bold text-[#17211b]" x-text="item.nombre"></span>
                        <span class="block text-xs text-[#68756d]">
                            <span x-text="item.item_tipo ?? ''"></span>
                            <span x-show="item.item_id" x-cloak x-text="'#' + item.item_id"></span>
                            <span x-show="item.serial" x-cloak x-text="'· ' + item.serial"></span>
                            <span x-show="item.fuentes?.length" x-cloak x-text="'· ' + item.fuentes.join(' · ')"></span>
                        </span>
                        <span class="block text-sm text-[#68756d]" x-text="item.motivo"></span>
                        <span class="block text-xs text-[#68756d]" x-show="item.solicitada_at" x-cloak x-text="'Solicitada em ' + item.solicitada_at + (item.solicitada_por_nombre ? ' por ' + item.solicitada_por_nombre : '')"></span>
                        <span class="mt-1 flex flex-wrap gap-2">
                            <template x-for="doc in item.documentos_cartorial" :key="doc.id + '-' + doc.tipo">
                                <a x-show="doc.url"
                                    :href="doc.url"
                                    target="_blank"
                                    rel="noopener"
                                    class="inline-flex items-center rounded-md border border-[#d9e2dc] bg-white px-2 py-0.5 text-xs font-bold text-emerald-800 transition hover:bg-[#f7faf8]"
                                    x-text="doc.papel_etiqueta"></a>
                            </template>
                        </span>
                    </div>
                    <span class="ml-auto inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-0.5 text-xs font-bold text-emerald-800" x-text="item.accion_etiqueta"></span>
                    @can('generarTermo', $gestorUser)
                    <button x-show="item.accion === 'criar_devolucao' && item.item_type && item.item_id"
                        x-cloak
                        type="button"
                        @click="abrirTermo(item.item_type, item.item_id, 'devolucion')"
                        class="rounded-md border border-[#d9e2dc] bg-white px-2.5 py-1 text-xs font-bold text-[#17211b] transition hover:bg-[#f7faf8] focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                        Criar termo de devolução
                    </button>
                    @endcan
                    @can('gestionarPendencias', $gestorUser)
                    <button x-show="item.accion === 'revisar_pareo'"
                        x-cloak
                        type="button"
                        @click="revisarPendencia(item)"
                        class="rounded-md border border-[#d9e2dc] bg-white px-2.5 py-1 text-xs font-bold text-[#17211b] transition hover:bg-[#f7faf8] focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                        Dar por revisado
                    </button>
                    @endcan
                    @can('gestionarPendencias', $gestorUser)
                    <button type="button"
                        @click="resolverPendencia(item)"
                        class="rounded-md border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-bold text-emerald-800 transition hover:bg-emerald-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                        Marcar resolvida
                    </button>
                    <button type="button"
                        @click="quitarPendencia(item)"
                        class="rounded-md border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-bold text-red-700 transition hover:bg-red-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500">
                        Quitar
                    </button>
                    @endcan
                </li>
            </template>
        </ul>

        <div x-show="pendenciasDevolucao.mostrarHistorial" x-cloak class="border-t border-[#d9e2dc]">
            <div class="border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
                <h4 class="font-bold text-[#17211b]">Histórico</h4>
                <p class="mt-0.5 text-xs text-[#68756d]">Adições, resoluções e eliminações desta lista, com quem e quando.</p>
            </div>
            <p x-show="pendenciasDevolucao.historial.length === 0" class="px-4 py-4 text-sm text-[#68756d]">Nenhum registro no histórico.</p>
            <ul class="divide-y divide-[#e8eee9]">
                <template x-for="item in pendenciasDevolucao.historial" :key="item.id">
                    <li class="px-4 py-3">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="text-sm font-bold text-[#17211b]" x-text="item.nombre"></span>
                            <span class="inline-flex items-center rounded-full border px-2 py-0.5 text-xs font-bold"
                                :class="item.estado === 'pendiente' ? 'border-amber-200 bg-amber-50 text-amber-700' : (item.estado === 'resuelta' ? 'border-emerald-200 bg-emerald-50 text-emerald-800' : 'border-red-200 bg-red-50 text-red-700')"
                                x-text="item.estado === 'pendiente' ? 'Pendente' : (item.estado === 'resuelta' ? 'Resolvida' : 'Eliminada')"></span>
                            <span class="text-xs text-[#68756d]" x-text="item.origen === 'manual' ? 'Manual' : 'Gerada'"></span>
                        </div>
                        <span class="block text-xs text-[#68756d]" x-text="'Solicitada em ' + item.solicitada_at + (item.solicitada_por_nombre ? ' por ' + item.solicitada_por_nombre : '')"></span>
                        <span class="block text-xs text-[#68756d]" x-show="item.cerrada_at" x-cloak x-text="'Encerrada em ' + item.cerrada_at + (item.cerrada_por_nombre ? ' por ' + item.cerrada_por_nombre : '') + (item.cierre_motivo ? ' · ' + item.cierre_motivo : '')"></span>
                    </li>
                </template>
            </ul>
        </div>
    </div>

    {{--
        Ficha de un medio.

        Se abre al pulsar el nombre de un medio del listado: los datos del
        equipo no vienen en la página (son muchos y la ficha se abre en cada
        consulta), así que se piden a GLPI bajo demanda y se muestran aquí.
    --}}
    <div x-show="medio !== null || cargando"
        x-cloak
        x-transition
        class="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6">

        {{-- Backdrop --}}
        <div class="absolute inset-0 bg-[#17211b]/60 backdrop-blur-sm" @click="medio = null"></div>

        {{-- Contenido --}}
        <div class="relative w-full max-w-2xl overflow-hidden rounded-2xl border border-[#d9e2dc] bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b border-[#d9e2dc] bg-[#f7faf8] px-6 py-4">
                <h2 class="text-xl font-bold text-[#17211b]">Meio no inventário do GLPI</h2>
                <button type="button" @click="medio = null" class="text-[#68756d] hover:text-[#17211b]" aria-label="Fechar">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>

            <div class="p-6">
                {{-- El estado de la consulta (cargando, error, datos) vive en
                     Alpine: lo que llega del servidor es el detalle ya
                     consultado. --}}
                <p x-show="cargando" x-cloak class="text-sm text-[#68756d]">Consultando o GLPI…</p>

                <p x-show="error !== null" x-cloak class="text-sm text-red-700" x-text="error"></p>

                <dl x-show="! cargando && error === null && medio !== null" x-cloak class="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                    <template x-for="[rotulo, valor] in Object.entries(medio?.datos ?? {})" :key="rotulo">
                        <div>
                            <dt class="text-xs font-bold uppercase tracking-[0.06em] text-[#68756d]" x-text="rotulo"></dt>
                            <dd class="mt-0.5 break-words text-[#17211b]" x-text="valor"></dd>
                        </div>
                    </template>
                </dl>
            </div>

            <div x-show="medio?.url_inventario" x-cloak class="flex justify-end border-t border-[#d9e2dc] bg-[#f7faf8] px-6 py-4">
                <a :href="medio?.url_inventario"
                    target="_blank"
                    rel="noopener"
                    class="inline-flex items-center gap-2 rounded-lg border border-[#d9e2dc] bg-white px-4 py-2 text-sm font-bold text-[#17211b] transition hover:bg-[#f7faf8] focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                    Abrir no inventário do GLPI
                </a>
            </div>
        </div>
    </div>

    @can('generarTermo', $gestorUser)
    {{--
        Emisión del termo.

        Los datos del usuario y del equipo llegan de GLPI al abrir el modal y
        se muestran como lectura: lo único editable son los ajustes que el
        inventario no siempre tiene (CNPJ, color, observaciones) y los
        componentes que GLPI puede no haber registrado.
    --}}
    <div x-show="termoNuevo.abierto"
        x-cloak
        x-transition
        class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto p-4 sm:p-6">
        <div class="fixed inset-0 bg-[#17211b]/60 backdrop-blur-sm" @click="fecharTermo()"></div>

        <div class="relative my-8 w-full max-w-3xl overflow-hidden rounded-2xl border border-[#d9e2dc] bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b border-[#d9e2dc] bg-[#f7faf8] px-6 py-4">
                <h2 class="text-xl font-bold text-[#17211b]">Gerar termo de responsabilidade</h2>
                <button type="button" @click="fecharTermo()" class="text-[#68756d] hover:text-[#17211b]" aria-label="Fechar">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>

            <div class="p-6">
                <p x-show="termoNuevo.cargando" x-cloak class="text-sm text-[#68756d]">Consultando o equipamento no GLPI…</p>
                <p x-show="termoNuevo.error !== null" x-cloak class="text-sm font-bold text-red-700" x-text="termoNuevo.error"></p>

                <form x-show="! termoNuevo.cargando && termoNuevo.error === null && termoNuevo.datos !== null"
                    x-cloak
                    action="{{ route('gestor-users.termos.store', $gestorUser) }}"
                    method="POST">
                    @csrf
                    <input type="hidden" name="item_type" :value="termoNuevo.item_type">
                    <input type="hidden" name="item_id" :value="termoNuevo.item_id">

                    <div class="mb-5 grid gap-3 rounded-lg border border-[#e8eee9] bg-[#f7faf8] p-4 text-sm sm:grid-cols-2">
                        <div>
                            <span class="block text-xs font-bold uppercase tracking-[0.06em] text-[#68756d]">Colaborador</span>
                            <span class="text-[#17211b]" x-text="termoNuevo.datos?.usuario?.nombre ?? '—'"></span>
                            <span class="block font-mono text-xs text-[#68756d]" x-text="'CPF: ' + (termoNuevo.datos?.usuario?.cpf ?? '—')"></span>
                        </div>
                        <div>
                            <span class="block text-xs font-bold uppercase tracking-[0.06em] text-[#68756d]">Equipamento</span>
                            <span class="text-[#17211b]" x-text="(termoNuevo.datos?.dispositivo?.tipo ?? '') + ' · ' + (termoNuevo.datos?.dispositivo?.nombre ?? '—')"></span>
                            <span class="block font-mono text-xs text-[#68756d]" x-text="'Série: ' + (termoNuevo.datos?.dispositivo?.serial ?? '—')"></span>
                        </div>
                        <div class="sm:col-span-2">
                            <span class="block text-xs font-bold uppercase tracking-[0.06em] text-[#68756d]">Empresa</span>
                            <span class="text-[#17211b]" x-text="termoNuevo.datos?.empresa?.nombre ?? '—'"></span>
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <label class="mb-1 block text-sm font-bold text-[#17211b]" for="termo_tipo">Tipo de termo*</label>
                            <select id="termo_tipo" name="tipo" x-model="termoNuevo.form.tipo" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                                <template x-for="tipo in termoNuevo.datos?.tipos ?? []" :key="tipo.valor">
                                    <option :value="tipo.valor" x-text="tipo.etiqueta"></option>
                                </template>
                            </select>
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-bold text-[#17211b]" for="termo_cnpj">CNPJ da empresa</label>
                            <input id="termo_cnpj" name="cnpj" type="text" maxlength="20" x-model="termoNuevo.form.cnpj" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-bold text-[#17211b]" for="termo_procesador">Processador</label>
                            <input id="termo_procesador" name="procesador" type="text" maxlength="150" x-model="termoNuevo.form.procesador" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-bold text-[#17211b]" for="termo_color">Cor</label>
                            <input id="termo_color" name="color" type="text" maxlength="50" x-model="termoNuevo.form.color" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-bold text-[#17211b]" for="termo_ram">Memória</label>
                            <input id="termo_ram" name="ram" type="text" maxlength="50" x-model="termoNuevo.form.ram" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-bold text-[#17211b]" for="termo_almacenamiento">Armazenamento</label>
                            <input id="termo_almacenamiento" name="almacenamiento" type="text" maxlength="50" x-model="termoNuevo.form.almacenamiento" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-bold text-[#17211b]" for="termo_mac">MAC / IMEI</label>
                            <input id="termo_mac" name="mac" type="text" maxlength="100" x-model="termoNuevo.form.mac" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        </div>

                        <div>
                            <label class="mb-1 block text-sm font-bold text-[#17211b]" for="termo_estado">Estado de conservação</label>
                            <input id="termo_estado" name="estado_conservacion" type="text" maxlength="100" x-model="termoNuevo.form.estado_conservacion" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                        </div>

                        <div class="sm:col-span-2">
                            <span class="mb-1 block text-sm font-bold text-[#17211b]">Imagens do equipamento</span>
                            <p x-show="!termoNuevo.datos.imagenes?.length" x-cloak class="text-sm text-[#68756d]">Nenhuma imagem do equipamento no GLPI.</p>
                            <template x-if="termoNuevo.datos.imagenes?.length">
                                <div class="grid grid-cols-3 gap-2 sm:grid-cols-4">
                                    <template x-for="imagen in termoNuevo.datos.imagenes" :key="imagen.id">
                                        <img :src="'data:' + imagen.mime + ';base64,' + imagen.base64"
                                            :alt="imagen.nombre || 'Imagem do equipamento'"
                                            class="h-24 w-full rounded-lg border border-[#d9e2dc] object-cover">
                                    </template>
                                </div>
                            </template>
                        </div>

                        <div class="sm:col-span-2">
                            <label class="mb-1 block text-sm font-bold text-[#17211b]" for="termo_observaciones">Observações</label>
                            <textarea id="termo_observaciones" name="observaciones" rows="2" maxlength="2000" x-model="termoNuevo.form.observaciones" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20"></textarea>
                        </div>
                    </div>

                    @error('item_id')<small class="mt-2 block text-xs font-bold text-red-700">{{ $message }}</small>@enderror

                    <div class="mt-6 flex justify-end gap-3">
                        <button type="button" @click="fecharTermo()" class="inline-flex items-center justify-center rounded-lg border border-[#d9e2dc] bg-white px-4 py-2 text-sm font-bold text-[#17211b] hover:bg-[#f7faf8]">Cancelar</button>
                        <button type="submit" class="inline-flex items-center justify-center rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-800" :disabled="termoNuevo.datos === null">Gerar termo</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endcan

    @can('actualizarTermo', $gestorUser)
    {{-- Subida del PDF firmado --}}
    <div x-show="firmado.abierto"
        x-cloak
        x-transition
        class="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6">
        <div class="fixed inset-0 bg-[#17211b]/60 backdrop-blur-sm" @click="firmado.abierto = false"></div>

        <div class="relative w-full max-w-lg overflow-hidden rounded-2xl border border-[#d9e2dc] bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b border-[#d9e2dc] bg-[#f7faf8] px-6 py-4">
                <h2 class="text-xl font-bold text-[#17211b]">Anexar termo assinado</h2>
                <button type="button" @click="firmado.abierto = false" class="text-[#68756d] hover:text-[#17211b]" aria-label="Fechar">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>

            <form :action="firmado.url" method="POST" enctype="multipart/form-data" class="p-6">
                @csrf
                <p class="mb-4 text-sm text-[#68756d]">O PDF assinado substitui o estado do termo por «Assinado». Guarde aqui o documento devolvido pelo colaborador.</p>
                <div class="flex flex-wrap items-center gap-3">
                    <label class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-emerald-700 px-3 py-2 text-sm font-bold text-white hover:bg-emerald-800">
                        Selecionar PDF
                        <input type="file" name="pdf_firmado" accept="application/pdf,.pdf" required class="sr-only"
                            @change="firmado.archivo = $event.target.files[0]?.name ?? ''">
                    </label>
                    <span x-show="firmado.archivo" x-cloak x-text="firmado.archivo" class="text-sm text-[#17211b]"></span>
                    <span x-show="!firmado.archivo" x-cloak class="text-sm text-[#68756d]">Nenhum arquivo escolhido</span>
                </div>
                @error('pdf_firmado')<small class="mt-2 block text-xs font-bold text-red-700">{{ $message }}</small>@enderror
                <div class="mt-6 flex justify-end gap-3">
                    <button type="button" @click="firmado.abierto = false" class="inline-flex items-center justify-center rounded-lg border border-[#d9e2dc] bg-white px-4 py-2 text-sm font-bold text-[#17211b] hover:bg-[#f7faf8]">Cancelar</button>
                    <button type="submit" class="inline-flex items-center justify-center rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-800">Salvar PDF</button>
                </div>
            </form>
        </div>
    </div>
    @endcan

    @can('actualizarTermo', $gestorUser)
    {{-- Envío del PDF firmado al cartorial --}}
    <div x-show="envioCartorial.abierto"
        x-cloak
        x-transition
        class="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6">
        <div class="absolute inset-0 bg-[#17211b]/60 backdrop-blur-sm" @click="envioCartorial.abierto = false"></div>

        <div class="relative w-full max-w-lg overflow-hidden rounded-2xl border border-[#d9e2dc] bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b border-[#d9e2dc] bg-[#f7faf8] px-6 py-4">
                <h2 class="text-xl font-bold text-[#17211b]">Enviar termo ao cartorial</h2>
                <button type="button" @click="envioCartorial.abierto = false" class="text-[#68756d] hover:text-[#17211b]" aria-label="Fechar">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>

            <div class="p-6">
                <p x-show="envioCartorial.cargando" x-cloak class="text-sm text-[#68756d]">Consultando o cartorial…</p>

                <p x-show="envioCartorial.error !== null" x-cloak class="text-sm font-bold text-red-700" x-text="envioCartorial.error"></p>

                <template x-if="envioCartorial.preview">
                    <div class="space-y-3 text-sm text-[#17211b]">
                        <p>
                            Documento: <strong x-text="`${envioCartorial.preview.tipo_nombre} (nº ${envioCartorial.preview.tipo_adagio})`"></strong>
                        </p>
                        <p x-show="envioCartorial.preview.documento_existente"
                            x-cloak
                            class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 font-bold text-amber-800">
                            Já existe um documento deste tipo no cartorial. Ele será substituído por este termo assinado.
                        </p>
                        <p x-show="envioCartorial.preview.puede_enviar && !envioCartorial.preview.documento_existente"
                            x-cloak
                            class="text-[#68756d]">
                            Nenhum documento deste tipo no cartorial ainda.
                        </p>
                        <p x-show="!envioCartorial.preview.puede_enviar && envioCartorial.preview.mensaje"
                            x-cloak
                            class="font-bold text-amber-700"
                            x-text="envioCartorial.preview.mensaje"></p>
                    </div>
                </template>

                <div class="mt-6 flex justify-end gap-3">
                    <button type="button" @click="envioCartorial.abierto = false" class="inline-flex items-center justify-center rounded-lg border border-[#d9e2dc] bg-white px-4 py-2 text-sm font-bold text-[#17211b] hover:bg-[#f7faf8]">Cancelar</button>
                    <button type="button"
                        @click="enviarCartorial()"
                        :disabled="envioCartorial.enviando || envioCartorial.cargando || envioCartorial.preview?.puede_enviar === false"
                        class="inline-flex cursor-pointer items-center justify-center rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-800 disabled:cursor-not-allowed disabled:opacity-50">
                        <span x-show="!envioCartorial.enviando">Enviar ao cartorial</span>
                        <span x-show="envioCartorial.enviando" x-cloak>Enviando…</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    @endcan

    @can('anularTermo', $gestorUser)
    {{-- Anulación del termo --}}
    <div x-show="anulacion.abierto"
        x-cloak
        x-transition
        class="fixed inset-0 z-50 flex items-center justify-center p-4 sm:p-6">
        <div class="fixed inset-0 bg-[#17211b]/60 backdrop-blur-sm" @click="anulacion.abierto = false"></div>

        <div class="relative w-full max-w-lg overflow-hidden rounded-2xl border border-[#d9e2dc] bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b border-[#d9e2dc] bg-[#f7faf8] px-6 py-4">
                <h2 class="text-xl font-bold text-[#17211b]">Anular termo</h2>
                <button type="button" @click="anulacion.abierto = false" class="text-[#68756d] hover:text-[#17211b]" aria-label="Fechar">
                    <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
                    </svg>
                </button>
            </div>

            <form :action="anulacion.url" method="POST" class="p-6">
                @csrf
                <p class="mb-4 text-sm text-[#68756d]">O termo anulado deixa de ser vigente, mas não se apaga: o histórico e os PDF continuam disponíveis. Depois de anulá-lo pode emitir outro para o mesmo equipamento.</p>
                <label class="mb-1 block text-sm font-bold text-[#17211b]" for="motivo_anulacion">Motivo*</label>
                <input id="motivo_anulacion" name="motivo_anulacion" type="text" minlength="5" maxlength="500" required x-model="anulacion.motivo" class="w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                @error('motivo_anulacion')<small class="mt-2 block text-xs font-bold text-red-700">{{ $message }}</small>@enderror
                <div class="mt-6 flex justify-end gap-3">
                    <button type="button" @click="anulacion.abierto = false" class="inline-flex items-center justify-center rounded-lg border border-[#d9e2dc] bg-white px-4 py-2 text-sm font-bold text-[#17211b] hover:bg-[#f7faf8]">Cancelar</button>
                    <button type="submit" class="inline-flex items-center justify-center rounded-lg border border-red-200 bg-red-50 px-4 py-2 text-sm font-bold text-red-700 hover:bg-red-100">Anular termo</button>
                </div>
            </form>
        </div>
    </div>
    @endcan
</div>
