<?php

namespace App\Http\Controllers\Api;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\DatoPersonal;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Nombramiento;
use App\Domains\Personal\Services\Adscripciones;
use App\Domains\Seguridad\Services\Bitacora;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Áreas, personas, adscripciones y nombramientos por API (2026-12-08; antes DepartmentController y EmployeeController).
 *   GET  /api/departamentos                       permiso personal.ver     (solo áreas)
 *   POST /api/departamentos                       permiso personal.editar
 *   GET  /api/empleados?q=…                       permiso personal.ver     (CURP/RFC/NSS nunca salen)
 *   POST /api/empleados                           permiso personal.editar
 *   POST /api/empleados/{empleado}/adscripciones  permiso personal.editar  (cambia de área, puesto o tipo de nómina desde una fecha)
 *   POST /api/empleados/{empleado}/nombramientos  permiso personal.editar
 * 2026-12-18 (A7, D7 y D14): «matricula» (antes numero_empleado) y «direccion_id» (antes dependencia_id). La persona se da como la
 * da RH: matrícula y nombre completo; CURP, RFC, NSS, nacimiento y sexo son opcionales y van a sus datos personales.
 */
class PersonalController
{
    public function departamentos()
    {
        return Departamento::areas()->where('activo', true)->orderBy('nombre')->paginate(50);
    }

    public function crearDepartamento(Request $r, Bitacora $bitacora)
    {
        $d = $r->validate([
            'direccion_id' => 'required|exists:direcciones,id',
            'clave' => 'required|string|max:20',
            'nombre' => 'required|string|max:150',
            'nivel' => 'nullable|in:subdireccion,area',
            'parent_id' => 'nullable|exists:departamentos,id',
            'responsable' => 'nullable|string|max:150',
        ]);
        abort_if(Departamento::where('direccion_id', $d['direccion_id'])->where('clave', $d['clave'])->exists(), 422, 'Esa clave ya existe en la dirección.');
        $d['nivel'] ??= Departamento::AREA;
        abort_if($d['nivel'] === Departamento::AREA && Departamento::areaPorNombre($d['nombre']), 422, 'Ya hay un área con ese nombre.');
        $dep = Departamento::create($d + ['activo' => true]);
        $bitacora->registrar('departamento.creado', 'departamento', $dep->id, ['clave' => $dep->clave, 'nivel' => $dep->nivel]);

        return response()->json($dep, 201);
    }

    public function empleados(Request $r)
    {
        return Empleado::buscar($r->string('q')->toString())->orderBy('nombre_completo')->paginate(30);
    }

    public function crearEmpleado(Request $r, Bitacora $bitacora)
    {
        $r->merge(['curp' => $r->filled('curp') ? strtoupper(trim((string) $r->input('curp'))) : null,
            'rfc' => $r->filled('rfc') ? strtoupper(trim((string) $r->input('rfc'))) : null]);
        $d = $r->validate([
            'matricula' => 'required|string|max:30|unique:empleados,matricula',
            'nombre_completo' => 'required_without:nombre|nullable|string|max:255',
            'nombre' => 'nullable|string|max:100',
            'apellido_paterno' => 'nullable|string|max:100',
            'apellido_materno' => 'nullable|string|max:100',
            'email' => 'nullable|email',
            'curp' => ['nullable', 'regex:/^[A-Z][AEIOUX][A-Z]{2}\d{2}(0[1-9]|1[0-2])(0[1-9]|[12]\d|3[01])[HMX][A-Z]{2}[B-DF-HJ-NP-TV-Z]{3}[A-Z\d]\d$/'],
            'rfc' => ['nullable', 'regex:/^[A-ZÑ&]{4}\d{6}[A-Z\d]{3}$/'],
            'nss' => 'nullable|digits:11',
            'fecha_nacimiento' => 'nullable|date|before:-15 years',
            'sexo' => 'nullable|in:H,M,X',
        ]);
        abort_if($d['curp'] !== null && DatoPersonal::where('curp_hash', DatoPersonal::hashCurp($d['curp']))->exists(), 422, 'Ya existe una persona con esa CURP.');
        $personales = array_filter(array_intersect_key($d, array_flip(['curp', 'rfc', 'nss', 'fecha_nacimiento', 'sexo'])), 'filled');

        $e = DB::transaction(function () use ($d, $personales, $r) {
            $e = Empleado::create(array_intersect_key($d, array_flip(['matricula', 'nombre_completo', 'nombre', 'apellido_paterno', 'apellido_materno', 'email'])));
            if ($personales !== []) {
                $e->datosPersonales()->create($personales + ['capturado_por' => $r->user()?->id]);
            }

            return $e;
        });
        $bitacora->registrar('empleado.creado', 'empleado', $e->id, ['matricula' => $e->matricula]); // sin datos sensibles

        return response()->json($e, 201);
    }

    public function crearAdscripcion(Request $r, Empleado $empleado, Adscripciones $adscripciones)
    {
        $d = $r->validate([
            'departamento_id' => 'required|exists:departamentos,id,nivel,area',
            'puesto_id' => 'nullable|exists:puestos,id',
            'tipo_nomina_id' => 'nullable|exists:tipos_nomina,id',
            'tipo_trabajador_id' => 'nullable|exists:tipos_trabajador,id',
            'desde' => 'required|date_format:Y-m-d',
        ]);
        try {
            $a = $adscripciones->cambiar($empleado, $d, $d['desde'], 'api', $r->user());
        } catch (DomainException $e) {
            abort(422, $e->getMessage());
        }

        return response()->json($a, 201);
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
