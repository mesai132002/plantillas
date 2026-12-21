<?php

namespace App\Http\Controllers\Web;

use App\Domains\Asistencia\Services\CalendarioPersona;
use App\Domains\Asistencia\Services\CuadriculaAsistencia;
use App\Domains\Asistencia\Services\ResolutorHorario;
use App\Domains\Personal\Models\Adscripcion;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Services\Adscripciones;
use App\Domains\Seguridad\Services\Cuentas;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Ficha de la persona (2026-12-18, A7b; D5: todo lo que el Excel de RH dice de una persona se ve aquí, buscada por matrícula).
 *
 *   GET  /personal?buscar=                 personal         asistencia.ver   lista y búsqueda (matrícula exacta → su ficha directo)
 *   GET  /personal/{empleado}              personal.ficha   asistencia.ver   la ficha (si la cuenta puede ver a esa persona)
 *   POST /personal/{empleado}/cuenta       personal.cuenta  usuarios.contrasena_temporal
 *        crea su cuenta de trabajador si no tiene (entra con su matrícula, sin rol) y genera una contraseña temporal (se ve una vez)
 *
 * Qué personas ve cada quien: las mismas que en asistencia (RH todas; el jefe las de sus áreas: CalendarioPersona::puedeVer). Los
 * datos personales (CURP, RFC, NSS) solo con personal.ver, y enmascarados. Solo lee, salvo «cuenta».
 * Servicios con memoria (ResolutorHorario) se piden en cada método, no en el constructor (lección del 2026-12-17).
 */
class FichaController
{
    public function buscar(Request $r, CuadriculaAsistencia $cuadricula): View|RedirectResponse
    {
        $d = $r->validate(['buscar' => 'nullable|string|max:100']);
        $buscar = trim((string) ($d['buscar'] ?? ''));
        $areas = $cuadricula->areasPermitidas($r->user());
        $visibles = Empleado::query()->when($areas !== null, fn ($q) => $q->where(fn ($w) => $w
            ->whereExists(Adscripciones::existeEn('empleados.id', $areas, '1900-01-01', '9999-12-31'))
            ->orWhereExists(fn ($x) => $x->selectRaw('1')->from('asistencia_diaria as ad')->whereColumn('ad.empleado_id', 'empleados.id')
                ->whereIn('ad.departamento_id', $areas))));

        if ($buscar !== '') {
            $exacta = (clone $visibles)->where('matricula', $buscar)->first();
            if ($exacta) {
                return redirect()->route('personal.ficha', $exacta);
            }
        }
        // 2026-12-21 (nota de Ivan en la prueba a mano de A7b): sin búsqueda, la lista. RH ve a todos; el jefe, solo a su personal
        // de hoy (quien está hoy en sus áreas). Al buscar, el jefe también encuentra a quien estuvo en sus áreas (como en asistencia).
        $hoy = now()->toDateString();
        $consulta = $buscar !== '' ? (clone $visibles)->buscar($buscar)
            : Empleado::query()->when($areas !== null, fn ($q) => $q->whereExists(Adscripciones::existeEn('empleados.id', $areas, $hoy, $hoy)));
        $personas = $consulta->orderBy('nombre_completo')
            ->paginate(25, ['empleados.id', 'matricula', 'nombre_completo', 'estatus'], 'pagina')->withQueryString();

        return view('personal.buscar', ['buscar' => $buscar, 'personas' => $personas, 'todas' => $areas === null,
            'areasPorPersona' => app(Adscripciones::class)->nombresDeArea($personas->getCollection()->pluck('id')->all(), $hoy, $hoy)]);
    }

    public function ficha(Request $r, Empleado $empleado, CalendarioPersona $calendario, Cuentas $cuentas): View|RedirectResponse
    {
        $u = $r->user();
        if (! $calendario->puedeVer($u, $empleado)) {
            return redirect()->route('personal')->with('aviso', 'Esa persona no está en tus áreas.');
        }
        $hoy = now()->toDateString();
        $historia = Adscripcion::with(['departamento.direccion', 'departamento.padre', 'puesto', 'tipoNomina', 'tipoTrabajador'])
            ->where('empleado_id', $empleado->id)->orderByDesc('fecha_inicio')->orderByDesc('id')->get();
        $actual = $historia->first(fn (Adscripcion $a) => $a->fecha_inicio->toDateString() <= $hoy && ($a->fecha_fin === null || $a->fecha_fin->toDateString() >= $hoy));
        $cuenta = $cuentas->deEmpleado($empleado);
        $personales = $u->tienePermiso('personal.ver') ? $empleado->datosPersonales : null;

        return view('personal.ficha', [
            'empleado' => $empleado,
            'hoy' => $hoy,
            'actual' => $actual,
            'historia' => $historia,
            'horarios' => app(ResolutorHorario::class)->cadena($empleado->id, $hoy),
            'veDatosPersonales' => $u->tienePermiso('personal.ver'),
            'personales' => $personales ? [
                'CURP' => self::enmascarar($personales->curp, 4, 2), 'RFC' => self::enmascarar($personales->rfc, 4, 2),
                'NSS' => self::enmascarar($personales->nss, 0, 4), 'Fecha de nacimiento' => $personales->fecha_nacimiento?->format('d/m/Y'),
                'Sexo' => ['H' => 'Hombre', 'M' => 'Mujer', 'X' => 'No binario'][$personales->sexo] ?? null,
            ] : null,
            'cuenta' => $cuenta,
            'puedeCuenta' => $u->tienePermiso('usuarios.contrasena_temporal') && (! $cuenta || $cuentas->puedeDarTemporal($u, $cuenta)),
        ]);
    }

    /** Crea su cuenta de trabajador (si no tiene) y le genera una contraseña temporal, que se enseña una sola vez. */
    public function cuenta(Request $r, Empleado $empleado, CalendarioPersona $calendario, Cuentas $cuentas): View|RedirectResponse
    {
        $u = $r->user();
        if (! $calendario->puedeVer($u, $empleado)) {
            return redirect()->route('personal')->with('aviso', 'Esa persona no está en tus áreas.');
        }
        $cuenta = $cuentas->deEmpleado($empleado);
        if ($cuenta && ! $cuentas->puedeDarTemporal($u, $cuenta)) {
            return redirect()->route('personal.ficha', $empleado)->with('aviso', 'Su cuenta tiene roles (no es solo de trabajador): la contraseña se la cambia el administrador del sistema.');
        }
        $cuenta ??= $cuentas->crearDeTrabajador($empleado, $u);
        $clave = $cuentas->contrasenaTemporal($cuenta, $u);

        return view('cuentas.temporal', ['cuenta' => $cuenta, 'clave' => $clave, 'volver' => route('personal.ficha', $empleado)]);
    }

    /** «XAXX••••••••••XA»: deja ver el principio y el final, nunca todo. */
    private static function enmascarar(?string $valor, int $inicio, int $fin): ?string
    {
        if (! filled($valor)) {
            return null;
        }
        $largo = mb_strlen($valor);
        if ($largo <= $inicio + $fin) {
            return str_repeat('•', $largo);
        }

        return mb_substr($valor, 0, $inicio).str_repeat('•', $largo - $inicio - $fin).mb_substr($valor, -$fin);
    }
}
