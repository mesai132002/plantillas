<?php
use App\Http\Controllers\Web\TableroController;
use Illuminate\Support\Facades\Route;

// Portada / Tablero (2026-12-07): resources/views/tablero/index.blade.php. Pendiente: inicio de sesión web antes de datos reales.
Route::get('/', [TableroController::class, 'index'])->name('tablero');

// Lo que antes respondía «/» (estado de la API, para monitoreo). La marca sale de config/plantillas.php («Plantillas» en el servidor).
Route::get('/estado', fn () => response()->json(['application' => config('plantillas.marca'), 'status' => 'api-ready']))->name('estado');
