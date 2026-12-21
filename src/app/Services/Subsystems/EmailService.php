<?php

namespace App\Services\Subsystems;

use App\Contracts\SubsystemConnectionInterface;
use App\Contracts\UsernameAvailabilityInterface;
use App\DTO\SubsystemOperationResult;
use App\Models\Subsystem;
use App\Models\UserSubsystemAccount;

/**
 * Gestiona la casilla de correo corporativa (ej. panel de un proveedor de
 * email, cPanel, Google Workspace, Zimbra, etc. según api_config).
 */
class EmailService extends BaseSubsystemService implements SubsystemConnectionInterface, UsernameAvailabilityInterface
{
    public function testConnection(Subsystem $subsystem): SubsystemOperationResult
    {
        $response = $this->http($subsystem)->get('/mailboxes', ['limit' => 1]);

        if ($response->failed()) {
            return SubsystemOperationResult::fail(
                'O serviço de e-mail não está disponível ou recusou a autenticação (HTTP '.$response->status().')',
            );
        }

        return SubsystemOperationResult::ok(mensaje: 'Conexão e autenticação com o serviço de e-mail bem-sucedidas');
    }

    public function createUser(array $userData, Subsystem $subsystem): SubsystemOperationResult
    {
        // La casilla se crea en la dirección corporativa ya determinada:
        // es la misma identidad que usan los demás subsistemas. El helper
        // dominio() sigue solo para loginEnUso() (comprobar disponibilidad
        // por login antes de que exista corporativo).
        $direccion = $this->emailCorporativo($userData);

        if ($direccion === null) {
            return SubsystemOperationResult::fail(self::EMAIL_CORPORATIVO_NAO_DEFINIDO);
        }

        $response = $this->http($subsystem)->post('/mailboxes', [
            'address' => $direccion,
            'name' => $userData['nombre_completo'],
            'password' => $userData['password_general'] ?? null,
        ]);

        if ($response->failed()) {
            return SubsystemOperationResult::fail('Não foi possível criar a caixa de correio', $response->json() ?? []);
        }

        return SubsystemOperationResult::ok(
            credencialUsuario: $direccion,
            externalAccountId: (string) ($response->json('id') ?? $direccion),
            estado: 'activo',
            raw: $response->json() ?? [],
        );
    }

    public function suspendUser(UserSubsystemAccount $account, array $suspensionData): SubsystemOperationResult
    {
        $response = $this->http($account->subsystem)->patch(
            '/mailboxes/'.$account->external_account_id,
            ['active' => false, 'reason' => $suspensionData['motivo_suspension'] ?? null],
        );

        if ($response->failed()) {
            return SubsystemOperationResult::fail('Não foi possível suspender a caixa de correio', $response->json() ?? []);
        }

        return SubsystemOperationResult::ok(estado: 'suspendido', raw: $response->json() ?? []);
    }

    public function reactivateUser(UserSubsystemAccount $account, array $reactivationData = []): SubsystemOperationResult
    {
        $response = $this->http($account->subsystem)->patch('/mailboxes/'.$account->external_account_id, ['active' => true]);

        if ($response->failed()) {
            return SubsystemOperationResult::fail('Não foi possível reativar a caixa de correio', $response->json() ?? []);
        }

        return SubsystemOperationResult::ok(estado: 'activo', raw: $response->json() ?? []);
    }

    public function disableUser(UserSubsystemAccount $account, array $suspensionData = []): SubsystemOperationResult
    {
        // Deshabilitar, no borrar. Antes hacía DELETE, con lo que la casilla
        // desaparecía de verdad y la baja (Fase 2.6) era irreversible: el
        // mismo PATCH que usa suspendUser la deja en el sitio y sin acceso.
        $response = $this->http($account->subsystem)->patch('/mailboxes/'.$account->external_account_id, ['active' => false]);

        if ($response->failed()) {
            return SubsystemOperationResult::fail('Não foi possível desabilitar a caixa de correio', $response->json() ?? []);
        }

        return SubsystemOperationResult::ok(estado: 'deshabilitado', raw: $response->json() ?? []);
    }

    public function getUserStatus(UserSubsystemAccount $account): SubsystemOperationResult
    {
        $response = $this->http($account->subsystem)->get('/mailboxes/'.$account->external_account_id);

        if ($response->failed()) {
            return SubsystemOperationResult::fail('Não foi possível consultar o estado da caixa de correio', $response->json() ?? []);
        }

        return SubsystemOperationResult::ok(
            estado: $response->json('active') ? 'activo' : 'deshabilitado',
            raw: $response->json() ?? [],
        );
    }

    /**
     * Restablece la contraseña de una casilla de correo.
     */
    public function resetPassword(UserSubsystemAccount $account, string $newPassword): SubsystemOperationResult
    {
        $response = $this->http($account->subsystem)->patch(
            '/mailboxes/'.$account->external_account_id,
            ['password' => $newPassword],
        );

        if ($response->failed()) {
            return SubsystemOperationResult::fail('Não foi possível redefinir a senha da caixa de correio', $response->json() ?? []);
        }

        return SubsystemOperationResult::ok(raw: $response->json() ?? []);
    }

    public function supportsUpdateUser(): bool
    {
        return true;
    }

    /**
     * Solo se actualiza el nombre visible de la casilla. La dirección es la
     * identidad de la cuenta (es como se construyó el login) y los teléfonos no
     * existen como atributos en este driver.
     */
    public function updateUser(UserSubsystemAccount $account, array $userData): SubsystemOperationResult
    {
        $response = $this->http($account->subsystem)->patch(
            '/mailboxes/'.$account->external_account_id,
            ['name' => $userData['nombre_completo']],
        );

        if ($response->failed()) {
            return SubsystemOperationResult::fail('Não foi possível atualizar o nome da caixa de correio', $response->json() ?? []);
        }

        return SubsystemOperationResult::ok(estado: 'activo', raw: $response->json() ?? []);
    }

    /**
     * El dominio con el que se construiría la casilla. Se extrae a un helper
     * porque ahora lo necesitan tanto createUser() como loginEnUso(): si las
     * dos rutas calcularan el dominio por su cuenta, la comprobación podría
     * mirar en un dominio distinto del que luego se crea la casilla, que es
     * justo el error que esta comprobación existe para evitar.
     */
    private function dominio(Subsystem $subsystem, ?string $empresa): string
    {
        return $subsystem->api_config['dominio'] ?? ($empresa ?? 'empresa').'.com.br';
    }

    /**
     * La dirección del buzón **es** la identidad de la cuenta, igual que en el
     * alta: se consulta el mismo valor que se crearía, no el login suelto.
     *
     * 404 = el buzón não existe = libre; cualquier otro error = null (no
     * comprobable), no false.
     */
    public function loginEnUso(string $login, ?string $empresa, Subsystem $subsystem): ?bool
    {
        $direccion = $login.'@'.$this->dominio($subsystem, $empresa);

        try {
            $response = $this->http($subsystem)->get('/mailboxes/'.rawurlencode($direccion));
        } catch (\Throwable $exception) {
            $this->log('Não foi possível verificar a disponibilidade do login no serviço de e-mail', [
                'login' => $login,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($response->status() === 404) {
            return false;
        }

        if ($response->failed()) {
            return null;
        }

        return true;
    }
}
