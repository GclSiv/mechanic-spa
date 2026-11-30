<?php

/*
|--------------------------------------------------------------------------
| Guarda de aislamiento para phpunit.mysql.xml (DEPLOY-01 · Fase 1)
|--------------------------------------------------------------------------
| Se ejecuta ANTES de cargar la aplicación, de cualquier prueba y de RefreshDatabase.
| RefreshDatabase en MySQL ejecuta migrate:fresh (destruye tablas), así que la comprobación
| no puede ir después: si algo no cuadra, el proceso termina sin tocar ninguna base.
*/

require __DIR__.'/../vendor/autoload.php';

$leer = static function (string $clave): ?string {
    if (array_key_exists($clave, $_SERVER)) {
        return (string) $_SERVER[$clave];
    }
    if (array_key_exists($clave, $_ENV)) {
        return (string) $_ENV[$clave];
    }
    $valor = getenv($clave);

    return $valor === false ? null : (string) $valor;
};

$errores = [];

foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => 'mechanic_spa_test', 'DB_HOST' => '127.0.0.1'] as $clave => $esperado) {
    if ($leer($clave) !== $esperado) {
        $errores[] = "{$clave} debe ser '{$esperado}' (valor actual: ".($leer($clave) ?? 'sin definir').').';
    }
}

if (($leer('DB_URL') ?? '') !== '') {
    $errores[] = 'DB_URL debe estar vacío: anularía DB_DATABASE y DB_HOST.';
}

if (file_exists(__DIR__.'/../bootstrap/cache/config.php')) {
    $errores[] = 'Hay configuración cacheada (bootstrap/cache/config.php): ignoraría estas variables. Ejecute php artisan config:clear.';
}

if ($errores !== []) {
    fwrite(STDERR, "\nPRUEBAS MYSQL ABORTADAS (no se ha tocado ninguna base de datos):\n");
    foreach ($errores as $error) {
        fwrite(STDERR, " - {$error}\n");
    }
    fwrite(STDERR, "\n");
    exit(1);
}
