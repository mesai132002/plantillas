<?php

namespace App\Domains\Personal\Models;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * La persona (2026-12-08, de «etapas 1-8»). CURP, RFC y NSS van cifrados con APP_KEY y nunca salen en JSON ni en la bitácora;
 * la CURP se busca y se hace única con curp_hash (HMAC-SHA256 con APP_KEY: por eso la llave es la misma en laptop y servidor).
 * Datos de prueba: siempre sintéticos (SYN-…, «PERSONA SINTETICA»).
 */
class Empleado extends Model
{
    use SoftDeletes;

    protected $table = 'empleados';
    protected $guarded = ['id', 'curp_hash'];
    protected $hidden = ['curp', 'curp_hash', 'rfc', 'nss'];
    protected $casts = [
        'curp' => 'encrypted',
        'rfc' => 'encrypted',
        'nss' => 'encrypted',
        'fecha_nacimiento' => 'date',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $e) {
            if ($e->isDirty('curp')) {
                $e->curp = strtoupper(trim((string) $e->curp));
                $e->curp_hash = self::hashCurp($e->curp);
            }
        });
    }

    public static function hashCurp(string $curp): string
    {
        return hash_hmac('sha256', strtoupper(trim($curp)), (string) config('app.key'));
    }

    protected function nombreCompleto(): Attribute
    {
        return Attribute::get(fn () => trim("{$this->nombre} {$this->apellido_paterno} {$this->apellido_materno}"));
    }

    /** Busca por número, nombre o apellidos, o por CURP exacta (vía hash). */
    public function scopeBuscar(Builder $q, ?string $termino): Builder
    {
        if (! filled($termino)) {
            return $q;
        }
        $t = trim($termino);

        return $q->where(function ($w) use ($t) {
            $w->where('numero_empleado', 'ilike', "%{$t}%")
                ->orWhere('nombre', 'ilike', "%{$t}%")
                ->orWhere('apellido_paterno', 'ilike', "%{$t}%")
                ->orWhere('apellido_materno', 'ilike', "%{$t}%");
            if (preg_match('/^[A-Za-z]{4}\d{6}[A-Za-z0-9]{8}$/', $t)) {
                $w->orWhere('curp_hash', self::hashCurp($t));
            }
        });
    }

    public function nombramientos(): HasMany
    {
        return $this->hasMany(Nombramiento::class);
    }

    public function cuentasBancarias(): HasMany
    {
        return $this->hasMany(CuentaBancaria::class);
    }

    public function incidencias(): HasMany
    {
        return $this->hasMany(Incidencia::class);
    }

    public function asistencias(): HasMany
    {
        return $this->hasMany(AsistenciaDiaria::class);
    }

    /** Área (departamento) en la que está adscrita la persona en una fecha, según su nombramiento vigente → plaza. */
    public function departamentoEn(string $fecha): ?int
    {
        $n = $this->nombramientos()->vigentesEn($fecha)->with('plaza')->orderByDesc('fecha_inicio')->first();

        return $n?->plaza?->departamento_id;
    }
}
