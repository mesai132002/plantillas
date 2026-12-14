<?php

namespace App\Domains\Seguridad\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** Rol de acceso (superadmin, rh, jefe_area…). Permisos: CatalogosSeeder. */
class Rol extends Model
{
    protected $table = 'roles';
    protected $guarded = ['id'];

    public function permisos(): BelongsToMany
    {
        return $this->belongsToMany(Permiso::class, 'permiso_rol', 'rol_id', 'permiso_id');
    }

    public function usuarios(): BelongsToMany
    {
        return $this->belongsToMany(\App\Models\User::class, 'rol_usuario', 'rol_id', 'usuario_id');
    }
}
