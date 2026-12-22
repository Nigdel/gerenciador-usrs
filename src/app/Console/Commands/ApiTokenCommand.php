<?php

namespace App\Console\Commands;

use App\Enums\ApiAbility;
use App\Models\User;
use Illuminate\Console\Command;

class ApiTokenCommand extends Command
{
    protected $signature = 'api:token
                            {integracion : Nome da integração, ex.: chatwoot}
                            {--abilities=* : Abilities separadas por vírgula (ver api:token --help)}
                            {--admin : Emite o token para o usuário admin do sistema}
                            {--revoke : Revoga o token anterior dessa integração em vez de emitir um novo}';

    protected $description = 'Emite ou revoga um token de API para uma integração';

    public function handle(): int
    {
        $integracion = (string) $this->argument('integracion');

        if ($this->option('revoke')) {
            return $this->revocar($integracion);
        }

        return $this->emitir($integracion);
    }

    private function emitir(string $integracion): int
    {
        $abilities = $this->parsearAbilities();

        if ($abilities === null) {
            return self::FAILURE;
        }

        $user = $this->option('admin')
            ? $this->resolverAdmin()
            : $this->resolverUsuario();

        if (! $user instanceof User) {
            return self::FAILURE;
        }

        // Un token anterior de la misma integración deja de servir.
        $user->tokens()->where('name', $integracion)->delete();

        $token = $user->createToken($integracion, $abilities);

        $owner = $user->email ?? $user->name;
        $this->components->info("Token emitido para «{$integracion}» (owner: {$owner}).");
        $this->components->twoColumnDetail('Abilities', implode(', ', $abilities));
        $this->newLine();
        $this->line('  <fg=green>'.$token->plainTextToken.'</>');
        $this->components->warn('Guarde-o agora: ele não será exibido novamente.');

        return self::SUCCESS;
    }

    private function revocar(string $integracion): int
    {
        $user = $this->option('admin') ? $this->resolverAdmin() : null;

        $query = $user instanceof User
            ? $user->tokens()->where('name', $integracion)
            : User::query()
                ->whereHas('tokens', fn ($q) => $q->where('name', $integracion));

        $cantidad = (clone $query)->count();

        if ($cantidad === 0) {
            $this->components->warn("Não há nenhum token de «{$integracion}».");

            return self::FAILURE;
        }

        $query->delete();

        $this->components->info("Foram revogados {$cantidad} token(s) de «{$integracion}».");

        return self::SUCCESS;
    }

    /**
     * @return array<int, string>|null Null si las abilities no son válidas.
     */
    private function parsearAbilities(): ?array
    {
        $raw = $this->option('abilities');

        if ($raw === []) {
            $this->components->error('É necessário indicar ao menos uma ability com --abilities.');
            $this->line('  Disponibles: '.implode(', ', ApiAbility::values()));

            return null;
        }

        $abilities = collect($raw)
            ->flatMap(fn (string $valor) => explode(',', $valor))
            ->map(fn (string $valor) => trim($valor))
            ->filter()
            ->unique()
            ->values();

        $invalidas = $abilities->reject(
            fn (string $valor) => in_array($valor, ApiAbility::values(), true)
        );

        if ($invalidas->isNotEmpty()) {
            $this->components->error('Abilities não reconhecidas: '.$invalidas->implode(', '));
            $this->line('  Disponibles: '.implode(', ', ApiAbility::values()));

            return null;
        }

        return $abilities->all();
    }

    private function resolverAdmin(): ?User
    {
        $admin = User::query()->where('role', 'admin')->first();

        if (! $admin instanceof User) {
            $this->components->error('Não há nenhum usuário com role=admin.');

            return null;
        }

        return $admin;
    }

    private function resolverUsuario(): ?User
    {
        $email = $this->ask('E-mail do usuário dono do token');

        if ($email === null) {
            return null;
        }

        $user = User::query()->where('email', $email)->first();

        if (! $user instanceof User) {
            $this->components->error('Não existe um usuário com esse e-mail.');

            return null;
        }

        if ($user->isDp()) {
            $this->components->error('Não é possível emitir token para um usuário com perfil dp.');

            return null;
        }

        return $user;
    }
}
