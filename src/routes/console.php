<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Reactivación automática (Fase 2.2): las cuentas suspendidas con fecha de fin
 * vencida vuelven a estado activo sin intervención manual.
 *
 * withoutOverlapping evita que dos pasadas se pisen si una tanda de subsistemas
 * lentas dura más que el intervalo; onOneServer evita que se ejecuten en cada
 * contenedor a la vez. Los dos son relevantes en cuanto haya más de una
 * instancia.
 */
Schedule::command('accounts:reactivate-expired')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Reactivación automática de gestores suspendidos: cuando llega la fecha de
 * fin de la suspensión, se encola la misma operación que dispara el botón
 * manual. El gestor vuelve a 'activo' cuando sus cuentas cierran sin errores.
 */
Schedule::command('gestor-users:reactivate-expired')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Suspensión programada (Fase 2.3): aplica las suspensiones agendadas
 * (estado 'pendiente') cuando ya pasó su fecha de inicio.
 */
Schedule::command('accounts:apply-pending-suspensions')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Suspensión programada de gestores: inicia la operación del gestor y sus
 * cuentas capturadas al llegar la fecha indicada por la integración.
 */
Schedule::command('gestor-users:apply-pending-suspensions')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Caducidad de los secretos del payload (Sprint 1.1): el payload cifrado de
 * una operación guarda la contraseña general, y `cerrar()` ya la borra al
 * completarse. Este comando cubre lo que queda —fallidas que nadie reintentó y
 * completadas anteriores a la poda— pasado `operations.secret_ttl_hours`.
 *
 * Cada hora basta: el TTL por defecto está en días, así que hacerlo más a
 * menudo solo consumiría consultas.
 */
Schedule::command('operations:prune-secrets')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Backup de base de datos (Sprint 6.5)
 * Realiza un volcado cifrado de MySQL diariamente.
 */
Schedule::command('db:backup')
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Reconciliación de cuentas (Sprint 5.1)
 * Ejecuta diariamente la verificación y creación de discrepancias.
 */
Schedule::command('accounts:reconcile')
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Claves de idempotencia caducadas (Sprint 5.3)
 *
 * El TTL es de horas, así que una pasada al día deja huecos de hasta 24 h
 * durante los cuales `reservar()` ya trata una clave caducada como nueva y la
 * borra por su cuenta. Esta tarea es la red que evita que la tabla crezca si
 * nadie reintenta; con `--limit` se recorre en batches sin bloquear.
 */
Schedule::command('idempotency:prune')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Respaldo de ZapSign: el webhook avisa cuando un firmante actúa, pero si
 * no llega (o el gestor no es accesible desde internet) nadie se entera de
 * que el documento ya está firmado y el enlace de descarga caduca a la
 * hora. Cada diez minutos se despacha la sincronización de los documentos
 * a los que todavía no se les bajó el PDF firmado; el job solo descarga
 * cuando ZapSign dice que el documento está firmado del todo.
 */
Schedule::command('zapsign:sync')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();

/*
 * Respaldo de los medios de GLPI guardados en configuracion_adicional:
 * la tabla Meios de la ficha lee tipo+id desde ahí, así que equipos recién
 * asignados en GLPI no aparecerían hasta sincronizar. Cada diez minutos
 * se refrescan todas las cuentas (la ficha, además, sincroniza al gestor
 * que se está mirando en segundo plano al cargar).
 */
Schedule::command('glpi:sincronizar-medios')
    ->everyTenMinutes()
    ->withoutOverlapping()
    ->onOneServer();
