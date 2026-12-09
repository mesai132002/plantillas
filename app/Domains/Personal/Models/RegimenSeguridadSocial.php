<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;

class RegimenSeguridadSocial extends Model
{
    protected $table = 'regimenes_seguridad_social';
    protected $guarded = ['id'];
    protected $casts = ['activo' => 'boolean'];
}
