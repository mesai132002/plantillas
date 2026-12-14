<?php

namespace App\Domains\Asistencia\Models;

use Illuminate\Database\Eloquent\Model;

class Checada extends Model
{
    protected $table = 'checadas';
    protected $guarded = ['id'];
    protected $casts = ['marca_en' => 'datetime'];
}
