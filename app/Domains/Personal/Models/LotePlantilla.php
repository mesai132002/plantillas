<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Una carga de la plantilla de RH (2026-12-18, A7; la pantalla y el comando llegan con A8): archivo, huella SHA-256, fecha de corte,
 * estatus (revisado → aplicado | descartado) y conteos (altas, cambios, sin cambio, «ya no viene», errores). Se puede repetir con
 * cada plantilla nueva; «ya no viene» es solo aviso, nunca baja automática.
 */
class LotePlantilla extends Model
{
    protected $table = 'lotes_plantilla';
    protected $guarded = ['id'];
    protected $casts = ['fecha_corte' => 'date', 'conteos' => 'array', 'aplicado_en' => 'datetime', 'subido_por' => 'integer', 'aplicado_por' => 'integer'];

    public function filas(): HasMany
    {
        return $this->hasMany(LotePlantillaFila::class, 'lote_id');
    }
}