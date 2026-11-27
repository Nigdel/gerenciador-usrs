@extends('layouts.app')

@section('title', 'Contas do usuário')

@section('content')
    <section class="form-panel crud-panel" aria-labelledby="page-title">
        <div class="page-toolbar">
            <div class="form-heading">
                <p class="eyebrow">Usuário gerenciado</p>
                <h1 id="page-title">Contas de {{ $gestorUser->nombre_completo }}</h1>
                <p>Consulte e gerencie as contas vinculadas a cada subsistema.</p>
            </div>
            <a class="button button-primary" href="{{ route('gestor-users.accounts.create', $gestorUser) }}">Nova conta</a>
        </div>

        @if ($gestorUser->subsystemAccounts->isEmpty())
            <div class="border border-dashed border-[#d9e2dc] px-5 py-6 text-[#68756d]">Este usuário ainda não tem contas ativas.</div>
        @else
            <div class="overflow-x-auto rounded-lg border border-[#d9e2dc]">
                <table class="min-w-full border-collapse text-left">
                    <thead class="bg-[#f7faf8] text-xs uppercase tracking-[0.04em] text-[#68756d]">
                        <tr>
                            <th class="px-4 py-3.5 font-bold">Subsistema</th>
                            <th class="px-4 py-3.5 font-bold">Credencial</th>
                            <th class="px-4 py-3.5 font-bold">ID externo</th>
                            <th class="px-4 py-3.5 font-bold">Status</th>
                            <th class="px-4 py-3.5 font-bold">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($gestorUser->subsystemAccounts as $account)
                            <tr class="border-t border-[#e8eee9]">
                                <td class="px-4 py-3.5 font-bold">{{ $account->subsystem?->nombre ?? 'Não disponível' }}</td>
                                <td class="px-4 py-3.5">{{ $account->credencial_usuario }}</td>
                                <td class="px-4 py-3.5">{{ $account->external_account_id ?: 'Não informado' }}</td>
                                <td class="px-4 py-3.5">@include('components.account-status', ['status' => $account->estado])</td>
                                <td class="px-4 py-3.5">
                                    <div class="flex gap-3">
                                        <a class="inline-flex items-center justify-center text-[#1f5d49]" href="{{ route('gestor-users.accounts.edit', [$gestorUser, $account]) }}" aria-label="Editar cuenta {{ $account->credencial_usuario }}" title="Editar"><svg class="h-5 w-5" aria-hidden="true"><use href="#icon-edit"></use></svg><span class="sr-only">Editar</span></a>
                                        <form action="{{ route('gestor-users.accounts.destroy', [$gestorUser, $account]) }}" method="POST" onsubmit="return confirm('Deseja excluir esta conta?');">
                                            @csrf
                                            @method('DELETE')
                                            <button class="inline-flex items-center justify-center text-red-700" type="submit" aria-label="Excluir conta {{ $account->credencial_usuario }}" title="Excluir"><svg class="h-5 w-5" aria-hidden="true"><use href="#icon-trash"></use></svg><span class="sr-only">Excluir</span></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <div class="form-actions">
            <a class="button button-secondary" href="{{ route('gestor-users.show', $gestorUser) }}">Voltar ao usuário</a>
        </div>
    </section>
@endsection
