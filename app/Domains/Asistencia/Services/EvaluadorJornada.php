<?php

namespace App\Domains\Asistencia\Services;

/**
 * ¿Cumplió la jornada? (2026-12-16, A3f; Ivan: RH valida horarios de entrada y salida y si la persona cumplió las horas, o si llegó
 * tarde o salió antes por un permiso). Puro: sin base ni framework (pruebas en tests/Unit/EvaluadorJornadaTest).
 *
 * Compara la hora de llegada y la de salida del día con el horario que le toca (ResolutorHorario) y con los permisos por horas
 * AUTORIZADOS de ese día. Lo que un permiso cubre no cuenta en contra. Solo AVISA (decisión de Ivan: «marcar para revisión»):
 * no cambia el código del día; quien valida decide.
 *   - Llegó tarde más allá de la tolerancia de entrada, sin permiso que lo cubra  → aviso.
 *   - Salió antes más allá de la tolerancia de salida, sin permiso que lo cubra    → aviso.
 * Turnos que cruzan la medianoche (p. ej. 22:00–06:00): la salida es del día siguiente.
 */
final class EvaluadorJornada
{
    /**
     * @param  array{entrada:string, salida:string, tolerancia_min?:int, tolerancia_salida_min?:int}  $horario  horas HH:MM(:SS)
     * @param  list<array{inicio:string, fin:string, folio?:?string}>  $permisos  permisos por horas autorizados de ese día
     * @return array{estado:string, requeridos:int, trabajados:?int, retardo:int, retardo_cubierto:int, retardo_sin_permiso:int,
     *               salida_antes:int, salida_cubierta:int, salida_sin_permiso:int, alertas:list<string>, cubierto:list<string>,
     *               resumen:string}
     *         estado: completa | incompleta | sin_salida | sin_llegada | sin_datos
     */
    public function evaluar(array $horario, ?string $llegada, ?string $salida, array $permisos = []): array
    {
        $e = $this->minutos($horario['entrada']);
        $s = $this->minutos($horario['salida']);
        $nocturno = $s <= $e;
        if ($nocturno) {
            $s += 1440;
        }
        $l = $llegada !== null && $llegada !== '' ? $this->minutos($llegada) : null;
        if ($l !== null && $nocturno && $l < $e - 720) {
            $l += 1440;
        }
        $sa = $salida !== null && $salida !== '' ? $this->minutos($salida) : null;
        if ($sa !== null && $nocturno && $sa < ($l ?? $e)) {
            $sa += 1440;
        }
        $intervalos = $this->unir(array_map(function ($p) use ($e, $nocturno) {
            [$i, $f] = [$this->minutos($p['inicio']), $this->minutos($p['fin'])];
            if ($nocturno && $i < $e - 720) {
                [$i, $f] = [$i + 1440, $f + 1440];
            }

            return [$i, $f];
        }, $permisos));

        $retardo = $l !== null ? max(0, $l - $e) : 0;
        $retardoCubierto = $retardo > 0 ? $this->traslape($e, $e + $retardo, $intervalos) : 0;
        $salidaAntes = $sa !== null ? max(0, $s - $sa) : 0;
        $salidaCubierta = $salidaAntes > 0 ? $this->traslape($s - $salidaAntes, $s, $intervalos) : 0;
        $retardoSin = $retardo - $retardoCubierto;
        $salidaSin = $salidaAntes - $salidaCubierta;
        $requeridos = $s - $e;
        $trabajados = ($l !== null && $sa !== null) ? max(0, $sa - $l) : null;

        $alertas = [];
        if ($retardoSin > (int) ($horario['tolerancia_min'] ?? 0)) {
            $alertas[] = 'Llegó '.$this->duracion($retardoSin).' tarde'.($retardoCubierto > 0 ? ' sin permiso' : '');
        }
        if ($salidaSin > (int) ($horario['tolerancia_salida_min'] ?? 0)) {
            $alertas[] = 'Salió '.$this->duracion($salidaSin).' antes de las '.$this->hora($s).($salidaCubierta > 0 ? ' sin permiso' : '');
        }
        $cubierto = [];
        if ($retardoCubierto > 0) {
            $cubierto[] = 'El permiso cubre '.$this->duracion($retardoCubierto).' de la llegada';
        }
        if ($salidaCubierta > 0) {
            $cubierto[] = 'El permiso cubre '.$this->duracion($salidaCubierta).' de la salida';
        }

        $estado = match (true) {
            $l === null && $sa === null => 'sin_datos',
            $alertas !== [] => 'incompleta',
            $sa === null => 'sin_salida',
            $l === null => 'sin_llegada',
            default => 'completa',
        };

        return [
            'estado' => $estado,
            'requeridos' => $requeridos,
            'trabajados' => $trabajados,
            'retardo' => $retardo,
            'retardo_cubierto' => $retardoCubierto,
            'retardo_sin_permiso' => $retardoSin,
            'salida_antes' => $salidaAntes,
            'salida_cubierta' => $salidaCubierta,
            'salida_sin_permiso' => $salidaSin,
            'alertas' => $alertas,
            'cubierto' => $cubierto,
            'resumen' => $trabajados !== null
                ? 'Trabajó '.$this->duracion($trabajados).' de '.$this->duracion($requeridos)
                : 'Jornada de '.$this->duracion($requeridos),
        ];
    }

    /** «45 min», «1 h 05 min», «7 h» */
    public function duracion(int $minutos): string
    {
        $h = intdiv($minutos, 60);
        $m = $minutos % 60;

        return match (true) {
            $h === 0 => "{$m} min",
            $m === 0 => "{$h} h",
            default => sprintf('%d h %02d min', $h, $m),
        };
    }

    private function minutos(string $hora): int
    {
        [$h, $m] = array_map('intval', array_slice(explode(':', $hora), 0, 2) + [0, 0]);

        return $h * 60 + $m;
    }

    private function hora(int $minutos): string
    {
        $minutos %= 1440;

        return sprintf('%02d:%02d', intdiv($minutos, 60), $minutos % 60);
    }

    /** @param list<array{0:int,1:int}> $intervalos  @return list<array{0:int,1:int}> sin encimarse, en orden */
    private function unir(array $intervalos): array
    {
        usort($intervalos, fn ($a, $b) => $a[0] <=> $b[0]);
        $unidos = [];
        foreach ($intervalos as [$i, $f]) {
            if ($f <= $i) {
                continue;
            }
            $n = count($unidos);
            if ($n > 0 && $i <= $unidos[$n - 1][1]) {
                $unidos[$n - 1][1] = max($unidos[$n - 1][1], $f);
            } else {
                $unidos[] = [$i, $f];
            }
        }

        return $unidos;
    }

    /** Minutos de [desde, hasta] que caen dentro de los permisos. */
    private function traslape(int $desde, int $hasta, array $intervalos): int
    {
        $total = 0;
        foreach ($intervalos as [$i, $f]) {
            $total += max(0, min($hasta, $f) - max($desde, $i));
        }

        return $total;
    }
}
