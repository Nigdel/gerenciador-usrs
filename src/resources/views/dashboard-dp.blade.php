@extends('layouts.app')

@section('title', 'Painel do DP')

@section('content')
@php
    $btnPrimary = 'inline-flex items-center justify-center gap-2 rounded-lg bg-emerald-700 px-4 py-2 text-sm font-bold text-white transition hover:bg-emerald-800 focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600 focus-visible:ring-offset-2';
    $card = 'overflow-hidden rounded-xl border border-[#d9e2dc] bg-white';
    $cardHead = 'border-b border-[#d9e2dc] bg-[#f7faf8] px-5 py-3';
    $vazio = 'px-5 py-4 text-sm text-[#68756d]';
    $estadoClase = [
        'generado' => 'border-[#d9e2dc] bg-[#f7faf8] text-[#68756d]',
        'enviado' => 'border-amber-200 bg-amber-50 text-amber-700',
        'firmado' => 'border-emerald-200 bg-emerald-50 text-emerald-800',
    ];
@endphp

    <section class="w-full max-w-6xl rounded-xl border border-emerald-900/10 bg-white p-6 shadow-[0_24px_60px_rgba(23,52,37,0.12)] sm:p-10" aria-labelledby="page-title">
        <div class="mb-8 flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
            <div>
                <h1 id="page-title" class="mb-2 text-3xl font-bold tracking-normal text-[#17211b]">Painel do Departamento Pessoal</h1>
                <p class="max-w-prose leading-6 text-[#68756d]">O que precisa da sua ação: termos em andamento, documentos que não chegaram ao cartorial e gestores que exigem atenção.</p>
            </div>

            <form method="GET" action="{{ route('gestor-users.index') }}" class="flex gap-2" role="search">
                <label class="sr-only" for="painel-busca">Buscar gestor</label>
                <input id="painel-busca" type="search" name="q" placeholder="Nome, usuário, empresa, CPF ou e-mail"
                    class="w-72 rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] placeholder:text-[#a3b0a8] transition focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20">
                <button type="submit" class="{{ $btnPrimary }}">Buscar gestor</button>
            </form>
        </div>

        @if (session('success'))
            <div class="mb-6 rounded-md border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800" role="status">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="mb-6 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">{{ session('error') }}</div>
        @endif

        {{-- Termos pendentes: a fila principal de trabalho --}}
        <div class="{{ $card }} mb-8">
            <div class="{{ $cardHead }}">
                <h2 class="font-bold text-[#17211b]">Termos pendentes</h2>
                <p class="mt-0.5 text-xs text-[#68756d]">Cada termo diz qual é o próximo passo. Abra o gestor já na aba Termos.</p>
            </div>

            @if (empty($painel['termos']))
                <p class="{{ $vazio }}">Nenhum termo pendente. Quando um termo ficar aguardando assinatura ou o envio ao cartorial, ele aparece aqui.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full border-collapse text-left text-sm">
                        <thead class="border-b border-[#d9e2dc] bg-white text-xs uppercase tracking-[0.06em] text-[#68756d]">
                            <tr>
                                <th scope="col" class="px-4 py-3 font-bold">Gestor</th>
                                <th scope="col" class="px-4 py-3 font-bold">Equipamento</th>
                                <th scope="col" class="px-4 py-3 font-bold">Situação</th>
                                <th scope="col" class="px-4 py-3 font-bold">Desde</th>
                                <th scope="col" class="px-4 py-3 font-bold">Próxima ação</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#e8eee9]">
                            @foreach ($painel['termos'] as $termo)
                                <tr class="align-top">
                                    <td class="px-4 py-3">
                                        @if ($termo['gestor'])
                                            <a class="font-bold text-[#17211b] hover:text-emerald-700 hover:underline" href="{{ $termo['url'] }}">{{ $termo['gestor']->nombre_completo }}</a>
                                            <span class="block text-xs text-[#68756d]">{{ $termo['gestor']->usuario }}@if ($termo['gestor']->empresa) · {{ $termo['gestor']->empresa }}@endif</span>
                                        @else
                                            <span class="text-[#a3b0a8]">Gestor não disponível</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 text-[#17211b]">
                                        <span class="block font-bold">{{ $termo['equipo'] }}</span>
                                        <span class="block font-mono text-xs text-[#68756d]">{{ $termo['equipo_detalle'] }}</span>
                                    </td>
                                    <td class="px-4 py-3">
                                        <span class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-xs font-bold {{ $estadoClase[$termo['estado_valor']] ?? '' }}">{{ $termo['estado'] }}</span>
                                    </td>
                                    <td class="px-4 py-3 whitespace-nowrap {{ $termo['estado_valor'] === 'enviado' && $termo['dias'] >= 7 ? 'font-bold text-red-700' : 'text-[#68756d]' }}">
                                        {{ $termo['fecha'] ?: '—' }}
                                        @if ($termo['dias'] === 0)
                                            <span class="block text-xs">hoje</span>
                                        @elseif ($termo['dias'] === 1)
                                            <span class="block text-xs">há 1 dia</span>
                                        @elseif ($termo['dias'] > 1)
                                            <span class="block text-xs">há {{ $termo['dias'] }} dias</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 font-bold text-[#17211b]">{{ $termo['accion'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (($painel['termos_total'] ?? 0) > count($painel['termos']))
                    <p class="border-t border-[#d9e2dc] px-5 py-3 text-xs text-[#68756d]">Mostrando {{ count($painel['termos']) }} de {{ $painel['termos_total'] }} pendências — o restante está nas fichas dos gestores.</p>
                @endif
            @endif
        </div>

        {{-- Documentos com erro de envio ao cartorial --}}
        <div class="{{ $card }} mb-8">
            <div class="{{ $cardHead }}">
                <h2 class="font-bold text-[#17211b]">Documentos com erro de envio</h2>
                <p class="mt-0.5 text-xs text-[#68756d]">Envios ao cartorial que falharam. Reenvie aqui mesmo, sem abrir a ficha.</p>
            </div>

            @if (empty($painel['documentos_erro']))
                <p class="{{ $vazio }}">Nenhum documento com erro de envio no momento.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full border-collapse text-left text-sm">
                        <thead class="border-b border-[#d9e2dc] bg-white text-xs uppercase tracking-[0.06em] text-[#68756d]">
                            <tr>
                                <th scope="col" class="px-4 py-3 font-bold">Gestor</th>
                                <th scope="col" class="px-4 py-3 font-bold">Documento</th>
                                <th scope="col" class="px-4 py-3 font-bold">Erro</th>
                                <th scope="col" class="px-4 py-3 font-bold">Tentativas</th>
                                <th scope="col" class="px-4 py-3 font-bold"><span class="sr-only">Ações</span></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-[#e8eee9]">
                            @foreach ($painel['documentos_erro'] as $documento)
                                <tr class="align-top">
                                    <td class="px-4 py-3">
                                        @if ($documento['gestor'])
                                            <a class="font-bold text-[#17211b] hover:text-emerald-700 hover:underline" href="{{ $documento['url'] }}">{{ $documento['gestor']->nombre_completo }}</a>
                                        @else
                                            <span class="text-[#a3b0a8]">Gestor não disponível</span>
                                        @endif
                                        @if ($documento['fecha'])
                                            <span class="block text-xs text-[#68756d]">{{ $documento['fecha'] }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-3 font-bold text-[#17211b]">{{ $documento['tipo_nombre'] }}</td>
                                    <td class="px-4 py-3 text-sm font-bold text-red-700">{{ $documento['error'] ?: 'Erro não especificado' }}</td>
                                    <td class="px-4 py-3 font-mono text-[#17211b]">{{ $documento['intentos'] }}</td>
                                    <td class="px-4 py-3 text-right">
                                        @if ($documento['reintentar_url'])
                                            <form method="POST" action="{{ $documento['reintentar_url'] }}" class="inline">
                                                @csrf
                                                <button type="submit" class="rounded-md border border-red-200 bg-red-50 px-2.5 py-1 text-xs font-bold text-red-700 transition hover:bg-red-100 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-500">Tentar novamente</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if (($painel['documentos_erro_total'] ?? 0) > count($painel['documentos_erro']))
                    <p class="border-t border-[#d9e2dc] px-5 py-3 text-xs text-[#68756d]">Mostrando {{ count($painel['documentos_erro']) }} de {{ $painel['documentos_erro_total'] }} erros — o restante está nas abas Cartorial dos gestores.</p>
                @endif
            @endif
        </div>

        <div class="grid gap-8 lg:grid-cols-2">
            {{-- Equipamentos sem termo vigente --}}
            <div class="{{ $card }}">
                <div class="{{ $cardHead }}">
                    <h2 class="font-bold text-[#17211b]">Equipamentos sem termo vigente</h2>
                    <p class="mt-0.5 text-xs text-[#68756d]">Meios já sincronizados no GLPI para os quais ainda não há termo. É daqui que saem os novos termos.</p>
                </div>

                @if (empty($painel['medios_sem_termo']))
                    <p class="{{ $vazio }}">Todos os equipamentos sincronizados já têm um termo vigente.</p>
                @else
                    <ul class="divide-y divide-[#e8eee9]">
                        @foreach ($painel['medios_sem_termo'] as $item)
                            <li class="flex items-center justify-between gap-3 px-5 py-3">
                                <div>
                                    <a class="text-sm font-bold text-[#17211b] hover:text-emerald-700 hover:underline" href="{{ $item['url'] }}">{{ $item['gestor']->nombre_completo }}</a>
                                    <span class="block text-xs text-[#68756d]">{{ $item['gestor']->usuario }}@if ($item['gestor']->empresa) · {{ $item['gestor']->empresa }}@endif</span>
                                </div>
                                <span class="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-xs font-bold whitespace-nowrap text-amber-700">{{ $item['cantidad'] }} {{ $item['cantidad'] === 1 ? 'equipamento' : 'equipamentos' }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            {{-- Resumo de pendências de devolução (conteo local) --}}
            <div class="{{ $card }}">
                <div class="{{ $cardHead }}">
                    <h2 class="font-bold text-[#17211b]">Pendências de devolução</h2>
                    <p class="mt-0.5 text-xs text-[#68756d]">Meios sincronizados no GLPI e termos de entrega locais sem devolução assinada. Gere o detalhe por gestor na aba Termos.</p>
                </div>

                @if (($painel['pendencias_devolucao']['total'] ?? 0) === 0)
                    <p class="{{ $vazio }}">Nenhuma pendência local de devolução.</p>
                @else
                    <p class="border-b border-[#d9e2dc] px-5 py-3 text-sm text-[#68756d]">
                        {{ $painel['pendencias_devolucao']['total'] }} pendência(s) em {{ count($painel['pendencias_devolucao']['por_gestor']) }} gestor(es) — contagem local, sem cruzar com o cartorial.
                    </p>
                    <ul class="divide-y divide-[#e8eee9]">
                        @foreach ($painel['pendencias_devolucao']['por_gestor'] as $item)
                            <li class="flex items-center justify-between gap-3 px-5 py-3">
                                <div>
                                    <a class="text-sm font-bold text-[#17211b] hover:text-emerald-700 hover:underline" href="{{ $item['url'] }}">{{ $item['gestor']->nombre_completo }}</a>
                                    <span class="block text-xs text-[#68756d]">{{ $item['gestor']->usuario }}@if ($item['gestor']->empresa) · {{ $item['gestor']->empresa }}@endif</span>
                                </div>
                                <span class="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-0.5 text-xs font-bold whitespace-nowrap text-amber-700">{{ $item['cantidad'] }} {{ $item['cantidad'] === 1 ? 'pendência' : 'pendências' }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            {{-- Gestores sem cartorial --}}
            <div class="{{ $card }}">
                <div class="{{ $cardHead }}">
                    <h2 class="font-bold text-[#17211b]">Sem cartorial no Adagio</h2>
                    <p class="mt-0.5 text-xs text-[#68756d]">Gestores sem ID de cartorial registrado: não é possível consultar nem enviar documentos deles.</p>
                </div>

                @if (empty($painel['sem_cartorial']))
                    <p class="{{ $vazio }}">Todos os gestores ativos têm cartorial registrado no Adagio.</p>
                @else
                    <ul class="divide-y divide-[#e8eee9]">
                        @foreach ($painel['sem_cartorial'] as $item)
                            <li class="px-5 py-3">
                                <a class="text-sm font-bold text-[#17211b] hover:text-emerald-700 hover:underline" href="{{ $item['url'] }}">{{ $item['gestor']->nombre_completo }}</a>
                                <span class="block text-xs text-[#68756d]">{{ $item['gestor']->usuario }}@if ($item['gestor']->empresa) · {{ $item['gestor']->empresa }}@endif</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>

            {{-- Suspensões programadas e vigentes --}}
            <div class="{{ $card }}">
                <div class="{{ $cardHead }}">
                    <h2 class="font-bold text-[#17211b]">Suspensões</h2>
                    <p class="mt-0.5 text-xs text-[#68756d]">Programadas para começar e as que já estão em vigor.</p>
                </div>

                @if (empty($painel['suspensoes_programadas']) && empty($painel['suspensos']))
                    <p class="{{ $vazio }}">Nenhuma suspensão programada ou vigente.</p>
                @else
                    <div class="divide-y divide-[#e8eee9]">
                        @if (! empty($painel['suspensoes_programadas']))
                            <div class="px-5 py-3">
                                <h3 class="mb-2 text-xs font-bold uppercase tracking-[0.06em] text-amber-700">Programadas</h3>
                                <ul class="space-y-2">
                                    @foreach ($painel['suspensoes_programadas'] as $suspensao)
                                        <li class="text-sm">
                                            @if ($suspensao['gestor'])
                                                <a class="font-bold text-[#17211b] hover:text-emerald-700 hover:underline" href="{{ $suspensao['url'] }}">{{ $suspensao['gestor']->nombre_completo }}</a>
                                            @endif
                                            <span class="block text-xs text-[#68756d]">
                                                Início {{ $suspensao['inicio'] ?: '—' }} · Fim {{ $suspensao['fin'] }}@if ($suspensao['motivo']) · {{ $suspensao['motivo'] }}@endif
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @if (! empty($painel['suspensos']))
                            <div class="px-5 py-3">
                                <h3 class="mb-2 text-xs font-bold uppercase tracking-[0.06em] text-[#68756d]">Já suspensos</h3>
                                <ul class="space-y-2">
                                    @foreach ($painel['suspensos'] as $suspenso)
                                        <li class="text-sm">
                                            <a class="font-bold text-[#17211b] hover:text-emerald-700 hover:underline" href="{{ $suspenso['url'] }}">{{ $suspenso['nombre'] }}</a>
                                            <span class="block text-xs text-[#68756d]">
                                                @if ($suspenso['motivo']) {{ $suspenso['motivo'] }} · @endif
                                                Desde {{ $suspenso['suspendido_at'] ?: '—' }} ·
                                                @if ($suspenso['fin']) fim {{ $suspenso['fin'] }} @else sem data de fim @endif
                                            </span>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                    </div>
                @endif
            </div>

            {{-- Vencimentos próximos (só envios do próprio sistema) --}}
            @if (! empty($painel['vencendo']))
            <div class="{{ $card }}">
                <div class="{{ $cardHead }}">
                    <h2 class="font-bold text-[#17211b]">Documentos vencendo em 30 dias</h2>
                    <p class="mt-0.5 text-xs text-[#68756d]">Documentos enviados por este sistema com vencimento próximo ou já vencido. Os demais estão na aba Cartorial de cada gestor.</p>
                </div>

                <ul class="divide-y divide-[#e8eee9]">
                    @foreach ($painel['vencendo'] as $documento)
                        <li class="flex items-center justify-between gap-3 px-5 py-3">
                            <div>
                                @if ($documento['gestor'])
                                    <a class="text-sm font-bold text-[#17211b] hover:text-emerald-700 hover:underline" href="{{ $documento['url'] }}">{{ $documento['gestor']->nombre_completo }}</a>
                                @endif
                                <span class="block text-xs text-[#68756d]">{{ $documento['tipo_nombre'] }} · vence {{ $documento['vencimiento'] }}</span>
                            </div>
                            <span class="rounded-full border px-2.5 py-0.5 text-xs font-bold whitespace-nowrap {{ $documento['dias'] < 0 ? 'border-red-200 bg-red-50 text-red-700' : 'border-amber-200 bg-amber-50 text-amber-700' }}">
                                @if ($documento['dias'] < 0) vencido há {{ abs($documento['dias']) }} {{ abs($documento['dias']) === 1 ? 'dia' : 'dias' }}
                                @elseif ($documento['dias'] === 0) vence hoje
                                @elseif ($documento['dias'] === 1) vence amanhã
                                @else em {{ $documento['dias'] }} dias @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
            </div>
            @endif
        </div>
    </section>
@endsection
