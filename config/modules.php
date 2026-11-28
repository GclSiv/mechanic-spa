<?php

/*
|--------------------------------------------------------------------------
| Módulos opcionales del sistema
|--------------------------------------------------------------------------
| El dueño activa o desactiva estos módulos por instalación desde /dueno/modulos.
| Un módulo apagado desaparece del menú y responde 404 si se escribe la ruta.
|
| El núcleo operativo siempre está disponible y NO aparece aquí: recepción,
| órdenes, cotizaciones, Kanban, clientes, vehículos, refacciones, herramientas,
| personal, citas, configuración y finanzas (caja, pagos, cobranza y A2).
| Finanzas dejó de ser un módulo: apagarlo no bloqueaba pagos ni saldos.
*/

return [
    'reportes' => [
        'label'       => 'Reportes',
        'description' => 'Reporte de ingresos en pantalla y en PDF, y productividad por mecánico.',
        'default'     => true,
    ],
    'importar_clientes' => [
        'label'       => 'Importación de clientes',
        'description' => 'Carga masiva de clientes desde un archivo CSV.',
        'default'     => true,
    ],
];
