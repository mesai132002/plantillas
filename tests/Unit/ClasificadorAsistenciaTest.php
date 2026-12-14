<?php

namespace Tests\Unit;

use App\Domains\Asistencia\Services\ClasificadorAsistencia;
use PHPUnit\Framework\TestCase;

/** Clasificador (2026-12-08): las 5 pruebas de «etapas 1-8» (eran Pest) + la B + tolerancia del horario. Sin base de datos. */
class ClasificadorAsistenciaTest extends TestCase
{
    private function c(int $tolerancia = 10, int $limite = 30): ClasificadorAsistencia
    {
        return new ClasificadorAsistencia($tolerancia, $limite);
    }

    public function test_asistencia_dentro_de_la_tolerancia(): void
    {
        $this->assertSame(['A', 0], $this->c()->clasificar('09:00', ['09:05', '16:00'], false, false));
    }

    public function test_retardo_con_sus_minutos(): void
    {
        $this->assertSame(['R', 20], $this->c()->clasificar('09:00', ['09:20', '16:00'], false, false));
    }

    public function test_falta_si_llega_despues_del_limite_o_no_checa(): void
    {
        $this->assertSame(['F', 45], $this->c()->clasificar('09:00', ['09:45', '16:00'], false, false));
        $this->assertSame(['F', 0], $this->c()->clasificar('09:00', [], false, false));
    }

    public function test_pendiente_con_una_sola_marca(): void
    {
        $this->assertSame('P', $this->c()->clasificar('09:00', ['09:00'], false, false)[0]);
    }

    public function test_prioridad_incidencia_festivo_descanso(): void
    {
        $this->assertSame('V', $this->c()->clasificar('09:00', [], true, true, 'V')[0]);
        $this->assertSame('DF', $this->c()->clasificar('09:00', [], true, true)[0]);
        $this->assertSame('D', $this->c()->clasificar('09:00', [], true, false)[0]);
    }

    public function test_b_cuando_la_persona_ya_no_esta_en_el_area_que_captura(): void
    {
        $this->assertSame(['B', 0], $this->c()->clasificar('09:00', ['09:00', '16:00'], false, false, null, true));
        $this->assertSame('V', $this->c()->clasificar('09:00', [], false, false, 'V', true)[0], 'Un periodo autorizado gana sobre la B.');
    }

    public function test_la_tolerancia_y_el_limite_vienen_del_horario(): void
    {
        $this->assertSame(['A', 0], $this->c(20, 40)->clasificar('08:00', ['08:18', '15:00'], false, false));
        $this->assertSame(['R', 35], $this->c(20, 40)->clasificar('08:00', ['08:35', '15:00'], false, false));
    }
}
