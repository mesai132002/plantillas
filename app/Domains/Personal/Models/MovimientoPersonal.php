<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Alta, baja, cambio de sueldo o de plaza, licencia, reingreso: con datos antes/después, quién registró y quién autorizó. */
class MovimientoPersonal extends Model
{
    protected $table = 'movimientos_personal';
    protected $guarded = ['id'];
    protected $casts = ['fecha_efectiva' => 'date', 'datos' => 'array'];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }
}
