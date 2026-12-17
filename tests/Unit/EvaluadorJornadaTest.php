<?php

namespace Tests\Unit;

use App\Domains\Asistencia\Services\EvaluadorJornada;
use PHPUnit\Framework\TestCase;

/** ¿Cumplió la jornada? (2026-12-16, A3f): llegada, salida, tolerancias, permisos por horas y turnos de noche. Sin base de datos. */
class EvaluadorJornadaTest extends TestCase
{
    private const HORARIO = ['entrada' => '09:00', 'salida' => '16:00', 'tolerancia_min' => 10, 'tolerancia_salida_min' => 5];

    private function evaluar(?string $llegada, ?string $salida, array $permisos = [], array $horario = self::HORARIO): array
    {
        return (new EvaluadorJornada())->evaluar($horario, $llegada, $salida, $permisos);
    }

    public function test_a_tiempo_y_completa(): void
    {
        $j = $this->evaluar('09:05', '16:02');
        $this->assertSame('completa', $j['estado']);
        $this->assertSame([], $j['alertas']);
        $this->assertSame(420, $j['requeridos']);
        $this->assertSame('Trabajó 6 h 57 min de 7 h', $j['resumen']);
    }

    public function test_llegar_tarde_mas_alla_de_la_tolerancia_se_avisa(): void
    {
        $j = $this->evaluar('09:25', '16:00');
        $this->assertSame('incompleta', $j['estado']);
        $this->assertSame(25, $j['retardo_sin_permiso']);
        $this->assertSame(['Llegó 25 min tarde'], $j['alertas']);
    }

    public function test_salir_antes_se_avisa_y_dentro_de_la_tolerancia_no(): void
    {
        $this->assertSame(['Salió 30 min antes de las 16:00'], $this->evaluar('09:00', '15:30')['alertas']);
        $this->assertSame('completa', $this->evaluar('09:00', '15:56')['estado']);
    }

    public function test_un_permiso_autorizado_cubre_la_salida(): void
    {
        $j = $this->evaluar('09:00', '15:00', [['inicio' => '15:00', 'fin' => '16:00']]);
        $this->assertSame('completa', $j['estado']);
        $this->assertSame(60, $j['salida_cubierta']);
        $this->assertSame(['El permiso cubre 1 h de la salida'], $j['cubierto']);
    }

    public function test_un_permiso_que_cubre_solo_una_parte(): void
    {
        $j = $this->evaluar('10:30', '16:00', [['inicio' => '09:00', 'fin' => '10:00']]);
        $this->assertSame(30, $j['retardo_sin_permiso']);
        $this->assertSame(['Llegó 30 min tarde sin permiso'], $j['alertas']);
        $this->assertSame(['El permiso cubre 1 h de la llegada'], $j['cubierto']);
    }

    public function test_falta_la_salida_o_no_hay_horas(): void
    {
        $this->assertSame('sin_salida', $this->evaluar('09:00', null)['estado']);
        $this->assertSame('sin_llegada', $this->evaluar(null, '16:00')['estado']);
        $this->assertSame('sin_datos', $this->evaluar(null, null)['estado']);
    }

    public function test_turno_de_noche_que_termina_al_dia_siguiente(): void
    {
        $noche = ['entrada' => '22:00', 'salida' => '06:00', 'tolerancia_min' => 10, 'tolerancia_salida_min' => 0];
        $this->assertSame('completa', $this->evaluar('22:05', '06:00', [], $noche)['estado']);
        $j = $this->evaluar('22:00', '05:30', [], $noche);
        $this->assertSame(['Salió 30 min antes de las 06:00'], $j['alertas']);
        $this->assertSame(480, $j['requeridos']);
        $this->assertSame(450, $j['trabajados']);
    }
}
