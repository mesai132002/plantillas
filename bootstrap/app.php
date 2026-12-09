<?php
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
return Application::configure(basePath: dirname(__DIR__))
    // 2026-12-07: + web (portada / Tablero). Antes solo api, y routes/web.php no se cargaba.
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php', health: '/up')
    ->withMiddleware(function (Middleware $middleware): void {
        // 2026-12-08: «permiso:clave» (antes «permission:»), con la tabla «permisos».
        $middleware->alias(['permiso' => \App\Http\Middleware\RequierePermiso::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {})
    ->create();
