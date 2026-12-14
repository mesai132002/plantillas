<?php

namespace App\Domains\Nomina\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Recibo extends Model
{
    protected $table = 'recibos';
    protected $guarded = ['id'];
    protected $casts = ['dias_pagados' => 'decimal:2', 'total_percepciones' => 'decimal:2', 'total_deducciones' => 'decimal:2', 'neto' => 'decimal:2', 'snapshot' => 'array'];

    public function lineas(): HasMany
    {
        return $this->hasMany(ReciboLinea::class);
    }
}
