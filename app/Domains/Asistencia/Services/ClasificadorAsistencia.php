<?php

namespace App\Domains\Asistencia\Services;

/**
 * Propone el código de un día (2026-12-08; de «etapas 1-8», con la B y sin valores escritos aquí: la tolerancia y el límite
 * vienen del horario del área → tabla «horarios»). Puro: sin base ni framework (pruebas en tests/Unit).
 *
 * Orden: incidencia autorizada (V, I, C, DE) > B (la persona ya no está adscrita al área que captura) > DF festivo > D descanso >
 * sin checadas F > una sola checada P > llegada: hasta la tolerancia A; hasta el límite R (con minutos); después F (con minutos).
 *
 * Lo que propone queda «capturado» y marcado como automático: no cuenta para la nómina hasta que RH (o un usuario autorizado) lo
 * valida, y se puede cambiar o quitar (Ivan, 2026-12-08). Nunca da de baja a nadie.
 */
final class ClasificadorAsistencia
{
    public function __construct(private int $toleranciaMin = 10, private int $limiteFaltaMin = 30) {}

    /**
     * @param  list<string>  $checadas  horas «HH:MM» del día
     * @param  ?string  $incidencia  clave de un periodo ya autorizado (V, I, C, DE…), que gana sobre la checada
     * @param  bool  $fueraDeArea  la persona tiene su nombramiento en otra área en esa fecha
     * @return array{0:string,1:int}  [clave, minutos de retardo]
     */
    public function clasificar(string $entrada, array $checadas, bool $esDescanso, bool $esFestivo, ?string $incidencia = null, bool $fueraDeArea = false): array
    {
        if ($incidencia !== null) {
            return [$incidencia, 0];
        }
        if ($fueraDeArea) {
            return ['B', 0];
        }
        if ($esFestivo) {
            return ['DF', 0];
        }
        if ($esDescanso) {
            return ['D', 0];
        }
        if ($checadas === []) {
            return ['F', 0];
        }

        sort($checadas);
        $retardo = max(0, $this->minutos($checadas[0]) - $this->minutos($entrada));
        if ($retardo <= $this->toleranciaMin) {
            return [count($checadas) === 1 ? 'P' : 'A', 0];   // una sola marca: pendiente de revisar
        }
        if ($retardo <= $this->limiteFaltaMin) {
            return ['R', $retardo];
        }

        return ['F', $retardo];
    }

    private function minutos(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }
}
