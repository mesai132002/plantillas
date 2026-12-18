<?php

use App\Http\Controllers\Api\AsistenciaController;
use App\Http\Controllers\Api\NominaController;
use App\Http\Controllers\Api\PersonalController;
use App\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

/*
 * API (2026-12-08: rutas, campos y permisos en español, sobre las tablas nuevas). Todas con token de Sanctum, salvo login, y con
 * «permiso:clave» (claves y roles en database/seeders/CatalogosSeeder.php). Detalle de cada una en su controlador.
 */
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/departamentos', [PersonalController::class, 'departamentos'])->middleware('permiso:personal.ver');
    Route::post('/departamentos', [PersonalController::class, 'crearDepartamento'])->middleware('permiso:personal.editar');
    Route::get('/empleados', [PersonalController::class, 'empleados'])->middleware('permiso:personal.ver');
    Route::post('/empleados', [PersonalController::class, 'crearEmpleado'])->middleware('permiso:personal.editar');
    Route::post('/empleados/{empleado}/adscripciones', [PersonalController::class, 'crearAdscripcion'])->middleware('permiso:personal.editar');
    Route::post('/empleados/{empleado}/nombramientos', [PersonalController::class, 'crearNombramiento'])->middleware('permiso:personal.editar');

    Route::get('/asistencia', [AsistenciaController::class, 'index'])->middleware('permiso:asistencia.ver');
    Route::post('/asistencia/importar', [AsistenciaController::class, 'importar'])->middleware('permiso:asistencia.importar');
    Route::post('/asistencia', [AsistenciaController::class, 'guardar'])->middleware('permiso:asistencia.capturar');
    Route::delete('/asistencia/{registro}', [AsistenciaController::class, 'quitar'])->middleware('permiso:asistencia.capturar');
    Route::post('/asistencia/{registro}/validar', [AsistenciaController::class, 'validar'])->middleware('permiso:asistencia.validar');
    Route::get('/asistencia/{registro}/historial', [AsistenciaController::class, 'historial'])->middleware('permiso:asistencia.ver');

    Route::post('/nominas', [NominaController::class, 'crear'])->middleware('permiso:nomina.crear');
    Route::post('/nominas/{nomina}/calcular', [NominaController::class, 'calcular'])->middleware('permiso:nomina.calcular');
    Route::post('/nominas/{nomina}/enviar', [NominaController::class, 'enviar'])->middleware('permiso:nomina.enviar');
    Route::post('/nominas/{nomina}/autorizar', [NominaController::class, 'autorizar'])->middleware('permiso:nomina.autorizar');
    Route::post('/nominas/{nomina}/cerrar', [NominaController::class, 'cerrar'])->middleware('permiso:nomina.cerrar');
    Route::post('/tesoreria/nominas/{nomina}/dispersion', [NominaController::class, 'dispersion'])->middleware('permiso:tesoreria.dispersar');
    Route::post('/cfdi/nominas/{nomina}/solicitar', [NominaController::class, 'cfdi'])->middleware('permiso:cfdi.timbrar');
    Route::post('/contabilidad/nominas/{nomina}/poliza', [NominaController::class, 'poliza'])->middleware('permiso:contabilidad.polizar');
});
