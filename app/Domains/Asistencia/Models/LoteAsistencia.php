<?php

namespace App\Domains\Asistencia\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un archivo o envío de asistencia (área, RH, reloj o API) y su resultado. */
class LoteAsistencia extends Model
{
    protected $table = 'lotes_asistencia';
    protected $guarded = ['id'];
    protected $casts = ['aplicado_en' => 'datetime'];

    public function filas(): HasMany
    {
        return $this->hasMany(LoteAsistenciaFila::class, 'lote_id');
    }
}
