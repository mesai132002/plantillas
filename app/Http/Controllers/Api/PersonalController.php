<?php

namespace App\Http\Controllers\Api;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Nombramiento;
use App\Domains\Seguridad\Services\Bitacora;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Áreas, personas y nombramientos por API (2026-12-08; antes DepartmentController y EmployeeController).
 *   GET  /api/departamentos                      permiso personal.ver
 *   POST /api/departamentos                      permiso personal.editar
 *   GET  /api/empleados?q=…                      permiso personal.ver   (CURP/RFC/NSS nunca salen)
 *   POST /api/empleados                          permiso personal.editar
 *   POST /api/empleados/{empleado}/nombramientos permiso personal.editar
 * Las pantallas de RH vienen después de Asistencia.
 */
class PersonalController
{
    public function departamentos()
    {
        return Departamento::where('activo', true)->orderBy('nombre')->paginate(50);
    }

    public function crearDepartamento(Request $r, Bitacora $bitacora)
    {
        $d = $r->validate([
            'dependencia_id' => 'required|exists:dependencias,id',
            'clave' => 'required|string|max:20',
            'nombre' => 'required|string|max:150',
            'parent_id' => 'nullable|exists:departamentos,id',
            'responsable' => 'nullable|string|max:150',
        ]);
        abort_if(Departamento::where('dependencia_id', $d['dependencia_id'])->where('clave', $d['clave'])->exists(), 422, 'Esa clave ya existe en la dependencia.');
        $dep = Departamento::create($d + ['activo' => true]);
        $bitacora->registrar('departamento.creado', 'departamento', $dep->id, ['clave' => $dep->clave]);

        return response()->json($dep, 201);
    }

    public function empleados(Request $r)
    {
        return Empleado::buscar($r->string('q')->toString())->orderBy('apellido_paterno')->orderBy('nombre')->paginate(30);
    }

    public function crearEmpleado(Request $r, Bitacora $bitacora)
    {
        $r->merge(['curp' => strtoupper(trim((string) $r->input('curp'))), 'rfc' => $r->filled('rfc') ? strtoupper(trim((string) $r->input('rfc'))) : null]);
        $d = $r->validate([
            'numero_empleado' => 'required|string|max:20|unique:empleados,numero_empleado',
            'curp' => ['required', 'regex:/^[A-Z][AEIOUX][A-Z]{2}\d{2}(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])[HMX][A-Z]{2}[B-DF-HJ-NP-TV-Z]{3}[A-Z\d]\d$/'],
            'rfc' => ['nullable', 'regex:/^[A-ZÑ&]{4}\d{6}[A-Z\d]{3}$/'],
            'nss' => 'nullable|digits:11',
            'nombre' => 'required|string|max:100',
            'apellido_paterno' => 'required|string|max:100',
            'apellido_materno' => 'nullable|string|max:100',
            'fecha_nacimiento' => 'required|date|before:-15 years',
            'sexo' => 'required|in:H,M,X',
            'email' => 'nullable|email',
        ]);
        abort_if(Empleado::where('curp_hash', Empleado::hashCurp($d['curp']))->exists(), 422, 'Ya existe una persona con esa CURP.');
        $e = Empleado::create($d);
        $bitacora->registrar('empleado.creado', 'empleado', $e->id, ['numero_empleado' => $e->numero_empleado]); // sin datos sensibles

        return response()->json($e, 201);
    }

    public function crearNombramiento(Request $r, Empleado $empleado, Bitacora $bitacora)
    {
        $d = $r->validate([
            'plaza_id' => 'required|exists:plazas,id',
            'tipo_trabajador_id' => 'required|exists:tipos_trabajador,id',
            'sindicato_id' => 'nullable|exists:sindicatos,id',
            'regimen_seguridad_social_id' => 'required|exists:regimenes_seguridad_social,id',
            'nivel_salarial_id' => 'required|exists:niveles_salariales,id',
            'tipo_nombramiento' => 'required|in:definitivo,interino,temporal,eventual',
            'sueldo_mensual' => 'required|numeric|min:0',
            'compensacion_mensual' => 'nullable|numeric|min:0',
            'periodicidad' => 'required|in:semanal,quincenal,mensual',
            'fecha_ingreso_antiguedad' => 'required|date',
            'fecha_inicio' => 'required|date',
            'fecha_fin' => 'nullable|date|after_or_equal:fecha_inicio',
            'documento_fundamento' => 'nullable|string|max:200',
        ]);

        return DB::transaction(function () use ($empleado, $d, $bitacora) {
            $n = Nombramiento::create($d + ['empleado_id' => $empleado->id, 'compensacion_mensual' => $d['compensacion_mensual'] ?? 0, 'estatus' => 'vigente']);
            DB::table('plazas')->where('id', $n->plaza_id)->update(['estatus' => 'ocupada', 'updated_at' => now()]);
            $bitacora->registrar('nombramiento.creado', 'nombramiento', $n->id, ['empleado_id' => $empleado->id, 'plaza_id' => $n->plaza_id]);

            return response()->json($n, 201);
        });
    }
}
