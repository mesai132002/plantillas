<?php

namespace Tests\Unit;

use App\Domains\Nomina\Services\DiasPagadosCalculador;
use PHPUnit\Framework\TestCase;

/** Días pagados (2026-12-08). Solo recibe lo validado; los retardos cuentan solo si hay parámetro. Sin base de datos. */
class DiasPagadosCalculadorTest extends TestCase
{
    public function test_sin_incidencias_paga_el_periodo_completo(): void
    {
        $this->assertSame('15.00', (new DiasPagadosCalculador)->calcular(15, 0, 0));
    }

    public function test_faltas_retardos_y_dias_sin_goce_validados(): void
    {
        // 2 faltas + 7 retardos (cada 3 = 1 día → 2) + 1.5 días sin goce = 5.5
        $this->assertSame('9.50', (new DiasPagadosCalculador)->calcular(15, 2, 7, '1.50', 3));
    }

    public function test_sin_parametro_los_retardos_no_descuentan(): void
    {
        $this->assertSame('15.00', (new DiasPagadosCalculador)->calcular(15, 0, 9, '0', 0));
    }

    public function test_nunca_negativo(): void
    {
        $this->assertSame('0.00', (new DiasPagadosCalculador)->calcular(15, 20, 0));
    }
}
