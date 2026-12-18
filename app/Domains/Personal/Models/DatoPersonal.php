<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Datos personales de una persona (2026-12-18, A7, D14): una por persona y TODO opcional; RH los llena cuando los tenga (el Excel
 * no los trae). Tabla aparte para poder dejarla fuera en revisiones o migraciones. CURP, RFC y NSS van cifrados con APP_KEY y nunca
 * salen en JSON ni en la bitácora; la CURP se busca y se hace única con curp_hash (HMAC-SHA256 con APP_KEY: por eso la llave es la
 * misma en laptop y servidor). Antes estaban en «empleados»: la migración del 2026-12-18 los movió aquí con sus valores.
 */
class DatoPersonal extends Model
{
    protected $table = 'datos_personales';
    protected $guarded = ['id', 'curp_hash'];
    protected $hidden = ['curp', 'curp_hash', 'rfc', 'nss'];
    protected $casts = ['curp' => 'encrypted', 'rfc' => 'encrypted', 'nss' => 'encrypted', 'fecha_nacimiento' => 'date'];

    protected static function booted(): void
    {
        static::saving(function (self $d) {
            if ($d->isDirty('curp')) {
                $curp = filled($d->curp) ? strtoupper(trim((string) $d->curp)) : null;
                $d->curp = $curp;
                $d->curp_hash = $curp !== null ? self::hashCurp($curp) : null;
            }
        });
    }

    public static function hashCurp(string $curp): string
    {
        return hash_hmac('sha256', strtoupper(trim($curp)), (string) config('app.key'));
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }
}
