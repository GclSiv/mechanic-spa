<?php

/*
| Proceso hijo para QuoteConcurrencyMysqlTest (QA-COT-02C).
| Cada worker carga su modelo ANTES de la barrera (modelo desactualizado), señala que está listo y
| espera a que el test libere la barrera para ejecutar la acción al mismo tiempo que los demás.
| Solo se ejecuta contra mechanic_spa_test; aborta en cualquier otro caso.
*/

use App\Actions\Quotes\CreateQuoteAction;
use App\Http\Controllers\QuoteController;
use App\Models\Quote;
use App\Models\RepairOrder;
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

[, $accion, $barrera, $listo] = $argv;
$args = array_slice($argv, 4);

// Argumentos: approve [quoteId, nombre] | reject [quoteId] | send [orderId, quoteId]
//             destroy [orderId, quoteId] | create [orderId]
$orderId = in_array($accion, ['send', 'destroy', 'create'], true) ? (int) $args[0] : null;
$quoteId = match ($accion) {
    'send', 'destroy' => (int) $args[1],
    'create' => null,
    default => (int) $args[0],
};

// Carga previa (modelo desactualizado respecto al estado que tendrá tras el bloqueo).
$order = $orderId ? RepairOrder::find($orderId) : null;
$quote = $quoteId ? Quote::find($quoteId) : null;
touch($listo.'.'.getmypid());

$limite = microtime(true) + 30;
while (! file_exists($barrera) && microtime(true) < $limite) {
    usleep(1000);
}

try {
    switch ($accion) {
        case 'approve':
            $quote->approve('presencial', (string) $args[1]);
            break;
        case 'reject':
            $quote->reject('motivo de prueba');
            break;
        case 'send':
            app(QuoteController::class)->send($order, $quote);
            break;
        case 'destroy':
            app(QuoteController::class)->destroy($order, $quote);
            break;
        case 'create':
            app(CreateQuoteAction::class)->execute($order);
            break;
    }
    echo json_encode(['ok' => true, 'accion' => $accion])."\n";
} catch (ValidationException) {
    echo json_encode(['ok' => false, 'error' => 'validacion'])."\n";
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => 'excepcion', 'clase' => $e::class])."\n";
}
