<?php

namespace App\Domains\Seguridad\Services;

use App\Domains\Personal\Models\Empleado;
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
 *
 * 2026-12-18 (A7b, D15): cuentas que entran con la MATRÍCULA. La de un trabajador (sin rol, con matrícula) se crea sin contraseña:
 * no entra hasta que alguien le genere una CONTRASEÑA TEMPORAL única (contrasenaTemporal: se enseña una sola vez, dura
 * DIAS_TEMPORAL días y se cambia al primer ingreso). RH (usuarios.contrasena_temporal) solo la da a cuentas de trabajador;
 * el superadmin (usuarios.gestionar), a cualquier otra. Nadie se la da a sí mismo. Nada de esto guarda la contraseña en la bitácora.
 */
class Cuentas
{
    /** Días que dura una contraseña temporal sin cambiarla. */
    public const DIAS_TEMPORAL = 7;

    private const ALFABETO = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(private Bitacora $bitacora) {}

    public function crear(array $datos, array $rolIds, array $areas): User
    {
        return DB::transaction(function () use ($datos, $rolIds, $areas) {
            $u = User::create([
                'nombre' => trim($datos['nombre']), 'email' => self::correo($datos['email'] ?? null),
                'matricula' => self::matricula($datos['matricula'] ?? null),
                'password' => $datos['password'], 'activo' => (bool) ($datos['activo'] ?? true),
            ]);
            $u->roles()->sync($rolIds);
            $u->departamentos()->sync($this->filasAreas($areas));

            $this->bitacora->registrar('usuario.creado', 'usuario', $u->id, [
                'email' => $u->email, 'matricula' => $u->matricula, 'activo' => $u->activo, 'roles' => $this->clavesRol($rolIds), 'areas' => $areas, 'via' => 'panel',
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
                'nombre' => $u->nombre, 'email' => $u->email, 'matricula' => $u->matricula, 'activo' => $u->activo,
                'roles' => $u->roles()->orderBy('clave')->pluck('clave')->all(),
                'areas' => $u->departamentos()->get()->mapWithKeys(fn ($d) => [$d->id => (bool) $d->pivot->puede_capturar])->all(),
            ];

            $u->forceFill(['nombre' => trim($datos['nombre']), 'email' => self::correo($datos['email'] ?? null),
                'matricula' => self::matricula($datos['matricula'] ?? null), 'activo' => $activo])->save();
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

            $despues = ['nombre' => $u->nombre, 'email' => $u->email, 'matricula' => $u->matricula, 'activo' => $u->activo,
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

    /**
     * Cambia un área por otra (2026-12-22; Alejandro: «si se registró mal») o, con $de = null, le asigna una más. Conserva si podía
     * capturar. Vale desde su siguiente página. Lo que ya capturó en el área anterior no se mueve (queda en el historial con su nombre).
     */
    public function cambiarArea(User $u, ?int $de, int $a): void
    {
        DB::transaction(function () use ($u, $de, $a) {
            User::whereKey($u->id)->lockForUpdate()->first();
            $hoy = $u->departamentos()->get()->mapWithKeys(fn ($d) => [$d->id => (bool) $d->pivot->puede_capturar])->all();
            if ($de !== null && ! array_key_exists($de, $hoy)) {
                throw ValidationException::withMessages(['area_de' => 'Esa cuenta ya no atiende el área que querías cambiar: recarga la página.']);
            }
            if (array_key_exists($a, $hoy)) {
                throw ValidationException::withMessages(['area_a' => 'Esa cuenta ya atiende esa área.']);
            }
            $captura = $de !== null ? $hoy[$de] : $u->tienePermiso('asistencia.capturar');
            if ($de !== null) {
                $u->departamentos()->detach($de);
            }
            $u->departamentos()->attach($a, ['puede_capturar' => $captura]);
            $this->bitacora->registrar('usuario.area_cambiada', 'usuario', $u->id, ['de' => $de, 'a' => $a, 'puede_capturar' => $captura]);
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
            $temporal = (bool) $u->debe_cambiar_contrasena;
            $u->forceFill(['password' => $nueva, 'remember_token' => Str::random(60), 'debe_cambiar_contrasena' => false])->save();
            $this->bitacora->registrar('usuario.contrasena_cambiada', 'usuario', $u->id, ['por' => 'la misma cuenta'] + ($temporal ? ['era_temporal' => true] : []));
        });
    }

    /** ¿$quien puede generarle una contraseña temporal a $cuenta? */
    public function puedeDarTemporal(User $quien, User $cuenta): bool
    {
        if ($quien->is($cuenta)) {
            return false;
        }
        if ($quien->tienePermiso('usuarios.gestionar')) {
            return true;
        }

        return $quien->tienePermiso('usuarios.contrasena_temporal') && self::esDeTrabajador($cuenta);
    }

    /** Cuenta de trabajador: entra con su matrícula y no tiene ningún rol (solo ve «Mi cuenta» por ahora). */
    public static function esDeTrabajador(User $cuenta): bool
    {
        return filled($cuenta->matricula) && ! $cuenta->roles()->exists();
    }

    /** La cuenta de una persona (por empleado_id o por matrícula), o null. */
    public function deEmpleado(Empleado $e): ?User
    {
        return User::where('empleado_id', $e->id)->orWhere('matricula', $e->matricula)->orderBy('id')->first();
    }

    /** Crea la cuenta de trabajador de una persona: sin rol, sin contraseña (no entra hasta la temporal). */
    public function crearDeTrabajador(Empleado $e, User $quien): User
    {
        if ($ya = $this->deEmpleado($e)) {
            return $ya;
        }

        return DB::transaction(function () use ($e, $quien) {
            $u = User::create(['nombre' => $e->nombre_completo, 'matricula' => $e->matricula, 'empleado_id' => $e->id, 'activo' => true]);
            $this->bitacora->registrar('usuario.creado', 'usuario', $u->id, ['matricula' => $u->matricula, 'empleado_id' => $e->id,
                'roles' => [], 'via' => 'ficha', 'por' => $quien->id]);

            return $u;
        });
    }

    /**
     * Genera y guarda una contraseña temporal; la regresa para enseñarla UNA sola vez. La cuenta debe cambiarla al entrar y vence en
     * DIAS_TEMPORAL días. Termina sus sesiones recordadas y borra sus tokens de la API.
     */
    public function contrasenaTemporal(User $cuenta, User $quien): string
    {
        if (! $this->puedeDarTemporal($quien, $cuenta)) {
            throw ValidationException::withMessages(['cuenta' => 'No puedes darle una contraseña temporal a esa cuenta.']);
        }
        $clave = implode('-', array_map(fn () => self::bloque(4), range(1, 3)));
        DB::transaction(function () use ($cuenta, $quien, $clave) {
            $cuenta->forceFill(['password' => $clave, 'debe_cambiar_contrasena' => true, 'contrasena_temporal_en' => now(),
                'contrasena_temporal_por' => $quien->id, 'remember_token' => Str::random(60)])->save();
            $cuenta->tokens()->delete();
            $this->bitacora->registrar('usuario.contrasena_temporal', 'usuario', $cuenta->id, ['por' => $quien->id, 'vence_en_dias' => self::DIAS_TEMPORAL]);
        });

        return $clave;
    }

    /** ¿La contraseña temporal de esta cuenta ya venció? */
    public static function temporalVencida(User $u): bool
    {
        return $u->debe_cambiar_contrasena && $u->contrasena_temporal_en !== null
            && $u->contrasena_temporal_en->lt(now()->subDays(self::DIAS_TEMPORAL));
    }

    /** Cuatro letras o números sin los que se confunden (0/O, 1/I/L). */
    private static function bloque(int $n): string
    {
        $s = '';
        for ($i = 0; $i < $n; $i++) {
            $s .= self::ALFABETO[random_int(0, strlen(self::ALFABETO) - 1)];
        }

        return $s;
    }

    private static function correo(?string $correo): ?string
    {
        return filled($correo) ? mb_strtolower(trim($correo)) : null;
    }

    private static function matricula(?string $matricula): ?string
    {
        return filled($matricula) ? trim($matricula) : null;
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
