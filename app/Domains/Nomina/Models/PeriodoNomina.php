<?php

namespace App\Domains\Nomina\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PeriodoNomina extends Model
{
    protected $table = 'periodos_nomina';
    protected $guarded = ['id'];
    protected $casts = ['fecha_inicio' => 'date', 'fecha_fin' => 'date', 'fecha_pago' => 'date'];

    public function nominas(): HasMany
    {
        return $this->hasMany(Nomina::class);
    }
}
