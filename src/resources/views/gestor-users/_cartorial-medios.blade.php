{{--
    Listado de medios del panel de GLPI.

    Es la región que se repinta en segundo plano cuando la ficha sincroniza
    los medios del gestor al cargar (endpoint medios.sincronizar): el
    servidor devuelve este mismo parcial ya actualizado y el JS reemplaza
    el contenedor por su outerHTML.
--}}
<div id="medios-tabla-contenido">
    <div class="flex items-center justify-between gap-2 border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
        <h3 class="font-bold text-[#17211b]">{{ $tabla['titulo'] }}</h3>
        @can('actualizarTermo', $gestorUser)
        <button type="button"
            @click="abrirAsignacionMedio()"
            class="inline-flex h-8 w-8 cursor-pointer items-center justify-center rounded-full border border-emerald-600 bg-emerald-600 text-white transition hover:bg-emerald-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600"
            title="Atribuir meio"
            aria-label="Atribuir meio">
            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg>
        </button>
        @endcan
    </div>

    @if (! empty($tabla['aviso']))
    {{-- Sin sincronizar nunca: el aviso manda sobre el vacío, para que no
         se lea como un usuario sin equipos. --}}
    <p class="px-4 pt-3 text-sm font-bold text-amber-700">
        {{ $tabla['aviso'] }}
    </p>
    @endif

    @if (! empty($tabla['filas']))
    @include('gestor-users._cartorial-tabla', [
        'columnas' => $tabla['columnas'],
        'filas' => $tabla['filas'],
        'gestorUser' => $gestorUser,
    ])
    @elseif (empty($tabla['aviso']))
    <p class="px-4 pb-4 text-sm text-[#68756d]">
        Nenhum meio atribuído a este usuário no GLPI.
    </p>
    @endif
</div>
