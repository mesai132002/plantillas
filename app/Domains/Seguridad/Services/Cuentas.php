<?php

namespace App\Domains\Seguridad\Services;

use App\Domains\Seguridad\Models\Rol;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Altas y cambios de cuentas (2026-12-09, A2). Lo usan las pantallas /administracion/cuentas y /mi-cuenta.
 * Cada cambio deja su evento en la bitácora; NUNCA con la contraseña (ni su hash).
 *
 * Candados:
 *  - Nadie se desactiva ni se quita el rol «superadmin» a sí mismo (para no quedarse fuera por un clic).
 *  - Siempre queda al menos UNA cuenta activa con «superadmin».
 *  - Al desactivar una cuenta o cambiarle la contraseña, sus tokens de la API se borran y su sesión web termina en la
 *    siguiente página (middleware CuentaActiva / cambia el remember_token).
 *
 * $areas = [departamento_id => puede_capturar (bool)]  (tabla usuario_departamento, para jefes de área).
 */
class Cuentas
{
    public function __construct(private Bitacora $bitacora) {}

    public function crear(array $datos, array $rolIds, array $areas): User
    {
        return DB::transaction(function () use ($datos, $rolIds, $areas) {
            $u = User::create([
                'nombre' => trim($datos['nombre']), 'email' => mb_strtolower(trim($datos['email'])),
                'password' => $datos['password'], 'activo' => (bool) ($datos['activo'] ?? true),
            ]);
            $u->roles()->sync($rolIds);
            $u->departamentos()->sync($this->filasAreas($areas));

            $this->bitacora->registrar('usuario.creado', 'usuario', $u->id, [
                'email' => $u->email, 'activo' => $u->activo, 'roles' => $this->clavesRol($rolIds), 'areas' => $areas, 'via' => 'panel',
            ]);

            return $u;
        });
    }

    public function actualizar(User $u, array $datos, array $rolIds, array $areas, User $quien): User
    {
        $activo = (bool) ($datos['activo'] ?? false);
        $superadmin = Rol::where('clave', 'superadmin')->value('id');

        if ($u->is($quien) && ! $activo) {
            throw ValidationException::withMessages(['activo' => 'No puedes desactivar tu propia cuenta.']);
        }
        if ($u->is($quien) && $superadmin && $u->roles()->whereKey($superadmin)->exists() && ! in_array($superadmin, $rolIds)) {
            throw ValidationException::withMessages(['roles' => 'No puedes quitarte el rol de superadministrador.']);
        }

        return DB::transaction(function () use ($u, $datos, $rolIds, $areas, $activo, $superadmin) {
            $antes = [
                'nombre' => $u->nombre, 'email' => $u->email, 'activo' => $u->activo,
                'roles' => $u->roles()->orderBy('clave')->pluck('clave')->all(),
                'areas' => $u->departamentos()->get()->mapWithKeys(fn ($d) => [$d->id => (bool) $d->pivot->puede_capturar])->all(),
            ];

            $u->forceFill(['nombre' => trim($datos['nombre']), 'email' => mb_strtolower(trim($datos['email'])), 'activo' => $activo])->save();
            $u->roles()->sync($rolIds);
            $u->departamentos()->sync($this->filasAreas($areas));

            // Solo si ESTE cambio le quita a la cuenta ser superadmin activa (antes lo era y ahora no). Así, editar cualquier otra
            // cuenta nunca se bloquea, aunque la base no tenga superadmin (2026-12-11: lo marcó AdministracionWebTest).
            $eraSuperadmin = $antes['activo'] && in_array('superadmin', $antes['roles'], true);
            $esSuperadmin = $activo && in_array((int) $superadmin, array_map('intval', $rolIds), true);
            if ($superadmin && $eraSuperadmin && ! $esSuperadmin && $this->superadminsActivos($superadmin) === 0) {
                throw ValidationException::withMessages(['roles' => 'Debe quedar al menos una cuenta activa con el rol de superadministrador.']);
            }
            if ($antes['activo'] && ! $activo) {
                $u->tokens()->delete();
                $u->forceFill(['remember_token' => Str::random(60)])->save();
            }

            $despues = ['nombre' => $u->nombre, 'email' => $u->email, 'activo' => $u->activo,
                'roles' => $this->clavesRol($rolIds), 'areas' => $areas];
            $cambios = [];
            foreach ($despues as $campo => $valor) {
                if ($antes[$campo] != $valor) {
                    $cambios[$campo] = ['antes' => $antes[$campo], 'despues' => $valor];
                }
            }
            if ($cambios) {
                $this->bitacora->registrar('usuario.actualizado', 'usuario', $u->id, $cambios);
            }

            return $u;
        });
    }

    /** El superadmin (permiso usuarios.gestionar) le pone una contraseña nueva a otra cuenta. */
    public function restablecerContrasena(User $u, string $nueva): void
    {
        DB::transaction(function () use ($u, $nueva) {
            $u->forceFill(['password' => $nueva, 'remember_token' => Str::random(60)])->save();
            $u->tokens()->delete();
            $this->bitacora->registrar('usuario.contrasena_restablecida', 'usuario', $u->id, ['tokens_api' => 'borrados']);
        });
    }

    /** Cada quien la suya, con la actual. */
    public function cambiarPropia(User $u, string $actual, string $nueva): void
    {
        if (! Hash::check($actual, $u->password)) {
            throw ValidationException::withMessages(['actual' => 'La contraseña actual no es correcta.']);
        }
        if (Hash::check($nueva, $u->password)) {
            throw ValidationException::withMessages(['password' => 'La contraseña nueva debe ser distinta de la actual.']);
        }
        DB::transaction(function () use ($u, $nueva) {
            $u->forceFill(['password' => $nueva, 'remember_token' => Str::random(60)])->save();
            $this->bitacora->registrar('usuario.contrasena_cambiada', 'usuario', $u->id, ['por' => 'la misma cuenta']);
        });
    }

    /** Cuenta las superadmin activas bloqueando sus filas (FOR UPDATE), para que dos cambios a la vez no dejen cero. */
    private function superadminsActivos(int $rolId): int
    {
        return User::where('activo', true)->whereHas('roles', fn ($q) => $q->whereKey($rolId))->lockForUpdate()->pluck('id')->count();
    }

    private function clavesRol(array $rolIds): array
    {
        return Rol::whereIn('id', $rolIds)->orderBy('clave')->pluck('clave')->all();
    }

    /** [id => bool] → filas del pivote. */
    private function filasAreas(array $areas): array
    {
        $filas = [];
        foreach ($areas as $id => $captura) {
            $filas[(int) $id] = ['puede_capturar' => (bool) $captura];
        }

        return $filas;
    }
}
