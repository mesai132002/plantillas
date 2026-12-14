<?php

namespace App\Domains\Nomina\Models;

use Illuminate\Database\Eloquent\Model;

class ReciboLinea extends Model
{
    protected $table = 'recibo_lineas';
    protected $guarded = ['id'];
    protected $casts = ['importe' => 'decimal:2'];
}
