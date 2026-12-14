<?php

namespace App\Http\Controllers\Web;

use App\Domains\Seguridad\Models\EventoBitacora;
use App\Domains\Seguridad\Models\ParametroSistema;
use App\Domains\Seguridad\Models\Rol;
use App\Models\User;
use App\Services\Tablero\Resumen;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Panel de administración (2026-12-09, A2). GET /administracion (route 'administracion').
 * Entra quien tenga «parametros.gestionar» o «usuarios.gestionar» (por omisión, el superadmin); cada bloque sale según su permiso.
 *
 *  - Portada: interruptor «datos reales / de muestra» → PUT /administracion/datos-reales (permiso parametros.gestionar).
 *    Lo ve cualquiera que abra la portada, con o sin sesión. Deja «parametro.cambiado» en la bitácora (antes, después, motivo).
 *  - Cuentas: resumen y enlace a /administracion/cuentas (CuentasController).
 */
class AdministracionController
{
    public function index(Request $request): View
    {
        $claves = $request->user()->clavesPermiso();
        $parametros = in_array('parametros.gestionar', $claves);
        $usuarios = in_array('usuarios.gestionar', $claves);
        abort_unless($parametros || $usuarios, 403, 'Permiso insuficiente.');

        $vista = ['puedeParametros' => $parametros, 'puedeUsuarios' => $usuarios];

        if ($parametros) {
            $parametro = ParametroSistema::where('clave', Resumen::PARAMETRO)->first();
            $vista['datosReales'] = Resumen::datosReales();
            $vista['origen'] = $parametro ? 'panel' : '.env';
            $vista['cambios'] = EventoBitacora::where('accion', 'parametro.cambiado')
                ->where('datos->clave', Resumen::PARAMETRO)
                ->orderByDesc('id')->limit(5)->get();
            $vista['nombres'] = User::whereIn('id', $vista['cambios']->pluck('usuario_id')->filter())->pluck('nombre', 'id');
        }

        if ($usuarios) {
            $vista['totalActivas'] = User::where('activo', true)->count();
            $vista['totalInactivas'] = User::where('activo', false)->count();
            $vista['porRol'] = Rol::withCount(['usuarios' => fn ($q) => $q->where('activo', true)])->orderBy('nombre')->get();
        }

        return view('administracion.index', $vista);
    }

    public function datosReales(Request $request): RedirectResponse
    {
        $d = $request->validate(['datos_reales' => 'required|boolean', 'motivo' => 'nullable|string|max:500']);
        $nuevo = (bool) $d['datos_reales'];

        ParametroSistema::fijar(Resumen::PARAMETRO, $nuevo, $d['motivo'] ?? null,
            'La portada muestra datos reales (true) o de muestra (false), para cualquiera que la abra');

        return redirect()->route('administracion')
            ->with('estado', $nuevo ? 'La portada ahora cuenta en la base (datos reales).' : 'La portada ahora enseña datos de muestra.');
    }
}
