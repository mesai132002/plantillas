<?php

namespace App\Domains\Organizacion\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Área o subdirección (árbol dentro de una dirección). El ÁREA es la «adscripción» de asistencia y de las cuentas de jefe de área.
 * 2026-12-18 (A7): Dirección › Subdirección › Área como en el Excel de RH. nivel = subdireccion | area; un área cuelga de su
 * subdirección (parent_id). nombre_busqueda = el nombre en MAYÚSCULAS, sin acentos ni dobles espacios: así se encuentra el área por
 * el nombre que da RH (único entre las áreas vivas). Se llena solo al guardar.
 */
class Departamento extends Model
{
    use SoftDeletes;

    public const AREA = 'area';

    public const SUBDIRECCION = 'subdireccion';

    protected $table = 'departamentos';
    protected $guarded = ['id', 'nombre_busqueda'];
    protected $casts = ['activo' => 'boolean'];
    protected $attributes = ['nivel' => self::AREA];

    protected static function booted(): void
    {
        static::saving(function (self $d) {
            if ($d->isDirty('nombre') || $d->nombre_busqueda === null) {
                $d->nombre_busqueda = self::normalizarNombre((string) $d->nombre);
            }
        });
    }

    /** «Área de  Atención  ciudadana» → «AREA DE ATENCION CIUDADANA». */
    public static function normalizarNombre(string $nombre): string
    {
        $s = mb_strtoupper(trim($nombre));
        $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U']);

        return preg_replace('/\s+/u', ' ', $s);
    }

    /** Solo áreas (no subdirecciones): selectores, filtros, cuentas y asistencia. */
    public function scopeAreas(Builder $q): Builder
    {
        return $q->where('departamentos.nivel', self::AREA);
    }

    /** El área viva con ese nombre (como lo escribe RH), o null. */
    public static function areaPorNombre(string $nombre): ?self
    {
        return static::areas()->where('nombre_busqueda', self::normalizarNombre($nombre))->first();
    }

    public function direccion(): BelongsTo
    {
        return $this->belongsTo(Direccion::class);
    }

    public function padre(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function hijos(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function plazas(): HasMany
    {
        return $this->hasMany(Plaza::class);
    }

    /** «DIRECCIÓN › SUBDIRECCIÓN › ÁREA» (sin la «(Sin subdirección)» de RH). */
    public function ruta(): string
    {
        $partes = [$this->direccion?->nombre, $this->nivel === self::AREA ? $this->padre?->nombre : null, $this->nombre];

        return implode(' › ', array_filter($partes, fn ($p) => filled($p) && ! str_starts_with((string) $p, '(Sin ')));
    }
}
