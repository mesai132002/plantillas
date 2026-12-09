<?php

namespace App\Domains\Organizacion\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Puesto extends Model
{
    use SoftDeletes;

    protected $table = 'puestos';
    protected $guarded = ['id'];
    protected $casts = ['es_confianza' => 'boolean', 'activo' => 'boolean'];
}
