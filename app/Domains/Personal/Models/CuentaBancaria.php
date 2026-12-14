<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Cuenta bancaria (2026-12-08, de «etapas 1-8»): CLABE cifrada; en pantalla solo los últimos 4 dígitos. Una principal activa. */
class CuentaBancaria extends Model
{
    use SoftDeletes;

    protected $table = 'empleado_cuentas_bancarias';
    protected $guarded = ['id', 'clabe_ultimos4'];
    protected $hidden = ['clabe'];
    protected $casts = ['clabe' => 'encrypted', 'principal' => 'boolean', 'activo' => 'boolean'];

    protected static function booted(): void
    {
        static::saving(function (self $c) {
            if ($c->isDirty('clabe')) {
                $c->clabe_ultimos4 = substr((string) $c->clabe, -4);
            }
        });
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function banco(): BelongsTo
    {
        return $this->belongsTo(Banco::class);
    }
}
