<?php

namespace App\Domains\Personal\Models;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Puesto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dónde trabaja una persona y desde cuándo (2026-12-18, A7): área, puesto, tipo de nómina y (opcional) tipo de trabajador, sin plaza
 * ni sueldo; el nombramiento sigue siendo de Nómina. Una abierta por persona (fecha_fin vacía). Fuente: plantilla_rh (la carga del
 * Excel, A8), pantalla, api o nombramiento (las que la migración sacó de los nombramientos que ya había).
 * asistencia_aplicada, caso_especial y observaciones_admin se guardan tal cual vienen del Excel hasta que RH diga qué significan.
 * Se escribe y se consulta con Personal\Services\Adscripciones.
 */
class Adscripcion extends Model
{
    protected $table = 'adscripciones';
    protected $guarded = ['id'];
    protected $casts = ['fecha_inicio' => 'date', 'fecha_fin' => 'date', 'empleado_id' => 'integer', 'departamento_id' => 'integer',
        'puesto_id' => 'integer', 'tipo_nomina_id' => 'integer', 'tipo_trabajador_id' => 'integer'];

    /** Las que cubren una fecha (AAAA-MM-DD). */
    public function scopeVigentesEn(Builder $q, string $fecha): Builder
    {
        return $q->where('fecha_inicio', '<=', $fecha)->where(fn ($w) => $w->whereNull('fecha_fin')->orWhere('fecha_fin', '>=', $fecha));
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(Departamento::class);
    }

    public function puesto(): BelongsTo
    {
        return $this->belongsTo(Puesto::class);
    }

    public function tipoNomina(): BelongsTo
    {
        return $this->belongsTo(TipoNomina::class);
    }

    public function tipoTrabajador(): BelongsTo
    {
        return $this->belongsTo(TipoTrabajador::class);
    }
}
