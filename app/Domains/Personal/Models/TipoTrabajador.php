<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;

class TipoTrabajador extends Model
{
    protected $table = 'tipos_trabajador';
    protected $guarded = ['id'];
    protected $casts = ['activo' => 'boolean'];
}
