<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Vacaciones, incapacidad, comisión, permiso o día económico por rango de fechas (hoja «Periodos» del Excel de RH).
 * 2026-12-16 (A3f): también el PERMISO POR HORAS de un día (hora_inicio–hora_fin, tipo PERMISO_HORAS).
 * 2026-12-17 (A6, «Permisos y periodos»): un rango puede apartar días FUTUROS. Al registrarlo, sus días laborables toman la letra
 * del tipo (PED, PEH, V, DE, I, C) «por validar»; cada día guarda en asistencia_diaria.datos_origen el id de la incidencia y lo que
 * tenía antes (para regresarlo si se rechaza o se cancela). Lo registra el área (por autorizar) o RH (autorizado de una vez).
 * 2026-12-23: las que se registraron juntas (varias personas, un área, todas) comparten datos_origen.grupo (PermisosEnGrupo).
 * Escribe Asistencia\Services\PermisosAsistencia; pantalla /asistencia/permisos.
 */
class Incidencia extends Model
{
    use SoftDeletes;

    protected $table = 'incidencias';
    protected $guarded = ['id'];
    protected $casts = ['fecha_inicio' => 'date', 'fecha_fin' => 'date', 'dias' => 'decimal:2', 'autorizado_en' => 'datetime',
        'rechazado_en' => 'datetime', 'datos_origen' => 'array', 'registrado_por' => 'integer', 'autorizado_por' => 'integer', 'rechazado_por' => 'integer'];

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

    /** Rangos de día completo (vacaciones, permiso, incapacidad…). */
    public function scopeDiaCompleto(Builder $q): Builder
    {
        return $q->whereNull('hora_inicio');
    }

    /** Las que siguen vivas: por autorizar o autorizadas (no las rechazadas). */
    public function scopeVigentes(Builder $q): Builder
    {
        return $q->whereNull('rechazado_por');
    }

    /** Las que tocan algún día entre $desde y $hasta. */
    public function scopeEntre(Builder $q, string $desde, string $hasta): Builder
    {
        return $q->where('fecha_inicio', '<=', $hasta)->where('fecha_fin', '>=', $desde);
    }

    /** Las de un mismo registro en grupo. */
    public function scopeDelGrupo(Builder $q, string $grupo): Builder
    {
        return $q->whereRaw("incidencias.datos_origen->>'grupo' = ?", [$grupo]);
    }

    public function esPorHoras(): bool
    {
        return $this->hora_inicio !== null;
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

    /** «17/12/2026», «22/12/2026 al 24/12/2026» o «17/12/2026, 14:00–16:00». */
    public function cuando(): string
    {
        $inicio = $this->fecha_inicio->format('d/m/Y');

        return match (true) {
            $this->esPorHoras() => $inicio.', '.$this->horas(),
            $this->fecha_fin->equalTo($this->fecha_inicio) => $inicio,
            default => $inicio.' al '.$this->fecha_fin->format('d/m/Y'),
        };
    }
}
