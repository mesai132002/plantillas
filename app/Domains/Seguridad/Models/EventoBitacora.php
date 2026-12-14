<?php

namespace App\Domains\Seguridad\Models;

use Illuminate\Database\Eloquent\Model;

/** Bitácora de solo-agregar (el disparador impide cambios). Escribir siempre con App\Domains\Seguridad\Services\Bitacora. */
class EventoBitacora extends Model
{
    protected $table = 'bitacora_eventos';
    protected $guarded = ['id'];
    public $timestamps = false;
    // created_at SIN cast de fecha: se guarda tal como se firmó (ISO en UTC con microsegundos); ver Bitacora::firmar.
    protected $casts = ['datos' => 'array'];
}
