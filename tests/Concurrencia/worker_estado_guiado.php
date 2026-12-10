<?php

/*
| Proceso hijo para FlujoGuiadoConcurrenciaMysqlTest (FLUJO-01B-R1).
| Carga la orden ANTES de la barrera (vista desactualizada), espera la barrera y ejecuta la misma acción de
| controlador que usa el endpoint de estado con una petición guiada. Solo opera contra mechanic_spa_test.
|
| Argumentos: <barrera> <listo> <orderId> <nuevoStatusId> <desdeStatusId> <userId>
*/

use App\Actions\RepairOrders\SugerenciaFlujoAction;
use App\Actions\RepairOrders\EstadoFinancieroAction;
use App\Http\Controllers\RepairOrderController;
use App\Models\RepairOrder;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$conexion = DB::connection();
if ($conexion->getDriverName() !== 'mysql' || $conexion->getDatabaseName() !== 'mechanic_spa_test') {
    fwrite(STDERR, "Worker abortado: solo se permite mechanic_spa_test.\n");
    exit(3);
}

[, $barrera, $listo, $orderId, $nuevoId, $desdeId, $userId] = $argv;

$orden = RepairOrder::find((int) $orderId);
$usuario = User::find((int) $userId);
touch($listo.'.'.getmypid());

$limite = microtime(true) + 30;
while (! file_exists($barrera) && microtime(true) < $limite) {
    usleep(1000);
}

$request = Request::create('/repair-orders/'.$orderId.'/status', 'PATCH', [
    'status_id' => (int) $nuevoId,
    'desde_status_id' => (int) $desdeId,
    'guiada' => true,
]);
$request->setUserResolver(fn () => $usuario);

try {
    $respuesta = app(RepairOrderController::class)->updateStatus(
        $request,
        $orden,
        app(EstadoFinancieroAction::class),
        app(SugerenciaFlujoAction::class),
    );

    // Éxito: redirección a la propia orden. Rechazo: back() a una URL distinta.
    $cambio = $respuesta instanceof RedirectResponse
        && str_ends_with((string) parse_url($respuesta->getTargetUrl(), PHP_URL_PATH), '/repair-orders/'.$orderId);

    echo json_encode(['ok' => true, 'cambio' => $cambio])."\n";
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e::class, 'mensaje' => $e->getMessage()])."\n";
}
