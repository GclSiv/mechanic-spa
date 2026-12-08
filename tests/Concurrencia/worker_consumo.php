<?php

/*
| Proceso hijo para ConsumoConcurrenciaMysqlTest (COT-03F/G).
| Carga la orden y el concepto ANTES de la barrera (estado desactualizado), espera la barrera y ejecuta la operación.
| Solo se ejecuta contra mechanic_spa_test; aborta en cualquier otro caso.
|
| Argumentos: consumir|devolver <barrera> <listo> <orderId> <itemId> <cantidad> <clave> <userId> [motivo]
*/

use App\Actions\RepairOrders\ConsumoRefaccionAction;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$conexion = DB::connection();
if ($conexion->getDriverName() !== 'mysql' || $conexion->getDatabaseName() !== 'mechanic_spa_test') {
    fwrite(STDERR, "Worker abortado: solo se permite mechanic_spa_test.\n");
    exit(3);
}

[, $accion, $barrera, $listo, $orderId, $itemId, $cantidad, $clave, $userId] = $argv;
$motivo = $argv[9] ?? 'Devolución de prueba';

$orden = RepairOrder::find((int) $orderId);
$item = RepairOrderItem::find((int) $itemId);
touch($listo.'.'.getmypid());

$limite = microtime(true) + 30;
while (! file_exists($barrera) && microtime(true) < $limite) {
    usleep(1000);
}

try {
    $servicio = app(ConsumoRefaccionAction::class);
    if ($accion === 'consumir') {
        $servicio->consumir($orden, $item, (int) $cantidad, (int) $userId, $clave);
    } else {
        $servicio->devolver($orden, $item, (int) $cantidad, (int) $userId, $clave, $motivo);
    }
    echo json_encode(['ok' => true, 'accion' => $accion])."\n";
} catch (ValidationException $e) {
    echo json_encode(['ok' => false, 'error' => 'validacion', 'campos' => array_keys($e->errors())])."\n";
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => 'excepcion', 'clase' => $e::class])."\n";
}
