<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Calendario de negocio del taller. Laravel y MySQL siguen en UTC; esta clase convierte
 * días y meses de negocio en intervalos UTC semiabiertos [inicio, fin).
 */
final class PeriodoNegocio
{
    public static function zona(): string
    {
        return (string) config('business.timezone', 'America/Mexico_City');
    }

    /** Fecha de calendario de negocio de hoy (Y-m-d). */
    public static function hoy(): string
    {
        return Carbon::now(self::zona())->toDateString();
    }

    /** Fecha de negocio dentro de N días (Y-m-d). */
    public static function hoyMas(int $dias): string
    {
        return Carbon::now(self::zona())->addDays($dias)->toDateString();
    }

    /** Intervalo UTC [inicio, fin) de un día de negocio. */
    public static function diaUtc(string $fecha): array
    {
        $inicio = Carbon::createFromFormat('!Y-m-d', $fecha, self::zona())->startOfDay();

        return [$inicio->copy()->utc(), $inicio->copy()->addDay()->utc()];
    }

    /** Intervalo UTC [inicio de desde, inicio del día siguiente a hasta). */
    public static function rangoUtc(string $desde, string $hasta): array
    {
        [$inicio] = self::diaUtc($desde);
        [, $fin] = self::diaUtc($hasta);

        return [$inicio, $fin];
    }

    /** Intervalo UTC [inicio, fin) de un mes de negocio. */
    public static function mesUtc(int $mes, int $anio): array
    {
        $desde = sprintf('%04d-%02d-01', $anio, $mes);
        $hasta = Carbon::createFromFormat('!Y-m-d', $desde, self::zona())->endOfMonth()->toDateString();

        return self::rangoUtc($desde, $hasta);
    }
}
