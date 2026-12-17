{{--
    Ficha del cartorial en Adagio.

    Se carga al activar la pestaña Cartorial (endpoint
    gestor-users.cartorial-ficha): esta plantilla pinta el estado Alpine
    (cargando, aviso, sin cartorial o datos), sin datos del servidor. La
    estructura ya mapeada la arma GestorUserCartorialService::fichaCartorial().
--}}
<p x-show="fichaCartorial.cargando" x-cloak class="px-4 py-3 text-sm text-[#68756d]">Consultando o cartorial…</p>

<p x-show="fichaCartorial.error !== null" x-cloak class="px-4 py-3 text-sm font-bold text-red-700" x-text="fichaCartorial.error"></p>

<template x-if="fichaCartorial.cargado && fichaCartorial.datos?.aviso">
    <p class="px-4 py-3 text-sm font-bold text-amber-700" x-text="fichaCartorial.datos.aviso"></p>
</template>

<template x-if="fichaCartorial.cargado && fichaCartorial.datos?.sem_cartorial">
    <p class="px-4 py-3 text-sm text-[#68756d]">Sem dados cartoriais</p>
</template>

<template x-if="fichaCartorial.cargado && fichaCartorial.datos && ! fichaCartorial.datos.aviso && ! fichaCartorial.datos.sem_cartorial">
<div>
    <div class="flex flex-wrap items-start justify-between gap-4 border-b border-[#d9e2dc] bg-[#f7faf8] px-4 py-3">
        <div class="flex items-center gap-3">
            <span class="flex h-11 w-11 shrink-0 items-center justify-center rounded-full bg-emerald-700 text-sm font-bold text-white" aria-hidden="true" x-text="fichaCartorial.datos.iniciais"></span>
            <div>
                <h3 class="font-bold text-[#17211b]" x-text="fichaCartorial.datos.nome"></h3>
                <p class="text-xs text-[#68756d]"
                    x-text="[fichaCartorial.datos.funcao, fichaCartorial.datos.empresa, fichaCartorial.datos.desde ? 'desde ' + fichaCartorial.datos.desde : null].filter(Boolean).join(' · ')"></p>
            </div>
        </div>

        <div class="flex flex-wrap gap-2">
            <span x-show="fichaCartorial.datos.afastamento"
                x-cloak
                class="rounded-full bg-amber-100 px-3 py-1 text-xs font-bold text-amber-800"
                x-text="fichaCartorial.datos.afastamento"></span>

            <span x-show="fichaCartorial.datos.cadastro_ativo"
                x-cloak
                class="rounded-full bg-emerald-100 px-3 py-1 text-xs font-bold text-emerald-800">Cadastro ativo</span>
            <span x-show="! fichaCartorial.datos.cadastro_ativo"
                x-cloak
                class="rounded-full bg-[#e8eee9] px-3 py-1 text-xs font-bold text-[#68756d]">Cadastro inativo</span>

            <span x-show="fichaCartorial.datos.conta_excluida"
                x-cloak
                class="rounded-full bg-red-100 px-3 py-1 text-xs font-bold text-red-700">Conta excluída</span>
        </div>
    </div>

    <div class="grid grid-cols-3 gap-px bg-[#e8eee9]">
        <template x-for="columna in fichaCartorial.datos.columnas" :key="columna.titulo">
            <div class="bg-white px-4 py-3">
                <h4 class="text-xs font-bold uppercase tracking-[0.06em] text-[#68756d]" x-text="columna.titulo"></h4>
                <dl class="mt-2 space-y-2">
                    <template x-for="fila in columna.filas" :key="fila.etiqueta">
                        <div class="flex items-baseline justify-between gap-4">
                            <dt class="text-sm text-[#68756d]" x-text="fila.etiqueta"></dt>
                            <dd class="text-right text-sm font-bold text-[#17211b]" x-text="fila.valor"></dd>
                        </div>
                    </template>
                </dl>
            </div>
        </template>
    </div>

    <p x-show="fichaCartorial.datos.pie"
        x-cloak
        class="border-t border-[#d9e2dc] bg-[#f7faf8] px-4 py-2 text-xs text-[#68756d]"
        x-text="fichaCartorial.datos.pie"></p>
</div>
</template>
