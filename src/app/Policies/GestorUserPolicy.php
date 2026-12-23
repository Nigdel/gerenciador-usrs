<?php

namespace App\Policies;

use App\Models\GestorUser;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class GestorUserPolicy
{
    use HandlesAuthorization;

    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return in_array($user->role, ['admin', 'operador', 'auditor', 'dp']);
    }

    /**
     * Determine whether the user can view the model.
     *
     * Es la ficha completa: cuentas y credenciales de subsistemas,
     * operaciones e histórico. El rol `dp` no entra aquí: tiene su propia
     * ability (`viewCartorial`) para la parte documental, y mezclar ambas
     * le abriría por URL el polling de operaciones y el resto de datos.
     */
    public function view(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador', 'auditor']);
    }

    /**
     * Ver la ficha reducida: datos básicos, cartorial y termos.
     *
     * Es la puerta de entrada de la ficha para `dp`. Los endpoints
     * documentales (ficha y documentos del cartorial, detalle y
     * sincronización de medios) se autorizan con esta ability y no con
     * `view`, para que `dp` no necesite —ni obtenga— la ficha completa.
     */
    public function viewCartorial(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador', 'auditor', 'dp']);
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return in_array($user->role, ['admin', 'operador']);
    }

    public function createAccount(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador'])
            && ! $gestorUser->estaSuspendido()
            && ! $gestorUser->estaDadoDeBaja();
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador']);
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, GestorUser $gestorUser): bool
    {
        return $user->role === 'admin';
    }

    /**
     * Determine whether the user can suspend accounts.
     */
    public function suspend(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador']);
    }

    /**
     * Determine whether the user can reset passwords.
     */
    public function resetPassword(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador']);
    }

    /**
     * Determine whether the user can give the user an offboarding (baja).
     *
     * Exige admin, igual que eliminar. Deshabilitar el acceso de una persona
     * en todos los subsistemas es una acción de RRHH desde el punto de vista
     * de quien la pide: el operador que la ejecute no debería poder hacerlo.
     */
    public function offboard(User $user, GestorUser $gestorUser): bool
    {
        return $user->role === 'admin';
    }

    /**
     * Suspend or reactivate the manager and all accounts captured for that action.
     *
     * Suspender también lo puede hacer `dp` (Departamento Pessoal), sin
     * aprobación: es la única acción sobre el gestor que tiene fuera de la
     * parte documental. Reactivar sigue siendo solo de admin.
     */
    public function suspendManager(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'dp']);
    }

    public function reactivateManager(User $user, GestorUser $gestorUser): bool
    {
        return $user->role === 'admin';
    }

    /**
     * Ver los termos emitidos y sus PDF. El auditor puede consultarlos, pero
     * no emitirlos ni anularlos.
     */
    public function viewTermos(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador', 'auditor', 'dp']);
    }

    /**
     * Emitir un termo nuevo para un medio del gestor. Un termo es un
     * documento con efectos legales: no lo genera cualquiera que pueda mirar
     * la ficha.
     */
    public function generarTermo(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador', 'dp'])
            && ! $gestorUser->estaDadoDeBaja();
    }

    /**
     * Marcar enviado o subir el PDF firmado: es el seguimiento del mismo
     * documento, así que lo puede hacer quien puede emitirlo.
     */
    public function actualizarTermo(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador', 'dp']);
    }

    /**
     * Subir (o reintentar) un documento al cartorial del gestor en Adagio.
     *
     * Lo puede hacer quien trabaja la parte documental: admin, operador y
     * `dp`. El auditor no, porque es solo lectura.
     */
    public function subirDocumentoCartorial(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador', 'dp']);
    }

    /**
     * Gestionar la lista persistida de pendencias de devolução del gestor
     * (generar/adicionar, marcar resuelta, quitar, dar por revisado).
     *
     * Es trabajo documental de DP/operador/admin, también sobre un gestor
     * ya desligado —por eso no lleva el veto de baja de `generarTermo`—,
     * pero el auditor no escribe en ella.
     */
    public function gestionarPendencias(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador', 'dp']);
    }

    /**
     * Anular un termo vigente para poder emitir otro.
     */
    public function anularTermo(User $user, GestorUser $gestorUser): bool
    {
        return in_array($user->role, ['admin', 'operador']);
    }
}
