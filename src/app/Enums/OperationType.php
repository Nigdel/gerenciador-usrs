<?php

namespace App\Enums;

/**
 * Tipo de operación que sale a los subsistemas (Fase 3.2).
 *
 * Cada caso corresponde a un método por cuenta de uno de los orquestadores. El
 * job ProcessOperationAccount despacha sobre este valor, así que añadir un caso
 * aquí obliga a resolverlo también en ese job: es a propósito que quede
 * explícito y no se resuelva por reflexión.
 */
enum OperationType: string
{
    case Alta = 'alta';
    case Suspension = 'suspension';
    case SuspensionGestor = 'suspension_gestor';
    case Baja = 'baja';
    case Reactivacion = 'reactivacion';
    case ReactivacionGestor = 'reactivacion_gestor';
    /**
     * Reactivación de una cuenta suelta (p. ej. la que hace el scheduler al
     * vencer fin_suspension). A diferencia de Reactivacion, NO cambia el
     * estado del GestorUser: no figura en queCambianElEstadoDelUsuario().
     */
    case ReactivacionCuenta = 'reactivacion_cuenta';
    case Sincronizacion = 'sincronizacion';
    case ResetPassword = 'reset_password';

    /**
     * Texto para el operador, en el panel de operaciones de la ficha.
     */
    public function etiqueta(): string
    {
        return match ($this) {
            self::Alta => 'Cadastro',
            self::Suspension => 'Suspensão',
            self::SuspensionGestor => 'Suspensão do gestor',
            self::Baja => 'Desligamento',
            self::Reactivacion => 'Reativação',
            self::ReactivacionGestor => 'Reativação do gestor',
            self::ReactivacionCuenta => 'Reativação de conta',
            self::Sincronizacion => 'Sincronização de dados',
            self::ResetPassword => 'Redefinição de senha',
        };
    }

    /**
     * Aviso de que el trabajo se ha encolado y aún no ha terminado.
     *
     * Importa que no suene a que ya está hecho: desde la Fase 3.2 la respuesta
     * llega antes de que ninguna cuenta se haya tocado, y un "Suspendido
     * correctamente" en ese momento sería mentira.
     */
    public function aviso(): string
    {
        return match ($this) {
            self::Alta => 'O cadastro nos subsistemas está em andamento',
            self::Suspension => 'A suspensão está em andamento',
            self::SuspensionGestor => 'A suspensão do gestor está em andamento',
            self::Baja => 'O desligamento está em andamento',
            self::Reactivacion => 'A reativação está em andamento',
            self::ReactivacionGestor => 'A reativação do gestor está em andamento',
            self::ReactivacionCuenta => 'A reativação da conta está em andamento',
            self::Sincronizacion => 'A sincronização está em andamento',
            self::ResetPassword => 'A redefinição de senha está em andamento',
        };
    }

    /**
     * Ability de la policy que autoriza reintentar una cuenta de este tipo.
     *
     * Reintentar es repetir la acción original, así que se autoriza con la
     * misma regla que la autorizó la primera vez y no con una propia: un
     * reintento de una baja no puede poder hacer quien no puede dar de baja.
     *
     * Se resuelve con match y no por convención de nombres a propósito: un
     * caso nuevo sin resolver aquí sale corriendo en vez de autorizar de más.
     */
    public function ability(): string
    {
        return match ($this) {
            self::Alta => 'create',
            self::Suspension => 'suspend',
            self::SuspensionGestor => 'suspendManager',
            self::Baja => 'offboard',
            self::Reactivacion, self::ReactivacionCuenta, self::Sincronizacion => 'update',
            self::ReactivacionGestor => 'reactivateManager',
            self::ResetPassword => 'resetPassword',
        };
    }

    /**
     * Los tipos cuyo desenlace cambia además el estado del GestorUser.
     *
     * Las operaciones por cuenta no cambian el estado del gestor. Las
     * operaciones de gestor esperan a que todas las cuentas terminen.
     *
     * ReactivacionCuenta queda fuera a propósito: reactivar una cuenta suelta
     * no debe reactivar al gestor (Reactivacion sí lo hace).
     *
     * @return array<int, self>
     */
    public static function queCambianElEstadoDelUsuario(): array
    {
        return [self::SuspensionGestor, self::Baja, self::Reactivacion, self::ReactivacionGestor];
    }
}
