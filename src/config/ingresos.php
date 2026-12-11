<?php

return [
    // Tope del ZIP que se sube por POST /api/ingresos. Al subirlo a 100 MB hay
    // que acompañarlo en nginx (client_max_body_size) y en PHP
    // (upload_max_filesize/post_max_size), o la petición muere antes de llegar
    // a la validación.
    'max_zip_bytes' => (int) env('INGRESOS_MAX_ZIP_BYTES', 100 * 1024 * 1024),
    'max_archivos' => (int) env('INGRESOS_MAX_ARCHIVOS', 50),
    // El ZIP va comprimido: 100 MB de entrada pueden ser bastante más al
    // descomprimir. Se deja margen para no rechazar un ZIP válido por este
    // límite, sin abrir la puerta a un zip bomb sin control.
    'max_bytes_descomprimidos' => (int) env('INGRESOS_MAX_BYTES_DESCOMPRIMIDOS', 300 * 1024 * 1024),
    'extensiones_permitidas' => ['pdf', 'jpg', 'jpeg', 'png'],
];
