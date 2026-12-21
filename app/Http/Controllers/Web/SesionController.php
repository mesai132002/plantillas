<?php

namespace App\Http\Controllers\Web;

use App\Domains\Seguridad\Services\Bitacora;
use App\Domains\Seguridad\Services\Cuentas;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Inicio de sesión web (2026-12-09, A2). Sin Breeze ni Node: sesión de Laravel (guardia «web», tabla «usuarios»).
 *
 *   GET  /entrar  formulario (route 'entrar')          POST /entrar  entrar (route 'entrar.enviar')
 *   POST /salir   salir (route 'salir')
 *
 * - Solo entran cuentas activas. El mensaje de error es el mismo para correo inexistente, contraseña mala o cuenta inactiva
 *   (no le dice a nadie qué correos existen).
 * - Límite: INTENTOS por correo + dirección IP; al llegar, espera BLOQUEO segundos (y queda un evento «sesion.bloqueada»).
 * - Al entrar: sesión nueva (evita fijación de sesión), «ultimo_acceso_en» y un evento «sesion.iniciada» en la bitácora.
 * - La API sigue con tokens (AuthController, POST /api/auth/login); esto es solo para las pantallas.
 * - 2026-12-18 (A7b, D15): se entra con el CORREO o con la MATRÍCULA (el campo sigue llamándose «email»). Una cuenta sin contraseña
 *   no entra. Con contraseña temporal: si ya venció (Cuentas::DIAS_TEMPORAL) no entra; si no, entra directo a «Mi cuenta» a
 *   cambiarla (y el middleware DebeCambiarContrasena no la deja ir a otra página antes).
 */
class SesionController
{
    private const INTENTOS = 5;
    private const BLOQUEO = 300;

    public function formulario(): View
    {
        return view('sesion.entrar');
    }

    public function entrar(Request $request, Bitacora $bitacora): RedirectResponse
    {
        $d = $request->validate(['email' => 'required|string|max:255', 'password' => 'required|string|max:255'],
            ['email.required' => 'Escribe tu correo o tu matrícula.']);
        $escrito = trim($d['email']);
        $esCorreo = str_contains($escrito, '@');
        $correo = $esCorreo ? mb_strtolower($escrito) : $escrito;
        $llave = 'entrar|'.mb_strtolower($correo).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($llave, self::INTENTOS)) {
            $faltan = RateLimiter::availableIn($llave);
            throw ValidationException::withMessages([
                'email' => 'Demasiados intentos. Espera '.ceil($faltan / 60).' min y vuelve a intentar.',
            ]);
        }

        if (! Auth::attempt([$esCorreo ? 'email' : 'matricula' => $correo, 'password' => $d['password'], 'activo' => true], $request->boolean('recordar'))) {
            RateLimiter::hit($llave, self::BLOQUEO);
            if (RateLimiter::attempts($llave) === self::INTENTOS) {
                $bitacora->registrar('sesion.bloqueada', 'usuario', null, ['email' => $correo, 'ip' => $request->ip()]);
            }
            throw ValidationException::withMessages(['email' => 'El correo o la contraseña no son correctos, o la cuenta está inactiva.']);
        }
        if (Cuentas::temporalVencida($request->user())) {
            Auth::guard('web')->logout();
            throw ValidationException::withMessages(['email' => 'Tu contraseña temporal venció (dura '.Cuentas::DIAS_TEMPORAL.' días). Pide una nueva a Recursos Humanos.']);
        }

        RateLimiter::clear($llave);
        $request->session()->regenerate();
        $usuario = $request->user();
        $usuario->forceFill(['ultimo_acceso_en' => now()])->save();
        $bitacora->registrar('sesion.iniciada', 'usuario', $usuario->id, ['ip' => $request->ip()]);

        if ($usuario->debe_cambiar_contrasena) {
            return redirect()->route('mi-cuenta')->with('aviso', 'Entraste con una contraseña temporal: cámbiala por una tuya para seguir.');
        }

        return redirect()->intended(route('tablero'));
    }

    public function salir(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('tablero');
    }
}
