<?php

namespace App\Models;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Seguridad\Models\Rol;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Cuenta de acceso (tabla «usuarios», 2026-12-08). Permisos propios: roles → permisos (sin paquetes externos).
 * - tienePermiso('asistencia.validar') lo usa el middleware «permiso:…» (routes/api.php).
 * - departamentos(): áreas autorizadas (jefes de área). Con «asistencia.todas_las_areas» (RH, superadmin) ve todas.
 */
class User extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $table = 'usuarios';
    protected $fillable = ['nombre', 'email', 'password', 'activo', 'empleado_id'];
    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'activo' => 'boolean', 'ultimo_acceso_en' => 'datetime'];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Rol::class, 'rol_usuario', 'usuario_id', 'rol_id');
    }

    public function departamentos(): BelongsToMany
    {
        return $this->belongsToMany(Departamento::class, 'usuario_departamento', 'usuario_id', 'departamento_id')
            ->withPivot('puede_capturar')->withTimestamps();
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }

    public function tienePermiso(string $permiso): bool
    {
        return $this->activo && $this->roles()->whereHas('permisos', fn ($q) => $q->where('clave', $permiso))->exists();
    }

    /** ¿Puede ver (o capturar, con $capturar) la asistencia de esta área? */
    public function puedeAtenderDepartamento(?int $departamentoId, bool $capturar = false): bool
    {
        if ($this->tienePermiso('asistencia.todas_las_areas')) {
            return true;
        }
        if ($departamentoId === null) {
            return false;
        }
        $q = $this->departamentos()->where('departamentos.id', $departamentoId);

        return $capturar ? $q->wherePivot('puede_capturar', true)->exists() : $q->exists();
    }
}
