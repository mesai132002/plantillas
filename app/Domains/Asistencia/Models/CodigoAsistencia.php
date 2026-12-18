<?php

namespace App\Domains\Asistencia\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Los códigos del día: los 11 del sistema de asistencia de RH (A, F, I, C, P, DF, B, D, V, R, DE), el 12 «PED» Permiso de día
 * completo y el 13 «PEH» Permiso por horas (A6; 2026-12-18: antes un solo «PE», Ivan pidió distinguirlos). Catálogo en
 * CatalogosSeeder; uno nuevo no necesita migración.
 */
class CodigoAsistencia extends Model
{
    /** Permiso de día completo (A6): no viene ese día, con aviso. */
    public const PERMISO_DIA = 'PED';

    /** Permiso por horas (A3f/A6): llega tarde o sale antes, con aviso; el día guarda su llegada y su salida. */
    public const PERMISO_HORAS = 'PEH';

    /** Los dos permisos: nunca descuentan por sí solos; RH los confirma o los cambia (Web\PermisosController). */
    public const PERMISOS = [self::PERMISO_DIA, self::PERMISO_HORAS];

    protected $table = 'codigos_asistencia';
    protected $guarded = ['id'];
    protected $casts = ['cuenta_como_asistencia' => 'boolean', 'descuenta_en_nomina' => 'boolean', 'cuenta_como_retardo' => 'boolean', 'requiere_documento' => 'boolean', 'activo' => 'boolean'];

    /** id del código por su clave (A, F, B…). */
    public static function idDe(string $clave): int
    {
        return (int) static::where('clave', $clave)->valueOrFail('id');
    }

    /**
     * ¿El día guarda hora de llegada y de salida con este código? Los que cuentan como asistencia (A, C, R) y el Permiso por
     * horas «PEH» (llegó tarde o salió antes con permiso, y la jornada se sigue revisando; Ivan, 2026-12-17, P2). El de día
     * completo «PED» no lleva horas (2026-12-18).
     */
    public function admiteHoras(): bool
    {
        return $this->cuenta_como_asistencia || $this->clave === self::PERMISO_HORAS;
    }

    /** Claves que guardan horas (para la pantalla del día: data-solo-codigo). */
    public static function clavesConHoras(): array
    {
        return static::where('activo', true)->get()->filter->admiteHoras()->pluck('clave')->values()->all();
    }
}
