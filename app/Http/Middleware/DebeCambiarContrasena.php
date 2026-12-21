<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Una cuenta que entró con contraseña temporal solo puede ir a «Mi cuenta» (para cambiarla) o salir (2026-12-18, A7b, D15). Va en el
 * grupo «web» (bootstrap/app.php), después de CuentaActiva. La API no la usa: esas cuentas no tienen token hasta que la cambian.
 */
class DebeCambiarContrasena
{
    public function handle(Request $request, Closure $next): Response
    {
        $u = $request->user();
        if ($u && $u->debe_cambiar_contrasena && ! $request->routeIs('mi-cuenta', 'mi-cuenta.contrasena', 'salir')) {
            return redirect()->route('mi-cuenta')->with('aviso', 'Antes de seguir, cambia tu contraseña temporal por una tuya (mínimo 12 caracteres).');
        }

        return $next($request);
    }
}
