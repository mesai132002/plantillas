<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Sindicato extends Model
{
    use SoftDeletes;

    protected $table = 'sindicatos';
    protected $guarded = ['id'];
    protected $casts = ['cuota_porcentaje' => 'decimal:2', 'activo' => 'boolean'];
}
