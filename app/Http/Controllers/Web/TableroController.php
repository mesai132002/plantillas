<?php

namespace App\Http\Controllers\Web;

use App\Services\Tablero\Resumen;
use Illuminate\Contracts\View\View;

/**
 * Portada / Tablero: GET / (route 'tablero'). 2026-12-07.
 * Diseño: la maqueta original del tablero (carpeta de originales, local), llevada a la estructura de SIMIT
 * (layout + componentes x-ui.* + public/css/tablero-ui.css). Vista: resources/views/tablero/index.blade.php.
 */
class TableroController
{
    public function index(Resumen $resumen): View
    {
        $hoy = now()->locale('es');

        return view('tablero.index', [
            'datos' => $resumen->datos(),
            'fecha' => ucfirst($hoy->isoFormat('dddd, D [de] MMMM [de] YYYY')),
        ]);
    }
}
