<?php

/*
| Proceso hijo para ValidacionConcurrenciaMysqlTest (COT-03FGH-QA03).
| Carga orden y concepto ANTES de la barrera (estado desactualizado), espera la barrera y ejecuta la validación.
| Solo se ejecuta contra mechanic_spa_test; aborta en cualquier otro caso.
|
| Argumentos: <barrera> <listo> <orderId> <itemId> <userId>
*/

use App\Actions\Comisiones\ValidarTrabajoAction;
use App\Models\RepairOrder;
use App\Models\RepairOrderItem;
use App\Models\User;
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

[, $barrera, $listo, $orderId, $itemId, $userId] = $argv;

$orden = RepairOrder::find((int) $orderId);
$item = RepairOrderItem::find((int) $itemId);
$usuario = User::find((int) $userId);
touch($listo.'.'.getmypid());

$limite = microtime(true) + 30;
while (! file_exists($barrera) && microtime(true) < $limite) {
    usleep(1000);
}

try {
    $resultado = app(ValidarTrabajoAction::class)->ejecutar($orden, $item, $usuario);
    echo json_encode(['ok' => true, 'estado' => $resultado->commission_state, 'validado' => $resultado->commission_validated_at !== null])."\n";
} catch (ValidationException $e) {
    echo json_encode(['ok' => false, 'error' => 'validacion', 'campos' => array_keys($e->errors())])."\n";
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => 'excepcion', 'clase' => $e::class])."\n";
}
