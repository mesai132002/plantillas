<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\Horario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué horario le toca a una persona en una fecha (2026-12-16, A3f; Ivan: «capas, gana la más particular»).
 *
 * Orden (gana la primera que tenga un horario vigente ese día):
 *   1. persona                     el horario puesto a esa persona
 *   2. puesto                      el de su puesto (plaza del nombramiento vigente)
 *   3. área + tipo de trabajador   el de su área de adscripción para su tipo (sindicalizado, confianza…)
 *   4. área                        el de su área de adscripción
 *   5. tipo de trabajador          el de su tipo
 *   6. general                     el de todo el Ayuntamiento
 * Área, puesto y tipo salen del nombramiento vigente ese día (plaza → área y puesto; nombramiento → tipo de trabajador).
 * Si en una capa hay dos vigentes, gana el que empezó más reciente. Solo lee; carga la tabla de horarios una vez por petición.
 */
class ResolutorHorario
{
    public const ORDEN = ['persona', 'puesto', 'area_tipo', 'area', 'tipo', 'general'];

    private ?Collection $horarios = null;

    /** @var array<int, list<object>> empleado_id => sus nombramientos (fecha_inicio, fecha_fin, departamento_id, puesto_id, tipo_trabajador_id) */
    private array $nombramientos = [];

    /** Carga de una vez los nombramientos de varias personas (para la cuadrícula). */
    public function precargar(array $empleadoIds): void
    {
        $faltan = array_values(array_diff(array_unique(array_map('intval', $empleadoIds)), array_keys($this->nombramientos)));
        if ($faltan === []) {
            return;
        }
        foreach ($faltan as $id) {
            $this->nombramientos[$id] = [];
        }
        DB::table('nombramientos as n')->join('plazas as p', 'p.id', '=', 'n.plaza_id')
            ->whereIn('n.empleado_id', $faltan)->whereNull('n.deleted_at')
            ->orderByDesc('n.fecha_inicio')
            ->get(['n.empleado_id', 'n.fecha_inicio', 'n.fecha_fin', 'p.departamento_id', 'p.puesto_id', 'n.tipo_trabajador_id'])
            ->each(function ($n) {
                $this->nombramientos[(int) $n->empleado_id][] = $n;
            });
    }

    /** Área, puesto y tipo de trabajador de la persona en esa fecha (null si no tiene nombramiento vigente). */
    public function contexto(int $empleadoId, string $fecha): array
    {
        $this->precargar([$empleadoId]);
        foreach ($this->nombramientos[$empleadoId] as $n) {   // ya vienen del más reciente al más viejo
            if (substr((string) $n->fecha_inicio, 0, 10) <= $fecha && ($n->fecha_fin === null || substr((string) $n->fecha_fin, 0, 10) >= $fecha)) {
                return ['departamento_id' => (int) $n->departamento_id, 'puesto_id' => (int) $n->puesto_id, 'tipo_trabajador_id' => (int) $n->tipo_trabajador_id];
            }
        }

        return ['departamento_id' => null, 'puesto_id' => null, 'tipo_trabajador_id' => null];
    }

    /**
     * El horario que le toca, o null si nadie ha puesto uno que aplique.
     *
     * @return ?array{horario:Horario, capa:string, por_que:string}
     */
    public function para(int $empleadoId, string $fecha): ?array
    {
        foreach ($this->cadena($empleadoId, $fecha) as $paso) {
            if ($paso['gana']) {
                return ['horario' => $paso['horario'], 'capa' => $paso['capa'], 'por_que' => $paso['por_que']];
            }
        }

        return null;
    }

    /**
     * Las seis capas para esa persona y fecha, con el horario de cada una (si hay) y cuál gana. Para explicarlo en pantalla.
     *
     * @return list<array{capa:string, titulo:string, horario:?Horario, gana:bool, por_que:string}>
     */
    public function cadena(int $empleadoId, string $fecha): array
    {
        $ctx = $this->contexto($empleadoId, $fecha);
        $vigentes = $this->horarios()->filter(fn (Horario $h) => $h->vigenteEn($fecha));
        $pasos = [];
        $yaGano = false;
        foreach (self::ORDEN as $capa) {
            $h = $vigentes->first(fn (Horario $h) => $h->capa() === $capa && $this->aplica($h, $capa, $empleadoId, $ctx));
            $gana = $h !== null && ! $yaGano;
            $yaGano = $yaGano || $gana;
            $pasos[] = ['capa' => $capa, 'titulo' => Horario::CAPAS[$capa], 'horario' => $h, 'gana' => $gana,
                'por_que' => $h ? $this->porQue($h) : ''];
        }

        return $pasos;
    }

    /** «Horario del área ÁREA DEMO A (GENERAL DEMO)» */
    public function porQue(Horario $h): string
    {
        $de = match ($h->capa()) {
            'persona' => 'Horario propio de la persona',
            'puesto' => 'Horario del puesto '.($h->puesto?->nombre ?? ''),
            'area_tipo' => 'Horario de '.($h->departamento?->nombre ?? '').' para '.mb_strtolower($h->tipoTrabajador?->nombre ?? ''),
            'area' => 'Horario del área '.($h->departamento?->nombre ?? ''),
            'tipo' => 'Horario del tipo de trabajador '.mb_strtolower($h->tipoTrabajador?->nombre ?? ''),
            default => 'Horario general',
        };

        return trim($de).' («'.$h->nombre.'»)';
    }

    private function aplica(Horario $h, string $capa, int $empleadoId, array $ctx): bool
    {
        return match ($capa) {
            'persona' => (int) $h->empleado_id === $empleadoId,
            'puesto' => $ctx['puesto_id'] !== null && (int) $h->puesto_id === $ctx['puesto_id'],
            'area_tipo' => $ctx['departamento_id'] !== null && (int) $h->departamento_id === $ctx['departamento_id']
                && (int) $h->tipo_trabajador_id === $ctx['tipo_trabajador_id'],
            'area' => $ctx['departamento_id'] !== null && (int) $h->departamento_id === $ctx['departamento_id'],
            'tipo' => $ctx['tipo_trabajador_id'] !== null && (int) $h->tipo_trabajador_id === $ctx['tipo_trabajador_id'],
            default => true,
        };
    }

    private function horarios(): Collection
    {
        return $this->horarios ??= Horario::with(['departamento', 'tipoTrabajador', 'puesto', 'empleado'])
            ->orderByDesc('vigente_desde')->orderByDesc('id')->get();
    }
}
