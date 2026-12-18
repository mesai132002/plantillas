<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Tipo de nómina (2026-12-18, A7, D5): la columna NOMINA del Excel de RH (Confianza, Mecanizada, Lista de raya, Policía). Va en la
 * adscripción de cada persona y es la capa «tipo» de los horarios. tipos_trabajador se queda para el nombramiento (§2.4).
 */
class TipoNomina extends Model
{
    protected $table = 'tipos_nomina';
    protected $guarded = ['id'];
    protected $casts = ['activo' => 'boolean'];
}
