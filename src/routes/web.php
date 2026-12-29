<?php

use App\Http\Controllers\CartorialDocumentoController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\GestorUserController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProvisioningOperationController;
use App\Http\Controllers\SubsystemController;
use App\Http\Controllers\TermoController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserSubsystemAccountController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
})->name('home');

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('verified')->name('dashboard');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Rutas protegidas del Gestor de Usuarios
    Route::resource('users', UserController::class);

    Route::get('gestor-users/lookup-cpf', [GestorUserController::class, 'lookupByCpf'])
        ->name('gestor-users.lookup-cpf');

    Route::post(
        'gestor-users/{gestorUser}/suspend',
        [GestorUserController::class, 'suspend']
    )->name('gestor-users.suspend');

    Route::post(
        'gestor-users/{gestorUser}/suspend-manager',
        [GestorUserController::class, 'suspendManager']
    )->name('gestor-users.suspend-manager');

    Route::post(
        'gestor-users/{gestorUser}/reactivate-manager',
        [GestorUserController::class, 'reactivateManager']
    )->name('gestor-users.reactivate-manager');

    Route::post(
        'gestor-users/{gestorUser}/reset-password',
        [GestorUserController::class, 'resetPassword']
    )->name('gestor-users.reset-password');

    Route::post(
        'gestor-users/{gestorUser}/offboard',
        [GestorUserController::class, 'offboard']
    )->name('gestor-users.offboard');

    Route::post(
        'gestor-users/{gestorUser}/reactivate',
        [GestorUserController::class, 'reactivate']
    )->name('gestor-users.reactivate');

    Route::post(
        'gestor-users/{gestorUser}/sync-subsystems',
        [GestorUserController::class, 'syncSubsystems']
    )->name('gestor-users.sync-subsystems');

    // Consulta el estado de una operación para el polling del panel (Fase
    // 3.2). Va dentro de {gestorUser} a propósito: comprobar que la operación
    // es de ese usuario es una condición de la ruta, no algo que se pueda
    // dejar para el controlador.
    Route::get(
        'gestor-users/{gestorUser}/operaciones/{operacion}',
        [GestorUserController::class, 'operacion']
    )->name('gestor-users.operaciones.show');

    // Reintenta una cuenta que falló (Sprint 1.2). El alcance por usuario es
    // la misma condición de ruta que en el polling, y por el mismo motivo: que
    // la fila sea de una operación de esta persona no es algo que pueda
    // comprobar el controlador con datos fiables si no viene en la URL.
    Route::post(
        'gestor-users/{gestorUser}/operaciones/{operacion}/cuentas/{cuenta}/retry',
        [GestorUserController::class, 'reintentar']
    )->name('gestor-users.operaciones.retry');

    // Los medios de GLPI todavía sin asignar, para el selector (Select2)
    // del modal de atribución de la card de medios.
    Route::get(
        'gestor-users/{gestorUser}/medios/disponibles',
        [GestorUserController::class, 'mediosDisponibles']
    )->name('gestor-users.medios.disponibles');

    // El detalle de un medio del gestor, en el inventario de GLPI. Va dentro de
    // {gestorUser} por la misma razón que el polling: que el medio sea de esta
    // persona es una condición de la ruta, no algo que el controlador pueda
    // comprobar con datos fiables si no viene en la URL.
    Route::get(
        'gestor-users/{gestorUser}/medios/{tipo}/{id}',
        [GestorUserController::class, 'medio']
    )->name('gestor-users.medios.show');

    // Un adjunto (foto o documento) del medio en GLPI, servido en línea
    // para las miniaturas del modal y para abrirlo en una pestaña nueva.
    Route::get(
        'gestor-users/{gestorUser}/medios/{tipo}/{id}/documentos/{documento}',
        [GestorUserController::class, 'documentoMedio']
    )->whereNumber('documento')->name('gestor-users.medios.documento');

    // Subida de fotos al medio como documentos de GLPI, desde el modal del
    // medio cuando todavía no tiene adjuntos.
    Route::post(
        'gestor-users/{gestorUser}/medios/{tipo}/{id}/documentos',
        [GestorUserController::class, 'subirDocumentosMedio']
    )->name('gestor-users.medios.documentos.store');

    // Atribución de un medio al usuario en GLPI (`users_id`), desde el
    // botón «+» de la card de medios.
    Route::post(
        'gestor-users/{gestorUser}/medios/{tipo}/{id}/asignar',
        [GestorUserController::class, 'asignarMedio']
    )->name('gestor-users.medios.asignar');

    // Estado documental del medio para poder desasignarlo (¿debe una
    // devolução?) y la propia desasignación en GLPI.
    Route::get(
        'gestor-users/{gestorUser}/medios/{tipo}/{id}/estado-entrega',
        [GestorUserController::class, 'estadoEntregaMedio']
    )->name('gestor-users.medios.estado-entrega');

    Route::post(
        'gestor-users/{gestorUser}/medios/{tipo}/{id}/desasignar',
        [GestorUserController::class, 'desasignarMedio']
    )->name('gestor-users.medios.desasignar');

    // Sincronización en segundo plano de los medios de este gestor con
    // GLPI al cargar la ficha: guarda tipo+id en configuracion_adicional
    // y devuelve la tabla ya actualizada para repintarla sin recargar.
    Route::post(
        'gestor-users/{gestorUser}/medios/sincronizar',
        [GestorUserController::class, 'sincronizarMedios']
    )->name('gestor-users.medios.sincronizar');

    // Los documentos del cartorial del gestor en Adagio. Van dentro de
    // {gestorUser} por la misma razón que los medios: el cartorial es de esta
    // persona. Se piden bajo demanda al activar la pestaña Cartorial, porque
    // viven en Adagio y la ficha no debe depender de ese sistema para abrirse.
    Route::get(
        'gestor-users/{gestorUser}/cartorial-documentos',
        [GestorUserController::class, 'cartorialDocumentos']
    )->name('gestor-users.cartorial-documentos');

    // La ficha del cartorial en Adagio, bajo demanda al activar la pestaña:
    // es la consulta externa lenta de la ficha y no debe pagarse en cada
    // carga de página.
    Route::get(
        'gestor-users/{gestorUser}/cartorial-ficha',
        [GestorUserController::class, 'cartorialFicha']
    )->name('gestor-users.cartorial-ficha');

    // Subida manual de un documento al cartorial: el archivo se encola con
    // el mismo mecanismo que los ingresos y el estado del envío se ve en
    // la pestaña Cartorial. Actualizar un documento es enviar otro del
    // mismo tipo (Adagio lo reemplaza). El reintento es el del registro
    // local que quedó en error.
    Route::post(
        'gestor-users/{gestorUser}/cartorial-documentos',
        [CartorialDocumentoController::class, 'store']
    )->name('gestor-users.cartorial-documentos.store');

    Route::post(
        'gestor-users/{gestorUser}/cartorial-documentos/{documento}/reintentar',
        [CartorialDocumentoController::class, 'reintentar']
    )->whereNumber('documento')->name('gestor-users.cartorial-documentos.reintentar');

    // Termos de responsabilidad. Van dentro de {gestorUser} por la misma razón
    // que los medios: el documento pertenece a una persona, y la ruta lo dice.
    Route::prefix('gestor-users/{gestorUser}/termos')
        ->name('gestor-users.termos.')
        ->group(function () {
            Route::get('formulario/{tipo}/{id}', [TermoController::class, 'formulario'])
                ->name('formulario');

            Route::post('/', [TermoController::class, 'store'])->name('store');

            Route::get('{termo}/pdf', [TermoController::class, 'pdfGenerado'])
                ->whereNumber('termo')
                ->name('pdf');

            Route::post('{termo}/enviado', [TermoController::class, 'marcarEnviado'])
                ->whereNumber('termo')
                ->name('enviado');

            Route::post('{termo}/firmado', [TermoController::class, 'subirFirmado'])
                ->whereNumber('termo')
                ->name('firmado');

            Route::get('{termo}/firmado/pdf', [TermoController::class, 'pdfFirmado'])
                ->whereNumber('termo')
                ->name('firmado.pdf');

            Route::get('{termo}/cartorial/preview', [TermoController::class, 'envioCartorialPreview'])
                ->whereNumber('termo')
                ->name('cartorial.preview');

            Route::post('{termo}/cartorial', [TermoController::class, 'enviarCartorial'])
                ->whereNumber('termo')
                ->name('cartorial.store');

            Route::post('{termo}/anular', [TermoController::class, 'anular'])
                ->whereNumber('termo')
                ->name('anular');

            // Card de termos de entrega vinculados junto aos meios no GLPI:
            // se pede ao ativar a pestaña Termos (cruza GLPI/Adagio, sem
            // persistir nada, como a conferência das pendências).
            Route::get('entregas-vinculadas', [TermoController::class, 'entregasVinculadas'])
                ->name('entregas-vinculadas');

            Route::get('pendencias-devolucao', [TermoController::class, 'pendenciasDevolucao'])
                ->name('pendencias-devolucao');

            Route::get('pendencias-devolucao/historial', [TermoController::class, 'historialPendencias'])
                ->name('pendencias-devolucao.historial');

            Route::post('pendencias-devolucao/generar', [TermoController::class, 'generarPendenciasDevolucao'])
                ->name('pendencias-devolucao.generar');

            Route::post('pendencias-devolucao', [TermoController::class, 'adicionarPendenciaManual'])
                ->name('pendencias-devolucao.store');

            Route::post('pendencias-devolucao/revisar', [TermoController::class, 'revisarPendencia'])
                ->name('pendencias-devolucao.revisar');

            Route::post('pendencias-devolucao/{pendencia}/resolver', [TermoController::class, 'resolverPendencia'])
                ->name('pendencias-devolucao.resolver');

            Route::post('pendencias-devolucao/{pendencia}/eliminar', [TermoController::class, 'eliminarPendencia'])
                ->name('pendencias-devolucao.eliminar');
        });

    Route::resource('gestor-users', GestorUserController::class)
        ->parameters(['gestor-users' => 'gestorUser']);

    Route::post(
        'gestor-users/{gestorUser}/accounts/bulk',
        [UserSubsystemAccountController::class, 'storeMany']
    )->name('gestor-users.accounts.store-many');

    // Sin `show`: el controlador no tiene ese método ni hay vista para una
    // cuenta aislada (se trabaja desde la ficha, el índice y la edición).
    // La ruta que registraba el resource devolvía 500 al entrar.
    Route::resource('gestor-users.accounts', UserSubsystemAccountController::class)
        ->except(['show'])
        ->parameters([
            'gestor-users' => 'gestorUser',
            'accounts' => 'userSubsystemAccount',
        ]);

    Route::get('subsystems/{subsystem}/chatwoot/teams', [SubsystemController::class, 'chatwootTeams'])
        ->name('subsystems.chatwoot.teams');

    Route::post('subsystems/{subsystem}/test-connection', [SubsystemController::class, 'testConnection'])
        ->name('subsystems.test-connection');

    Route::post('subsystems/test-connections', [SubsystemController::class, 'testConnections'])
        ->name('subsystems.test-connections');

    Route::post('subsystems/{subsystem}/accounts/{userSubsystemAccount}/action', [SubsystemController::class, 'accountAction'])
        ->name('subsystems.accounts.action');

    Route::resource('subsystems', SubsystemController::class);
    Route::resource('operaciones', ProvisioningOperationController::class)->only(['index', 'show']);

});

require __DIR__.'/auth.php';
