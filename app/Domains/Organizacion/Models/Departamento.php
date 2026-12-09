<?php

namespace App\Domains\Organizacion\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Área (árbol dentro de una dependencia). Es la «adscripción» de asistencia y de las cuentas de jefe de área. */
class Departamento extends Model
{
    use SoftDeletes;

    protected $table = 'departamentos';
    protected $guarded = ['id'];
    protected $casts = ['activo' => 'boolean'];

    public function dependencia(): BelongsTo
    {
        return $this->belongsTo(Dependencia::class);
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
}
