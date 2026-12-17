<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Vacaciones, incapacidad, comisión, permiso o día económico por rango de fechas (hoja «Periodos»).
 * 2026-12-16 (A3f): también el PERMISO POR HORAS de un día (hora_inicio–hora_fin, tipo PERMISO_HORAS). Lo registra el área y solo
 * cuenta cuando RH lo autoriza; si RH lo rechaza queda con su motivo. Pantalla: /asistencia/permisos.
 */
class Incidencia extends Model
{
    use SoftDeletes;

    protected $table = 'incidencias';
    protected $guarded = ['id'];
    protected $casts = ['fecha_inicio' => 'date', 'fecha_fin' => 'date', 'dias' => 'decimal:2', 'autorizado_en' => 'datetime',
        'rechazado_en' => 'datetime', 'registrado_por' => 'integer', 'autorizado_por' => 'integer', 'rechazado_por' => 'integer'];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function tipo(): BelongsTo
    {
        return $this->belongsTo(TipoIncidencia::class, 'tipo_incidencia_id');
    }

    /** Permisos por horas (tienen hora de inicio y fin). */
    public function scopePorHoras(Builder $q): Builder
    {
        return $q->whereNotNull('hora_inicio');
    }

    /** por_autorizar | autorizado | rechazado */
    public function estado(): string
    {
        return match (true) {
            $this->autorizado_por !== null => 'autorizado',
            $this->rechazado_por !== null => 'rechazado',
            default => 'por_autorizar',
        };
    }

    /** «14:00–16:00» */
    public function horas(): string
    {
        return substr((string) $this->hora_inicio, 0, 5).'–'.substr((string) $this->hora_fin, 0, 5);
    }
}
