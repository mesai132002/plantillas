<?php

namespace App\Domains\Asistencia\Models;

use Illuminate\Database\Eloquent\Model;

class DiaFestivo extends Model
{
    protected $table = 'dias_festivos';
    protected $guarded = ['id'];
    protected $casts = ['fecha' => 'date'];
}
