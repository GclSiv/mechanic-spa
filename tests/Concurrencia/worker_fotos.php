<?php

/*
| Proceso hijo para RecepcionFotosConcurrenciaMysqlTest (REC-FOTO-01-R1).
| Carga la recepción ANTES de la barrera (lectura potencialmente obsoleta), espera la barrera y ejecuta la
| acción real de incorporación. Solo se ejecuta contra mechanic_spa_test; aborta en cualquier otro caso.
|
| Argumentos: <barrera> <listo> <recepcionId> <userId> <archivoTemporal> <nombreOriginal>
*/

use App\Actions\Recepciones\AgregarFotosRecepcionAction;
use App\Models\Recepcion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$conexion = DB::connection();
if ($conexion->getDriverName() !== 'mysql' || $conexion->getDatabaseName() !== 'mechanic_spa_test') {
    fwrite(STDERR, "Worker abortado: solo se permite mechanic_spa_test.\n");
    exit(3);
}

[, $barrera, $listo, $recepcionId, $userId, $archivo, $nombre] = $argv;

$recepcion = Recepcion::find((int) $recepcionId);
$usuario = User::find((int) $userId);
$foto = new UploadedFile($archivo, $nombre, null, null, true);
touch($listo.'.'.getmypid());

$limite = microtime(true) + 30;
while (! file_exists($barrera) && microtime(true) < $limite) {
    usleep(1000);
}

try {
    $rutas = app(AgregarFotosRecepcionAction::class)->execute($recepcion, [$foto], $usuario);
    echo json_encode(['ok' => true, 'rutas' => $rutas])."\n";
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'clase' => $e::class, 'mensaje' => $e->getMessage()])."\n";
}
