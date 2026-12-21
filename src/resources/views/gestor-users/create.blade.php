@extends('layouts.app')

@section('title', 'Novo usuário gerenciado')

@section('content')
    @php
        // Clases reutilizables basadas en la identidad visual de gestor-users/edit
        $btnBase = 'inline-flex items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-bold transition focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600 focus-visible:ring-offset-2';
        $btnPrimary = $btnBase.' bg-emerald-700 text-white hover:bg-emerald-800';
        $btnSecondary = $btnBase.' border border-[#d9e2dc] bg-white text-[#17211b] hover:bg-[#f7faf8]';
        $input = 'w-full rounded-lg border border-[#d9e2dc] bg-white px-3.5 py-2.5 text-sm text-[#17211b] placeholder:text-[#a3b0a8] transition focus:border-emerald-600 focus:outline-none focus:ring-2 focus:ring-emerald-600/20';
        $label = 'mb-1 block text-sm font-bold text-[#17211b]';
        $hint = 'mt-1 block text-xs text-[#68756d]';
        $err = 'mt-1 block text-xs font-bold text-red-700';
    @endphp

    <section class="w-full max-w-6xl rounded-xl border border-emerald-900/10 bg-white p-6 shadow-[0_24px_60px_rgba(23,52,37,0.12)] sm:p-10" aria-labelledby="page-title">
        {{-- Cabecera --}}
        <div class="mb-8">
            <a class="mb-2 block text-xs font-bold uppercase tracking-[0.08em] text-emerald-700 hover:text-emerald-800" href="{{ route('home') }}">Gestão de acessos</a>
            <h1 id="page-title" class="mb-2 text-3xl font-bold tracking-normal text-[#17211b]">Novo usuário</h1>
            <p class="max-w-prose leading-6 text-[#68756d]">Cadastre o usuário e crie suas contas nos subsistemas selecionados.</p>
        </div>

        @if ($errors->any())
            <div class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-bold text-red-700" role="alert">
                Revise os campos destacados.
            </div>
        @endif

        @php $chatwootSubsystem = $subsystems->firstWhere('slug', 'chatwoot'); @endphp

        <form action="{{ route('gestor-users.store') }}" method="POST">
            @csrf
            <div class="grid gap-6 sm:grid-cols-2">
                <div class="">
                    <label class="{{ $label }}" for="cpf">CPF <span aria-hidden="true" class="text-red-500">*</span></label>
                    <input id="cpf" name="cpf" type="text" pattern="\d{11}" minlength="11" maxlength="18" class="{{ $input }}" value="{{ old('cpf') }}" autocomplete="off" placeholder="Apenas 11 dígitos" title="CPF com 11 dígitos e dígitos verificadores válidos" required>
                    <small id="cpf-status" class="{{ $hint }}" aria-live="polite">Insira o CPF para consultar no Adagio.</small>
                    @error('cpf')<small class="{{ $err }}">{{ $message }}</small>@enderror
                </div>
                <div class="sm:col-span-2">
                    <label class="{{ $label }}" for="nombre_completo">Nome completo <span aria-hidden="true" class="text-red-500">*</span></label>
                    <input id="nombre_completo" name="nombre_completo" type="text" maxlength="255" class="{{ $input }}" value="{{ old('nombre_completo') }}" required>
                    @error('nombre_completo')<small class="{{ $err }}">{{ $message }}</small>@enderror
                </div>
                <div class="">
                    <label class="{{ $label }}" for="usuario">Usuário</label>
                    <input id="usuario" name="usuario" type="text" maxlength="255" class="{{ $input }}" value="{{ old('usuario') }}">
                    <small class="{{ $hint }}">Se ficar vazio, o sistema proporá um.</small>
                    @error('usuario')<small class="{{ $err }}">{{ $message }}</small>@enderror
                </div>
                <div class="">
                    <label class="{{ $label }}" for="email_personal">E-mail pessoal</label>
                    <input id="email_personal" name="email_personal" type="email" maxlength="255" class="{{ $input }}" value="{{ old('email_personal') }}">
                    @error('email_personal')<small class="{{ $err }}">{{ $message }}</small>@enderror
                </div>
                <div class="">
                    <label class="{{ $label }}" for="email_corporativo">E-mail corporativo</label>
                    <input id="email_corporativo" name="email_corporativo" type="email" maxlength="255" class="{{ $input }}" value="{{ old('email_corporativo') }}">
                    <small class="{{ $hint }}">Usado para criar as contas e acessos nos subsistemas. Se ficar vazio, o sistema determina a partir do usuário.</small>
                    @error('email_corporativo')<small class="{{ $err }}">{{ $message }}</small>@enderror
                </div>
                <div class="">
                    <label class="{{ $label }}" for="empresa">Empresa <span aria-hidden="true" class="text-red-500">*</span></label>
                    <select id="empresa" name="empresa" class="{{ $input }}" required >
                        <option value="">Selecione uma empresa</option>
                        <option value="klios" @selected(old('empresa') === 'klios')>Klios</option>
                        <option value="federal" @selected(old('empresa') === 'federal')>Federal</option>
                    </select>
                    @error('empresa')<small class="{{ $err }}">{{ $message }}</small>@enderror
                </div>
                <div class="">
                    <label class="{{ $label }}" for="telefono_personal">Telefone pessoal</label>
                    <input id="telefono_personal" name="telefono_personal" type="tel" maxlength="30" class="{{ $input }}" value="{{ old('telefono_personal') }}">
                </div>
                <div class="">
                    <label class="{{ $label }}" for="telefono_trabajo">Telefone corporativo</label>
                    <input id="telefono_trabajo" name="telefono_trabajo" type="tel" maxlength="30" class="{{ $input }}" value="{{ old('telefono_trabajo') }}">
                </div>
                <div class="sm:col-span-2">
                    <label class="{{ $label }}" for="direccion_particular">Endereço particular</label>
                    <input id="direccion_particular" name="direccion_particular" type="text" maxlength="255" class="{{ $input }}" value="{{ old('direccion_particular') }}">
                </div>
                <div class="sm:col-span-2">
                    <label class="{{ $label }}" for="password_general">Senha padrão <span aria-hidden="true" class="text-red-500">*</span></label>
                    <input id="password_general" name="password_general" type="password" minlength="8" class="{{ $input }}" autocomplete="new-password" required>
                    <small class="{{ $hint }}">Será armazenada com hash e utilizada no provisionamento.</small>
                    @error('password_general')<small class="{{ $err }}">{{ $message }}</small>@enderror
                </div>
            </div>

            <fieldset class="mt-10 border-t border-[#d9e2dc] pt-6">
                <legend class="mb-2 text-lg font-bold text-[#17211b]">Contas nos subsistemas</legend>
                <p class="mb-4 text-sm text-[#68756d]">Selecione os subsistemas nos quais o usuário terá uma conta.</p>
                @if ($subsystems->isEmpty())
                    <div class="mb-6 rounded-xl border border-red-200 bg-red-50 p-4 text-sm font-bold text-red-700">Não há subsistemas ativos disponíveis.</div>
                @else
                    <div class="grid gap-3 sm:grid-cols-2">
                        @foreach ($subsystems as $subsystem)
                            <div class="rounded-xl border border-[#d9e2dc] transition hover:bg-[#f7faf8] {{ $subsystem->slug === 'adagio' ? 'opacity-75' : '' }}" data-subsystem-slug="{{ $subsystem->slug }}">
                                <label class="flex cursor-pointer items-start gap-3 p-4" for="subsystem-{{ $subsystem->id }}">
                                    <div class="mt-1">
                                        @if ($subsystem->slug === 'adagio')
                                            <input type="hidden" name="subsistemas[]" value="adagio">
                                        @endif
                                        <input id="subsystem-{{ $subsystem->id }}" name="subsistemas[]" type="checkbox" value="{{ $subsystem->slug }}" class="rounded border-[#d9e2dc] text-emerald-600 focus:ring-emerald-600" @checked($subsystem->slug === 'adagio' || in_array($subsystem->slug, old('subsistemas', []), true)) @disabled($subsystem->slug === 'adagio')>
                                    </div>
                                    <div class="flex-1">
                                        <strong class="block text-sm text-[#17211b]">{{ $subsystem->nombre }}</strong>
                                        <small class="block text-xs text-[#68756d]" data-original-text="{{ $subsystem->descripcion ?: $subsystem->slug }}">
                                            @if ($subsystem->slug === 'adagio')
                                                Consultando disponibilidade...
                                            @else
                                                {{ $subsystem->descripcion ?: $subsystem->slug }}
                                            @endif
                                        </small>
                                    </div>
                                </label>

                                {{-- Fuera del <label> a propósito: un panel con sus
                                     propios checkboxes dentro del label del
                                     subsistema hace que al pulsar el nombre de un
                                     equipo se active el checkbox de Chatwoot y se
                                     borre la selección. --}}
                                @if ($subsystem->slug === 'chatwoot')
                                    <div id="chatwoot-team-panel-{{ $subsystem->id }}" class="chatwoot-team-panel mx-4 mb-4 hidden rounded-lg border border-[#d9e2dc] bg-slate-50 p-3">
                                        <div class="mb-2 flex items-center justify-between gap-2">
                                            <strong class="text-xs text-[#17211b]">Equipes disponíveis</strong>
                                            <small id="chatwoot-team-status-{{ $subsystem->id }}" class="chatwoot-team-status text-[10px] text-[#68756d]">Selecione uma empresa e marque o Chatwoot.</small>
                                        </div>
                                        <div id="chatwoot-team-options-{{ $subsystem->id }}" class="chatwoot-team-options grid w-full gap-2 sm:grid-cols-2"></div>
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
                @error('subsistemas')<small class="{{ $err }}">{{ $message }}</small>@enderror
                @error('subsistemas.*')<small class="{{ $err }}">{{ $message }}</small>@enderror
            </fieldset>

            <div class="mt-10 flex items-center gap-3 border-t border-[#d9e2dc] pt-6">
                <a class="{{ $btnSecondary }}" href="{{ route('gestor-users.index') }}">Cancelar</a>
                <button class="{{ $btnPrimary }}" type="submit" @disabled($subsystems->isEmpty())>Criar usuário e contas</button>
            </div>
        </form>
    </section>
@endsection

@push('scripts')
    <script>
        (() => {
            const cpfInput = document.getElementById('cpf');
            const status = document.getElementById('cpf-status');
            const fields = {
                cpf: cpfInput,
                nombre_completo: document.getElementById('nombre_completo'),
                email_personal: document.getElementById('email_personal'),
                email_corporativo: document.getElementById('email_corporativo'),
                usuario: document.getElementById('usuario'),
                empresa: document.getElementById('empresa'),
            };
            let requestNumber = 0;
            let ultimoCpfConsultado = ''; // Para evitar consultas duplicadas

            // Validación para aceptar solo números en el campo CPF
            cpfInput.addEventListener('input', (e) => {
                // Remover todo lo que no sea dígito
                e.target.value = e.target.value.replace(/\D/g, '');

                // Limitar a 11 dígitos
                if (e.target.value.length > 11) {
                    e.target.value = e.target.value.slice(0, 11);
                }

                // Limpiar todos los campos cuando cambia el CPF
                fields.nombre_completo.value = '';
                fields.email_personal.value = '';
                fields.email_corporativo.value = '';
                fields.usuario.value = '';
                fields.empresa.value = '';
                // Resetear mensaje de Adagio
                if (adagioDescription) {
                    adagioDescription.textContent = 'Informe um CPF para verificar a disponibilidade';
                    adagioDescription.classList.remove('text-amber-700', 'text-[#1f5d49]');
                    adagioDescription.classList.add('text-[#68756d]');
                }

                // Resetear mensaje de status
                if (e.target.value.length === 0) {
                    status.textContent = 'Informe o CPF para consultar no Adagio.';
                    ultimoCpfConsultado = '';
                } else if (e.target.value.length < 11) {
                    status.textContent = `Informe mais ${11 - e.target.value.length} dígito(s).`;
                } else if (e.target.value !== ultimoCpfConsultado) {
                    // CPF completo y diferente al último consultado: consultar automáticamente
                    status.textContent = 'Consultando o Adagio...';
                    lookup().then(() => {
                        // Mover foco al siguiente campo después de la consulta
                        fields.nombre_completo.focus();
                    });
                }
            });

            // Buscar el checkbox y label de Adagio usando el atributo data-subsystem-slug
            const adagioLabel = document.querySelector('[data-subsystem-slug="adagio"]');
            const adagioCheckbox = adagioLabel ? adagioLabel.querySelector('input[type="checkbox"]') : null;
            const adagioDescription = adagioLabel ? adagioLabel.querySelector('small') : null;

            const determinarEmpresaPorEmail = (email) => {
                if (!email) return null;
                const emailLower = email.toLowerCase();
                if (emailLower.endsWith('@klios.com.br') || emailLower.includes('klios')) {
                    return 'klios';
                }
                if (emailLower.endsWith('@federalst.com.br') || emailLower.includes('federal')) {
                    return 'federal';
                }
                return null;
            };

            const lookup = async () => {
                // Acepta también un CPF pegado con puntos y guiones; el
                // backend recibe siempre los once dígitos.
                const cpf = cpfInput.value.replace(/\D/g, '');

                if (!cpf) {
                    status.textContent = 'Informe o CPF para consultar no Adagio.';
                    // Cuando no hay CPF, mostrar mensaje por defecto
                    if (adagioDescription) {
                        adagioDescription.textContent = 'Informe um CPF para verificar a disponibilidade';
                        adagioDescription.classList.remove('text-amber-700', 'text-[#1f5d49]');
                        adagioDescription.classList.add('text-[#68756d]');
                    }
                    return;
                }

                // Validar que tenga exactamente 11 dígitos
                if (cpf.length !== 11) {
                    status.textContent = 'O CPF deve conter exatamente 11 dígitos.';
                    return;
                }

                // No consultar si es el mismo CPF que ya se consultó
                if (cpf === ultimoCpfConsultado) {
                    return;
                }

                ultimoCpfConsultado = cpf;

                const currentRequest = ++requestNumber;
                status.textContent = 'Consultando o Adagio...';
                if (adagioDescription) {
                    adagioDescription.textContent = 'Consultando disponibilidade...';
                    adagioDescription.classList.remove('text-amber-700', 'text-[#1f5d49]');
                    adagioDescription.classList.add('text-[#68756d]');
                }

                try {
                    const response = await fetch("{{ route('gestor-users.lookup-cpf') }}?cpf=" + encodeURIComponent(cpf), {
                        headers: { Accept: 'application/json' },
                    });

                    if (currentRequest !== requestNumber) {
                        return;
                    }

                    if (!response.ok) {
                        let message = 'Não foi possível consultar o Adagio. Preencha os dados manualmente.';

                        try {
                            const errorPayload = await response.json();
                            message = errorPayload.errors?.cpf?.[0] ?? errorPayload.message ?? message;
                        } catch (parseError) {
                            // Respuesta sin JSON: se conserva el mensaje genérico.
                        }

                        if (currentRequest !== requestNumber) {
                            return;
                        }

                        status.textContent = message;

                        if (adagioDescription) {
                            adagioDescription.textContent = 'Revise o CPF antes de continuar';
                            adagioDescription.classList.remove('text-[#1f5d49]', 'text-[#68756d]');
                            adagioDescription.classList.add('text-amber-700');
                        }

                        return;
                    }

                    const result = await response.json();

                    if (!result.found) {
                        status.textContent = 'CPF não encontrado no Adagio. Preencha os dados manualmente.';
                        // Usuario NO existe: se creará en Adagio
                        if (adagioDescription) {
                            adagioDescription.textContent = 'Usuário não existe no Adagio, será criado automaticamente';
                            adagioDescription.classList.remove('text-[#1f5d49]', 'text-[#68756d]');
                            adagioDescription.classList.add('text-amber-700');
                        }
                        return;
                    }

                    // Usuario SÍ existe: se vinculará cuenta existente
                    if (adagioDescription) {
                        adagioDescription.textContent = 'Usuário já existe no Adagio, a conta existente será vinculada';
                        adagioDescription.classList.remove('text-amber-700', 'text-[#68756d]');
                        adagioDescription.classList.add('text-[#1f5d49]');
                    }

                    // Llenar los campos con los datos encontrados
                    Object.entries(result.user).forEach(([name, value]) => {
                        if (name === 'empresa') {
                            // La empresa se determina por el email, no por el valor que viene
                            return;
                        }
                        if (fields[name] && value !== null && value !== '') {
                            fields[name].value = value;
                        }
                    });

                    // Determinar la empresa según el email
                    const email = result.user.email_corporativo || result.user.email_personal || result.user.usuario;
                    const empresa = determinarEmpresaPorEmail(email);
                    if (empresa && fields.empresa) {
                        fields.empresa.value = empresa;
                        // Avisa a los paneles que dependen de la empresa (p. ej. equipos de Chatwoot).
                        fields.empresa.dispatchEvent(new Event('change'));
                    }

                    status.textContent = 'Dados encontrados no Adagio. Revise e preencha os campos restantes.';
                } catch (error) {
                    if (currentRequest === requestNumber) {
                        status.textContent = 'Não foi possível consultar o Adagio. Preencha os dados manualmente.';
                        // En caso de error
                        if (adagioDescription) {
                            adagioDescription.textContent = 'Erro ao consultar o Adagio; tentaremos criar o usuário';
                            adagioDescription.classList.remove('text-[#1f5d49]', 'text-[#68756d]');
                            adagioDescription.classList.add('text-amber-700');
                        }
                    }
                }
            };
        })();
    </script>
@endpush

@if ($chatwootSubsystem)
    @include('gestor-users._chatwoot-teams-script', [
        'chatwootCheckboxSelector' => '#subsystem-'.$chatwootSubsystem->id,
        'chatwootPanelSelector' => '#chatwoot-team-panel-'.$chatwootSubsystem->id,
        'chatwootOptionsSelector' => '#chatwoot-team-options-'.$chatwootSubsystem->id,
        'chatwootStatusSelector' => '#chatwoot-team-status-'.$chatwootSubsystem->id,
        'chatwootTeamsRoute' => route('subsystems.chatwoot.teams', $chatwootSubsystem),
        'chatwootEmpresa' => null,
        'chatwootEmpresaSelector' => '#empresa',
        'chatwootInitialStatus' => 'Selecione uma empresa e marque o Chatwoot.',
        'chatwootEmptyEmpresaMessage' => 'Selecione uma empresa e marque o Chatwoot.',
        'chatwootSelectedTeams' => old('subsystem_config.chatwoot.teams', []),
    ])
@endif
