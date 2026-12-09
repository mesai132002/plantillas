<?php

namespace App\Domains\Nomina\Services;

/**
 * Días a pagar en un periodo (2026-12-08; de «etapas 1-8», con decimales BCMath y sin valores escritos aquí).
 *
 * Solo recibe lo VALIDADO por un usuario autorizado (faltas y retardos de asistencia_diaria en «validado»/«cerrado», y días sin
 * goce de incidencias autorizadas): lo que el sistema marcó solo y nadie revisó no descuenta (decisión de Ivan, 2026-12-08).
 * $retardosPorFalta sale de parametros_sistema («asistencia.retardos_por_falta»); 0 = los retardos no se convierten en días.
 */
final class DiasPagadosCalculador
{
    public function calcular(int $diasPeriodo, int $faltas, int $retardos, string $diasSinGoce = '0', int $retardosPorFalta = 0): string
    {
        $porRetardos = $retardosPorFalta > 0 ? intdiv($retardos, $retardosPorFalta) : 0;
        $descuento = bcadd((string) ($faltas + $porRetardos), $diasSinGoce, 2);
        $dias = bcsub((string) $diasPeriodo, $descuento, 2);

        return bccomp($dias, '0', 2) < 0 ? '0.00' : $dias;
    }
}
