<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\AsistenciaHistorial;
use App\Domains\Asistencia\Models\CierreAsistencia;
use App\Domains\Asistencia\Services\RegistroAsistencia;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Seguridad\Models\EventoBitacora;
use App\Domains\Seguridad\Models\ParametroSistema;
use App\Models\User;
use App\Services\Tablero\Resumen;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pantalla /asistencia (2026-12-14 A3a consulta; 2026-12-15 día en foco, mes de una persona, captura y validación A3b, cierre
 * del día por área A3c) y la
 * portada con datos reales (H15). Datos 100 % sintéticos.
 * Periodo de prueba: Qna. 24 · 2026 (16-31 dic). Áreas A y B; SYN-700 en A, SYN-701 y SYN-702 en B.
 */
class AsistenciaWebTest extends TestCase
{
    use RefreshDatabase;

    private const RH = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar', 'asistencia.todas_las_areas'];

    private const JEFE = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
        PeriodoNomina::create(['anio' => 2026, 'numero' => 24, 'periodicidad' => 'quincenal', 'tipo' => 'ordinaria',
            'fecha_inicio' => '2026-12-16', 'fecha_fin' => '2026-12-31', 'fecha_pago' => '2026-12-31', 'estatus' => 'abierto']);
    }

    public function test_rh_ve_la_cuadricula_del_periodo_con_sus_codigos_y_el_resumen(): void
    {
        [$a, $b, $rh] = $this->muestra();

        $this->actingAs($rh)->get('/asistencia')
            ->assertOk()
            ->assertSee('Qna. 24 · 2026')
            ->assertSee('SYN-700')->assertSee('SYN-701')
            ->assertSee('16 dic: R · Retardo (18 min) · validado', false)
            ->assertSee('17 dic: F · Falta · por validar', false)
            ->assertSee('ui-codigo-capturado', false)
            ->assertViewHas('resumen', fn ($r) => $r['personas'] === 3 && $r['registros'] === 4 && $r['por_validar'] === 3
                && $r['validados'] === 1 && $r['alertas_b'] === 1);

        // Filtro por persona y por área.
        $this->actingAs($rh)->get('/asistencia?buscar=SYN-701')->assertOk()->assertSee('SYN-701')->assertDontSee('SYN-700');
        $this->actingAs($rh)->get("/asistencia?area={$a->id}")->assertOk()->assertSee('SYN-700')->assertDontSee('SYN-701');
        $this->actingAs($rh)->get('/asistencia?periodo=999999')->assertNotFound();
    }

    public function test_el_jefe_solo_ve_sus_areas_y_lo_que_capturo_su_area(): void
    {
        [$a, $b] = $this->muestra();
        $jefe = $this->usuarioCon(self::JEFE, [$a]);

        // SYN-702 está adscrita a B, pero el área A la capturó el 28 con «B»: el jefe de A la ve, solo con ese día.
        $this->actingAs($jefe)->get('/asistencia')
            ->assertOk()
            ->assertSee('SYN-700')->assertSee('SYN-702')
            ->assertSee('28 dic: B · Ya no está en departamento', false)
            ->assertDontSee('SYN-701')
            ->assertViewHas('resumen', fn ($r) => $r['registros'] === 3);

        // Otra área: no una pantalla 403, sino de regreso a sus áreas con un aviso (comentario de Ivan, 2026-12-15).
        $this->actingAs($jefe)->get("/asistencia?area={$b->id}")->assertRedirect()->assertSessionHas('aviso');
        $this->actingAs($jefe)->followingRedirects()->get("/asistencia?area={$b->id}")->assertOk()
            ->assertSee('Esa área no está entre tus áreas autorizadas')->assertSee('SYN-700');
        $this->actingAs($jefe)->get("/asistencia?area={$a->id}")->assertOk();
    }

    public function test_sin_sesion_sin_permiso_o_sin_areas(): void
    {
        $this->get('/asistencia')->assertRedirect(route('entrar'));
        $this->actingAs($this->usuarioCon(['personal.ver']))->get('/asistencia')->assertForbidden()
            ->assertSee('No se puede abrir')->assertSee('Ir al inicio');   // la página 403 con el diseño
        $this->actingAs($this->usuarioCon(['asistencia.ver']))->get('/asistencia')->assertOk()->assertSee('Sin áreas asignadas');

        // El menú ya lleva a la pantalla (ya no dice «en preparación»).
        $this->actingAs($this->usuarioCon(self::RH))->get('/')->assertOk()
            ->assertSee('href="'.route('asistencia').'"', false)
            ->assertDontSee('data-aviso="Asistencia · módulo en preparación"', false);
    }

    public function test_la_portada_con_datos_reales_saca_las_graficas_de_la_base(): void
    {
        $this->muestra();
        ParametroSistema::fijar(Resumen::PARAMETRO, true, 'Prueba');

        $this->get('/')->assertOk()
            ->assertSee('Sem. 51')->assertSee('Sem. 53')
            ->assertSee('Validación de asistencia')->assertSee('25%')
            ->assertSee('Días de área cerrados')
            ->assertSee('De la base: Qna. 24 · 2026 · 1 de 4 días validados')
            ->assertDontSee('Conciliación presupuestal')
            ->assertDontSee('Vista ilustrativa por semana');
    }

    public function test_el_dia_en_foco_y_validar_los_del_dia(): void
    {
        [$a, $b, $rh] = $this->muestra();
        $jefe = $this->usuarioCon(self::JEFE, [$a]);

        // 16 dic: SYN-700 R (validado) y SYN-701 A (por validar); SYN-702 sin registro.
        $this->actingAs($rh)->get('/asistencia?dia=2026-12-16')->assertOk()
            ->assertSee('Miércoles 16 de diciembre')->assertSee('data-foco', false)
            ->assertViewHas('foco', fn ($f) => $f['registros'] === 2 && $f['por_validar'] === 1 && $f['sin_registro'] === 1
                && $f['anterior'] === null && $f['siguiente'] === '2026-12-17');

        // El jefe del área A valida «los del día» 17: solo el F de SYN-700 (su área).
        $this->actingAs($jefe)->post('/asistencia/validar-dia', ['fecha' => '2026-12-17'])->assertSessionHas('estado');
        $f = $this->registro('SYN-700', '2026-12-17');
        $this->assertSame('validado', $f->estatus_validacion);
        $this->assertSame($jefe->id, (int) $f->validado_por);

        // El 16 su área ya no tiene nada por validar: aviso, y lo de B sigue igual.
        $this->actingAs($jefe)->post('/asistencia/validar-dia', ['fecha' => '2026-12-16'])->assertSessionHas('aviso');
        $this->assertSame('capturado', $this->registro('SYN-701', '2026-12-16')->estatus_validacion);
        $this->actingAs($rh)->post('/asistencia/validar-dia', ['fecha' => '2026-12-16'])->assertSessionHas('estado');
        $this->assertSame('validado', $this->registro('SYN-701', '2026-12-16')->estatus_validacion);
    }

    public function test_el_jefe_registra_corrige_valida_y_quita_un_dia_con_historial(): void
    {
        [$a] = $this->muestra();
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $id = Empleado::where('numero_empleado', 'SYN-700')->value('id');
        $url = "/asistencia/persona/{$id}";

        $this->actingAs($jefe)->get("{$url}?dia=2026-12-18")->assertOk()
            ->assertSee('Diciembre 2026')->assertSee('Viernes 18 de diciembre de 2026')->assertSee('Registrar el día');

        // Registrar F y corregirlo a I (incapacidad justificada): por validar las dos veces.
        $this->actingAs($jefe)->put("{$url}/dia", ['fecha' => '2026-12-18', 'codigo' => 'F'])->assertSessionHas('estado');
        $this->actingAs($jefe)->put("{$url}/dia", ['fecha' => '2026-12-18', 'codigo' => 'I', 'observaciones' => 'Incapacidad SYN-INC-1'])
            ->assertSessionHas('estado');
        $r = $this->registro('SYN-700', '2026-12-18');
        $this->assertSame(['I', 'area', 'capturado'], [$r->codigo->clave, $r->fuente, $r->estatus_validacion]);

        // Validar; corregir lo validado pide motivo.
        $this->actingAs($jefe)->post("{$url}/validar", ['fecha' => '2026-12-18'])->assertSessionHas('estado');
        $this->actingAs($jefe)->put("{$url}/dia", ['fecha' => '2026-12-18', 'codigo' => 'A'])->assertSessionHasErrors('motivo');
        $this->actingAs($jefe)->put("{$url}/dia", ['fecha' => '2026-12-18', 'codigo' => 'A', 'motivo' => 'Sí asistió, error de captura'])
            ->assertSessionHas('estado');
        $this->assertSame('A', $this->registro('SYN-700', '2026-12-18')->codigo->clave);

        // Quitar pide motivo; lo que tenía queda en el historial y se ve en la página.
        $this->actingAs($jefe)->delete("{$url}/dia", ['fecha' => '2026-12-18'])->assertSessionHasErrors('motivo_quitar');
        $this->actingAs($jefe)->delete("{$url}/dia", ['fecha' => '2026-12-18', 'motivo_quitar' => 'Persona equivocada'])->assertSessionHas('estado');
        $this->assertNull(AsistenciaDiaria::where('empleado_id', $id)->where('fecha', '2026-12-18')->first());
        $this->assertSame(['creado', 'corregido', 'validado', 'corregido', 'quitado'],
            AsistenciaHistorial::where('empleado_id', $id)->where('fecha', '2026-12-18')->orderBy('id')->pluck('accion')->all());
        $this->actingAs($jefe)->get("{$url}?dia=2026-12-18")->assertOk()->assertSee('Persona equivocada')->assertSee('Quitó');
    }

    public function test_lo_que_el_jefe_no_puede_se_avisa_sin_cambiar_nada(): void
    {
        [$a] = $this->muestra();
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $de700 = Empleado::where('numero_empleado', 'SYN-700')->value('id');
        $de701 = Empleado::where('numero_empleado', 'SYN-701')->value('id');

        // Día que registró RH: se ve, pero el panel lo explica y guardar no cambia nada.
        $this->actingAs($jefe)->get("/asistencia/persona/{$de700}?dia=2026-12-17")->assertOk()->assertSee('Este día lo registró RH');
        $this->actingAs($jefe)->put("/asistencia/persona/{$de700}/dia", ['fecha' => '2026-12-17', 'codigo' => 'I'])->assertSessionHas('aviso');
        $this->assertSame('F', $this->registro('SYN-700', '2026-12-17')->codigo->clave);

        // Persona de otra área: de regreso a la cuadrícula con un aviso.
        $this->actingAs($jefe)->get("/asistencia/persona/{$de701}")->assertRedirect(route('asistencia'))->assertSessionHas('aviso');
        $this->actingAs($jefe)->put("/asistencia/persona/{$de701}/dia", ['fecha' => '2026-12-16', 'codigo' => 'F'])->assertSessionHas('aviso');
        $this->assertSame('A', $this->registro('SYN-701', '2026-12-16')->codigo->clave);

        // Solo consulta (sin asistencia.capturar): la ruta no deja (403 con diseño).
        $consulta = $this->usuarioCon(['asistencia.ver', 'asistencia.todas_las_areas']);
        $this->actingAs($consulta)->get("/asistencia/persona/{$de700}?dia=2026-12-17")->assertOk()->assertSee('Tu cuenta solo consulta');
        $this->actingAs($consulta)->put("/asistencia/persona/{$de700}/dia", ['fecha' => '2026-12-17', 'codigo' => 'I'])->assertForbidden();
    }

    public function test_rh_cierra_el_dia_de_un_area_y_lo_reabre_con_motivo(): void
    {
        [$a, $b] = $this->muestra();
        $rh = $this->usuarioCon([...self::RH, 'asistencia.cerrar', 'asistencia.reabrir']);
        $de700 = Empleado::where('numero_empleado', 'SYN-700')->value('id');
        $dia = ['fecha' => '2026-12-16'];

        // 16 dic: el área A tiene todo validado (se puede cerrar); la B tiene 1 por validar (no).
        $this->actingAs($rh)->get('/asistencia?dia=2026-12-16')->assertOk()->assertSee('Cierre del día por área')
            ->assertViewHas('cierres', fn ($c) => collect($c)->firstWhere('departamento_id', $a->id)['puede_cerrar'] === true
                && collect($c)->firstWhere('departamento_id', $b->id)['falta'] === 'Faltan 1 por validar.');
        $this->actingAs($rh)->post('/asistencia/cerrar-dia', $dia + ['departamento_id' => $b->id])->assertSessionHas('aviso');
        $this->assertFalse(CierreAsistencia::where('departamento_id', $b->id)->exists());

        // Cerrar A: sus registros quedan «cerrado», con huella y evento en la bitácora; ya no se cambian.
        $this->actingAs($rh)->post('/asistencia/cerrar-dia', $dia + ['departamento_id' => $a->id])->assertSessionHas('estado');
        $this->assertSame('cerrado', $this->registro('SYN-700', '2026-12-16')->estatus_validacion);
        $cierre = CierreAsistencia::where('departamento_id', $a->id)->where('fecha', '2026-12-16')->firstOrFail();
        $this->assertSame(['cerrado', 1], [$cierre->estatus, $cierre->registros]);
        $this->assertSame(64, strlen($cierre->huella));
        $this->assertTrue(EventoBitacora::where('accion', 'asistencia.dia_cerrado')->exists());
        $this->actingAs($rh)->get("/asistencia/persona/{$de700}?dia=2026-12-16")->assertOk()->assertSee('El día está cerrado');
        $this->actingAs($rh)->put("/asistencia/persona/{$de700}/dia", $dia + ['codigo' => 'A'])->assertSessionHas('aviso');
        $this->assertSame('R', $this->registro('SYN-700', '2026-12-16')->codigo->clave);

        // Reabrir pide motivo; reabierto, los registros vuelven a «validado» y cada uno deja «reabierto» en el historial.
        $this->actingAs($rh)->post('/asistencia/reabrir-dia', $dia + ['departamento_id' => $a->id])->assertSessionHasErrors('motivo_reabrir');
        $this->actingAs($rh)->post('/asistencia/reabrir-dia', $dia + ['departamento_id' => $a->id, 'motivo_reabrir' => 'Llegó un justificante'])
            ->assertSessionHas('estado');
        $this->assertSame('validado', $this->registro('SYN-700', '2026-12-16')->estatus_validacion);
        $this->assertSame('reabierto', $cierre->fresh()->estatus);
        $this->assertSame('Llegó un justificante', AsistenciaHistorial::where('empleado_id', $de700)->where('accion', 'reabierto')->value('motivo'));

        // Se puede volver a cerrar (la misma fila).
        $this->actingAs($rh)->post('/asistencia/cerrar-dia', $dia + ['departamento_id' => $a->id])->assertSessionHas('estado');
        $this->assertSame(1, CierreAsistencia::where('departamento_id', $a->id)->count());
    }

    public function test_el_jefe_cierra_y_reabre_solo_sus_areas_y_no_con_la_nomina_autorizada(): void
    {
        [$a, $b] = $this->muestra();
        $jefe = $this->usuarioCon([...self::JEFE, 'asistencia.cerrar', 'asistencia.reabrir'], [$a]);
        $sinCierre = $this->usuarioCon(self::JEFE, [$a]);
        $rh = $this->usuarioCon([...self::RH, 'asistencia.cerrar', 'asistencia.reabrir']);
        $dia = ['fecha' => '2026-12-16', 'departamento_id' => $a->id];

        // 2026-12-16 (Ivan): el rol jefe_area del catálogo ya cierra y reabre.
        $permisos = \App\Domains\Seguridad\Models\Rol::where('clave', 'jefe_area')->firstOrFail()->permisos()->pluck('clave')->all();
        $this->assertContains('asistencia.cerrar', $permisos);
        $this->assertContains('asistencia.reabrir', $permisos);

        // Una cuenta sin esos permisos ve el estado pero no cierra (403 con el diseño si llega a la ruta).
        $this->actingAs($sinCierre)->get('/asistencia?dia=2026-12-16')->assertOk()->assertSee('Listo para cerrar (tu cuenta no cierra días).');
        $this->actingAs($sinCierre)->post('/asistencia/cerrar-dia', $dia)->assertForbidden();

        // El jefe cierra y reabre su área; la de otra área, no (aviso, sin cambios).
        $this->actingAs($jefe)->post('/asistencia/cerrar-dia', ['fecha' => '2026-12-16', 'departamento_id' => $b->id])->assertSessionHas('aviso');
        $this->assertFalse(CierreAsistencia::where('departamento_id', $b->id)->exists());
        $this->actingAs($jefe)->post('/asistencia/cerrar-dia', $dia)->assertSessionHas('estado');
        $this->actingAs($jefe)->post('/asistencia/reabrir-dia', $dia + ['motivo_reabrir' => 'Faltaba un justificante'])->assertSessionHas('estado');
        $this->assertSame($jefe->id, (int) CierreAsistencia::where('departamento_id', $a->id)->value('reabierto_por'));

        // Con la nómina del periodo autorizada, el día cerrado ya no se reabre.
        $this->actingAs($jefe)->post('/asistencia/cerrar-dia', $dia)->assertSessionHas('estado');
        DB::table('nominas')->insert(['periodo_nomina_id' => PeriodoNomina::value('id'), 'estatus' => 'autorizada',
            'creada_por' => $jefe->id, 'autorizada_por' => $rh->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($rh)->post('/asistencia/reabrir-dia', $dia + ['motivo_reabrir' => 'Prueba de reapertura'])->assertSessionHas('aviso');
        $this->assertSame('cerrado', CierreAsistencia::where('departamento_id', $a->id)->value('estatus'));
    }

    private function registro(string $numero, string $fecha): AsistenciaDiaria
    {
        return AsistenciaDiaria::with('codigo')->where('empleado_id', Empleado::where('numero_empleado', $numero)->value('id'))
            ->where('fecha', $fecha)->firstOrFail();
    }

    /** Dos áreas, tres personas, cuatro registros (uno validado) y la cuenta de RH. */
    private function muestra(): array
    {
        $a = $this->area('A');
        $b = $this->area('B');
        $this->persona('SYN-700', $a);
        $this->persona('SYN-701', $b);
        $this->persona('SYN-702', $b);
        $rh = $this->usuarioCon(self::RH);
        $registro = app(RegistroAsistencia::class);
        $poner = fn (string $numero, string $fecha, string $codigo, int $area, int $minutos = 0) => $registro->guardar(
            Empleado::where('numero_empleado', $numero)->firstOrFail(), $fecha,
            ['codigo' => $codigo, 'fuente' => 'rh', 'departamento_id' => $area, 'minutos_retardo' => $minutos], $rh)['registro'];

        $registro->validar($poner('SYN-700', '2026-12-16', 'R', $a->id, 18), $rh);
        $poner('SYN-700', '2026-12-17', 'F', $a->id);
        $poner('SYN-701', '2026-12-16', 'A', $b->id);
        $poner('SYN-702', '2026-12-28', 'B', $a->id);

        return [$a, $b, $rh];
    }
}
