<?php

return [
    'max_zip_bytes' => (int) env('INGRESOS_MAX_ZIP_BYTES', 20 * 1024 * 1024),
    'max_archivos' => (int) env('INGRESOS_MAX_ARCHIVOS', 50),
    'max_bytes_descomprimidos' => (int) env('INGRESOS_MAX_BYTES_DESCOMPRIMIDOS', 100 * 1024 * 1024),
    'extensiones_permitidas' => ['pdf', 'jpg', 'jpeg', 'png'],
];
