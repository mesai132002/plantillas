<?php

namespace App\Domains\Asistencia\Models;

use Illuminate\Database\Eloquent\Model;

class CierreAsistencia extends Model
{
    protected $table = 'cierres_asistencia';
    protected $guarded = ['id'];
    protected $casts = ['fecha' => 'date:Y-m-d', 'cerrado_en' => 'datetime', 'reabierto_en' => 'datetime'];
}
