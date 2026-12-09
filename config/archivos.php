<?php

/*
|--------------------------------------------------------------------------
| Discos de archivos de negocio (STORAGE-01)
|--------------------------------------------------------------------------
|
| Orden de lectura de un archivo privado: disco "privado" configurado, después
| "historico" (disco local heredado) y al final "legado" (público). La escritura
| siempre va al disco "privado". No se cambia FILESYSTEM_DISK.
|
*/

return [

    // Fotografías y evidencias privadas (escritura y lectura preferente).
    'privado' => env('ARCHIVOS_PRIVADO_DISCO', 'local'),

    // Disco local heredado: archivos escritos antes de configurar el disco remoto.
    'historico' => 'local',

    // Evidencias de herramientas (fotos y video).
    'medios' => env('ARCHIVOS_MEDIOS_DISCO', 'local'),

    // Logotipo del taller. Por defecto sigue en el disco público (compatibilidad).
    'logo' => env('ARCHIVOS_LOGO_DISCO', 'public'),

    // Disco público histórico: solo lectura de archivos legados.
    'legado' => 'public',

    // Presupuesto de imágenes embebidas en un mismo PDF (longitud del data URI acumulado).
    'pdf_acumulado_max' => 16 * 1024 * 1024,

];
