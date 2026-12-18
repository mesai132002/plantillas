<?php

namespace App\Models;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Seguridad\Models\Rol;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\HasApiTokens;

/**
 * Cuenta de acceso (tabla «usuarios», 2026-12-08). Permisos propios: roles → permisos (sin paquetes externos).
 * - tienePermiso('asistencia.validar') lo usa el middleware «permiso:…» (routes/api.php).
 * - departamentos(): áreas autorizadas (jefes de área). Con «asistencia.todas_las_areas» (RH, superadmin) ve todas.
 * - clavesPermiso(): todas sus claves en UNA consulta (2026-12-09, A2): el menú y el encabezado (layouts/app) la usan una vez por página.
 * - Las cuentas se crean y cambian en /administracion/cuentas (App\Domains\Seguridad\Services\Cuentas) o con «artisan usuarios:crear».
 * - 2026-12-18 (A7, P13): una cuenta puede entrar con su correo o con su MATRÍCULA (las que crea la carga de la plantilla de RH no
 *   traen correo). «password» vacío = todavía no puede entrar (RH le genera una contraseña temporal única, que se cambia al primer
 *   ingreso: debe_cambiar_contrasena). Pantallas y entrada con matrícula: A7b.
 */
class User extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $table = 'usuarios';
    protected $fillable = ['nombre', 'email', 'matricula', 'password', 'activo', 'empleado_id', 'debe_cambiar_contrasena',
        'contrasena_temporal_en', 'contrasena_temporal_por'];
    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return ['password' => 'hashed', 'activo' => 'boolean', 'ultimo_acceso_en' => 'datetime', 'debe_cambiar_contrasena' => 'boolean',
            'contrasena_temporal_en' => 'datetime'];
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

    /** Claves de permiso de la cuenta (sin repetir). Una cuenta inactiva no tiene ninguna. */
    public function clavesPermiso(): array
    {
        if (! $this->activo || ! $this->exists) {
            return [];
        }

        return DB::table('permisos')
            ->join('permiso_rol', 'permiso_rol.permiso_id', '=', 'permisos.id')
            ->join('rol_usuario', 'rol_usuario.rol_id', '=', 'permiso_rol.rol_id')
            ->where('rol_usuario.usuario_id', $this->id)
            ->distinct()->orderBy('permisos.clave')->pluck('permisos.clave')->all();
    }

    /** ¿Tiene al menos uno de estos permisos? (menú: una entrada puede pedir varios). */
    public function tieneAlgunPermiso(array $permisos): bool
    {
        return (bool) array_intersect($permisos, $this->clavesPermiso());
    }

    /** Dos letras para el círculo del encabezado («ADMINISTRADOR DEMO» → «AD»). */
    public function iniciales(): string
    {
        $palabras = array_values(array_filter(preg_split('/\s+/u', trim((string) $this->nombre)) ?: []));
        $letras = array_map(fn ($p) => mb_substr($p, 0, 1), array_slice($palabras, 0, 2));

        return mb_strtoupper(implode('', $letras)) ?: '?';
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
