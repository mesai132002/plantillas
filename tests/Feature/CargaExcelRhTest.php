<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\LoteAsistenciaFila;
use App\Domains\Asistencia\Services\ImportadorAsistencia;
use App\Domains\Asistencia\Services\LectorArchivoAsistencia;
use App\Domains\Asistencia\Services\ResolutorHorario;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Puesto;
use App\Domains\Personal\Models\Adscripcion;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Models\LotePlantillaFila;
use App\Domains\Personal\Services\Adscripciones;
use App\Domains\Personal\Services\CargaCapturasRh;
use App\Domains\Personal\Services\CargaPlantillaRh;
use App\Domains\Personal\Services\LibroExcelRh;
use App\Domains\Seguridad\Models\Rol;
use App\Models\User;
use Database\Seeders\CatalogosSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\LibroRhSintetico;
use Tests\TestCase;

/**
 * A8 (2026-12-21): cargar el Excel de RH (plantilla, horarios, periodos y capturas) con un libro SINTÉTICO que tiene las mismas
 * hojas y encabezados que el real (SYN-…, «PERSONA SINTETICA»). También: el importador de asistencia lee las columnas de RH.
 */
class CargaExcelRhTest extends TestCase
{
    use LibroRhSintetico;
    use RefreshDatabase;

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-21 10:00:00');
        $this->seed(CatalogosSeeder::class);
        $this->u = User::create(['nombre' => 'ADMIN SINTETICO', 'email' => 'syn.admin@example.test', 'password' => 'sintetica-larga-123', 'activo' => true]);
        $this->u->roles()->attach(Rol::where('clave', 'superadmin')->value('id'));
    }

    public function test_revisa_y_aplica_la_plantilla_con_horarios_periodos_y_capturas_y_se_puede_repetir(): void
    {
        $ruta = $this->libro('Base_datos_asistencia_2026-12-02.xlsx', $this->hojas());
        $libro = app(LibroExcelRh::class)->leer($ruta, basename($ruta));
        $this->assertSame('2026-12-02', $libro['corte']);
        $this->assertSame([], $libro['faltan']);
        $this->assertArrayNotHasKey('SUELDO_BASE', $libro['hojas']['Plantilla_total'][0], 'Las columnas de sueldo no se leen.');

        $carga = app(CargaPlantillaRh::class);
        $rev = $carga->revisar($libro, $this->u, basename($ruta), hash_file('sha256', $ruta), '2026-01-01');
        $this->assertSame([], $rev['errores']);
        $this->assertSame(['alta' => 4, 'cambio' => 0, 'sin_cambio' => 0, 'error' => 0, 'ya_no_viene' => 0], $rev['conteos']['personas']);
        $this->assertSame(['direcciones_nuevas' => 2, 'subdirecciones_nuevas' => 3, 'areas_nuevas' => 3, 'areas_movidas' => 0, 'puestos_nuevos' => 3],
            $rev['conteos']['organizacion']);
        $this->assertSame(['general' => 1, 'area' => 1, 'persona' => 1, 'error' => 0], $rev['conteos']['horarios']);
        $this->assertSame(['nuevos' => 1, 'ya_estan' => 0, 'se_enciman' => 0, 'error' => 0], $rev['conteos']['periodos']);
        $this->assertSame(0, Empleado::count(), 'Revisar no cambia la plantilla.');
        $this->assertSame(4, LotePlantillaFila::where('hoja', 'Plantilla_total')->count());
        $this->assertStringNotContainsString('99999', LotePlantillaFila::pluck('datos')->toJson());

        $r = $carga->aplicar($rev['lote'], $rev['plan'], $this->u);
        $this->assertSame('aplicado', $rev['lote']->fresh()->estatus);
        $this->assertSame(4, $r['cuentas']);
        $this->assertSame(['nuevos' => 3, 'cambiados' => 0, 'iguales' => 0], $r['horarios']);
        $this->assertSame(['registrados' => 1, 'no_registrados' => 0], $r['periodos']);
        $this->assertSame(['revisadas' => 4, 'distintas' => []], $r['comprobacion'], 'El sistema da a cada quien el horario y la capa del Excel.');

        // Organización: Dirección › Subdirección › Área (el área por su nombre de RH, con o sin acentos)
        $dos = Departamento::areaPorNombre('AREA SINTETICA DOS');
        $this->assertSame(['DIRECCION SINTETICA RH', 'SUBDIRECCION SINTETICA'], [$dos->direccion->nombre, $dos->padre->nombre]);
        $this->assertSame(Departamento::SUBDIRECCION, $dos->padre->nivel);
        $this->assertSame('(Sin subdirección)', Departamento::areaPorNombre('area sintetica uno')->padre->nombre);
        $this->assertSame('CHOFER SINTETICO', Puesto::where('nombre', 'CHOFER SINTETICO')->value('categoria'));

        // Personas, adscripción y cuenta (sin contraseña ni rol: no entra hasta la temporal)
        $r02 = Empleado::where('matricula', 'SYN-R02')->firstOrFail();
        $a = Adscripcion::where('empleado_id', $r02->id)->whereNull('fecha_fin')->firstOrFail();
        $this->assertSame([$dos->id, 'plantilla_rh', '2026-01-01', 'LISTA_RAYA'], [$a->departamento_id, $a->fuente, $a->fecha_inicio->toDateString(), $a->tipoNomina->clave]);
        $this->assertSame('Sí', Adscripcion::whereHas('empleado', fn ($q) => $q->where('matricula', 'SYN-R04'))->value('asistencia_aplicada'));
        $cuenta = User::where('matricula', 'SYN-R02')->firstOrFail();
        $this->assertSame([$r02->id, null, 0], [$cuenta->empleado_id, $cuenta->password, $cuenta->roles()->count()]);

        // Horarios por capas
        $r03 = Empleado::where('matricula', 'SYN-R03')->value('id');
        $h = app(ResolutorHorario::class)->para($r03, '2026-12-02');
        $this->assertSame(['persona', '07:00', 'D'], [$h['capa'], substr($h['horario']->entrada, 0, 5), $h['horario']->descanso]);

        // Periodo: autorizado (lo cargó un superadmin) y sus días con su letra, por validar
        $vac = Incidencia::where('empleado_id', Empleado::where('matricula', 'SYN-R01')->value('id'))->firstOrFail();
        $this->assertSame(['autorizado', 'Periodos'], [$vac->estado(), $vac->datos_origen['hoja']]);
        $this->assertSame(['V', 'V', 'V'], AsistenciaDiaria::with('codigo')->where('empleado_id', $vac->empleado_id)->orderBy('fecha')->get()->map(fn ($d) => $d->codigo->clave)->all());

        // Capturas: dos lotes (RH y área); se apartan las que tumbarían el lote
        $c = app(CargaCapturasRh::class)->cargar($libro['hojas']['Capturas'], $this->u, basename($ruta), hash_file('sha256', $ruta));
        $this->assertSame(['la matrícula no existe (no viene en la plantilla)' => 1, 'CODIGO y CLAVE no coinciden' => 1], $c['apartadas']);
        $this->assertSame([['area', '2026-12', 'aplicado', 1], ['rh', '2026-12', 'aplicado', 2]],   // un lote por mes y por quién capturó
            array_map(fn ($l) => [$l['fuente'], $l['mes'], $l['estatus'], $l['aplicadas']], $c['lotes']));
        $ret = AsistenciaDiaria::with('codigo')->where('empleado_id', $r02->id)->where('fecha', '2026-12-01')->firstOrFail();
        $this->assertSame(['R', '09:20', 'rh', 'capturado', $dos->id], [$ret->codigo->clave, substr($ret->hora_llegada, 0, 5), $ret->fuente, $ret->estatus_validacion, $ret->departamento_id]);
        $deArea = AsistenciaDiaria::where('empleado_id', $r03)->where('fecha', '2026-12-02')->firstOrFail();
        $this->assertSame(['area', $dos->id], [$deArea->fuente, $deArea->departamento_id]);

        // Otra vez el mismo archivo: nada cambia y las capturas no entran dos veces
        $otra = $carga->revisar($libro, $this->u, basename($ruta), hash_file('sha256', $ruta), '2026-01-01');
        $this->assertSame(['alta' => 0, 'cambio' => 0, 'sin_cambio' => 4, 'error' => 0, 'ya_no_viene' => 0], $otra['conteos']['personas']);
        $this->assertSame(['nuevos' => 0, 'ya_estan' => 1, 'se_enciman' => 0, 'error' => 0], $otra['conteos']['periodos']);
        $r2 = app(CargaPlantillaRh::class)->aplicar($otra['lote'], $otra['plan'], $this->u);
        $this->assertSame([0, ['nuevos' => 0, 'cambiados' => 0, 'iguales' => 3]], [$r2['cuentas'], $r2['horarios']]);
        $c2 = app(CargaCapturasRh::class)->cargar($libro['hojas']['Capturas'], $this->u, basename($ruta), hash_file('sha256', $ruta));
        $this->assertSame([3, []], [$c2['ya_cargadas'], $c2['lotes']], 'Las ya cargadas ni pasan por el importador.');
        $this->assertSame(4, Empleado::count());
        $this->assertSame(6, AsistenciaDiaria::count());   // 3 de vacaciones + 3 capturas
    }

    public function test_una_plantilla_nueva_cambia_adscripciones_desde_el_corte_y_quien_ya_no_viene_solo_es_aviso(): void
    {
        $carga = app(CargaPlantillaRh::class);
        $primera = $this->libro('Base_datos_asistencia_2026-12-02.xlsx', $this->hojas());
        $libro = app(LibroExcelRh::class)->leer($primera, basename($primera));
        $rev = $carga->revisar($libro, $this->u, basename($primera), hash_file('sha256', $primera), '2026-01-01');
        $carga->aplicar($rev['lote'], $rev['plan'], $this->u);

        $hojas = $this->hojas();
        $hojas['Plantilla_total'][2][5] = 'AREA SINTETICA TRES';            // SYN-R02 se cambia de área (y de dirección)
        $hojas['Plantilla_total'][2][3] = 'OTRA DIRECCION SINTETICA';
        $hojas['Plantilla_total'][2][4] = '(Sin subdirección)';
        unset($hojas['Plantilla_total'][4]);                                  // SYN-R04 ya no viene
        $hojas['Plantilla_total'][] = ['SYN-R05', 'PERSONA SINTETICA CINCO', 'Confianza', 'OTRA DIRECCION SINTETICA', '', 'AREA SINTETICA TRES',
            'POLICIA SINTETICO', 'POLICIA SINTETICO', '', '', '', '09:00', '16:00', 'S, D', 'general', '', '', ''];
        $hojas['Periodos'] = [$hojas['Periodos'][0]];
        $hojas['Capturas'] = [$hojas['Capturas'][0]];
        $segunda = $this->libro('Base_datos_asistencia_2026-12-15.xlsx', $hojas);
        $libro2 = app(LibroExcelRh::class)->leer($segunda, basename($segunda));
        $rev2 = app(CargaPlantillaRh::class)->revisar($libro2, $this->u, basename($segunda), hash_file('sha256', $segunda), $libro2['corte']);
        $this->assertSame(['alta' => 1, 'cambio' => 1, 'sin_cambio' => 2, 'error' => 0, 'ya_no_viene' => 1], $rev2['conteos']['personas']);
        $this->assertSame(['área'], $rev2['plan']['personas']['SYN-R02']['cambios']);
        // assertEquals: jsonb guarda las llaves en su propio orden.
        $this->assertEquals(['matricula' => 'SYN-R04', 'nombre' => 'PERSONA SINTETICA CUATRO'],
            LotePlantillaFila::where('lote_id', $rev2['lote']->id)->where('accion', 'ya_no_viene')->firstOrFail()->datos);
        app(CargaPlantillaRh::class)->aplicar($rev2['lote'], $rev2['plan'], $this->u);

        $r02 = Empleado::where('matricula', 'SYN-R02')->value('id');
        $historia = Adscripcion::where('empleado_id', $r02)->orderBy('fecha_inicio')->get();
        $this->assertSame([['2026-01-01', '2026-12-14'], ['2026-12-15', null]],
            $historia->map(fn ($a) => [$a->fecha_inicio->toDateString(), $a->fecha_fin?->toDateString()])->all());
        $tres = Departamento::areaPorNombre('AREA SINTETICA TRES')->id;
        $ads = app(Adscripciones::class);
        $this->assertSame([Departamento::areaPorNombre('AREA SINTETICA DOS')->id, $tres], [$ads->areaEn($r02, '2026-12-14'), $ads->areaEn($r02, '2026-12-15')]);
        $r04 = Empleado::where('matricula', 'SYN-R04')->firstOrFail();
        $this->assertSame('activo', $r04->estatus, 'Nadie se da de baja solo.');
        $this->assertNotNull(Adscripcion::where('empleado_id', $r04->id)->whereNull('fecha_fin')->first());
    }

    public function test_un_error_en_la_plantilla_no_deja_aplicar_nada(): void
    {
        $hojas = $this->hojas();
        $hojas['Plantilla_total'][3][0] = 'SYN-R01';           // matrícula repetida
        $hojas['Plantilla_total'][4][2] = 'Honorarios';        // NOMINA desconocida
        $ruta = $this->libro('Base_datos_asistencia_2026-12-02.xlsx', $hojas);
        $libro = app(LibroExcelRh::class)->leer($ruta, basename($ruta));
        $carga = app(CargaPlantillaRh::class);
        $rev = $carga->revisar($libro, $this->u, basename($ruta), hash_file('sha256', $ruta), '2026-01-01');

        $this->assertCount(3, $rev['errores'], 'Las 2 filas y el horario de SYN-R03, que ya no viene en la plantilla.');
        $this->assertStringContainsString('ya viene en la fila 2', $rev['errores'][0]);
        $this->assertStringContainsString('NOMINA desconocida', $rev['errores'][1]);
        $this->assertStringStartsWith('Horarios, fila 4:', $rev['errores'][2]);
        try {
            $carga->aplicar($rev['lote'], $rev['plan'], $this->u);
            $this->fail('Con errores no se aplica.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('No se aplicó nada', $e->getMessage());
        }
        $this->assertSame([0, 0], [Empleado::count(), Departamento::count()]);
    }

    public function test_dos_periodos_encimados_de_la_misma_persona_solo_se_avisan_y_se_registra_el_primero(): void
    {
        $hojas = $this->hojas();
        $hojas['Periodos'][] = ['SYN-R01', 'PERSONA SINTETICA UNO', 'ÁREA SINTÉTICA UNO', 'Incapacidad', '15/12/2026', '15/12/2026', '', 'Recursos Humanos'];
        $ruta = $this->libro('Base_datos_asistencia_2026-12-02.xlsx', $hojas);
        $libro = app(LibroExcelRh::class)->leer($ruta, basename($ruta));
        $carga = app(CargaPlantillaRh::class);
        $rev = $carga->revisar($libro, $this->u, basename($ruta), hash_file('sha256', $ruta), '2026-01-01');

        $this->assertSame([], $rev['errores'], 'No es error: no detiene la carga.');
        $this->assertSame(['nuevos' => 1, 'ya_estan' => 0, 'se_enciman' => 1, 'error' => 0], $rev['conteos']['periodos']);
        $this->assertSame(['Periodos, fila 3 (SYN-R01): se encima con la fila 2 de la misma persona; no se registra (RH dice cuál vale).'], $rev['avisos']);
        $r = $carga->aplicar($rev['lote'], $rev['plan'], $this->u);
        $this->assertSame(['registrados' => 1, 'no_registrados' => 0], $r['periodos']);
        $this->assertSame(['VACACIONES'], Incidencia::with('tipo')->get()->map(fn ($i) => $i->tipo->clave)->all());
    }

    public function test_el_comando_carga_todo_y_las_capturas_quedan_por_validar(): void
    {
        $ruta = $this->libro('Base_datos_asistencia_2026-12-02.xlsx', $this->hojas());

        $this->artisan('plantillas:cargar-excel-rh', ['archivo' => $ruta, '--revisar' => true])
            ->expectsOutputToContain('Sin errores')->assertExitCode(0);
        $this->assertSame(0, Empleado::count());

        $this->artisan('plantillas:cargar-excel-rh', ['archivo' => $ruta, '--aplicar' => true])
            ->expectsOutputToContain('valen desde 2026-01-01')
            ->expectsConfirmation('¿Aplicar la plantilla en «plantillas_test» y cargar 5 capturas (por validar)?', 'yes')
            ->expectsOutputToContain('el sistema les da el mismo horario y capa que el Excel')
            ->expectsOutputToContain('Capturas cargadas: quedan POR VALIDAR')
            ->assertExitCode(0);
        $this->assertSame(4, Empleado::count());
        $this->assertSame(0, AsistenciaDiaria::where('estatus_validacion', '!=', 'capturado')->count());
    }

    public function test_el_importador_lee_las_columnas_de_rh_codigo_clave_y_area_de_captura(): void
    {
        $a = $this->area('A');
        $this->persona('SYN-800', $a);
        $csv = tempnam(sys_get_temp_dir(), 'rh').'.csv';
        file_put_contents($csv, "FECHA;MATRICULA;NOMBRE;CODIGO;CLAVE;AREA_CAPTURA\n01/12/2026;SYN-800;PERSONA SINTETICA;1;A;area sintetica a\n02/12/2026;SYN-800;PERSONA SINTETICA;2;A;\n");
        $leido = app(LectorArchivoAsistencia::class)->leer($csv, 'csv');
        $this->assertSame(['fecha', 'matricula', 'codigo', 'letra', 'area_captura'], $leido['columnas']);
        $this->assertSame([], $leido['ignoradas'], 'NOMBRE solo informa: no se guarda y no se avisa (2026-12-21).');
        $this->assertArrayNotHasKey('nombre', $leido['filas'][0]);

        $lote = app(ImportadorAsistencia::class)->revisar($leido['filas'], 'area', $this->u);
        $filas = LoteAsistenciaFila::where('lote_id', $lote->id)->orderBy('numero_fila')->get();
        $this->assertSame(['valida', 'error'], $filas->pluck('estatus')->all());
        $this->assertSame(['El código 2 es «F», pero la clave dice «A».'], $filas[1]->errores);

        // Solo CLAVE (sin CODIGO) también sirve
        file_put_contents($csv, "FECHA;MATRICULA;CLAVE\n03/12/2026;SYN-800;r\n");
        $solo = app(LectorArchivoAsistencia::class)->leer($csv, 'csv');
        $this->assertSame(['R', 'R'], [$solo['filas'][0]['codigo'], $solo['filas'][0]['letra']]);
    }
}
