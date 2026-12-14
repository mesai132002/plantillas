<?php

namespace App\Domains\Nomina\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Una versión de la nómina de un periodo. Recalcular crea otra versión; la anterior queda «reemplazada». */
class Nomina extends Model
{
    protected $table = 'nominas';
    protected $guarded = ['id'];
    protected $casts = ['calculada_en' => 'datetime', 'enviada_en' => 'datetime', 'autorizada_en' => 'datetime', 'cerrada_en' => 'datetime'];

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(PeriodoNomina::class, 'periodo_nomina_id');
    }

    public function recibos(): HasMany
    {
        return $this->hasMany(Recibo::class);
    }
}
