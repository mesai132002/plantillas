<?php

namespace App\Domains\Personal\Models;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Personal\Services\Adscripciones;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * La persona (2026-12-08, de «etapas 1-8»).
 * 2026-12-18 (A7): como la da RH. «matricula» (antes numero_empleado, D7) y «nombre_completo» tal cual viene en el Excel; nombre y
 * apellidos son opcionales (si se dan y falta nombre_completo, se arma con ellos). CURP, RFC, NSS, nacimiento y sexo están en
 * datos_personales (D14, opcional). Dónde trabaja: adscripciones (Personal\Services\Adscripciones).
 * Datos de prueba: siempre sintéticos (SYN-…, «PERSONA SINTETICA»).
 */
class Empleado extends Model
{
    use SoftDeletes;

    protected $table = 'empleados';
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(function (self $e) {
            $e->matricula = trim((string) $e->matricula);
            if (! filled($e->nombre_completo)) {
                $e->nombre_completo = trim(preg_replace('/\s+/u', ' ', "{$e->nombre} {$e->apellido_paterno} {$e->apellido_materno}"));
            }
        });
    }

    /** Busca por matrícula o nombre, o por CURP exacta (en sus datos personales, vía hash). */
    public function scopeBuscar(Builder $q, ?string $termino): Builder
    {
        if (! filled($termino)) {
            return $q;
        }
        $t = trim($termino);

        return $q->where(function ($w) use ($t) {
            $w->where('empleados.matricula', 'ilike', "%{$t}%")
                ->orWhere('empleados.nombre_completo', 'ilike', '%'.preg_replace('/\s+/u', '%', $t).'%');
            if (preg_match('/^[A-Za-z]{4}\d{6}[A-Za-z0-9]{8}$/', $t)) {
                $w->orWhereHas('datosPersonales', fn ($d) => $d->where('curp_hash', DatoPersonal::hashCurp($t)));
            }
        });
    }

    public function datosPersonales(): HasOne
    {
        return $this->hasOne(DatoPersonal::class);
    }

    public function adscripciones(): HasMany
    {
        return $this->hasMany(Adscripcion::class);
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

    /** Área en la que trabaja la persona en una fecha (su adscripción; 2026-12-18, antes nombramiento → plaza). */
    public function departamentoEn(string $fecha): ?int
    {
        return app(Adscripciones::class)->areaEn($this->id, $fecha);
    }
}
