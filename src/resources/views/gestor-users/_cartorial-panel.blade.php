{{--
    Interior de un panel del cartorial.

    Lo comparten la pestaña Cartorial (la ficha) y la de Termos (la cuenta
    de GLPI con sus medios): el contenedor —borde, ancho en la grid— lo pone
    el bucle de cada pestaña; aquí va solo lo que se pinta dentro.
--}}
                @isset($panel['ficha'])
                @include('gestor-users._cartorial-ficha', ['ficha' => $panel['ficha']])
                @else
                <div class="border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
                    <h3 class="font-bold text-[#17211b]">{{ $panel['titulo'] }}</h3>
                    @if (filled($panel['descripcion']))
                    <p class="mt-0.5 text-xs text-[#68756d]">{{ $panel['descripcion'] }}</p>
                    @endif
                </div>

                <dl class="grid gap-px bg-[#e8eee9] sm:grid-cols-2">
                    @foreach ($panel['campos'] as $campo)
                    <div class="bg-white px-4 py-3">
                        <dt class="text-xs font-bold uppercase tracking-[0.06em] text-[#68756d]">{{ $campo['etiqueta'] }}</dt>
                        <dd class="mt-0.5 break-words text-[#17211b] {{ $campo['valor'] === null ? 'text-[#a3b0a8]' : '' }}">
                            {{ $campo['valor'] ?? 'Não informado' }}
                        </dd>
                    </div>
                    @endforeach
                </dl>

                {{-- Listado dentro del panel: es el que le pertenece (los
                     medios son de la cuenta de GLPI). --}}
                @if (! empty($panel['tabla']))
                <div class="border-t border-[#d9e2dc]">
                    <div class="px-4 py-3">
                        <h4 class="text-sm font-bold text-[#17211b]">{{ $panel['tabla']['titulo'] }}</h4>
                        @if (filled($panel['tabla']['descripcion']))
                        <p class="mt-0.5 text-xs text-[#68756d]">{{ $panel['tabla']['descripcion'] }}</p>
                        @endif
                    </div>

                    @if (! empty($panel['tabla']['aviso']))
                    {{-- GLPI no respondió: el listado vacío es una falta de
                         información, no una información. --}}
                    <p class="px-4 pt-3 text-sm font-bold text-amber-700">
                        {{ $panel['tabla']['aviso'] }}
                    </p>
                    @endif

                    @if (! empty($panel['tabla']['filas']))
                    @include('gestor-users._cartorial-tabla', [
                        'columnas' => $panel['tabla']['columnas'],
                        'filas' => $panel['tabla']['filas'],
                        'gestorUser' => $gestorUser,
                    ])
                    @elseif (empty($panel['tabla']['aviso']))
                    <p class="px-4 pb-4 text-sm text-[#68756d]">
                        Nenhum meio atribuído a este usuário no GLPI.
                    </p>
                    @endif
                </div>
                @endif
                @endisset
