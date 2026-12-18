{{--
    Listado de medios del panel de GLPI.

    Es la región que se repinta en segundo plano cuando la ficha sincroniza
    los medios del gestor al cargar (endpoint medios.sincronizar): el
    servidor devuelve este mismo parcial ya actualizado y el JS reemplaza
    el contenedor por su outerHTML.
--}}
<div id="medios-tabla-contenido" class="border-t border-[#d9e2dc]">
    <div class="px-4 py-3">
        <h4 class="text-sm font-bold text-[#17211b]">{{ $tabla['titulo'] }}</h4>
        @if (filled($tabla['descripcion'] ?? null))
        <p class="mt-0.5 text-xs text-[#68756d]">{{ $tabla['descripcion'] }}</p>
        @endif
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
