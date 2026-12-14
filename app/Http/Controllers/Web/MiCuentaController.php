<?php

namespace App\Http\Controllers\Web;

use App\Domains\Seguridad\Services\Cuentas;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;

/**
 * Mi cuenta (2026-12-09, A2): cualquiera con sesión ve sus datos, roles y áreas, y cambia SU contraseña (pide la actual).
 *   GET /mi-cuenta (route 'mi-cuenta') · PUT /mi-cuenta/contrasena (route 'mi-cuenta.contrasena')
 */
class MiCuentaController
{
    public function mostrar(Request $request): View
    {
        $u = $request->user()->load(['roles:id,clave,nombre', 'departamentos:id,clave,nombre']);

        return view('cuentas.mia', ['cuenta' => $u]);
    }

    public function contrasena(Request $request, Cuentas $cuentas): RedirectResponse
    {
        $d = $request->validate([
            'actual' => 'required|string',
            'password' => ['required', 'confirmed', Password::min(12)],
        ]);
        $cuentas->cambiarPropia($request->user(), $d['actual'], $d['password']);
        $request->session()->regenerate();

        return redirect()->route('mi-cuenta')->with('estado', 'Tu contraseña cambió. La próxima vez entra con la nueva.');
    }
}
