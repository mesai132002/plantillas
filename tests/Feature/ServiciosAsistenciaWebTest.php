<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\DiaFestivo;
use App\Domains\Asistencia\Models\Horario;
use App\Domains\Asistencia\Services\RegistroAsistencia;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Seguridad\Models\EventoBitacora;
use App\Models\User;
use App\Services\SubidaPorPartes;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Servicios de Asistencia, parte 1 (2026-12-23, Alejandro): letrero y submenú, calendario de «Inhábiles y permisos», registro en grupo,
 * días inhábiles, horarios a varias áreas o matrículas y filtros. Datos 100 % sintéticos: SYN-900 y SYN-902 en el área A, SYN-901 en
 * la B. Sin horario, descansan sábado y domingo. Hoy es el miércoles 23 de diciembre de 2026.
 */
class ServiciosAsistenciaWebTest extends TestCase
{
    use RefreshDatabase;

    private const RH = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar', 'asistencia.importar', 'asistencia.todas_las_areas',
        'asistencia.horarios', 'asistencia.permisos_autorizar', 'personal.editar'];

    private const JEFE = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar', 'asistencia.importar'];

    private User $rh;

    private User $jefe;

    private Departamento $a;

    private Departamento $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00:00');
        $this->seed(CatalogosSeeder::class);
        PeriodoNomina::create(['anio' => 2026, 'numero' => 24, 'periodicidad' => 'quincenal', 'tipo' => 'ordinaria',
            'fecha_inicio' => '2026-12-16', 'fecha_fin' => '2026-12-31', 'fecha_pago' => '2026-12-31', 'estatus' => 'abierto']);
        $this->a = $this->area('A');
        $this->b = $this->area('B');
        $this->persona('SYN-900', $this->a);
        $this->persona('SYN-901', $this->b);
        $this->persona('SYN-902', $this->a);
        $this->rh = $this->usuarioCon(self::RH);
        $this->jefe = $this->usuarioCon(self::JEFE, [$this->a]);
    }

    protected function tearDown(): void
    {
        foreach ([$this->rh->id, $this->jefe->id] as $id) {   // lo que dejó en storage/app/privado (la base se deshace sola)
            foreach (glob(SubidaPorPartes::carpeta()."/{$id}-*") ?: [] as $f) {
                @unlink($f);
            }
        }
        parent::tearDown();
    }

    public function test_el_letrero_dice_a_quien_ensena_la_tabla_y_el_submenu_sale_segun_los_permisos(): void
    {
        $confianza = TipoNomina::where('clave', 'CONFIANZA')->firstOrFail();
        $this->actingAs($this->rh)->get('/asistencia')->assertOk()->assertSee('Todas las personas')
            ->assertSee('Inhábiles y permisos')->assertSee('Entradas y salidas')->assertSee('Lista de asistencia')->assertSee('Importar archivo');
        $this->actingAs($this->rh)->get("/asistencia?area={$this->a->id}&tipo={$confianza->id}")->assertOk()
            ->assertSee("AREA SINTETICA A · {$confianza->nombre}")->assertDontSee('Todas las personas');
        $this->actingAs($this->jefe)->get('/asistencia')->assertOk()->assertSee('Todo tu personal')->assertDontSee(route('asistencia.horarios'));

        $soloVer = $this->usuarioCon(['asistencia.ver'], [$this->a]);
        $this->actingAs($soloVer)->get('/asistencia')->assertOk()->assertSee(route('personal'))
            ->assertDontSee('Inhábiles y permisos')->assertDontSee('Entradas y salidas');
    }

    public function test_varias_matriculas_quedan_por_autorizar_y_rh_autoriza_al_grupo(): void
    {
        $grupo = $this->preparar($this->jefe, ['tipo' => 'VACACIONES', 'quien' => 'lista', 'matriculas' => "SYN-900, SYN-902\nSYN-901;SYN-999",
            'fecha_inicio' => '2026-12-28', 'fecha_fin' => '2026-12-29']);
        $this->assertSame(0, Incidencia::count(), 'Antes de aceptar no se guarda nada.');
        $this->get("/asistencia/permisos/grupo/{$grupo}")->assertOk()->assertSee('No existen:')->assertSee('SYN-999')
            ->assertSee('No están en tus áreas ese día:')->assertSee('SYN-901')->assertSee('Registrar a 2 personas');
        $this->actingAs($this->rh)->get("/asistencia/permisos/grupo/{$grupo}")->assertRedirect('/asistencia/permisos');   // solo quien lo preparó

        $this->registrar($this->jefe, $grupo, 2);
        $this->assertSame(['2026-12-28' => 'V', '2026-12-29' => 'V'], $this->codigos('SYN-900'));
        $this->assertSame([], $this->codigos('SYN-901'));
        $this->assertSame(2, Incidencia::delGrupo($grupo)->whereNull('autorizado_por')->count());
        $this->registrar($this->jefe, $grupo, 2);   // repetir la petición no repite a nadie
        $this->assertSame(2, Incidencia::count());

        // El jefe no autoriza; RH lo ve en un renglón y autoriza a todas.
        $this->actingAs($this->jefe)->postJson("/asistencia/permisos/grupo/{$grupo}/autorizar")->assertForbidden();
        $this->actingAs($this->rh)->get('/asistencia/permisos')->assertOk()->assertSee('Vacaciones · 2 personas')->assertSee('Autorizar a todas');
        $this->actingAs($this->rh)->get("/asistencia/permisos?grupo={$grupo}")->assertOk()->assertSee('SYN-900')->assertSee('SYN-902');
        $this->actingAs($this->rh)->postJson("/asistencia/permisos/grupo/{$grupo}/autorizar")->assertOk()->assertJson(['ok' => true, 'listo' => true]);
        $this->assertSame(2, Incidencia::delGrupo($grupo)->whereNotNull('autorizado_por')->count());
        $this->assertSame(1, EventoBitacora::where('accion', 'asistencia.permiso_grupo')->count());
    }

    public function test_el_jefe_cancela_su_grupo_y_los_dias_quedan_como_estaban(): void
    {
        $grupo = $this->preparar($this->jefe, ['tipo' => 'PERMISO', 'quien' => 'filtro', 'area' => $this->a->id,
            'fecha_inicio' => '2026-12-28', 'fecha_fin' => '2026-12-28']);
        $this->registrar($this->jefe, $grupo, 2);
        $this->assertSame(['2026-12-28' => 'PED'], $this->codigos('SYN-902'));
        $this->postJson("/asistencia/permisos/grupo/{$grupo}/cancelar")->assertOk()->assertJson(['ok' => true, 'listo' => true]);
        $this->assertSame([], $this->codigos('SYN-902'));
        $this->assertSame(0, Incidencia::count());

        // Un área que no es suya no se puede.
        $this->post('/asistencia/permisos', ['tipo' => 'PERMISO', 'quien' => 'filtro', 'area' => $this->b->id, 'fecha_inicio' => '2026-12-28',
            'fecha_fin' => '2026-12-28', 'motivo' => 'Otra área sintética'])->assertSessionHas('aviso');
    }

    public function test_un_dia_inhabil_para_todas_respeta_a_quien_vino_y_se_puede_anular(): void
    {
        // Los inhábiles son de RH.
        $datos = ['tipo' => 'DIA_INHABIL', 'quien' => 'filtro', 'fecha_inicio' => '2026-12-24', 'fecha_fin' => '2026-12-24'];
        $this->actingAs($this->jefe)->post('/asistencia/permisos', $datos + ['motivo' => 'Suspensión sintética'])->assertSessionHas('aviso');
        $this->actingAs($this->jefe)->post('/asistencia/permisos', ['quien' => 'persona', 'matricula' => 'SYN-900'] + $datos + ['motivo' => 'Suspensión sintética'])
            ->assertSessionHas('aviso');
        $this->assertSame(0, Incidencia::count());

        $syn901 = Empleado::where('matricula', 'SYN-901')->firstOrFail();
        app(RegistroAsistencia::class)->guardar($syn901, '2026-12-24', ['codigo' => 'A', 'fuente' => 'rh', 'departamento_id' => $this->b->id], $this->rh);
        $grupo = $this->preparar($this->rh, $datos);
        $this->get("/asistencia/permisos/grupo/{$grupo}")->assertOk()->assertSee('Todas las personas')->assertSee('1 «A»', false);
        $this->registrar($this->rh, $grupo, 3);
        $this->assertSame(['2026-12-24' => 'DF'], $this->codigos('SYN-900'));
        $this->assertSame(['2026-12-24' => 'A'], $this->codigos('SYN-901'), 'Quien ya tenía registro se queda igual.');
        $this->assertSame(1, DiaFestivo::where('fecha', '2026-12-24')->whereNull('departamento_id')->count());
        $this->get("/asistencia/permisos/grupo/{$grupo}")->assertOk()->assertSee('A quién no se registró')->assertSee('ya tiene registro');

        // SYN-902 sí vino: se cambia solo su día, y anular el grupo ya no lo toca.
        $syn902 = Empleado::where('matricula', 'SYN-902')->firstOrFail();
        $this->put("/asistencia/persona/{$syn902->id}/dia", ['fecha' => '2026-12-24', 'codigo' => 'A', 'motivo' => 'Sí vino a trabajar'])->assertSessionHas('estado');
        $this->assertSame(['2026-12-24' => 'A'], $this->codigos('SYN-902'));

        // Unas vacaciones que lo cruzan no cuentan el inhábil.
        $this->post('/asistencia/permisos', ['tipo' => 'VACACIONES', 'matricula' => 'SYN-900', 'fecha_inicio' => '2026-12-23', 'fecha_fin' => '2026-12-25',
            'motivo' => 'Vacaciones sintéticas'])->assertSessionHas('estado');
        $this->assertSame(['2026-12-23' => 'V', '2026-12-24' => 'DF', '2026-12-25' => 'V'], $this->codigos('SYN-900'));

        $this->postJson("/asistencia/permisos/grupo/{$grupo}/rechazar", [])->assertStatus(422);   // pide motivo
        $this->postJson("/asistencia/permisos/grupo/{$grupo}/rechazar", ['motivo_rechazo' => 'Se canceló la suspensión'])->assertOk()->assertJson(['listo' => true]);
        $this->assertSame(['2026-12-23' => 'V', '2026-12-25' => 'V'], $this->codigos('SYN-900'));
        $this->assertSame(['2026-12-24' => 'A'], $this->codigos('SYN-902'));
        $this->assertSame(0, DiaFestivo::where('fecha', '2026-12-24')->count());
    }

    public function test_el_calendario_ensena_a_las_personas_del_dia_y_cada_quien_ve_sus_areas(): void
    {
        foreach (['SYN-900' => 'VACACIONES', 'SYN-901' => 'INCAPACIDAD'] as $matricula => $tipo) {
            $this->actingAs($this->rh)->post('/asistencia/permisos', ['tipo' => $tipo, 'matricula' => $matricula, 'fecha_inicio' => '2026-12-23',
                'fecha_fin' => '2026-12-23', 'motivo' => 'Motivo sintético'])->assertSessionHas('estado');
        }
        $this->get('/asistencia/permisos')->assertOk()->assertSee('Diciembre 2026')->assertSee('Miércoles 23 de diciembre · Hoy')
            ->assertSee('SYN-900')->assertSee('SYN-901');
        $dia = fn (User $u, string $consulta) => collect($this->actingAs($u)->get("/asistencia/permisos?{$consulta}")->assertOk()
            ->viewData('calendario')['personas']->items())->pluck('matricula')->all();
        $this->assertSame(['SYN-901'], $dia($this->rh, 'dia=2026-12-23&letra=I'));
        $this->assertSame(['SYN-900'], $dia($this->rh, 'dia=2026-12-23&quien_dia=SYN-900'));
        $this->assertSame([], $dia($this->rh, 'dia=2026-12-22'));
        $this->assertSame(['SYN-900'], $dia($this->jefe, 'dia=2026-12-23'));
        $this->actingAs($this->rh)->get('/asistencia/permisos?mes=2027-01')->assertOk()->assertSee('Enero 2027')->assertSee('1 de enero');
    }

    public function test_un_horario_a_varias_matriculas_o_areas_todos_o_ninguno_y_la_lista_se_filtra(): void
    {
        $poner = fn (array $d) => $this->actingAs($this->rh)->post('/asistencia/horarios', $d + ['nombre' => 'HORARIO SINTETICO', 'entrada' => '09:00',
            'salida' => '16:00', 'descanso' => ['S', 'D'], 'tolerancia_min' => 10, 'limite_falta_min' => 30, 'tolerancia_salida_min' => 5,
            'vigente_desde' => '2026-01-01']);

        $poner(['capa' => 'persona', 'matriculas' => "SYN-900\nSYN-999"])->assertSessionHasErrors('matriculas');
        $this->assertSame(0, Horario::count());
        $poner(['capa' => 'persona', 'matriculas' => "SYN-900\nSYN-901"])->assertSessionHas('estado', fn ($m) => str_contains($m, '2 personas'));
        $poner(['capa' => 'area', 'departamentos' => [$this->a->id, $this->b->id]])->assertSessionHas('estado', fn ($m) => str_contains($m, '2 áreas'));
        $this->assertSame(4, Horario::count());

        // SYN-900 ya tiene uno: sin «reemplazar» no se guarda ninguno; con él, el anterior termina un día antes.
        $otro = ['capa' => 'persona', 'matriculas' => 'SYN-900, SYN-902', 'nombre' => 'OTRO SINTETICO', 'vigente_desde' => '2026-12-16'];
        $poner($otro)->assertSessionHasErrors('vigente_desde');
        $this->assertSame(4, Horario::count());
        $poner($otro + ['reemplazar' => '1'])->assertSessionHas('estado', fn ($m) => str_contains($m, 'terminó 1 horario anterior'));
        $this->assertSame(6, Horario::count());
        $syn900 = Empleado::where('matricula', 'SYN-900')->value('id');
        $this->assertSame(['2026-12-15', null], Horario::where('empleado_id', $syn900)->orderBy('vigente_desde')->get()
            ->map(fn ($h) => $h->vigente_hasta?->toDateString())->all());

        // Filtros: capa, área (los del área y los propios de su gente) y texto.
        $ver = fn (string $consulta) => $this->actingAs($this->rh)->get("/asistencia/horarios?{$consulta}")->assertOk()->viewData('horarios')->total();
        $this->assertSame(5, $ver(''));
        $this->assertSame(6, $ver('ver=todos'));
        $this->assertSame(2, $ver('capa=area'));
        $this->assertSame(3, $ver("area={$this->a->id}"));
        $this->assertSame(1, $ver('de=SYN-901'));
        $this->get("/asistencia/horarios/nuevo?area={$this->a->id}")->assertOk()->assertSee('Áreas (una o varias)');
    }

    public function test_personas_se_filtran_por_area_tipo_y_estatus(): void
    {
        Empleado::where('matricula', 'SYN-902')->firstOrFail()->update(['estatus' => 'baja']);
        $confianza = TipoNomina::where('clave', 'CONFIANZA')->value('id');
        $ver = fn (User $u, string $consulta) => $this->actingAs($u)->get("/personal?{$consulta}")->assertOk()->viewData('personas')->pluck('matricula')->sort()->values()->all();
        $this->assertSame(['SYN-900', 'SYN-902'], $ver($this->rh, "area={$this->a->id}"));
        $this->assertSame(['SYN-900'], $ver($this->rh, "area={$this->a->id}&estatus=activo&tipo={$confianza}"));
        $this->assertSame(['SYN-902'], $ver($this->rh, 'estatus=baja'));
        $this->assertSame([], $ver($this->rh, 'tipo='.TipoNomina::where('clave', '!=', 'CONFIANZA')->value('id')));
        $this->actingAs($this->jefe)->get("/personal?area={$this->b->id}")->assertRedirect('/personal')->assertSessionHas('aviso');
    }

    /** Pide el registro en grupo y regresa su id. */
    private function preparar(User $u, array $datos): string
    {
        $r = $this->actingAs($u)->post('/asistencia/permisos', $datos + ['motivo' => 'Motivo sintético']);
        $this->assertMatchesRegularExpression('#/asistencia/permisos/grupo/[a-f0-9]{32}$#', (string) $r->headers->get('Location'));

        return substr((string) $r->headers->get('Location'), -32);
    }

    /** Acepta: como la pantalla, repite la petición hasta terminar. */
    private function registrar(User $u, string $grupo, int $total): void
    {
        for ($i = 0; $i < 20; $i++) {
            $r = $this->actingAs($u)->postJson("/asistencia/permisos/grupo/{$grupo}/registrar")->assertOk()->assertJson(['ok' => true, 'total' => $total]);
            if ($r->json('listo')) {
                return;
            }
        }
        $this->fail('El registro en grupo no terminó.');
    }

    /** fecha => letra de los días registrados de una persona. */
    private function codigos(string $matricula): array
    {
        return AsistenciaDiaria::with('codigo')->whereHas('empleado', fn ($e) => $e->where('matricula', $matricula))->orderBy('fecha')->get()
            ->mapWithKeys(fn ($r) => [$r->fecha->format('Y-m-d') => $r->codigo->clave])->all();
    }
}
