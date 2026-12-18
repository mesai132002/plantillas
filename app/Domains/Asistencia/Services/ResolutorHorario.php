<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\Horario;
use App\Domains\Personal\Services\Adscripciones;
use Illuminate\Support\Collection;

/**
 * Qué horario le toca a una persona en una fecha (2026-12-16, A3f; Ivan: «capas, gana la más particular»).
 *
 * Orden (gana la primera que tenga un horario vigente ese día):
 *   1. persona                     el horario puesto a esa persona
 *   2. puesto                      el de su puesto
 *   3. área + tipo de nómina       el de su área para su tipo de nómina (confianza, mecanizada…)
 *   4. área                        el de su área
 *   5. tipo de nómina              el de su tipo de nómina
 *   6. general                     el de todo el Ayuntamiento
 * 2026-12-18 (A7): área, puesto y tipo de nómina salen de su ADSCRIPCIÓN ese día (Personal\Services\Adscripciones), no del
 * nombramiento; la capa «tipo» es el tipo de nómina (antes, tipo de trabajador).
 * Si en una capa hay dos vigentes, gana el que empezó más reciente. Solo lee; carga la tabla de horarios una vez por petición.
 */
class ResolutorHorario
{
    public const ORDEN = ['persona', 'puesto', 'area_tipo', 'area', 'tipo', 'general'];

    private ?Collection $horarios = null;

    public function __construct(private Adscripciones $adscripciones) {}

    /** Carga de una vez las adscripciones de varias personas (para la cuadrícula). */
    public function precargar(array $empleadoIds): void
    {
        $this->adscripciones->precargar($empleadoIds);
    }

    /** Área, puesto y tipo de nómina de la persona en esa fecha (null si ese día no tiene adscripción). */
    public function contexto(int $empleadoId, string $fecha): array
    {
        return $this->adscripciones->contexto($empleadoId, $fecha);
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
            'area_tipo' => 'Horario de '.($h->departamento?->nombre ?? '').' para '.mb_strtolower($h->tipoNomina?->nombre ?? ''),
            'area' => 'Horario del área '.($h->departamento?->nombre ?? ''),
            'tipo' => 'Horario del tipo de nómina '.mb_strtolower($h->tipoNomina?->nombre ?? ''),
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
                && $ctx['tipo_nomina_id'] !== null && (int) $h->tipo_nomina_id === $ctx['tipo_nomina_id'],
            'area' => $ctx['departamento_id'] !== null && (int) $h->departamento_id === $ctx['departamento_id'],
            'tipo' => $ctx['tipo_nomina_id'] !== null && (int) $h->tipo_nomina_id === $ctx['tipo_nomina_id'],
            default => true,
        };
    }

    private function horarios(): Collection
    {
        return $this->horarios ??= Horario::with(['departamento', 'tipoNomina', 'puesto', 'empleado'])
            ->orderByDesc('vigente_desde')->orderByDesc('id')->get();
    }
}
