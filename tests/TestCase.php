<?php

namespace Tests;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Dependencia;
use App\Domains\Organizacion\Models\NivelSalarial;
use App\Domains\Organizacion\Models\Plaza;
use App\Domains\Organizacion\Models\Puesto;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Nombramiento;
use App\Domains\Personal\Models\RegimenSeguridadSocial;
use App\Domains\Personal\Models\TipoTrabajador;
use App\Domains\Seguridad\Models\Permiso;
use App\Domains\Seguridad\Models\Rol;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * Ayudas para las pruebas con base (2026-12-08). Todo sintético. Antes de usarlas: $this->seed(CatalogosSeeder::class).
 */
abstract class TestCase extends BaseTestCase
{
    private int $secuencia = 0;

    /** Cuenta con un rol de prueba que tiene exactamente esos permisos y, opcionalmente, esas áreas. */
    protected function usuarioCon(array $permisos, array $departamentos = []): User
    {
        $n = ++$this->secuencia;
        $u = User::create(['nombre' => "USUARIO SINTETICO {$n}", 'email' => "syn.prueba{$n}@example.test", 'password' => 'sintetica-larga-123', 'activo' => true]);
        $rol = Rol::create(['clave' => "prueba_{$n}", 'nombre' => "Prueba {$n}"]);
        $rol->permisos()->sync(Permiso::whereIn('clave', $permisos)->pluck('id'));
        $u->roles()->attach($rol);
        foreach ($departamentos as $d) {
            $u->departamentos()->attach($d->id, ['puede_capturar' => true]);
        }

        return $u;
    }

    protected function area(string $clave): Departamento
    {
        $dep = Dependencia::firstOrCreate(['clave' => 'SYN'], ['nombre' => 'DEPENDENCIA SINTETICA']);

        return Departamento::firstOrCreate(['dependencia_id' => $dep->id, 'clave' => $clave], ['nombre' => "AREA SINTETICA {$clave}"]);
    }

    /** Persona sintética con nombramiento quincenal vigente desde 2026-01-01 en una plaza del área. */
    protected function persona(string $numero, Departamento $area, string $sueldo = '15000.00'): Empleado
    {
        $n = ++$this->secuencia;
        $e = Empleado::create(['numero_empleado' => $numero, 'curp' => 'XAXX900101HVZXXX'.chr(65 + intdiv($n, 10) % 26).($n % 10),
            'nombre' => 'PERSONA', 'apellido_paterno' => 'SINTETICA', 'fecha_nacimiento' => '1990-01-01', 'sexo' => 'H']);
        $puesto = Puesto::firstOrCreate(['clave' => 'SYN-P'], ['nombre' => 'PUESTO SINTETICO']);
        $nivel = NivelSalarial::firstOrCreate(['clave' => 'SYN-N', 'vigente_desde' => '2026-01-01'], ['sueldo_mensual' => $sueldo]);
        $plaza = Plaza::create(['clave_presupuestal' => "SYN-PZ-{$n}", 'puesto_id' => $puesto->id, 'departamento_id' => $area->id,
            'nivel_salarial_id' => $nivel->id, 'estatus' => 'ocupada']);
        Nombramiento::create(['empleado_id' => $e->id, 'plaza_id' => $plaza->id, 'tipo_trabajador_id' => TipoTrabajador::where('clave', 'CONFIANZA')->value('id'),
            'regimen_seguridad_social_id' => RegimenSeguridadSocial::where('clave', 'IPE')->value('id'), 'nivel_salarial_id' => $nivel->id,
            'sueldo_mensual' => $sueldo, 'periodicidad' => 'quincenal', 'fecha_ingreso_antiguedad' => '2026-01-01', 'fecha_inicio' => '2026-01-01']);

        return $e;
    }
}
