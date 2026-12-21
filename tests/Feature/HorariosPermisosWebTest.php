<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\AsistenciaHistorial;
use App\Domains\Asistencia\Models\Horario;
use App\Domains\Asistencia\Models\LoteAsistencia;
use App\Domains\Asistencia\Services\PlantillaAsistencia;
use App\Domains\Asistencia\Services\ResolutorHorario;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Organizacion\Models\Puesto;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Seguridad\Models\EventoBitacora;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/**
 * A3f (2026-12-16): horarios por capas (RH), hora de salida, ¿cumplió la jornada?, permisos por horas (el área registra, RH
 * autoriza) y la plantilla de Excel con listas desplegables. Datos 100 % sintéticos. SYN-900 en el área A, SYN-901 en la B;
 * las dos de confianza y con el puesto SYN-P (TestCase::persona).
 */
class HorariosPermisosWebTest extends TestCase
{
    use RefreshDatabase;

    private const RH = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar', 'asistencia.importar', 'asistencia.todas_las_areas',
        'asistencia.horarios', 'asistencia.permisos_autorizar'];

    private const JEFE = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar', 'asistencia.importar'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
        PeriodoNomina::create(['anio' => 2026, 'numero' => 24, 'periodicidad' => 'quincenal', 'tipo' => 'ordinaria',
            'fecha_inicio' => '2026-12-16', 'fecha_fin' => '2026-12-31', 'fecha_pago' => '2026-12-31', 'estatus' => 'abierto']);
    }

    public function test_rh_pone_horarios_por_capas_y_gana_el_mas_particular(): void
    {
        [$a] = $this->muestra();
        $rh = $this->usuarioCon(self::RH);
        $syn900 = Empleado::where('matricula', 'SYN-900')->value('id');
        $syn901 = Empleado::where('matricula', 'SYN-901')->value('id');
        $confianza = TipoNomina::where('clave', 'CONFIANZA')->value('id');   // 2026-12-18 (A7): la capa «tipo» es el tipo de nómina
        $capa = fn (int $empleado) => app(ResolutorHorario::class)->para($empleado, '2026-12-17')['capa'] ?? null;
        $poner = fn (array $datos) => $this->actingAs($rh)->post('/asistencia/horarios', $datos + [
            'nombre' => 'HORARIO SINTETICO', 'entrada' => '09:00', 'salida' => '16:00', 'descanso' => ['S', 'D'], 'tolerancia_min' => 10,
            'limite_falta_min' => 30, 'tolerancia_salida_min' => 5, 'vigente_desde' => '2026-01-01']);

        $this->assertNull($capa($syn900), 'Sin horarios, a nadie le toca uno.');
        $poner(['capa' => 'general'])->assertRedirect('/asistencia/horarios')->assertSessionHas('estado');
        $this->assertSame(['general', 'general'], [$capa($syn900), $capa($syn901)]);

        $poner(['capa' => 'tipo', 'tipo_nomina_id' => $confianza, 'entrada' => '08:30'])->assertSessionHas('estado');
        $poner(['capa' => 'area', 'departamento_id' => $a->id, 'entrada' => '08:00', 'salida' => '15:00'])->assertSessionHas('estado');
        $this->assertSame(['area', 'tipo'], [$capa($syn900), $capa($syn901)]);

        $poner(['capa' => 'area_tipo', 'departamento_id' => $a->id, 'tipo_nomina_id' => $confianza, 'entrada' => '07:00', 'salida' => '14:00'])
            ->assertSessionHas('estado');
        $this->assertSame('area_tipo', $capa($syn900));
        $poner(['capa' => 'puesto', 'puesto_id' => Puesto::where('clave', 'SYN-P')->value('id'), 'entrada' => '06:00', 'salida' => '13:00'])
            ->assertSessionHas('estado');
        $this->assertSame(['puesto', 'puesto'], [$capa($syn900), $capa($syn901)]);
        $poner(['capa' => 'persona', 'matricula' => 'SYN-900', 'entrada' => '10:00', 'salida' => '17:00'])->assertSessionHas('estado');
        $this->assertSame(['persona', 'puesto'], [$capa($syn900), $capa($syn901)]);

        // Lo que falta o se encima se explica y no se guarda.
        $poner(['capa' => 'area'])->assertSessionHasErrors('departamento_id');
        $poner(['capa' => 'persona', 'matricula' => 'SYN-999'])->assertSessionHasErrors('matricula');
        $poner(['capa' => 'general', 'vigente_desde' => '2026-06-01'])->assertSessionHasErrors('vigente_desde');
        $this->assertSame(6, Horario::count());

        // Terminar el general y poner otro desde el día siguiente.
        $general = Horario::whereNull('empleado_id')->whereNull('puesto_id')->whereNull('departamento_id')->whereNull('tipo_nomina_id')->firstOrFail();
        $this->actingAs($rh)->post("/asistencia/horarios/{$general->id}/terminar", ['hasta' => '2026-05-31'])->assertSessionHas('estado');
        $poner(['capa' => 'general', 'vigente_desde' => '2026-06-01', 'entrada' => '08:45'])->assertSessionHas('estado');
        $this->assertSame('2026-05-31', $general->fresh()->vigente_hasta->toDateString());

        // «¿Qué horario le toca a…?» explica las capas.
        $this->actingAs($rh)->get('/asistencia/horarios?buscar=SYN-900&fecha=2026-12-17')->assertOk()
            ->assertSee('Este le toca')->assertSee('10:00–17:00')->assertSee('También aplica, pero gana uno de arriba');

        $this->assertSame(7, EventoBitacora::where('accion', 'asistencia.horario_creado')->count());
        $this->assertSame(1, EventoBitacora::where('accion', 'asistencia.horario_terminado')->count());

        // El jefe de área no pone horarios.
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $this->actingAs($jefe)->get('/asistencia/horarios')->assertForbidden();
    }

    public function test_el_area_registra_un_permiso_rh_lo_autoriza_y_cubre_la_salida(): void
    {
        [$a] = $this->muestra();
        $this->horarioGeneral();
        $rh = $this->usuarioCon(self::RH);
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $id = Empleado::where('matricula', 'SYN-900')->value('id');
        $dia = "/asistencia/persona/{$id}?dia=2026-12-17";

        // Salió una hora antes: la jornada lo avisa en el día y en la cuadrícula (el código no cambia).
        $this->actingAs($jefe)->put("/asistencia/persona/{$id}/dia", ['fecha' => '2026-12-17', 'codigo' => 'A', 'hora_llegada' => '09:00', 'hora_salida' => '15:00'])
            ->assertSessionHas('estado');
        $this->actingAs($jefe)->get($dia)->assertOk()->assertSee('Salió 1 h antes de las 16:00')->assertSee('Horario general');
        $this->actingAs($jefe)->get('/asistencia?dia=2026-12-17')->assertOk()->assertSee('revisar: salió 1 h antes de las 16:00');

        // El jefe registra el permiso; mientras RH no lo autoriza, no cubre.
        $this->actingAs($jefe)->post('/asistencia/permisos', ['matricula' => 'SYN-900', 'fecha' => '2026-12-17', 'hora_inicio' => '15:00',
            'hora_fin' => '16:00', 'motivo' => 'Cita médica sintética', 'volver' => 'dia'])
            ->assertRedirect(route('asistencia.persona', ['empleado' => $id, 'mes' => '2026-12', 'dia' => '2026-12-17']).'#dia');
        $permiso = Incidencia::porHoras()->firstOrFail();
        $this->assertSame('por_autorizar', $permiso->estado());
        $this->actingAs($jefe)->get($dia)->assertSee('Salió 1 h antes de las 16:00')->assertSee('Por autorizar');

        // El jefe no autoriza; tampoco registra para otra área; no se enciman dos permisos.
        $this->actingAs($jefe)->post("/asistencia/permisos/{$permiso->id}/autorizar")->assertForbidden();
        $this->actingAs($jefe)->post('/asistencia/permisos', ['matricula' => 'SYN-901', 'fecha' => '2026-12-17', 'hora_inicio' => '15:00',
            'hora_fin' => '16:00', 'motivo' => 'Otra área'])->assertSessionHas('aviso');
        $this->actingAs($jefe)->post('/asistencia/permisos', ['matricula' => 'SYN-900', 'fecha' => '2026-12-17', 'hora_inicio' => '15:30',
            'hora_fin' => '16:30', 'motivo' => 'Se encima'])->assertSessionHas('aviso');
        $this->assertSame(1, Incidencia::porHoras()->count());

        // RH lo autoriza: ya cubre la salida.
        $this->actingAs($rh)->get('/asistencia/permisos')->assertOk()->assertSee('Por autorizar (1)')->assertSee('Cita médica sintética');
        $this->actingAs($rh)->post("/asistencia/permisos/{$permiso->id}/autorizar")->assertSessionHas('estado');
        $this->assertSame('autorizado', $permiso->fresh()->estado());
        $this->actingAs($jefe)->get($dia)->assertOk()->assertSee('El permiso cubre 1 h de la salida')->assertSee('Cumplió su jornada')
            ->assertDontSee('Salió 1 h antes de las 16:00');
        $this->actingAs($rh)->post("/asistencia/permisos/{$permiso->id}/autorizar")->assertSessionHas('aviso');   // ya estaba

        // Rechazar pide motivo, y el área lo ve; cancelar solo lo que sigue por autorizar.
        $this->actingAs($jefe)->post('/asistencia/permisos', ['matricula' => 'SYN-900', 'fecha' => '2026-12-18', 'hora_inicio' => '09:00',
            'hora_fin' => '10:00', 'motivo' => 'Trámite sintético'])->assertSessionHas('estado');
        $otro = Incidencia::porHoras()->where('fecha_inicio', '2026-12-18')->firstOrFail();
        $this->actingAs($rh)->post("/asistencia/permisos/{$otro->id}/rechazar")->assertSessionHasErrors('motivo_rechazo');
        $this->actingAs($rh)->post("/asistencia/permisos/{$otro->id}/rechazar", ['motivo_rechazo' => 'Sin oficio del jefe'])->assertSessionHas('estado');
        $this->actingAs($jefe)->get('/asistencia/permisos?ver=rechazados')->assertOk()->assertSee('Sin oficio del jefe');

        $this->actingAs($jefe)->post('/asistencia/permisos', ['matricula' => 'SYN-900', 'fecha' => '2026-12-21', 'hora_inicio' => '09:00',
            'hora_fin' => '09:30', 'motivo' => 'Se cancela'])->assertSessionHas('estado');
        $tercero = Incidencia::porHoras()->where('fecha_inicio', '2026-12-21')->firstOrFail();
        $this->actingAs($jefe)->delete("/asistencia/permisos/{$tercero->id}")->assertSessionHas('estado');
        $this->assertSoftDeleted($tercero);
        $this->actingAs($jefe)->delete("/asistencia/permisos/{$permiso->id}")->assertSessionHas('aviso');   // ya autorizado

        foreach (['registrado' => 3, 'autorizado' => 1, 'rechazado' => 1, 'cancelado' => 1] as $accion => $n) {
            $this->assertSame($n, EventoBitacora::where('accion', "asistencia.permiso_{$accion}")->count(), $accion);
        }
    }

    public function test_la_hora_de_salida_se_guarda_y_los_minutos_de_retardo_salen_de_su_horario(): void
    {
        [$a] = $this->muestra();
        $this->horarioGeneral();
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $id = Empleado::where('matricula', 'SYN-900')->value('id');
        $url = "/asistencia/persona/{$id}/dia";

        $this->actingAs($jefe)->put($url, ['fecha' => '2026-12-17', 'codigo' => 'R', 'hora_llegada' => '09:25', 'hora_salida' => '16:00'])
            ->assertSessionHas('estado');
        $r = AsistenciaDiaria::where('empleado_id', $id)->where('fecha', '2026-12-17')->firstOrFail();
        $this->assertSame([25, '09:25', '16:00'], [(int) $r->minutos_retardo, substr($r->hora_llegada, 0, 5), substr($r->hora_salida, 0, 5)]);
        $nuevo = AsistenciaHistorial::where('asistencia_diaria_id', $r->id)->orderByDesc('id')->value('datos_nuevos');
        $this->assertSame('16:00', substr((string) $nuevo['hora_salida'], 0, 5), 'El historial guarda también la hora de salida.');

        // Lo mismo otra vez: no hay cambios. Un código que no es asistencia (I) no lleva horas.
        $this->actingAs($jefe)->put($url, ['fecha' => '2026-12-17', 'codigo' => 'R', 'hora_llegada' => '09:25', 'hora_salida' => '16:00', 'minutos_retardo' => '25'])
            ->assertSessionHas('aviso', 'No hubo cambios: el día ya tenía esos datos.');
        $this->actingAs($jefe)->put($url, ['fecha' => '2026-12-17', 'codigo' => 'I', 'hora_llegada' => '09:25', 'hora_salida' => '16:00'])
            ->assertSessionHas('estado');
        $r->refresh();
        $this->assertSame([null, null, 0], [$r->hora_llegada, $r->hora_salida, (int) $r->minutos_retardo]);
    }

    public function test_la_plantilla_de_excel_trae_listas_y_al_subirla_solo_se_leen_los_valores(): void
    {
        [$a] = $this->muestra();
        $rh = $this->usuarioCon(self::RH);

        $respuesta = $this->actingAs($rh)->get('/asistencia/importar/plantilla')->assertOk()->assertDownload('plantilla-asistencia.xlsx');
        $hojas = [];
        $lector = new Reader();
        $lector->open($respuesta->baseResponse->getFile()->getPathname());
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $renglon) {
                $hojas[$hoja->getName()][] = $renglon->toArray();
            }
        }
        $lector->close();
        $this->assertSame(['Capturas', 'Instrucciones', 'Códigos', 'Listas'], array_keys($hojas));
        // 2026-12-21 (A8b): las 12 columnas de la hoja Capturas del Excel de RH; NOMBRE, AREA, CODIGO y ESTATUS con fórmulas.
        $this->assertSame(['FECHA', 'MATRICULA', 'NOMBRE', 'AREA', 'CODIGO', 'CLAVE', 'ESTATUS', 'HORA_LLEGADA', 'OBSERVACIONES',
            'CAPTURADO_POR', 'AREA_CAPTURA', 'GUARDADO'], PlantillaAsistencia::ENCABEZADOS);
        $this->assertSame(PlantillaAsistencia::ENCABEZADOS, $hojas['Capturas'][0]);
        $this->assertCount(PlantillaAsistencia::FILAS + 1, $hojas['Capturas']);
        $this->assertStringStartsWith('=IF($B2=""', $hojas['Capturas'][1][2], 'NOMBRE sale de la matrícula.');
        $listas = array_slice($hojas['Listas'], 1);
        $this->assertContains(['SYN-900', 'PERSONA SINTETICA', 'AREA SINTETICA A'], array_map(fn ($f) => array_slice($f, 0, 3), $listas),
            'La lista trae a las personas de sus áreas, con nombre y área.');
        $this->assertContains(['A', 1, 'Asistió'], array_map(fn ($f) => array_slice($f, 4, 3), $listas));
        $this->assertContains('AREA SINTETICA A', array_column($listas, 8));

        $csv = $this->actingAs($rh)->get('/asistencia/importar/plantilla?formato=csv')->assertOk()->assertDownload('plantilla-asistencia.csv');
        $this->assertStringContainsString('hora_salida', $csv->streamedContent());

        // Llenada como la deja Excel: CODIGO/NOMBRE/AREA/ESTATUS con su resultado, y una columna HORA_SALIDA agregada al final.
        $archivo = $this->xlsx([[...PlantillaAsistencia::ENCABEZADOS, 'HORA_SALIDA'],
            ['17/12/2026', 'SYN-900', 'PERSONA SINTETICA', 'AREA SINTETICA A', '10', 'R', 'Retardo', '09:20', 'Prueba', '', '', '', '15:30']]);
        $this->actingAs($rh)->post('/asistencia/importar', ['archivo' => $archivo])->assertSessionHas('estado');
        $this->assertStringNotContainsString('no se usan', (string) session('estado'), 'NOMBRE, AREA, ESTATUS… no se reportan como columnas ignoradas.');
        $lote = LoteAsistencia::firstOrFail();
        $this->assertSame('validado', $lote->estatus);
        $this->actingAs($rh)->post(route('asistencia.importar.aplicar', $lote))->assertSessionHas('estado');
        $r = AsistenciaDiaria::with('codigo')->where('empleado_id', Empleado::where('matricula', 'SYN-900')->value('id'))->firstOrFail();
        $this->assertSame(['R', '09:20', '15:30'], [$r->codigo->clave, substr($r->hora_llegada, 0, 5), substr($r->hora_salida, 0, 5)]);
    }

    /** Dos áreas y dos personas sintéticas. */
    private function muestra(): array
    {
        $a = $this->area('A');
        $b = $this->area('B');
        $this->persona('SYN-900', $a);
        $this->persona('SYN-901', $b);

        return [$a, $b];
    }

    private function horarioGeneral(): Horario
    {
        return Horario::create(['nombre' => 'GENERAL SINTETICO', 'entrada' => '09:00', 'salida' => '16:00', 'descanso' => 'S,D',
            'tolerancia_min' => 10, 'limite_falta_min' => 30, 'tolerancia_salida_min' => 5, 'vigente_desde' => '2026-01-01']);
    }

    /** Un XLSX de prueba (hoja «Capturas») escrito con OpenSpout. */
    private function xlsx(array $renglones): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $escritor = new Writer();
        $escritor->openToFile($ruta);
        $escritor->getCurrentSheet()->setName('Capturas');
        foreach ($renglones as $valores) {
            $escritor->addRow(Row::fromValues($valores));
        }
        $escritor->close();

        return new UploadedFile($ruta, 'plantilla-llena.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
