<?php

namespace App\Domains\Asistencia\Models;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Puesto;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\TipoNomina;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Horario con tolerancia y límite de retardo (antes escrito en config/nomina.php).
 * 2026-12-16 (A3f, Ivan): por CAPAS. A quién aplica lo dicen departamento_id, tipo_trabajador_id, puesto_id y empleado_id; el que
 * decide para una persona en una fecha es App\Domains\Asistencia\Services\ResolutorHorario (de lo más particular a lo general).
 * 2026-12-18 (A7, D5): la capa «tipo» es el TIPO DE NÓMINA (tipo_nomina_id: Confianza, Mecanizada, Lista de raya, Policía), como
 * en el Excel de RH; antes era el tipo de trabajador.
 */
class Horario extends Model
{
    /** Capas, de la que más gana a la que menos. */
    public const CAPAS = [
        'persona' => 'Una persona',
        'puesto' => 'Un puesto',
        'area_tipo' => 'Un área y un tipo de nómina',
        'area' => 'Un área',
        'tipo' => 'Un tipo de nómina',
        'general' => 'Todo el Ayuntamiento',
    ];

    /** Las capas en SQL, en el mismo orden (para ordenar la lista). */
    public const ORDEN_SQL = 'case when horarios.empleado_id is not null then 0 when horarios.puesto_id is not null then 1
        when horarios.departamento_id is not null and horarios.tipo_nomina_id is not null then 2 when horarios.departamento_id is not null then 3
        when horarios.tipo_nomina_id is not null then 4 else 5 end';

    public const DIAS = ['L' => 'lunes', 'M' => 'martes', 'X' => 'miércoles', 'J' => 'jueves', 'V' => 'viernes', 'S' => 'sábado', 'D' => 'domingo'];

    protected $table = 'horarios';
    protected $guarded = ['id'];
    protected $casts = ['vigente_desde' => 'date', 'vigente_hasta' => 'date', 'tolerancia_min' => 'integer',
        'limite_falta_min' => 'integer', 'tolerancia_salida_min' => 'integer'];

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(Departamento::class);
    }

    public function tipoNomina(): BelongsTo
    {
        return $this->belongsTo(TipoNomina::class);
    }

    public function puesto(): BelongsTo
    {
        return $this->belongsTo(Puesto::class);
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    /** Solo los de una capa (las mismas reglas que capa()). */
    public function scopeDeCapa(Builder $q, string $capa): Builder
    {
        return $q->whereRaw('('.self::ORDEN_SQL.') = ?', [array_search($capa, array_keys(self::CAPAS), true)]);
    }

    /** persona | puesto | area_tipo | area | tipo | general */
    public function capa(): string
    {
        return match (true) {
            $this->empleado_id !== null => 'persona',
            $this->puesto_id !== null => 'puesto',
            $this->departamento_id !== null && $this->tipo_nomina_id !== null => 'area_tipo',
            $this->departamento_id !== null => 'area',
            $this->tipo_nomina_id !== null => 'tipo',
            default => 'general',
        };
    }

    /** «Área DEMO A · Confianza», «Puesto AUXILIAR», «SYN-0001 PERSONA…», «Todo el Ayuntamiento». */
    public function aQuien(): string
    {
        return match ($this->capa()) {
            'persona' => trim(($this->empleado?->matricula ?? '').' '.($this->empleado?->nombre_completo ?? '')),
            'puesto' => 'Puesto '.($this->puesto?->nombre ?? '—'),
            'area_tipo' => ($this->departamento?->nombre ?? '—').' · '.($this->tipoNomina?->nombre ?? '—'),
            'area' => $this->departamento?->nombre ?? '—',
            'tipo' => $this->tipoNomina?->nombre ?? '—',
            default => 'Todo el Ayuntamiento',
        };
    }

    public function vigenteEn(string $fecha): bool
    {
        return $this->vigente_desde->toDateString() <= $fecha && ($this->vigente_hasta === null || $this->vigente_hasta->toDateString() >= $fecha);
    }

    /** «08:00–15:00» */
    public function horas(): string
    {
        return substr((string) $this->entrada, 0, 5).'–'.substr((string) $this->salida, 0, 5);
    }

    /** «sábado y domingo» */
    public function descansoTexto(): string
    {
        $dias = array_values(array_filter(array_map(fn ($l) => self::DIAS[trim($l)] ?? null, explode(',', (string) $this->descanso))));
        if ($dias === []) {
            return 'ninguno';
        }
        $ultimo = array_pop($dias);

        return $dias ? implode(', ', $dias).' y '.$ultimo : $ultimo;
    }

    /**
     * El horario GENERAL o de un ÁREA vigente en una fecha (como antes de las capas; lo usa la muestra sintética).
     * Para una persona usar ResolutorHorario, que mira todas las capas.
     */
    public static function vigente(?int $departamentoId, string $fecha): ?self
    {
        $q = fn ($dep) => static::query()->whereNull('empleado_id')->whereNull('puesto_id')->whereNull('tipo_nomina_id')
            ->where(fn ($w) => $dep === null ? $w->whereNull('departamento_id') : $w->where('departamento_id', $dep))
            ->where('vigente_desde', '<=', $fecha)
            ->where(fn ($w) => $w->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $fecha))
            ->orderByDesc('vigente_desde')->first();

        return ($departamentoId ? $q($departamentoId) : null) ?? $q(null);
    }

    /** ¿La fecha es día de descanso? (descanso = «S,D», con L M X J V S D) */
    public function esDescanso(string $fecha): bool
    {
        $letra = ['D', 'L', 'M', 'X', 'J', 'V', 'S'][(int) date('w', strtotime($fecha))];

        return in_array($letra, array_map('trim', explode(',', (string) $this->descanso)), true);
    }
}
