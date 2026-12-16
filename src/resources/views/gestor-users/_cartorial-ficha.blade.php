{{--
    Ficha del cartorial en Adagio.

    La arma GestorUserCartorialService::fichaCartorial(): aquí solo se
    pinta. Si Adagio no respondió, hay aviso; si el propietario no tiene
    cartorial, se dice; si lo tiene, cabecera con estado, las columnas
    Pessoal/Contato/Vínculo ya filtradas (sin filas vacías) y el pie.
--}}
@if (! empty($ficha['aviso'] ?? null))
<p class="px-4 py-3 text-sm font-bold text-amber-700">{{ $ficha['aviso'] }}</p>
@elseif (! empty($ficha['sem_cartorial'] ?? false))
<p class="px-4 py-3 text-sm text-[#68756d]">Sem dados cartoriais</p>
@else
<div class="flex flex-wrap items-start justify-between gap-4 border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
    <div class="flex items-center gap-3">
        <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-emerald-700 text-sm font-bold text-white" aria-hidden="true">{{ $ficha['iniciais'] }}</span>
        <div>
            <h3 class="font-bold text-[#17211b]">{{ $ficha['nome'] }}</h3>
            <p class="text-xs text-[#68756d]">
                @if (filled($ficha['funcao'] ?? null) && filled($ficha['desde'] ?? null))
                    {{ $ficha['funcao'] }} · desde {{ $ficha['desde'] }}
                @elseif (filled($ficha['funcao'] ?? null))
                    {{ $ficha['funcao'] }}
                @elseif (filled($ficha['desde'] ?? null))
                    desde {{ $ficha['desde'] }}
                @endif
            </p>
        </div>
    </div>

    <div class="flex flex-wrap gap-2">
        @if (filled($ficha['afastamento'] ?? null))
            <span class="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-800">{{ $ficha['afastamento'] }}</span>
        @endif

        @if (! empty($ficha['cadastro_ativo']))
            <span class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-bold text-emerald-800">Cadastro ativo</span>
        @else
            <span class="rounded-full bg-[#e8eee9] px-3 py-1 text-xs font-bold text-[#68756d]">Cadastro inativo</span>
        @endif

        @if (! empty($ficha['conta_excluida']))
            <span class="rounded-full bg-red-100 px-3 py-1 text-xs font-bold text-red-700">Conta excluída</span>
        @endif
    </div>
</div>

<div class="grid grid-cols-3 gap-px bg-[#e8eee9]">
    @foreach ($ficha['columnas'] as $coluna)
    <div class="bg-white px-4 py-3">
        <h4 class="text-xs font-bold uppercase tracking-[0.06em] text-[#68756d]">{{ $coluna['titulo'] }}</h4>
        <dl class="mt-2 space-y-2">
            @foreach ($coluna['filas'] as $fila)
            <div class="flex items-baseline justify-between gap-4">
                <dt class="text-sm text-[#68756d]">{{ $fila['etiqueta'] }}</dt>
                <dd class="text-right text-sm font-bold text-[#17211b]">{{ $fila['valor'] }}</dd>
            </div>
            @endforeach
        </dl>
    </div>
    @endforeach
</div>

@if (filled($ficha['pie'] ?? null))
<p class="border-t border-[#d9e2dc] bg-[#f7faf8] px-4 py-2 text-xs text-[#68756d]">{{ $ficha['pie'] }}</p>
@endif
@endif
