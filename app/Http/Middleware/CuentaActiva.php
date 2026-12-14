<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Saca de la sesión web a una cuenta que se desactivó mientras estaba dentro (2026-12-09, A2). Va en el grupo «web»
 * (bootstrap/app.php). En la API no hace falta: al desactivar una cuenta se borran sus tokens (Services\Cuentas).
 */
class CuentaActiva
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = Auth::guard('web')->user();
        if ($usuario && ! $usuario->activo) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('entrar')->withErrors(['email' => 'Tu cuenta está inactiva. Pide ayuda al administrador.']);
        }

        return $next($request);
    }
}
