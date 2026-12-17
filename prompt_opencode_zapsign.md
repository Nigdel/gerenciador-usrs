# Tarea: integrar ZapSign en gestor-users (Laravel)

Portar a PHP/Laravel un script Python que ya funciona contra el sandbox de ZapSign, y añadir la descarga automática del PDF cuando TODOS los firmantes hayan firmado. El código Laravel está en `src/` y corre en Docker (servicio `app`).

## Antes de escribir código
1. Revisa la estructura del proyecto (rutas, autenticación de la API, servicios, config, migraciones, colas, scheduler, tests) y sigue sus convenciones e idioma.
2. ZapSign no es un subsistema de usuarios: NO lo metas en `app/Services/Subsystems` ni implementes la interfaz de esos subsistemas. Usa `app/Services/ZapSign/`.
3. Muéstrame un plan corto y espera mi confirmación.

## Configuración
`.env` (añadir las claves vacías a `.env.example`; nunca escribir ni registrar en logs el token):

    ZAPSIGN_ENV=sandbox
    ZAPSIGN_TOKEN=
    ZAPSIGN_WEBHOOK_SECRET=

En `config/services.php`, la URL base según el entorno:
- sandbox: `https://sandbox.api.zapsign.com.br/api/v1`
- prod: `https://api.zapsign.com.br/api/v1`

## Comportamiento del script original a reproducir
- Auth: `Authorization: Bearer <token>`, JSON, timeout 30 s.
- Crear: `POST /docs/` con
  `{"name": "...(máx 255)", "base64_pdf": "...", "lang": "es", "signers": [{"name": "...", "email": "...", "send_automatic_email": true}]}`
- Validar el PDF: extensión .pdf, cabecera `%PDF-`, máximo 10 MB.
- Detalle: `GET /docs/{token}/`
- Listar: `GET /docs/?page=1&deleted=false&sort_order=desc`
- Los errores HTTP y de conexión deben devolverse con un mensaje claro.

## Qué construir
1. `ZapSignService` (cliente `Http` de Laravel): `createDocument(path, name, signers[])`, `getDocument(token)`, `listDocuments(page)`. Admite uno o varios firmantes.
2. Migración y modelo `ZapSignDocument`: token (único), nombre, entorno, status, signers (json), signed_path, signed_at, downloaded_at, timestamps.
3. Endpoints protegidos con la autenticación actual del gestor:
   - enviar a firmar (multipart: pdf + signers[] con name y email)
   - consultar estado
   - descargar el PDF firmado ya guardado
4. Job `SyncZapSignDocument(token)`, idempotente:
   - consulta el detalle y actualiza estado y firmantes
   - solo si el `status` del DOCUMENTO es `signed` (no basta con que haya firmado uno) y `signed_file` no es null, descarga de inmediato el PDF (el enlace caduca en unos 60 min) a un disco privado
   - si `signed_file` aún es null, reintentar más tarde
   - no volver a descargar si ya existe
5. Webhook `POST /api/webhooks/zapsign/{secret}` (sin sesión ni CSRF):
   - validar el secreto
   - tomar del payload solo el token del documento, ignorar tokens desconocidos, despachar el job y responder 200
   - no confiar en el estado ni en las URLs del payload; el job vuelve a consultar la API
6. Respaldo por si el webhook no llega (o el gestor no es accesible desde internet): comando `zapsign:sync` programado cada 10 minutos para los documentos pendientes. Indícame cómo dejar el scheduler y el worker de colas corriendo en Docker.

## Pruebas
Con `Http::fake()`, sin llamar a la API real: creación; validación del PDF; firma parcial (no descarga); firma completa (descarga una sola vez); webhook con secreto incorrecto.

## Al terminar
Dame los pasos para probar en sandbox y para registrar la URL del webhook en ZapSign (consulta https://docs.zapsign.com.br/).