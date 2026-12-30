{{--
    Historial de termos del gestor.

    El termo no se edita: lo que cambia es su estado y los PDF que se le
    adjuntan. Las acciones disponibles dependen de ese estado, que las decide
    el enum TermoEstado: la vista no repite las reglas de negocio.
--}}
@php
$estadoClase = [
    'generado' => 'border-[#d9e2dc] bg-[#f7faf8] text-[#68756d]',
    'enviado' => 'border-amber-200 bg-amber-50 text-amber-700',
    'firmado' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
    'anulado' => 'border-red-200 bg-red-50 text-red-700',
];
@endphp

<div class="overflow-x-auto">
    <table class="min-w-full border-collapse text-left text-sm">
        <thead class="border-b border-[#d9e2dc] bg-[#f7faf8] text-xs uppercase tracking-[0.06em] text-[#68756d]">
            <tr>
                <th scope="col" class="px-4 py-3.5 font-bold">Equipamento</th>
                <th scope="col" class="px-4 py-3.5 font-bold">Tipo</th>
                <th scope="col" class="px-4 py-3.5 font-bold">Situação</th>
                <th scope="col" class="px-4 py-3.5 font-bold">Gerado em</th>
                <th scope="col" class="px-4 py-3.5 font-bold">Arquivos</th>
                <th scope="col" class="px-4 py-3.5 font-bold"><span class="sr-only">Ações</span></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-[#e8eee9]">
            @foreach ($termos as $termo)
            <tr class="align-top transition hover:bg-[#f7faf8]">
                <td class="px-4 py-3.5 text-[#17211b]">
                    <span class="block font-bold">{{ $termo->item_name ?: 'Equipamento sem nome' }}</span>
                    <span class="block font-mono text-xs text-[#68756d]">{{ $termo->item_type }} #{{ $termo->item_id }}@if ($termo->item_serial) · {{ $termo->item_serial }}@endif</span>
                    @if ($termo->estado->value === 'anulado' && $termo->motivo_anulacion)
                    <span class="mt-1 block text-xs text-red-700">Motivo: {{ $termo->motivo_anulacion }}</span>
                    @endif
                </td>
                <td class="px-4 py-3.5 text-[#17211b]">
                    {{-- El tipo se lee por el sentido de la flecha: entrega
                         (entra), devolução (sale devuelta) y transferência
                         (va y viene). El rótulo queda en tooltip/sr-only. --}}
                    @php($tipoClase = match ($termo->tipo->value) {
                        'entrega' => 'text-blue-600',
                        'devolucion' => 'text-emerald-600',
                        default => 'text-violet-600',
                    })
                    <span class="inline-flex items-center justify-center {{ $tipoClase }}" title="{{ $termo->tipo->etiqueta() }}">
                        @if ($termo->tipo->value === 'entrega')
                        <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 12h13M13 6l6 6-6 6"></path></svg>
                        @elseif ($termo->tipo->value === 'devolucion')
                        <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12H7M11 6l-6 6 6 6"></path></svg>
                        @else
                        <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h12M13 3l4 4-4 4M20 17H8M11 13l-4 4 4 4"></path></svg>
                        @endif
                        <span class="sr-only">{{ $termo->tipo->etiqueta() }}</span>
                    </span>
                </td>
                <td class="px-4 py-3.5">
                    <span class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-bold {{ $estadoClase[$termo->estado->value] ?? '' }}">
                        {{ $termo->estado->etiqueta() }}
                    </span>
                </td>
                <td class="px-4 py-3.5 text-[#17211b]">{{ $termo->generado_at?->format('d/m/Y') ?: '—' }}</td>
                <td class="px-4 py-3.5">
                    {{-- Sin la palabra «PDF»: icono + fecha de cada momento
                         (generado, enviado a assinatura, assinado). Los
                         PDFs siguen abriéndose con un clic en su icono. --}}
                    <div class="flex flex-col items-start gap-1">
                        @if ($termo->pdf_generado)
                        <a href="{{ route('gestor-users.termos.pdf', [$gestorUser, $termo]) }}"
                            target="_blank"
                            rel="noopener"
                            class="inline-flex items-center gap-1.5 font-bold text-emerald-800 hover:text-emerald-900"
                            title="PDF gerado{{ $termo->generado_at ? ' em '.$termo->generado_at->format('d/m/Y') : '' }}">
                            <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path><path d="M14 3v5h5"></path></svg>
                            <span>{{ $termo->generado_at?->format('d/m/Y') ?: '—' }}</span>
                            <span class="sr-only">PDF gerado</span>
                        </a>
                        @endif
                        @if ($termo->enviado_at)
                        <span class="inline-flex items-center gap-1.5 font-bold text-amber-700" title="Enviado para assinatura em {{ $termo->enviado_at->format('d/m/Y') }}">
                            <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V5M6 11l6-6 6 6"></path><path d="M4 20h16"></path></svg>
                            <span>{{ $termo->enviado_at->format('d/m/Y') }}</span>
                            <span class="sr-only">Enviado para assinatura</span>
                        </span>
                        @endif
                        @if ($termo->pdf_firmado)
                        <a href="{{ route('gestor-users.termos.firmado.pdf', [$gestorUser, $termo]) }}"
                            target="_blank"
                            rel="noopener"
                            class="inline-flex items-center gap-1.5 font-bold text-blue-700 hover:text-blue-900"
                            title="PDF assinado{{ $termo->firmado_at ? ' em '.$termo->firmado_at->format('d/m/Y') : '' }}">
                            <svg class="h-6 w-6" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"></path><path d="M14 3v5h5"></path><path d="m9 15 2 2 4-4"></path></svg>
                            <span>{{ $termo->firmado_at?->format('d/m/Y') ?: '—' }}</span>
                            <span class="sr-only">PDF assinado</span>
                        </a>
                        @endif
                        @if (! $termo->pdf_generado && ! $termo->enviado_at && ! $termo->pdf_firmado)
                        <span class="text-[#a3b0a8]">—</span>
                        @endif
                    </div>
                </td>
                <td class="px-4 py-3.5">
                    <div class="flex flex-wrap items-center justify-start gap-2 whitespace-nowrap sm:justify-end">
                        @if ($termo->estado->value === 'generado')
                        @can('actualizarTermo', $gestorUser)
                        <form action="{{ route('gestor-users.termos.enviado', [$gestorUser, $termo]) }}" method="POST">
                            @csrf
                            <button type="submit" class="rounded-md border border-[#d9e2dc] bg-white px-2.5 py-1 text-xs font-bold text-[#17211b] transition hover:bg-[#f7faf8]">Enviar para assinatura</button>
                        </form>
                        @endcan
                        @endif

                        @if ($termo->permiteSubirFirmado())
                        @can('actualizarTermo', $gestorUser)
                        <button type="button"
                            @click="abrirFirmado({{ $termo->id }}, @js(route('gestor-users.termos.firmado', [$gestorUser, $termo])))"
                            class="rounded-md border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-bold text-emerald-800 transition hover:bg-emerald-100">Anexar assinado</button>
                        @endcan
                        @endif

                        @if ($termo->estado->value === 'firmado' && $termo->pdf_firmado)
                        @can('actualizarTermo', $gestorUser)
                        {{-- Subir al cartorial: flecha de subida; si ya se
                             subió (consta en auditoría), refresco azul que
                             indica que se va a enviar de nuevo. --}}
                        @php($enviadoCartorial = in_array($termo->id, $termosEnviadosCartorial ?? [], true))
                        <button type="button"
                            @click="abrirEnvioCartorial({{ $termo->id }}, @js(route('gestor-users.termos.cartorial.preview', [$gestorUser, $termo])), @js(route('gestor-users.termos.cartorial.store', [$gestorUser, $termo])))"
                            class="inline-flex cursor-pointer items-center justify-center focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600 {{ $enviadoCartorial ? 'text-blue-600 hover:text-blue-800' : 'text-emerald-600 hover:text-emerald-800' }}"
                            title="{{ $enviadoCartorial ? 'Já enviado ao cartorial — enviar novamente' : 'Enviar ao cartorial' }}"
                            aria-label="{{ $enviadoCartorial ? 'Já enviado ao cartorial — enviar novamente' : 'Enviar ao cartorial' }}">
                            @if ($enviadoCartorial)
                            <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12a8 8 0 1 1-2.34-5.66"></path><path d="M20 3v5h-5"></path></svg>
                            @else
                            <svg class="h-8 w-8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V5M6 11l6-6 6 6"></path><path d="M4 20h16"></path></svg>
                            @endif
                            <span class="sr-only">{{ $enviadoCartorial ? 'Já enviado ao cartorial — enviar novamente' : 'Enviar ao cartorial' }}</span>
                        </button>
                        @endcan
                        @endif

                        @if ($termo->permiteAnular())
                        @can('anularTermo', $gestorUser)
                        <button type="button"
                            @click="abrirAnulacion({{ $termo->id }}, @js(route('gestor-users.termos.anular', [$gestorUser, $termo])))"
                            class="inline-flex h-8 w-8 cursor-pointer items-center justify-center rounded-full border border-red-600 bg-red-600 text-white transition hover:bg-red-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500"
                            title="Anular"
                            aria-label="Anular">
                            <svg class="h-5 w-5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" viewBox="0 0 24 24" aria-hidden="true"><path d="M6 18L18 6M6 6l12 12"></path></svg>
                            <span class="sr-only">Anular</span>
                        </button>
                        @endcan
                        @endif
                    </div>
                </td>
            </tr>
            @endforeach
        </tbody>
    </table>
</div>
