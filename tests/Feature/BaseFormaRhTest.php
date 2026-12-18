<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Models\Horario;
use App\Domains\Asistencia\Services\CuadriculaAsistencia;
use App\Domains\Asistencia\Services\ResolutorHorario;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Direccion;
use App\Domains\Personal\Models\Adscripcion;
use App\Domains\Personal\Models\DatoPersonal;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Personal\Services\Adscripciones;
use App\Domains\Seguridad\Models\EventoBitacora;
use App\Models\User;
use Database\Seeders\CatalogosSeeder;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A7 (2026-12-18): la base con la forma del Excel de RH. Dirección › Subdirección › Área, matrícula y nombre completo, datos
 * personales aparte y opcionales, adscripciones (el único lugar para «dónde trabaja»), la capa «tipo» de horarios por tipo de
 * nómina, periodos:generar y cuentas con matrícula. Todo sintético (SYN-…).
 */
class BaseFormaRhTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
    }

    public function test_direccion_subdireccion_y_area_y_el_area_se_encuentra_por_el_nombre_de_rh(): void
    {
        $this->assertSame(['CONFIANZA', 'LISTA_RAYA', 'MECANIZADA', 'POLICIA'], TipoNomina::orderBy('clave')->pluck('clave')->all());

        $dir = Direccion::create(['clave' => 'D01', 'nombre' => 'DIRECCION SINTETICA']);
        $sub = Departamento::create(['direccion_id' => $dir->id, 'clave' => 'D01-S01', 'nombre' => '(Sin subdirección)', 'nivel' => Departamento::SUBDIRECCION]);
        $area = Departamento::create(['direccion_id' => $dir->id, 'parent_id' => $sub->id, 'clave' => 'D01-S01-A01', 'nombre' => 'Atención  Ciudadana']);

        $this->assertSame('ATENCION CIUDADANA', $area->nombre_busqueda);
        $this->assertSame($area->id, Departamento::areaPorNombre('  atención ciudadana ')?->id, 'Sin importar acentos, mayúsculas ni espacios.');
        $this->assertSame('DIRECCION SINTETICA › Atención  Ciudadana', $area->load('direccion', 'padre')->ruta(), '«(Sin subdirección)» no se enseña.');
        $this->assertSame([$area->id], Departamento::areas()->where('direccion_id', $dir->id)->pluck('id')->all(), 'Las subdirecciones no son áreas.');

        $this->expectException(QueryException::class);   // dos áreas vivas no comparten nombre
        Departamento::create(['direccion_id' => $dir->id, 'parent_id' => $sub->id, 'clave' => 'D01-S01-A02', 'nombre' => 'ATENCION CIUDADANA']);
    }

    public function test_la_persona_va_con_matricula_y_nombre_completo_y_sus_datos_personales_son_opcionales_y_cifrados(): void
    {
        $sola = Empleado::create(['matricula' => ' SYN-A70 ', 'nombre_completo' => 'PERSONA SINTETICA UNO']);
        $partes = Empleado::create(['matricula' => 'SYN-A71', 'nombre' => 'PERSONA', 'apellido_paterno' => 'SINTETICA', 'apellido_materno' => 'DOS']);
        $this->assertSame(['SYN-A70', 'PERSONA SINTETICA DOS'], [$sola->matricula, $partes->nombre_completo]);
        $this->assertNull($sola->datosPersonales, 'Sin datos personales no pasa nada.');

        $partes->datosPersonales()->create(['curp' => 'xaxx900101hvzxxxa1', 'fecha_nacimiento' => '1990-01-01', 'sexo' => 'H']);
        $crudo = DB::table('datos_personales')->where('empleado_id', $partes->id)->first();
        $this->assertNotSame('XAXX900101HVZXXXA1', $crudo->curp, 'La CURP se guarda cifrada.');
        $this->assertSame('XAXX900101HVZXXXA1', $partes->fresh()->datosPersonales->curp);
        $this->assertArrayNotHasKey('curp', $partes->fresh()->datosPersonales->toArray(), 'Nunca sale en JSON.');

        $this->assertSame([$partes->id], Empleado::buscar('XAXX900101HVZXXXA1')->pluck('id')->all(), 'Se busca por CURP exacta.');
        $this->assertSame([$sola->id], Empleado::buscar('sintetica uno')->pluck('id')->all(), 'Y por nombre.');
        $this->assertSame([$partes->id], Empleado::buscar('A71')->pluck('id')->all(), 'Y por matrícula.');

        $this->expectException(QueryException::class);   // la CURP sigue siendo única
        DatoPersonal::create(['empleado_id' => $sola->id, 'curp' => 'XAXX900101HVZXXXA1']);
    }

    public function test_cambiar_de_area_cierra_la_adscripcion_anterior_y_todo_pregunta_al_mismo_lugar(): void
    {
        [$a, $b] = [$this->area('A'), $this->area('B')];
        $e = $this->persona('SYN-A72', $a);
        $rh = $this->usuarioCon(['asistencia.ver', 'asistencia.todas_las_areas']);
        $servicio = app(Adscripciones::class);

        $this->assertSame($a->id, $e->departamentoEn('2026-12-20'));
        $servicio->cambiar($e, ['departamento_id' => $b->id, 'tipo_nomina_id' => TipoNomina::where('clave', 'LISTA_RAYA')->value('id')], '2026-12-21', 'pantalla', $rh);

        $historia = Adscripcion::where('empleado_id', $e->id)->orderBy('fecha_inicio')->get();
        $this->assertSame([['2026-01-01', '2026-12-20', $a->id], ['2026-12-21', null, $b->id]],
            $historia->map(fn ($x) => [$x->fecha_inicio->toDateString(), $x->fecha_fin?->toDateString(), $x->departamento_id])->all());
        $this->assertSame([$a->id, $b->id], [$e->departamentoEn('2026-12-20'), $e->departamentoEn('2026-12-21')]);
        $this->assertTrue(EventoBitacora::where('accion', 'personal.adscripcion')->where('entidad_id', (string) $e->id)->exists());

        // El mismo día se corrige en su lugar; antes de que empiece la abierta, no.
        $servicio->cambiar($e, ['departamento_id' => $b->id, 'caso_especial' => 'SINTETICO'], '2026-12-21', 'pantalla', $rh);
        $this->assertSame(2, Adscripcion::where('empleado_id', $e->id)->count());
        try {
            $servicio->cambiar($e, ['departamento_id' => $a->id], '2026-12-01', 'pantalla', $rh);
            $this->fail('No se cambia desde antes de la adscripción abierta.');
        } catch (DomainException $ex) {
            $this->assertStringContainsString('no se puede cambiar desde antes', $ex->getMessage());
        }

        // La cuadrícula lo enseña en su área de cada periodo.
        $cuadricula = app(CuadriculaAsistencia::class);
        $this->assertTrue($cuadricula->personasDelFiltro([$b->id], '2026-12-21', '2026-12-31', null)->whereKey($e->id)->exists());
        $this->assertFalse($cuadricula->personasDelFiltro([$b->id], '2026-12-01', '2026-12-15', null)->whereKey($e->id)->exists());
    }

    public function test_la_capa_tipo_de_horario_es_el_tipo_de_nomina_de_la_adscripcion(): void
    {
        $a = $this->area('A');
        $e = $this->persona('SYN-A73', $a);   // TestCase: Confianza
        $lista = TipoNomina::where('clave', 'LISTA_RAYA')->value('id');
        Horario::create(['nombre' => 'LISTA DE RAYA SINTETICO', 'tipo_nomina_id' => $lista, 'entrada' => '07:00', 'salida' => '14:00',
            'descanso' => 'D', 'tolerancia_min' => 10, 'limite_falta_min' => 30, 'vigente_desde' => '2026-01-01']);
        Horario::create(['nombre' => 'GENERAL SINTETICO', 'entrada' => '09:00', 'salida' => '16:00', 'descanso' => 'S,D',
            'tolerancia_min' => 10, 'limite_falta_min' => 30, 'vigente_desde' => '2026-01-01']);

        $this->assertSame('general', app(ResolutorHorario::class)->para($e->id, '2026-12-28')['capa']);
        app(Adscripciones::class)->cambiar($e, ['departamento_id' => $a->id, 'tipo_nomina_id' => $lista], '2026-12-28', 'pantalla');
        $r = app(ResolutorHorario::class)->para($e->id, '2026-12-28');
        $this->assertSame(['tipo', '07:00–14:00'], [$r['capa'], $r['horario']->horas()]);
        $this->assertStringContainsString('tipo de nómina lista de raya', $r['por_que']);
        $this->assertSame('general', app(ResolutorHorario::class)->para($e->id, '2026-12-27')['capa'], 'Antes del cambio seguía en Confianza.');
    }

    public function test_por_api_la_persona_se_da_como_la_da_rh_y_se_cambia_su_adscripcion(): void
    {
        $a = $this->area('A');
        $editor = $this->usuarioCon(['personal.ver', 'personal.editar']);

        $this->actingAs($editor)->postJson('/api/empleados', ['matricula' => 'SYN-A74', 'nombre_completo' => 'PERSONA SINTETICA API'])
            ->assertCreated()->assertJsonPath('matricula', 'SYN-A74');
        $conCurp = $this->actingAs($editor)->postJson('/api/empleados', ['matricula' => 'SYN-A75', 'nombre_completo' => 'PERSONA SINTETICA CURP',
            'curp' => 'XAXX900101HVZXXXB2', 'sexo' => 'M'])->assertCreated();
        $this->assertStringNotContainsString('XAXX900101HVZXXXB2', $conCurp->getContent(), 'La CURP no regresa en la respuesta.');
        $this->assertSame('M', Empleado::where('matricula', 'SYN-A75')->firstOrFail()->datosPersonales->sexo);
        $this->actingAs($editor)->postJson('/api/empleados', ['matricula' => 'SYN-A76', 'nombre_completo' => 'OTRA', 'curp' => 'XAXX900101HVZXXXB2'])
            ->assertStatus(422);
        $this->actingAs($editor)->postJson('/api/empleados', ['matricula' => 'SYN-A74', 'nombre_completo' => 'REPETIDA'])->assertStatus(422);

        $id = Empleado::where('matricula', 'SYN-A74')->value('id');
        $this->actingAs($editor)->postJson("/api/empleados/{$id}/adscripciones", ['departamento_id' => $a->id, 'desde' => '2026-12-01'])
            ->assertCreated()->assertJsonPath('fuente', 'api');
        $this->assertSame($a->id, Empleado::find($id)->departamentoEn('2026-12-18'));
        $this->actingAs($editor)->getJson('/api/departamentos')->assertOk()->assertJsonPath('data.0.id', $a->id);
    }

    public function test_periodos_generar_crea_las_24_quincenas_una_sola_vez(): void
    {
        $this->artisan('periodos:generar', ['anio' => 2027])->assertExitCode(0);
        $this->assertSame(24, PeriodoNomina::where('anio', 2027)->count());
        $feb = PeriodoNomina::where('anio', 2027)->where('numero', 4)->firstOrFail();
        $this->assertSame(['2027-02-16', '2027-02-28'], [substr((string) $feb->fecha_inicio, 0, 10), substr((string) $feb->fecha_fin, 0, 10)]);
        $dic = PeriodoNomina::where('anio', 2027)->where('numero', 24)->firstOrFail();
        $this->assertSame('2027-12-31', substr((string) $dic->fecha_fin, 0, 10));

        $this->artisan('periodos:generar', ['anio' => 2027])->expectsOutputToContain('0 quincena(s) nueva(s)')->assertExitCode(0);
        $this->assertSame(24, PeriodoNomina::where('anio', 2027)->count());
        $this->assertSame(1, EventoBitacora::where('accion', 'nomina.periodos_generados')->count());
    }

    public function test_una_cuenta_puede_tener_matricula_sin_correo_y_sin_contrasena_todavia(): void
    {
        $u = User::create(['nombre' => 'PERSONA SINTETICA', 'matricula' => 'SYN-A77', 'activo' => true, 'debe_cambiar_contrasena' => true]);
        $this->assertNull($u->fresh()->password, 'Sin contraseña no puede entrar hasta que RH le genere una (P13).');
        $this->assertTrue($u->fresh()->debe_cambiar_contrasena);

        $this->expectException(QueryException::class);   // sin correo ni matrícula, no
        User::create(['nombre' => 'SIN IDENTIDAD', 'activo' => true]);
    }
}
