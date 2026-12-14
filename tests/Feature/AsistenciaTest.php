<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\AsistenciaHistorial;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Seguridad\Models\Rol;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Asistencia (2026-12-08): importación todo-o-nada, RH gana con historial, áreas autorizadas, quitar con motivo. */
class AsistenciaTest extends TestCase
{
    use RefreshDatabase;

    private const RH = ['asistencia.ver', 'asistencia.capturar', 'asistencia.importar', 'asistencia.validar', 'asistencia.todas_las_areas'];

    private const JEFE = ['asistencia.ver', 'asistencia.capturar', 'asistencia.importar'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
    }

    public function test_importacion_idempotente_y_rh_gana_guardando_lo_del_area(): void
    {
        $a = $this->area('A');
        $e = $this->persona('SYN-100', $a);
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $rh = $this->usuarioCon(self::RH);
        $fila = ['numero_empleado' => 'SYN-100', 'fecha' => '2026-12-01', 'codigo' => 2, 'clave_origen' => 'area-1'];

        $this->actingAs($jefe)->postJson('/api/asistencia/importar', ['filas' => [$fila]])->assertOk()->assertJsonPath('filas_aplicadas', 1);
        $this->actingAs($jefe)->postJson('/api/asistencia/importar', ['filas' => [$fila]])->assertOk()->assertJsonPath('filas_duplicadas', 1);

        $rhFila = ['numero_empleado' => 'SYN-100', 'fecha' => '2026-12-01', 'codigo' => 'A', 'clave_origen' => 'rh-1'];
        $this->actingAs($rh)->postJson('/api/asistencia/importar', ['filas' => [$rhFila]])->assertOk()->assertJsonPath('conflictos', 1);
        $this->assertDatabaseHas('asistencia_diaria', ['empleado_id' => $e->id, 'fuente' => 'rh', 'clave_origen' => 'rh-1',
            'codigo_asistencia_id' => CodigoAsistencia::idDe('A'), 'estatus_validacion' => 'capturado']);
        $reemplazo = AsistenciaHistorial::where('empleado_id', $e->id)->where('accion', 'reemplazado_rh')->firstOrFail();
        $this->assertSame(['F', 'area'], [$reemplazo->datos_anteriores['codigo'], $reemplazo->datos_anteriores['fuente']], 'Lo del área queda completo.');

        // El área ya no puede cambiar lo de RH, pero el intento queda guardado.
        $otra = ['numero_empleado' => 'SYN-100', 'fecha' => '2026-12-01', 'codigo' => 'F', 'clave_origen' => 'area-2'];
        $this->actingAs($jefe)->postJson('/api/asistencia/importar', ['filas' => [$otra]])->assertOk()->assertJsonPath('conflictos', 1);
        $this->assertSame('rh', AsistenciaDiaria::where('empleado_id', $e->id)->value('fuente'));
        $this->assertTrue(AsistenciaHistorial::where('accion', 'rechazado_rh')->exists());
    }

    public function test_un_lote_con_una_fila_mala_no_aplica_ninguna(): void
    {
        $a = $this->area('A');
        $this->persona('SYN-100', $a);
        $rh = $this->usuarioCon(self::RH);

        $this->actingAs($rh)->postJson('/api/asistencia/importar', ['filas' => [
            ['numero_empleado' => 'SYN-100', 'fecha' => '2026-12-01', 'codigo' => 1],
            ['numero_empleado' => 'SYN-999', 'fecha' => '2026-12-01', 'codigo' => 1],
        ]])->assertStatus(422)->assertJsonPath('estatus', 'rechazado')->assertJsonPath('filas_con_error', 1);

        $this->assertSame(0, AsistenciaDiaria::count());
    }

    public function test_el_jefe_de_area_no_captura_otra_area(): void
    {
        $a = $this->area('A');
        $b = $this->area('B');
        $this->persona('SYN-200', $b);
        $jefe = $this->usuarioCon(self::JEFE, [$a]);

        $this->actingAs($jefe)->postJson('/api/asistencia', ['numero_empleado' => 'SYN-200', 'fecha' => '2026-12-02', 'codigo' => 'F'])
            ->assertForbidden();
        $this->assertSame(0, AsistenciaDiaria::count());
    }

    public function test_quitar_pide_motivo_y_deja_el_registro_completo_en_el_historial(): void
    {
        $a = $this->area('A');
        $e = $this->persona('SYN-300', $a);
        $rh = $this->usuarioCon(self::RH);

        $id = $this->actingAs($rh)->postJson('/api/asistencia', ['numero_empleado' => 'SYN-300', 'fecha' => '2026-12-03', 'codigo' => 'R',
            'hora_llegada' => '09:20', 'minutos_retardo' => 20])->assertCreated()->json('registro.id');
        $this->actingAs($rh)->deleteJson("/api/asistencia/{$id}")->assertStatus(422);
        $this->actingAs($rh)->deleteJson("/api/asistencia/{$id}", ['motivo' => 'Capturado por error'])->assertNoContent();

        $this->assertSame(0, AsistenciaDiaria::count());
        $h = AsistenciaHistorial::where('empleado_id', $e->id)->where('accion', 'quitado')->firstOrFail();
        $this->assertSame('R', $h->datos_anteriores['codigo']);
        $this->assertSame('Capturado por error', $h->motivo);
        $this->assertSame($rh->id, $h->usuario_id);
    }

    public function test_validar_y_cambiar_lo_validado_pide_motivo(): void
    {
        $a = $this->area('A');
        $this->persona('SYN-400', $a);
        $rh = $this->usuarioCon(self::RH);
        $id = $this->actingAs($rh)->postJson('/api/asistencia', ['numero_empleado' => 'SYN-400', 'fecha' => '2026-12-04', 'codigo' => 'F'])->json('registro.id');

        $this->actingAs($rh)->postJson("/api/asistencia/{$id}/validar")->assertOk()->assertJsonPath('estatus_validacion', 'validado');
        $this->actingAs($rh)->postJson('/api/asistencia', ['numero_empleado' => 'SYN-400', 'fecha' => '2026-12-04', 'codigo' => 'A'])->assertStatus(409);
        $this->actingAs($rh)->postJson('/api/asistencia', ['numero_empleado' => 'SYN-400', 'fecha' => '2026-12-04', 'codigo' => 'A',
            'motivo' => 'Presentó justificante'])->assertOk()->assertJsonPath('registro.estatus_validacion', 'capturado');
    }

    /** 2026-12-11 (Ivan): el jefe de área también valida, solo sus áreas, y queda quién validó. El superadmin tiene todos los permisos. */
    public function test_el_jefe_de_area_valida_su_area_y_queda_quien_valido(): void
    {
        $a = $this->area('A');
        $b = $this->area('B');
        $this->persona('SYN-600', $a);
        $this->persona('SYN-601', $b);
        $rh = $this->usuarioCon(self::RH);
        $jefe = $this->usuarioCon([...self::JEFE, 'asistencia.validar'], [$a]);

        $suyo = $this->actingAs($jefe)->postJson('/api/asistencia', ['numero_empleado' => 'SYN-600', 'fecha' => '2026-12-07', 'codigo' => 'F'])
            ->assertCreated()->json('registro.id');
        $ajeno = $this->actingAs($rh)->postJson('/api/asistencia', ['numero_empleado' => 'SYN-601', 'fecha' => '2026-12-07', 'codigo' => 'F'])
            ->assertCreated()->json('registro.id');

        $this->actingAs($jefe)->postJson("/api/asistencia/{$suyo}/validar")->assertOk()->assertJsonPath('estatus_validacion', 'validado');
        $this->actingAs($jefe)->postJson("/api/asistencia/{$ajeno}/validar")->assertForbidden();

        $this->assertSame($jefe->id, (int) AsistenciaDiaria::findOrFail($suyo)->validado_por);
        $this->assertSame('capturado', AsistenciaDiaria::findOrFail($ajeno)->estatus_validacion);
        $h = AsistenciaHistorial::where('asistencia_diaria_id', $suyo)->where('accion', 'validado')->firstOrFail();
        $this->assertSame($jefe->id, (int) $h->usuario_id);

        // Los roles del catálogo ya lo traen.
        $this->assertContains('asistencia.validar', Rol::where('clave', 'jefe_area')->firstOrFail()->permisos()->pluck('clave')->all());
        $super = Rol::where('clave', 'superadmin')->firstOrFail()->permisos()->pluck('clave')->all();
        $this->assertEqualsCanonicalizing(array_keys(CatalogosSeeder::PERMISOS), $super);   // 2026-12-14: todos
    }

    public function test_el_historial_es_de_solo_agregar(): void
    {
        $a = $this->area('A');
        $this->persona('SYN-500', $a);
        $rh = $this->usuarioCon(self::RH);
        $this->actingAs($rh)->postJson('/api/asistencia', ['numero_empleado' => 'SYN-500', 'fecha' => '2026-12-05', 'codigo' => 'A'])->assertCreated();

        $this->assertRechazado(fn () => DB::table('asistencia_historial')->update(['motivo' => 'cambiado']));
        $this->assertRechazado(fn () => DB::table('asistencia_historial')->delete());
    }

    public function test_sin_permiso_no_entra(): void
    {
        $this->actingAs($this->usuarioCon([]))->getJson('/api/asistencia')->assertForbidden();
        $this->actingAs($this->usuarioCon([]))->getJson('/api/empleados')->assertForbidden();
    }

    private function assertRechazado(callable $f): void
    {
        try {
            DB::transaction($f);   // en un punto de guardado: el error no rompe la transacción de la prueba
            $this->fail('La base debió rechazarlo.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('solo-agregar', $e->getMessage());
        }
    }
}
