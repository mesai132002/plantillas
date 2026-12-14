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

    /**
     * Cambia (o crea) un parámetro y deja el evento «parametro.cambiado» en la bitácora con el valor de antes y el de después
     * (2026-12-09, A2: el interruptor de la portada en /administracion). Solo para valores sin datos personales.
     */
    public static function fijar(string $clave, mixed $valor, ?string $motivo = null, ?string $descripcion = null): self
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($clave, $valor, $motivo, $descripcion) {
            $p = static::where('clave', $clave)->lockForUpdate()->first() ?? new static(['clave' => $clave, 'descripcion' => $descripcion]);
            $antes = $p->exists ? ($p->valor['valor'] ?? null) : null;
            $p->valor = ['valor' => $valor];
            $p->actualizado_por = auth()->id();
            $p->save();
            app(\App\Domains\Seguridad\Services\Bitacora::class)
                ->registrar('parametro.cambiado', 'parametro_sistema', $p->id, ['clave' => $clave, 'antes' => $antes, 'despues' => $valor], $motivo);

            return $p;
        });
    }
}
