<?php

namespace App\Domains\Seguridad\Models;

use Illuminate\Database\Eloquent\Model;

/** Parámetros que cambia un administrador sin tocar código. «valor» se guarda como {"valor": …}. */
class ParametroSistema extends Model
{
    protected $table = 'parametros_sistema';
    protected $guarded = ['id'];
    protected $casts = ['valor' => 'array'];

    /** Valor de un parámetro, o $omision si no existe (o si la base no responde). */
    public static function valor(string $clave, mixed $omision = null): mixed
    {
        try {
            $p = static::where('clave', $clave)->first();
        } catch (\Throwable) {
            return $omision;
        }

        return $p ? ($p->valor['valor'] ?? $omision) : $omision;
    }
}
