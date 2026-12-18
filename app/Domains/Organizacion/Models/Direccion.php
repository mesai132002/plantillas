<?php

namespace App\Domains\Organizacion\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Dirección (2026-12-18, A7, D7; antes «Dependencia», tabla «dependencias»). Primer nivel del Excel de RH: Dirección › Subdirección ›
 * Área. Sus subdirecciones y áreas son departamentos (columna nivel).
 */
class Direccion extends Model
{
    use SoftDeletes;

    protected $table = 'direcciones';
    protected $guarded = ['id'];
    protected $casts = ['activo' => 'boolean'];

    public function departamentos(): HasMany
    {
        return $this->hasMany(Departamento::class);
    }

    public function areas(): HasMany
    {
        return $this->departamentos()->where('nivel', Departamento::AREA);
    }
}
