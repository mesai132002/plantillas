<?php
use App\Http\Controllers\Web\AdministracionController;
use App\Http\Controllers\Web\AsistenciaController;
use App\Http\Controllers\Web\CuentasController;
use App\Http\Controllers\Web\MiCuentaController;
use App\Http\Controllers\Web\SesionController;
use App\Http\Controllers\Web\TableroController;
use Illuminate\Support\Facades\Route;

// Portada / Tablero (2026-12-07): resources/views/tablero/index.blade.php. Abierta a todos; los datos reales o de muestra los
// decide el interruptor del panel de administración (2026-12-09).
Route::get('/', [TableroController::class, 'index'])->name('tablero');

// Lo que antes respondía «/» (estado de la API, para monitoreo). La marca sale de config/plantillas.php («Plantillas» en el servidor).
Route::get('/estado', fn () => response()->json(['application' => config('plantillas.marca'), 'status' => 'api-ready']))->name('estado');

// Inicio de sesión web (2026-12-09, A2). Límite de intentos dentro de SesionController.
Route::middleware('guest')->group(function () {
    Route::get('/entrar', [SesionController::class, 'formulario'])->name('entrar');
    Route::post('/entrar', [SesionController::class, 'entrar'])->name('entrar.enviar');
});

Route::middleware('auth')->group(function () {
    Route::post('/salir', [SesionController::class, 'salir'])->name('salir');

    // Mi cuenta: datos propios y cambio de la contraseña propia.
    Route::get('/mi-cuenta', [MiCuentaController::class, 'mostrar'])->name('mi-cuenta');
    Route::put('/mi-cuenta/contrasena', [MiCuentaController::class, 'contrasena'])->name('mi-cuenta.contrasena');

    // Asistencia (2026-12-14 A3a consulta; 2026-12-15 A3b captura y validación, A3c cierre del día). Detalle de cada ruta en Web\AsistenciaController.
    Route::get('/asistencia', [AsistenciaController::class, 'index'])->middleware('permiso:asistencia.ver')->name('asistencia');
    Route::prefix('asistencia')->name('asistencia')->controller(AsistenciaController::class)->group(function () {
        Route::post('/validar-dia', 'validarDia')->middleware('permiso:asistencia.validar')->name('.validar-dia');
        Route::post('/cerrar-dia', 'cerrarDia')->middleware('permiso:asistencia.cerrar')->name('.cerrar-dia');
        Route::post('/reabrir-dia', 'reabrirDia')->middleware('permiso:asistencia.reabrir')->name('.reabrir-dia');
        Route::get('/persona/{empleado}', 'persona')->whereNumber('empleado')->middleware('permiso:asistencia.ver')->name('.persona');
        Route::put('/persona/{empleado}/dia', 'guardar')->whereNumber('empleado')->middleware('permiso:asistencia.capturar')->name('.dia.guardar');
        Route::post('/persona/{empleado}/validar', 'validar')->whereNumber('empleado')->middleware('permiso:asistencia.validar')->name('.dia.validar');
        Route::delete('/persona/{empleado}/dia', 'quitar')->whereNumber('empleado')->middleware('permiso:asistencia.capturar')->name('.dia.quitar');
    });

    // Panel de administración: el controlador revisa «parametros.gestionar» o «usuarios.gestionar».
    Route::get('/administracion', [AdministracionController::class, 'index'])->name('administracion');
    Route::put('/administracion/datos-reales', [AdministracionController::class, 'datosReales'])
        ->middleware('permiso:parametros.gestionar')->name('administracion.datos-reales');

    // Cuentas, roles y áreas de cada jefe; contraseña de otros.
    Route::middleware('permiso:usuarios.gestionar')->prefix('administracion/cuentas')->name('cuentas.')
        ->controller(CuentasController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/nueva', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('/{usuario}/editar', 'edit')->whereNumber('usuario')->name('edit');
            Route::put('/{usuario}', 'update')->whereNumber('usuario')->name('update');
            Route::put('/{usuario}/contrasena', 'contrasena')->whereNumber('usuario')->name('contrasena');
        });
});
