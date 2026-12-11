# Análisis: suspensión de gestor y suspensión de cuentas

Revisión: 2026-12-09 · Rama `feature/i18n-pt-br`

Documento de contexto para futuras tareas sobre suspensión de gestores. Describe los
endpoints, la diferencia entre ellos y la cadena completa de código que ejecuta la
operación.

---

## 1. Endpoints implicados

| Método | Endpoint | Ability | Controlador |
|---|---|---|---|
| `POST` | `/api/usuarios/suspender` | `usuarios:suspender` | `Api\UserSuspensionController@store` |
| `POST` | `/api/usuarios/suspender-gestor` | `usuarios:suspender` | `Api\ManagerSuspensionController@suspend` |
| `POST` | `/api/usuarios/habilitar-gestor` | `usuarios:suspender` | `Api\ManagerSuspensionController@reactivate` |

Rutas: `src/routes/api.php:72`, `:79`, `:86`.

En la web existe el equivalente para la ficha del gestor:

| Método | Ruta | Controlador |
|---|---|---|
| `POST` | `gestor-users/{gestorUser}/suspend-manager` | `GestorUserController@suspendManager` |

Ruta: `src/routes/web.php:36` · Controlador: `src/app/Http/Controllers/GestorUserController.php:404`.

---

## 2. Diferencia entre `suspender` y `suspender-gestor`

Son dos niveles distintos:

### `/api/usuarios/suspender` — nivel cuenta/subsistema

- Identificación por `cpf` **o** `usuario`.
- Suspende las cuentas de los subsistemas indicados en `subsistemas`, o de todos
  si se omite.
- `motivo_suspension` obligatorio; `inicio_suspension` / `fin_suspension` opcionales.
- **No cambia** el estado del `GestorUser` (sigue `Activo`).
- Tipo de operación: `suspension`.
- Auditoría: `USUARIO_SUSPENDIDO`.
- Permite suspensión programada por cuenta (estado `pendiente` hasta la fecha).

Request: `src/app/Http/Requests/SuspendUserRequest.php`.

### `/api/usuarios/suspender-gestor` — nivel usuario/gestor

- Identificación solo por `cpf` (validado con `App\Rules\Cpf`).
- Suspende **todas** las cuentas activas del gestor.
- `motivo_suspension` obligatorio (mín. 5 caracteres); `fin_suspension` >= hoy.
- Exige que el gestor esté `Activo`.
- Guarda en la tabla pivote `gestor_user_suspension_accounts` qué cuentas se
  suspendieron por esta operación.
- Si todas las cuentas se deshabilitan correctamente, marca al gestor como
  `Suspendido`.
- Tipo de operación: `suspension_gestor`.
- Auditoría: `USUARIO_SUSPENDIDO_GESTOR`.
- Reactivación con `habilitar-gestor`: vuelve a `Activo` y reactiva **solo** las
  cuentas del snapshot.

Request: `src/app/Http/Requests/SuspendManagerUserApiRequest.php`.

### Resumen práctico

- `suspender` → revocar acceso a subsistemas concretos sin tocar el estado del usuario.
- `suspender-gestor` → suspender a la persona completa (vacaciones, licencia, etc.),
  con snapshot de cuentas y reactivación posterior controlada.

---

## 3. Flujo completo de `suspender-gestor`

```
routes/api.php:79
  └─ ManagerSuspensionController::suspend()
      └─ GestorUserSuspensionService::suspender()          ← núcleo de negocio
          ├─ valida estado Activo / sin suspensión previa incompleta
          ├─ snapshot de cuentas activas (pivote)
          └─ ProvisioningOperationService::describir()
              └─ crea provisioning_operations + provisioning_operation_accounts
                  └─ despachar()
                      └─ ProcessOperationAccount (job por cuenta)
                          └─ UserOffboardingService::suspenderCuentaPorGestor()
                              └─ Driver::disableUser() + confirmación + estado cuenta
                                  └─ registrarResultado()
                                      └─ aplicarEstadoDelUsuario()
                                          └─ GestorUser.estado = Suspendido
```

### 3.1 Entrada

`src/app/Http/Controllers/Api/ManagerSuspensionController.php:30`

```php
$gestorUser = GestorUser::query()->where('cpf', $payload['cpf'])->firstOrFail();
$operacion = $this->suspensionService->suspender(
    $gestorUser,
    $payload['motivo_suspension'],
    $payload['inicio_suspension'] ?? null,
    $payload['fin_suspension'] ?? null,
);
```

### 3.2 Núcleo de negocio

`src/app/Services/GestorUserSuspensionService.php:21`

- `suspender()` calcula si la suspensión es programada (`inicio` futuro).
- Dentro de una transacción:
  - Bloquea el gestor con `lockForUpdate()`.
  - Rechaza si no está `Activo`.
  - Rechaza si ya hay una suspensión previa incompleta
    (`cuentasSuspendidasPorGestor()->exists()`).
  - Reúne las cuentas en estado `Activo`.
  - Guarda el snapshot con `cuentasSuspendidasPorGestor()->sync(...)`.
  - Llama a `operations->describir(OperationType::SuspensionGestor, ...)`.
- Si **no** es programada, llama a `operations->despachar($operacion)` (línea 68).
- Registra auditoría `USUARIO_SUSPENDIDO_GESTOR` (línea 71).
- Relación del snapshot: `GestorUser::cuentasSuspendidasPorGestor()`
  (`src/app/Models/GestorUser.php:155`).
- Migración de la pivote:
  `src/database/migrations/2026_10_15_090000_add_manager_suspension_snapshot.php:16`.

### 3.3 Creación de la operación

`src/app/Services/ProvisioningOperationService.php:63` → `describir()`

- Crea la cabecera en `provisioning_operations` con tipo `suspension_gestor`.
- Crea una fila `pendiente` por cuenta en `provisioning_operation_accounts`.
- Parámetro `aplazarSinCuentas: true` permite dejar pendiente una operación
  programada aunque no haya cuentas.
- Si no hay cuentas y no es programada, cierra la operación y aplica el estado
  del usuario.

### 3.4 Despacho a cola

`src/app/Services/ProvisioningOperationService.php:229` → `despachar()`

```php
$operacion->forceFill(['estado' => OperationStatus::EnCurso])->save();

$operacion->cuentas()
    ->where('estado', OperationAccountStatus::Pendiente)
    ->orderBy('id')
    ->pluck('id')
    ->each(fn (int $filaId) => ProcessOperationAccount::dispatch($filaId)->onQueue(self::COLA));
```

### 3.5 Ejecución por cuenta

`src/app/Jobs/ProcessOperationAccount.php:112`

```php
OperationType::SuspensionGestor => $this->sobreLaCuentaDeGestor(
    $fila,
    fn (UserSubsystemAccount $cuenta) => $offboarding->suspenderCuentaPorGestor($cuenta),
),
```

`sobreLaCuentaDeGestor()` (línea 184) trata una cuenta ya eliminada como éxito
(no bloquea la transición del gestor).

`src/app/Services/UserOffboardingService.php:164` → `suspenderCuentaPorGestor()`

- Si la cuenta ya no está activa, no hace nada.
- Resuelve el driver del subsistema.
- Ejecuta `disableUser($cuenta)`.
- Confirma el estado remoto (`deshabilitado`/`suspendido`).
- Actualiza la cuenta a `SubsystemAccountStatus::Deshabilitado`.

### 3.6 Cierre y cambio de estado del gestor

`ProvisioningOperationService::registrarResultado()` (`:295`) cierra la operación
y, si no hubo errores, llama a `aplicarEstadoDelUsuario()` (`:358`):

```php
OperationType::SuspensionGestor => $usuario->update([
    'estado' => GestorUserStatus::Suspendido,
    'suspendido_at' => now(),
    'motivo_suspension_gestor' => $operacion->payload['motivo_suspension_gestor'] ?? null,
    'fin_suspension_gestor' => $operacion->payload['fin_suspension_gestor'] ?? null,
]),
```

Punto importante: el gestor **solo** pasa a `Suspendido` cuando todas las cuentas
se deshabilitaron sin error. Si alguna falla, sigue `Activo` y la operación queda
con error para reintentar.

### 3.7 Suspensión programada

Si `inicio_suspension` es futura:

- `GestorUserSuspensionService` no despacha la operación.
- El scheduler ejecuta `src/app/Console/Commands/ApplyPendingManagerSuspensionsCommand.php:19`.
- Ese comando llama a `ProvisioningOperationService::despacharSuspensionGestorProgramada()`
  (`:123`), que valida con lock, comprueba la fecha y encola las cuentas pendientes.

### 3.8 Reactivación

- API: `ManagerSuspensionController::reactivate()` (`:48`) → `GestorUserReactivationService::reactivar()`
  (`src/app/Services/GestorUserReactivationService.php:76`).
- Tipo de operación: `reactivacion_gestor`.
- Al completarse, `aplicarEstadoDelUsuario()` llama a `reactivarGestor()`:
  - Vuelve a `GestorUserStatus::Activo`.
  - Limpia `suspendido_at`, `motivo_suspension_gestor`, `fin_suspension_gestor`.
  - Hace `detach()` del snapshot de cuentas suspendidas por el gestor.

---

## 4. Archivos clave

| Archivo | Rol |
|---|---|
| `src/routes/api.php:79` | Ruta `POST /api/usuarios/suspender-gestor` |
| `src/routes/web.php:36` | Ruta web `suspend-manager` |
| `src/app/Http/Controllers/Api/ManagerSuspensionController.php:30` | Entrada API |
| `src/app/Http/Controllers/GestorUserController.php:404` | Entrada web |
| `src/app/Http/Requests/SuspendManagerUserApiRequest.php` | Validación API |
| `src/app/Services/GestorUserSuspensionService.php:21` | Núcleo de negocio |
| `src/app/Services/ProvisioningOperationService.php:63` | Creación de operación |
| `src/app/Services/ProvisioningOperationService.php:229` | Despacho a cola |
| `src/app/Jobs/ProcessOperationAccount.php:112` | Ejecución por cuenta |
| `src/app/Services/UserOffboardingService.php:164` | Deshabilitación real en subsistema |
| `src/app/Services/ProvisioningOperationService.php:358` | Cambio de estado del gestor |
| `src/app/Console/Commands/ApplyPendingManagerSuspensionsCommand.php:19` | Suspensión programada |
| `src/app/Enums/OperationType.php:17` | Tipo `suspension_gestor` |
| `src/app/Models/GestorUser.php:155` | Relación del snapshot |
| `src/database/migrations/2026_10_15_090000_add_manager_suspension_snapshot.php:16` | Tabla pivote |

---

## 5. Notas para futuras tareas

- No confundir `suspension` (cuentas) con `suspension_gestor` (usuario completo).
- El estado del gestor se aplica al final, no al crear la operación.
- La tabla pivote es la fuente de verdad para saber qué cuentas reactivar.
- Una suspensión programada no toca subsistemas hasta la fecha de inicio.
- `habilitar-gestor` solo reactiva lo que estaba en el snapshot; otras cuentas
  deshabilitadas por otros motivos no se tocan.
- Ambas rutas son idempotentes vía `Idempotency-Key`.
