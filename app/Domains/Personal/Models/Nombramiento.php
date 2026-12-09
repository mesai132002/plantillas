<?php

namespace App\Domains\Personal\Models;

use App\Domains\Organizacion\Models\Plaza;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Persona + plaza + condiciones (régimen, sindicato, sueldo pactado) con vigencia. Una plaza: un nombramiento abierto. */
class Nombramiento extends Model
{
    use SoftDeletes;

    protected $table = 'nombramientos';
    protected $guarded = ['id'];
    protected $casts = ['sueldo_mensual' => 'decimal:2', 'compensacion_mensual' => 'decimal:2', 'fecha_ingreso_antiguedad' => 'date', 'fecha_inicio' => 'date', 'fecha_fin' => 'date'];

    /** Nombramientos que cubren una fecha (Y-m-d). */
    public function scopeVigentesEn(Builder $q, string $fecha): Builder
    {
        return $q->where('fecha_inicio', '<=', $fecha)
            ->where(fn ($w) => $w->whereNull('fecha_fin')->orWhere('fecha_fin', '>=', $fecha));
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function plaza(): BelongsTo
    {
        return $this->belongsTo(Plaza::class);
    }

    public function tipoTrabajador(): BelongsTo
    {
        return $this->belongsTo(TipoTrabajador::class);
    }
}
