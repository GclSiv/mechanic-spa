<?php

/*
| Proceso hijo para QuoteConcurrencyMysqlTest (QA-COT-02C).
| Cada worker carga su modelo ANTES de la barrera (modelo desactualizado), señala que está listo y
| espera a que el test libere la barrera para ejecutar la acción al mismo tiempo que los demás.
| Solo se ejecuta contra mechanic_spa_test; aborta en cualquier otro caso.
|
| Formato de argv: worker.php <accion> <barrera> <listo> [argumentos de la acción...]
|   cerrar_retener: <orderId> <liberar> <bloqueado>
|     - <bloqueado>: se crea cuando el cierre ya tiene el bloqueo de la orden dentro de la transacción.
|     - <liberar>: el cierre espera a que este archivo exista; si no aparece, hace rollback y falla.
*/

use App\Actions\Quotes\CreateQuoteAction;
use App\Http\Controllers\QuoteController;
use App\Models\Quote;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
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

// Validación de argumentos ANTES de señalar listo: un worker mal invocado termina de inmediato con diagnóstico.
if ($accion === 'cerrar_retener' && count($args) < 3) {
    fwrite(STDERR, 'cerrar_retener requiere 3 argumentos (orderId, liberar, bloqueado); recibidos: '.count($args).".\n");
    exit(2);
}

// Argumentos: approve [quoteId, nombre] | reject [quoteId] | send [orderId, quoteId]
//             destroy [orderId, quoteId] | create [orderId] | cerrar_retener [orderId, liberar, bloqueado]
$orderId = in_array($accion, ['send', 'destroy', 'create', 'crear_independiente', 'cerrar_retener'], true) ? (int) $args[0] : null;
$quoteId = match ($accion) {
    'send', 'destroy' => (int) $args[1],
    'create', 'crear_independiente', 'cerrar_retener' => null,
    default => (int) $args[0],
};

// Carga previa (modelo desactualizado respecto al estado que tendrá tras el bloqueo).
$order = $orderId ? RepairOrder::find($orderId) : null;
$quote = $quoteId ? Quote::find($quoteId) : null;
// COT-QA-FINAL-FIX03: publica el CONNECTION_ID del worker; el test lo compara con performance_schema.threads.PROCESSLIST_ID.
// COT-QA-FINAL-FIX05-B: el temporal incluye el PID del worker; dos workers nunca escriben ni renombran el mismo fichero.
// Los fallos de escritura, rename o touch se detectan y abortan; ningún aviso de PHP se silencia con @.
$idConexion = (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
$pid = getmypid();
$temporalConexion = $listo.'.conn.'.$pid.'.tmp';
try {
    if (file_put_contents($temporalConexion, (string) $idConexion) === false) {
        throw new RuntimeException("no se pudo escribir {$temporalConexion}");
    }
    if (! rename($temporalConexion, $listo.'.conn')) {
        throw new RuntimeException("no se pudo renombrar {$temporalConexion}");
    }
    if (! touch($listo.'.'.$pid)) {
        throw new RuntimeException("no se pudo publicar la señal {$listo}.{$pid}");
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Worker sin preparación (acción '.$accion.', pid '.$pid.'): '.$e->getMessage()."\n");
    exit(5);
}

$limite = microtime(true) + 30;
while (! file_exists($barrera) && microtime(true) < $limite) {
    usleep(1000);
}

// COT-QA-FINAL-FIX05-C: sin barrera liberada no se ejecuta la operación comercial, ni aunque haya expirado la espera.
if (! file_exists($barrera)) {
    fwrite(STDERR, 'Worker abortado sin ejecutar la acción: la barrera no fue liberada en 30 s (acción '.$accion.', pid '.$pid.").\n");
    exit(6);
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
        case 'cerrar_retener':
            // El cambio de estado simula el cierre con el bloqueo real de la orden. No sustituye al controlador de entrega.
            $liberar = (string) $args[1];
            $bloqueado = (string) $args[2];
            DB::transaction(function () use ($orderId, $liberar, $bloqueado) {
                $orden = RepairOrder::whereKey($orderId)->lockForUpdate()->firstOrFail();
                $orden->forceFill(['status_id' => RepairOrderStatus::where('slug', 'entregado')->value('id')])->save();
                touch($bloqueado);

                $limiteLiberacion = microtime(true) + 30;
                while (! file_exists($liberar) && microtime(true) < $limiteLiberacion) {
                    usleep(5000);
                }

                // Sin señal de liberación: excepción -> rollback. Nunca se confirma el cierre en silencio.
                if (! file_exists($liberar)) {
                    throw new RuntimeException('El cierre agotó el tiempo de espera sin señal de liberación.');
                }
            });
            break;
        case 'crear_independiente':
            app(CreateQuoteAction::class)->execute($order, null, Quote::KIND_ADICIONAL, true, (string) \Illuminate\Support\Str::uuid());
            break;
    }
    echo json_encode(['ok' => true, 'accion' => $accion])."\n";
} catch (ValidationException) {
    echo json_encode(['ok' => false, 'accion' => $accion, 'error' => 'validacion'])."\n";
} catch (Throwable $e) {
    // COT-QA-FINAL-FIX05-R2: información estructurada del modelo ausente (getModel/getIds), sin depender del texto del mensaje.
    $salida = ['ok' => false, 'accion' => $accion, 'error' => 'excepcion', 'clase' => $e::class, 'mensaje' => $e->getMessage()];
    if ($e instanceof \Illuminate\Database\Eloquent\ModelNotFoundException) {
        $salida['modelo'] = $e->getModel();
        $salida['ids'] = array_values(array_map('strval', $e->getIds()));
    }
    echo json_encode($salida)."\n";
}
