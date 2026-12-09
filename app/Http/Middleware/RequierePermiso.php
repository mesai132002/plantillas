<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** «permiso:clave» en las rutas (2026-12-08; antes «permission:…»). Claves: database/seeders/CatalogosSeeder.php. */
class RequierePermiso
{
    public function handle(Request $request, Closure $next, string $permiso): Response
    {
        $usuario = $request->user();
        abort_unless($usuario && $usuario->tienePermiso($permiso), 403, 'Permiso insuficiente.');

        return $next($request);
    }
}
