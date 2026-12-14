<?php

namespace App\Domains\Nomina\Models;

use Illuminate\Database\Eloquent\Model;

/** Concepto de percepción o deducción con vigencia (fijo | porcentaje_sueldo | sueldo_por_dias_pagados). */
class ConceptoNomina extends Model
{
    protected $table = 'conceptos_nomina';
    protected $guarded = ['id'];
    protected $casts = ['valor' => 'decimal:6', 'gravable' => 'boolean', 'activo' => 'boolean', 'vigente_desde' => 'date', 'vigente_hasta' => 'date'];
}
