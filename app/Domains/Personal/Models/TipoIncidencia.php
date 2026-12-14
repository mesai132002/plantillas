<?php

namespace App\Domains\Personal\Models;

use App\Domains\Asistencia\Models\CodigoAsistencia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TipoIncidencia extends Model
{
    protected $table = 'tipos_incidencia';
    protected $guarded = ['id'];
    protected $casts = ['con_goce_sueldo' => 'boolean', 'afecta_pago' => 'boolean', 'activo' => 'boolean'];

    public function codigoAsistencia(): BelongsTo
    {
        return $this->belongsTo(CodigoAsistencia::class);
    }
}
