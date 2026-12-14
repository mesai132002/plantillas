<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Services\RegistroAsistencia;
use App\Domains\Nomina\Models\ConceptoNomina;
use App\Domains\Nomina\Models\Nomina;
use App\Domains\Nomina\Models\PeriodoNomina;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Nómina (2026-12-08): decimales, versiones al recalcular, solo asistencia validada, separación de funciones, lo cerrado no cambia. */
class NominaTest extends TestCase
{
    use RefreshDatabase;

    private const ANALISTA = ['nomina.crear', 'nomina.calcular', 'nomina.enviar', 'nomina.autorizar'];

    private PeriodoNomina $periodo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
        $this->periodo = PeriodoNomina::create(['anio' => 2026, 'numero' => 23, 'periodicidad' => 'quincenal',
            'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-15', 'fecha_pago' => '2026-12-15']);
    }

    private function concepto(string $clave, string $naturaleza, string $metodo, string $valor): void
    {
        ConceptoNomina::create(['clave' => $clave, 'nombre' => "CONCEPTO SINTETICO {$clave}", 'naturaleza' => $naturaleza,
            'metodo_calculo' => $metodo, 'valor' => $valor, 'vigente_desde' => '2026-01-01']);
    }

    private function calcular($u, int $nominaId)
    {
        return $this->actingAs($u)->postJson("/api/nominas/{$nominaId}/calcular")->assertOk();
    }

    public function test_calcula_con_decimales(): void
    {
        $e = $this->persona('SYN-200', $this->area('A'), '20000.00');
        $this->concepto('P', 'percepcion', 'fijo', '10000');
        $this->concepto('D', 'deduccion', 'fijo', '500');
        $u = $this->usuarioCon(self::ANALISTA);

        $id = $this->actingAs($u)->postJson('/api/nominas', ['periodo_nomina_id' => $this->periodo->id])->assertCreated()->json('id');
        $this->calcular($u, $id)->assertJsonPath('estatus', 'calculada')->assertJsonPath('total_neto', '9500.00');
        $this->assertDatabaseHas('recibos', ['nomina_id' => $id, 'empleado_id' => $e->id,
            'total_percepciones' => '10000.00', 'total_deducciones' => '500.00', 'neto' => '9500.00']);
    }

    public function test_recalcular_crea_una_version_nueva_y_conserva_la_anterior(): void
    {
        $this->persona('SYN-201', $this->area('A'));
        $this->concepto('P', 'percepcion', 'fijo', '1000');
        $u = $this->usuarioCon(self::ANALISTA);
        $id = $this->actingAs($u)->postJson('/api/nominas', ['periodo_nomina_id' => $this->periodo->id])->json('id');
        $this->calcular($u, $id);

        $v2 = $this->actingAs($u)->postJson("/api/nominas/{$id}/calcular", ['motivo' => 'Corrección de concepto'])->assertOk();
        $v2->assertJsonPath('version', 2)->assertJsonPath('reemplaza_a_id', $id);
        $this->assertSame('reemplazada', Nomina::find($id)->estatus);
        $this->assertSame(1, DB::table('recibos')->where('nomina_id', $id)->count(), 'Los recibos de la versión 1 se conservan.');
    }

    public function test_solo_la_asistencia_validada_descuenta(): void
    {
        $a = $this->area('A');
        $e = $this->persona('SYN-202', $a, '15000.00');
        $this->concepto('SUELDO', 'percepcion', 'sueldo_por_dias_pagados', '100');   // 15000 / 30 = 500 diarios
        $u = $this->usuarioCon(self::ANALISTA);
        $rh = $this->usuarioCon(['asistencia.validar']);
        $r = app(RegistroAsistencia::class)->guardar($e, '2026-12-03', ['codigo' => 'F', 'fuente' => 'reloj', 'es_automatico' => true,
            'departamento_id' => $a->id], null)['registro'];

        $id = $this->actingAs($u)->postJson('/api/nominas', ['periodo_nomina_id' => $this->periodo->id])->json('id');
        $this->calcular($u, $id)->assertJsonPath('total_percepciones', '7500.00');   // la F sin validar no descuenta

        app(RegistroAsistencia::class)->validar($r, $rh);
        $this->calcular($u, $id)->assertJsonPath('total_percepciones', '7000.00')->assertJsonPath('recibos.0.faltas_validadas', 1);
    }

    public function test_quien_crea_o_calcula_no_autoriza(): void
    {
        $this->persona('SYN-203', $this->area('A'));
        $this->concepto('P', 'percepcion', 'fijo', '1000');
        $u = $this->usuarioCon(self::ANALISTA);
        $otro = $this->usuarioCon(['nomina.autorizar', 'nomina.cerrar']);
        $id = $this->actingAs($u)->postJson('/api/nominas', ['periodo_nomina_id' => $this->periodo->id])->json('id');
        $this->calcular($u, $id);
        $this->actingAs($u)->postJson("/api/nominas/{$id}/enviar")->assertOk();

        $this->actingAs($u)->postJson("/api/nominas/{$id}/autorizar")->assertStatus(409);
        try {
            DB::transaction(fn () => DB::table('nominas')->where('id', $id)->update(['autorizada_por' => $u->id]));
            $this->fail('La base debió rechazarlo (nominas_sod_chk).');
        } catch (QueryException $e) {
            $this->assertStringContainsString('nominas_sod_chk', $e->getMessage());
        }

        $this->actingAs($otro)->postJson("/api/nominas/{$id}/autorizar")->assertOk()->assertJsonPath('estatus', 'autorizada');
        $this->actingAs($otro)->postJson("/api/nominas/{$id}/cerrar")->assertOk()->assertJsonPath('estatus', 'cerrada');

        try {
            DB::transaction(fn () => DB::table('nominas')->where('id', $id)->update(['total_neto' => 1]));
            $this->fail('Una nómina cerrada no se modifica.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('no se modifica', $e->getMessage());
        }
        $this->actingAs($u)->postJson("/api/nominas/{$id}/calcular")->assertStatus(409);
    }
}
