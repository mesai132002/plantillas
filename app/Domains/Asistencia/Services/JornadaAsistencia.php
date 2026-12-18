<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Personal\Models\Incidencia;

/**
 * La jornada de una persona en un día (2026-12-16, A3f): el horario que le toca (ResolutorHorario), sus permisos por horas y si
 * cumplió (EvaluadorJornada, con los permisos AUTORIZADOS). Solo lee. La usan la cuadrícula, el calendario y el panel del día.
 */
class JornadaAsistencia
{
    /** @var array<string, list<Incidencia>> "empleado|fecha" => permisos y periodos que cubren ese día (todos los estados; A6) */
    private array $permisos = [];

    /** @var array<int, array{0:string,1:string}> empleado_id => [desde, hasta] ya cargados */
    private array $cargados = [];

    public function __construct(private ResolutorHorario $horarios, private EvaluadorJornada $evaluador) {}

    /** Carga de una vez horarios y permisos de varias personas en un rango (cuadrícula, mes). */
    public function precargar(array $empleadoIds, string $desde, string $hasta): void
    {
        $ids = array_values(array_filter(array_unique(array_map('intval', $empleadoIds)), function (int $id) use ($desde, $hasta) {
            $r = $this->cargados[$id] ?? null;

            return $r === null || $desde < $r[0] || $hasta > $r[1];   // lo que ya está cargado no se vuelve a pedir
        }));
        if ($ids === []) {
            return;
        }
        $this->horarios->precargar($ids);
        foreach ($ids as $id) {
            $this->cargados[$id] = [$desde, $hasta];
            foreach (array_keys($this->permisos) as $llave) {
                [$e, $f] = explode('|', $llave);
                if ((int) $e === $id && $f >= $desde && $f <= $hasta) {
                    unset($this->permisos[$llave]);
                }
            }
        }
        // 2026-12-17 (A6): también los de día completo (vacaciones, permiso, incapacidad…), en cada día que cubren.
        Incidencia::with('tipo')->whereIn('empleado_id', $ids)->entre($desde, $hasta)
            ->orderBy('fecha_inicio')->orderBy('hora_inicio')->get()
            ->each(function (Incidencia $p) use ($desde, $hasta) {
                $inicio = max($p->fecha_inicio->toDateString(), $desde);
                $fin = min($p->fecha_fin->toDateString(), $hasta);
                for ($f = \Carbon\CarbonImmutable::parse($inicio); $f->toDateString() <= $fin; $f = $f->addDay()) {
                    $this->permisos[$p->empleado_id.'|'.$f->toDateString()][] = $p;
                }
            });
    }

    /**
     * ¿Cumplió? null si ese día no tiene horas registradas o nadie le ha puesto horario.
     *
     * @return ?array  lo de EvaluadorJornada::evaluar + 'horario' (texto «Horario del área … · 09:00–16:00»)
     */
    public function evaluar(int $empleadoId, string $fecha, ?string $llegada, ?string $salida): ?array
    {
        if (! filled($llegada) && ! filled($salida)) {
            return null;
        }
        $h = $this->horarios->para($empleadoId, $fecha);
        if ($h === null) {
            return null;
        }
        $autorizados = array_values(array_filter($this->permisosDe($empleadoId, $fecha), fn (Incidencia $p) => $p->esPorHoras() && $p->estado() === 'autorizado'));

        return $this->evaluador->evaluar([
            'entrada' => (string) $h['horario']->entrada, 'salida' => (string) $h['horario']->salida,
            'tolerancia_min' => $h['horario']->tolerancia_min, 'tolerancia_salida_min' => $h['horario']->tolerancia_salida_min,
        ], $this->hhmm($llegada), $this->hhmm($salida), array_map(fn (Incidencia $p) => [
            'inicio' => (string) $p->hora_inicio, 'fin' => (string) $p->hora_fin, 'folio' => $p->folio,
        ], $autorizados)) + ['horario' => $h['por_que'].' · '.$h['horario']->horas()];
    }

    /** Minutos de retardo según su horario (para llenar «R» solo con la hora de llegada); null si no tiene horario. */
    public function minutosRetardo(int $empleadoId, string $fecha, string $llegada): ?int
    {
        $h = $this->horarios->para($empleadoId, $fecha);

        return $h ? $this->evaluador->evaluar(['entrada' => (string) $h['horario']->entrada, 'salida' => (string) $h['horario']->salida],
            $this->hhmm($llegada), null)['retardo'] : null;
    }

    /**
     * Todo lo del día para el panel de la persona: horario, evaluación y permisos (con su estado).
     *
     * @return array{horario:?array, evaluacion:?array, permisos:list<array>}
     */
    public function delDia(int $empleadoId, string $fecha, ?string $llegada, ?string $salida): array
    {
        $h = $this->horarios->para($empleadoId, $fecha);
        $estados = ['por_autorizar' => ['pendiente', 'Por autorizar'], 'autorizado' => ['ok', 'Autorizado'], 'rechazado' => ['revision', 'Rechazado']];

        return [
            'horario' => $h ? [
                'nombre' => $h['horario']->nombre, 'horas' => $h['horario']->horas(), 'por_que' => $h['por_que'],
                'descanso' => $h['horario']->descansoTexto(), 'es_descanso' => $h['horario']->esDescanso($fecha),
                'tolerancia_min' => $h['horario']->tolerancia_min, 'tolerancia_salida_min' => $h['horario']->tolerancia_salida_min,
            ] : null,
            'evaluacion' => $this->evaluar($empleadoId, $fecha, $llegada, $salida),
            'permisos' => array_map(fn (Incidencia $p) => [
                'id' => $p->id, 'horas' => $p->esPorHoras() ? $p->horas() : null, 'folio' => $p->folio, 'motivo' => $p->observaciones,
                'tipo' => PermisosAsistencia::TIPOS[$p->tipo?->clave] ?? $p->tipo?->nombre, 'cuando' => $p->cuando(),
                'estado' => $p->estado(), 'estado_tipo' => $estados[$p->estado()][0], 'estado_texto' => $estados[$p->estado()][1],
                'motivo_rechazo' => $p->motivo_rechazo,
            ], $this->permisosDe($empleadoId, $fecha)),
        ];
    }

    /** @return list<Incidencia> */
    private function permisosDe(int $empleadoId, string $fecha): array
    {
        $rango = $this->cargados[$empleadoId] ?? null;
        if ($rango === null || $fecha < $rango[0] || $fecha > $rango[1]) {
            $this->precargar([$empleadoId], $fecha, $fecha);
        }

        return $this->permisos[$empleadoId.'|'.$fecha] ?? [];
    }

    private function hhmm(?string $hora): ?string
    {
        return filled($hora) ? substr((string) $hora, 0, 5) : null;
    }
}
