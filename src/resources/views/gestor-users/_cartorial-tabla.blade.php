{{--
    Tabla de un listado del cartorial.

    La usan los listados que no son bloques de campos (los documentos y los
    medios): mismas columnas, mismas filas, misma forma. Se extrae porque a
    partir del segundo listado la tabla se repetía entera en la plantilla, y
    una copia que se queda desactualizada es peor que ninguna.

    No lleva cabecera propia: el contenedor que la llama pone el título.

    En los medios, el nombre de la columna "Descrição" —junto al icono del
    tipo— abre la ficha del equipo: los datos no vienen en la página (son
    muchos y la ficha se abre en cada consulta), así que se piden a GLPI
    bajo demanda y se muestran en un modal.
--}}
<div class="overflow-x-auto">
    <table class="min-w-full border-collapse text-left text-sm">
        <thead class="border-b border-[#d9e2dc] bg-[#f7faf8] text-xs uppercase tracking-[0.06em] text-[#68756d]">
            <tr>
                @foreach ($columnas as $columna)
                <th scope="col" class="px-4 py-3.5 font-bold {{ $columna === '' ? 'w-px whitespace-nowrap' : '' }}">{{ $columna }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody class="divide-y divide-[#e8eee9]">
            @foreach ($filas as $fila)
            <tr class="align-middle transition hover:bg-[#f7faf8]">
                @foreach ($columnas as $columna)
                @php($enlace = $fila['enlace'] ?? null)
                @php($medio = $fila['medio'] ?? null)
                @php($termo = $fila['termo'] ?? null)
                <td class="px-4 py-3.5 text-[#17211b] {{ $columna === '' ? 'w-px whitespace-nowrap' : '' }}">
                    @if ($medio && $columna === 'Descrição')
                    {{-- El icono del tipo va junto al nombre, que abre su
                         ficha: los datos se piden a GLPI en el momento,
                         porque son muchos y la ficha se abre en cada
                         consulta. El rótulo del tipo queda en el tooltip
                         del icono y para lectores de pantalla. --}}
                    <span class="inline-flex items-center gap-2">
                        <span class="shrink-0" title="{{ $fila['Tipo'] ?? '' }}">
                            @include('gestor-users._medios-icono', ['tipo' => $medio['tipo']])
                            <span class="sr-only">{{ $fila['Tipo'] ?? '' }}</span>
                        </span>
                        <button type="button"
                            @click="abrir(@js($medio['tipo']), @js($medio['id']))"
                            class="cursor-pointer text-left font-bold break-words text-emerald-800 underline decoration-emerald-300 underline-offset-2 hover:text-emerald-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600">
                            {{ $fila[$columna] ?? '—' }}
                        </button>
                    </span>
                    @elseif ($medio && $columna === 'Termo')
                    {{-- El estado del termo se muestra con un icono y su
                         texto al lado: «Ver» si ya está emitido (abre su
                         PDF; azul = firmado, ámbar = enviado, gris =
                         generado, y el tooltip lo confirma) o «Gerar» si
                         todavía no existe uno vigente —en verde, como
                         acción de creación—. --}}
                    @if (! empty($termo) && $termo['vigente'])
                    @php($termoClase = match ($termo['estado']) {
                        'firmado' => 'text-blue-600 hover:text-blue-800',
                        'enviado' => 'text-amber-600 hover:text-amber-700',
                        default => 'text-slate-500 hover:text-slate-700',
                    })
                    <a href="{{ $termo['pdf'] }}"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex items-center justify-center gap-1.5 {{ $termoClase }}"
                        title="{{ $termo['etiqueta'] }}"
                        aria-label="{{ $termo['etiqueta'] }}: abrir PDF do termo">
                        <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path><path d="M14 3v5h5"></path><path d="m9 15 2 2 4-4"></path></svg>
                        <span class="text-sm font-bold">Ver</span>
                        <span class="sr-only">{{ $termo['etiqueta'] }}</span>
                    </a>
                    @else
                    @can('generarTermo', $gestorUser)
                    <button type="button"
                        @click="abrirTermo(@js($medio['tipo']), @js($medio['id']))"
                        class="inline-flex cursor-pointer items-center justify-center gap-1.5 text-emerald-600 hover:text-emerald-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600"
                        title="{{ empty($termo) ? 'Gerar termo' : 'Novo termo' }}"
                        aria-label="{{ empty($termo) ? 'Gerar termo' : 'Novo termo' }}">
                        <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path><path d="M14 3v5h5"></path><path d="M12 12v6M9 15h6"></path></svg>
                        <span class="text-sm font-bold">Gerar</span>
                        <span class="sr-only">{{ empty($termo) ? 'Gerar termo' : 'Novo termo' }}</span>
                    </button>
                    @else
                    <span class="inline-flex items-center justify-center text-[#c3cec7]"
                        title="{{ $termo['etiqueta'] ?? 'Sem termo' }}">
                        <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path><path d="M14 3v5h5"></path></svg>
                        <span class="sr-only">{{ $termo['etiqueta'] ?? 'Sem termo' }}</span>
                    </span>
                    @endcan
                    @endif
                    @elseif ($medio && $columna === '')
                    {{-- La cruz final desasigna el medio en GLPI, si su
                         documentación lo permite (verifica entrega/
                         devolução antes de quitar la relación). --}}
                    @can('actualizarTermo', $gestorUser)
                    <button type="button"
                        @click="solicitarDesasignacionMedio(@js($medio['tipo']), @js($medio['id']), @js($fila['Descrição'] ?? ''))"
                        class="inline-flex h-8 w-8 cursor-pointer items-center justify-center rounded-full border border-red-600 bg-red-600 text-white transition hover:bg-red-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500"
                        title="Desatribuir meio"
                        aria-label="Desatribuir meio">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 18L18 6M6 6l12 12"></path></svg>
                    </button>
                    @endcan
                    @else
                    {{ $fila[$columna] ?? '—' }}
                    @endif
                </td>
                @endforeach
            </tr>
            @endforeach
        </tbody>
    </table>
</div>
