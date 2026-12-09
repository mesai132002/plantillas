<?php

namespace App\Domains\Organizacion\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Tabulador con vigencia: un cambio de sueldo es un renglón nuevo. */
class NivelSalarial extends Model
{
    use SoftDeletes;

    protected $table = 'niveles_salariales';
    protected $guarded = ['id'];
    protected $casts = ['sueldo_mensual' => 'decimal:2', 'vigente_desde' => 'date', 'vigente_hasta' => 'date'];
}
