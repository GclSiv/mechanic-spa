<?php

return [
    // Calendario del taller (cortes de día y mes, fechas de negocio).
    // Laravel/PHP y la conexión MySQL siguen en UTC; esta zona solo define límites de periodo.
    'timezone' => env('BUSINESS_TIMEZONE', 'America/Mexico_City'),
];
