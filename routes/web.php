<?php
use App\Http\Controllers\Web\AdministracionController;
use App\Http\Controllers\Web\AsistenciaController;
use App\Http\Controllers\Web\CuentasController;
use App\Http\Controllers\Web\FichaController;
use App\Http\Controllers\Web\HorariosController;
use App\Http\Controllers\Web\ImportacionAsistenciaController;
use App\Http\Controllers\Web\ImportacionRhController;
use App\Http\Controllers\Web\MiCuentaController;
use App\Http\Controllers\Web\PermisosController;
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

    // Importar asistencia desde CSV/XLSX (2026-12-16, A3d): subir → revisar → aplicar todo o nada. Detalle en Web\ImportacionAsistenciaController.
    Route::prefix('asistencia/importar')->name('asistencia.importar')->middleware('permiso:asistencia.importar')
        ->controller(ImportacionAsistenciaController::class)->group(function () {
            Route::get('/plantilla', 'plantilla')->name('.plantilla');
            Route::post('/', 'subir')->name('.subir');
            Route::get('/{lote}', 'lote')->whereNumber('lote')->name('.lote');
            Route::post('/{lote}/aplicar', 'aplicar')->whereNumber('lote')->name('.aplicar');
            Route::post('/{lote}/descartar', 'descartar')->whereNumber('lote')->name('.descartar');
        });
    Route::get('/asistencia/importar', [ImportacionAsistenciaController::class, 'index'])->middleware('permiso:asistencia.importar')
        ->name('asistencia.importar');
    // El Excel de RH desde la misma página (2026-12-21, A8b): actualizar el personal o las asistencias. Solo RH; detalle en Web\ImportacionRhController.
    Route::prefix('asistencia/importar/rh')->name('asistencia.importar.rh')->middleware('permiso:asistencia.importar')
        ->controller(ImportacionRhController::class)->group(function () {
            Route::post('/partes', 'partes')->name('.partes');
            Route::post('/personal', 'personalSubir')->name('.personal.subir');
            Route::get('/personal/{lote}', 'personal')->whereNumber('lote')->name('.personal');
            Route::post('/personal/{lote}/aplicar', 'personalAplicar')->whereNumber('lote')->name('.personal.aplicar');
            Route::post('/personal/{lote}/descartar', 'personalDescartar')->whereNumber('lote')->name('.personal.descartar');
            Route::post('/asistencias', 'asistenciasSubir')->name('.asistencias.subir');
            Route::get('/asistencias/{subida}', 'asistencias')->where('subida', '[a-f0-9]{32}')->name('.asistencias');
            Route::post('/asistencias/{subida}/aplicar', 'asistenciasAplicar')->where('subida', '[a-f0-9]{32}')->name('.asistencias.aplicar');
            Route::post('/asistencias/{subida}/descartar', 'asistenciasDescartar')->where('subida', '[a-f0-9]{32}')->name('.asistencias.descartar');
        });

    // Horarios por capas, para RH (2026-12-16, A3f). Detalle en Web\HorariosController.
    Route::prefix('asistencia/horarios')->name('asistencia.horarios')->middleware('permiso:asistencia.horarios')
        ->controller(HorariosController::class)->group(function () {
            Route::get('/nuevo', 'create')->name('.nuevo');
            Route::post('/', 'store')->name('.guardar');
            Route::get('/{horario}/editar', 'edit')->whereNumber('horario')->name('.editar');
            Route::put('/{horario}', 'update')->whereNumber('horario')->name('.actualizar');
            Route::post('/{horario}/terminar', 'terminar')->whereNumber('horario')->name('.terminar');
        });
    Route::get('/asistencia/horarios', [HorariosController::class, 'index'])->middleware('permiso:asistencia.horarios')->name('asistencia.horarios');

    // Inhábiles y permisos (antes «Permisos y periodos»): los registra el área (o RH), los autoriza RH (2026-12-16 A3f por horas; 2026-12-17 A6 día completo,
    // vacaciones, día económico, incapacidad, comisión). Detalle en Web\PermisosController.
    Route::get('/asistencia/permisos', [PermisosController::class, 'index'])->name('asistencia.permisos');   // revisa permisos adentro
    Route::prefix('asistencia/permisos')->name('asistencia.permisos')->controller(PermisosController::class)->group(function () {
        Route::post('/', 'store')->middleware('permiso:asistencia.capturar')->name('.guardar');
        Route::post('/{permiso}/autorizar', 'autorizar')->whereNumber('permiso')->middleware('permiso:asistencia.permisos_autorizar')->name('.autorizar');
        Route::post('/{permiso}/rechazar', 'rechazar')->whereNumber('permiso')->middleware('permiso:asistencia.permisos_autorizar')->name('.rechazar');
        Route::post('/{permiso}/cambiar', 'cambiar')->whereNumber('permiso')->middleware('permiso:asistencia.permisos_autorizar')->name('.cambiar');
        Route::delete('/{permiso}', 'cancelar')->whereNumber('permiso')->middleware('permiso:asistencia.capturar')->name('.cancelar');
        // En grupo (2026-12-23): se revisa y luego se registra por partes; después, autorizar, anular o cancelar a todo el grupo.
        Route::get('/grupo/{grupo}', 'grupo')->where('grupo', '[a-f0-9]{32}')->middleware('permiso:asistencia.capturar')->name('.grupo');
        Route::post('/grupo/{grupo}/registrar', 'grupoRegistrar')->where('grupo', '[a-f0-9]{32}')->middleware('permiso:asistencia.capturar')->name('.grupo.registrar');
        Route::post('/grupo/{grupo}/descartar', 'grupoDescartar')->where('grupo', '[a-f0-9]{32}')->middleware('permiso:asistencia.capturar')->name('.grupo.descartar');
        Route::post('/grupo/{grupo}/autorizar', 'grupoAutorizar')->where('grupo', '[a-f0-9]{32}')->middleware('permiso:asistencia.permisos_autorizar')->name('.grupo.autorizar');
        Route::post('/grupo/{grupo}/rechazar', 'grupoRechazar')->where('grupo', '[a-f0-9]{32}')->middleware('permiso:asistencia.permisos_autorizar')->name('.grupo.rechazar');
        Route::post('/grupo/{grupo}/cancelar', 'grupoCancelar')->where('grupo', '[a-f0-9]{32}')->middleware('permiso:asistencia.capturar')->name('.grupo.cancelar');
    });

    // Ficha de la persona y su cuenta de trabajador (2026-12-18, A7b). Detalle en Web\FichaController.
    Route::get('/personal', [FichaController::class, 'buscar'])->middleware('permiso:asistencia.ver')->name('personal');
    Route::get('/personal/{empleado}', [FichaController::class, 'ficha'])->whereNumber('empleado')->middleware('permiso:asistencia.ver')->name('personal.ficha');
    Route::post('/personal/{empleado}/cuenta', [FichaController::class, 'cuenta'])->whereNumber('empleado')
        ->middleware('permiso:usuarios.contrasena_temporal')->name('personal.cuenta');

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
            Route::put('/{usuario}/area', 'area')->whereNumber('usuario')->name('area');   // 2026-12-22: cambiar un área mal registrada
            Route::put('/{usuario}/contrasena', 'contrasena')->whereNumber('usuario')->name('contrasena');
            Route::post('/{usuario}/temporal', 'temporal')->whereNumber('usuario')->name('temporal');   // 2026-12-18, A7b
        });
});
