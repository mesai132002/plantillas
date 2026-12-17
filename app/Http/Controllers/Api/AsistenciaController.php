<?php

namespace App\Http\Controllers\Api;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\AsistenciaHistorial;
use App\Domains\Asistencia\Services\ImportadorAsistencia;
use App\Domains\Asistencia\Services\RegistroAsistencia;
use App\Domains\Personal\Models\Empleado;
use DomainException;
use Illuminate\Http\Request;

/**
 * Asistencia por API (2026-12-08). La pantalla /asistencia usará los mismos servicios.
 *   GET    /api/asistencia?desde=&hasta=&departamento_id=&empleado=   asistencia.ver      (solo tus áreas, salvo RH)
 *   POST   /api/asistencia/importar        {fuente?, filas:[…]}      asistencia.importar (todo o nada; ver ImportadorAsistencia)
 *   POST   /api/asistencia                 un día de una persona     asistencia.capturar (RH → fuente rh; jefe de área → area)
 *   DELETE /api/asistencia/{registro}      {motivo}                  asistencia.capturar
 *   POST   /api/asistencia/{registro}/validar                        asistencia.validar  (desde aquí cuenta para la nómina)
 *   GET    /api/asistencia/{registro}/historial                      asistencia.ver
 */
class AsistenciaController
{
    public function index(Request $r)
    {
        $u = $r->user();
        $q = AsistenciaDiaria::with(['empleado:id,numero_empleado,nombre,apellido_paterno,apellido_materno', 'codigo:id,numero,clave,nombre,color'])
            ->orderByDesc('fecha')->orderBy('empleado_id');
        if ($r->filled('desde')) {
            $q->where('fecha', '>=', $r->date('desde')->format('Y-m-d'));
        }
        if ($r->filled('hasta')) {
            $q->where('fecha', '<=', $r->date('hasta')->format('Y-m-d'));
        }
        if ($r->filled('departamento_id')) {
            abort_unless($u->puedeAtenderDepartamento((int) $r->input('departamento_id')), 403, 'Esa área no está entre tus áreas autorizadas.');
            $q->where('departamento_id', (int) $r->input('departamento_id'));
        } elseif (! $u->tienePermiso('asistencia.todas_las_areas')) {
            $q->whereIn('departamento_id', $u->departamentos()->pluck('departamentos.id'));
        }
        if ($r->filled('empleado')) {
            $q->whereHas('empleado', fn ($e) => $e->buscar($r->string('empleado')->toString()));
        }

        return $q->paginate(100);
    }

    public function importar(Request $r, ImportadorAsistencia $importador)
    {
        $d = $r->validate(['fuente' => 'nullable|in:area,rh,reloj', 'filas' => 'required|array|min:1|max:5000', 'filas.*' => 'array']);
        $fuente = $d['fuente'] ?? ($r->user()->tienePermiso('asistencia.todas_las_areas') ? 'rh' : 'area');
        try {
            $lote = $importador->importar($d['filas'], $fuente, $r->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
        $lote->load(['filas' => fn ($q) => $q->where('estatus', 'error')->select('id', 'lote_id', 'numero_fila', 'errores')]);

        return response()->json($lote, $lote->estatus === 'aplicado' ? 200 : 422);
    }

    public function guardar(Request $r, RegistroAsistencia $registro)
    {
        $d = $r->validate([
            'numero_empleado' => 'required|string|exists:empleados,numero_empleado',
            'fecha' => 'required|date_format:Y-m-d',
            'codigo' => 'required',
            'departamento_id' => 'nullable|integer|exists:departamentos,id',
            'hora_llegada' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'hora_salida' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            'minutos_retardo' => 'nullable|integer|min:0|max:1440',
            'observaciones' => 'nullable|string|max:500',
            'motivo' => 'nullable|string|max:500',
        ]);
        $u = $r->user();
        $empleado = Empleado::where('numero_empleado', $d['numero_empleado'])->firstOrFail();
        $departamentoId = $d['departamento_id'] ?? $empleado->departamentoEn($d['fecha']);
        abort_unless($u->puedeAtenderDepartamento($departamentoId, true), 403, 'Esa persona o área no está entre tus áreas autorizadas.');

        try {
            $res = $registro->guardar($empleado, $d['fecha'], [
                'codigo' => $d['codigo'], 'fuente' => $u->tienePermiso('asistencia.todas_las_areas') ? 'rh' : 'area',
                'departamento_id' => $departamentoId, 'hora_llegada' => $d['hora_llegada'] ?? null, 'hora_salida' => $d['hora_salida'] ?? null,
                'minutos_retardo' => $d['minutos_retardo'] ?? 0, 'observaciones' => $d['observaciones'] ?? null,
            ], $u, $d['motivo'] ?? null);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json($res, $res['resultado'] === 'creado' ? 201 : 200);
    }

    public function quitar(Request $r, AsistenciaDiaria $registro, RegistroAsistencia $servicio)
    {
        $d = $r->validate(['motivo' => 'required|string|min:5|max:500']);
        abort_unless($r->user()->puedeAtenderDepartamento($registro->departamento_id, true), 403, 'Ese registro no es de tus áreas.');
        try {
            $servicio->quitar($registro, $r->user(), $d['motivo']);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->noContent();
    }

    public function validar(Request $r, AsistenciaDiaria $registro, RegistroAsistencia $servicio)
    {
        // 2026-12-11: el jefe de área valida solo las áreas donde puede capturar; RH y superadmin, todas. Queda en validado_por y el historial.
        abort_unless($r->user()->puedeAtenderDepartamento($registro->departamento_id, true), 403, 'Ese registro no es de tus áreas.');
        try {
            return $servicio->validar($registro, $r->user());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }

    public function historial(Request $r, AsistenciaDiaria $registro)
    {
        abort_unless($r->user()->puedeAtenderDepartamento($registro->departamento_id), 403, 'Ese registro no es de tus áreas.');

        return AsistenciaHistorial::where('empleado_id', $registro->empleado_id)->where('fecha', $registro->fecha->format('Y-m-d'))
            ->orderBy('id')->get();
    }
}
