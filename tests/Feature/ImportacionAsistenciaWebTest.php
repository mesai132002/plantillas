<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\AsistenciaHistorial;
use App\Domains\Asistencia\Models\CierreAsistencia;
use App\Domains\Asistencia\Models\LoteAsistencia;
use App\Domains\Asistencia\Services\RegistroAsistencia;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Seguridad\Models\EventoBitacora;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

/**
 * Importar asistencia desde un archivo en /asistencia/importar (2026-12-16, A3d): subir → revisar → aplicar todo o nada.
 * Datos 100 % sintéticos. Áreas A y B; SYN-800 y SYN-801 en A, SYN-810 en B.
 */
class ImportacionAsistenciaWebTest extends TestCase
{
    use RefreshDatabase;

    private const RH = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar', 'asistencia.importar', 'asistencia.todas_las_areas'];

    private const JEFE = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar', 'asistencia.importar'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
    }

    public function test_csv_de_excel_se_revisa_sin_aplicar_y_luego_se_aplica_todo(): void
    {
        [$a] = $this->muestra();
        $rh = $this->usuarioCon(self::RH);
        // Como lo guarda Excel en español: BOM, punto y coma, encabezados con acentos y DD/MM/AAAA; «Nombre» no se usa ni se guarda.
        $csv = "\xEF\xBB\xBFNúmero de empleado;Fecha;Código;Hora;Nombre\r\n"
            ."SYN-800;17/12/2026;a;;PERSONA SINTETICA\r\n"
            ."SYN-801;17/12/2026;R;9:20;PERSONA SINTETICA\r\n";
        $archivo = UploadedFile::fake()->createWithContent('asistencia.csv', $csv);

        $respuesta = $this->actingAs($rh)->post('/asistencia/importar', ['archivo' => $archivo]);
        $lote = LoteAsistencia::firstOrFail();
        $respuesta->assertRedirect(route('asistencia.importar.lote', $lote))->assertSessionHas('estado');
        $this->assertSame(['validado', 'rh', 2], [$lote->estatus, $lote->fuente, $lote->filas_total]);
        $this->assertSame(0, AsistenciaDiaria::count(), 'Revisar no registra nada.');
        $fila = $lote->filas()->orderBy('numero_fila')->first();
        $this->assertSame(2, $fila->numero_fila, 'El número de fila es el renglón del archivo.');
        $this->assertEquals(['matricula' => 'SYN-800', 'fecha' => '2026-12-17', 'codigo' => 'A', 'hora_llegada' => ''], $fila->datos,
            'Solo se guardan las columnas reconocidas, ya normalizadas (PostgreSQL reordena las llaves: se compara sin orden).');

        $this->actingAs($rh)->get(route('asistencia.importar.lote', $lote))->assertOk()
            ->assertSee('Qué pasará al aplicar')->assertSee('Nuevo')->assertSee('Aplicar las 2 filas')->assertDontSee('PERSONA SINTETICA');

        $this->actingAs($rh)->post(route('asistencia.importar.aplicar', $lote))
            ->assertRedirect(route('asistencia.importar.lote', $lote))->assertSessionHas('estado');
        $this->assertSame('aplicado', $lote->fresh()->estatus);
        $r = AsistenciaDiaria::with('codigo')->where('empleado_id', Empleado::where('matricula', 'SYN-801')->value('id'))->firstOrFail();
        $this->assertSame(['R', 'rh', 'capturado', '09:20', $a->id], [$r->codigo->clave, $r->fuente, $r->estatus_validacion,
            substr($r->hora_llegada, 0, 5), $r->departamento_id]);
        $this->assertTrue(EventoBitacora::where('accion', 'asistencia.lote_aplicado')->exists());

        // El mismo archivo no entra dos veces.
        $this->actingAs($rh)->from('/asistencia/importar')
            ->post('/asistencia/importar', ['archivo' => UploadedFile::fake()->createWithContent('otra-vez.csv', $csv)])
            ->assertRedirect('/asistencia/importar')->assertSessionHas('aviso');
        $this->assertSame(1, LoteAsistencia::count());
    }

    public function test_un_archivo_mas_pesado_de_lo_que_deja_php_regresa_a_la_pagina_y_explica(): void
    {
        $rh = $this->usuarioCon(self::RH);
        $jefe = $this->usuarioCon(self::JEFE);
        $grande = ['CONTENT_LENGTH' => (string) (500 * 1024 * 1024)];   // más que post_max_size: no llega al controlador

        $this->actingAs($rh)->call('POST', '/asistencia/importar', [], [], [], $grande)->assertRedirect(route('asistencia.importar', ['muy_grande' => 1]));
        $this->actingAs($rh)->get('/asistencia/importar?muy_grande=1')->assertOk()->assertSee('El archivo pesa demasiado')
            ->assertSee('Si es el Excel completo de RH');
        $this->actingAs($jefe)->get('/asistencia/importar?muy_grande=1')->assertOk()->assertSee('El archivo pesa demasiado')
            ->assertDontSee('Excel completo de RH');
        $this->actingAs($rh)->call('POST', '/asistencia/importar', [], [], [], $grande + ['HTTP_ACCEPT' => 'application/json'])->assertStatus(413);
    }

    public function test_si_falta_una_columna_obligatoria_dice_cual_y_no_guarda_nada(): void
    {
        $this->muestra();
        $rh = $this->usuarioCon(self::RH);
        $archivo = UploadedFile::fake()->createWithContent('sin-codigo.csv', "matricula,fecha\nSYN-800,2026-12-17\n");

        $this->actingAs($rh)->from('/asistencia/importar')->post('/asistencia/importar', ['archivo' => $archivo])
            ->assertRedirect('/asistencia/importar')->assertSessionHasErrors(['archivo' => 'Al archivo le falta la columna codigo. La primera fila debe tener los encabezados; descarga la plantilla para ver el formato.']);
        $this->assertSame(0, LoteAsistencia::count());

        $this->actingAs($rh)->get('/asistencia/importar/plantilla')->assertOk()
            ->assertDownload('plantilla-asistencia.xlsx');   // 2026-12-16 (A3f): Excel con listas; el CSV simple con ?formato=csv
    }

    public function test_xlsx_con_filas_malas_no_aplica_nada_y_dice_cuales_y_por_que(): void
    {
        [$a] = $this->muestra();
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $malo = $this->xlsx([
            ['matricula', 'fecha', 'codigo'],
            ['SYN-800', '17/12/2026', 1],
            ['SYN-999', '17/12/2026', 'A'],
            ['SYN-810', '17/12/2026', 'A'],     // es del área B: el jefe solo atiende A
            ['SYN-801', '2026-13-01', 'Z'],
        ]);

        $this->actingAs($jefe)->post('/asistencia/importar', ['archivo' => $malo])->assertSessionHas('aviso');
        $lote = LoteAsistencia::firstOrFail();
        $this->assertSame(['rechazado', 'area', 3], [$lote->estatus, $lote->fuente, $lote->filas_con_error]);
        $this->actingAs($jefe)->get(route('asistencia.importar.lote', $lote))->assertOk()
            ->assertSee('No se aplicó nada.')->assertSee('No existe la matrícula SYN-999.')
            ->assertSee('Esa persona o área no está entre tus áreas autorizadas.')->assertSee('Código desconocido')
            ->assertSee('Subir el archivo corregido')->assertDontSee('Qué pasará al aplicar');
        $this->actingAs($jefe)->post(route('asistencia.importar.aplicar', $lote))->assertSessionHas('aviso');
        $this->assertSame(0, AsistenciaDiaria::count());

        // El mismo archivo rechazado se puede volver a subir (por ejemplo, después de dar de alta a la persona que faltaba).
        $this->actingAs($jefe)->post('/asistencia/importar', ['archivo' => $malo]);
        $this->assertSame(2, LoteAsistencia::count());

        $bueno = $this->xlsx([['Numero de empleado', 'Fecha', 'Codigo'], ['SYN-800', '17/12/2026', 1]]);
        $this->actingAs($jefe)->post('/asistencia/importar', ['archivo' => $bueno]);
        $nuevo = LoteAsistencia::orderByDesc('id')->firstOrFail();
        $this->assertSame('validado', $nuevo->estatus);
        $this->actingAs($jefe)->post(route('asistencia.importar.aplicar', $nuevo))->assertSessionHas('estado');
        $this->assertSame('A', AsistenciaDiaria::with('codigo')->firstOrFail()->codigo->clave, 'El código 1 es «A».');
    }

    public function test_cambiar_dias_validados_pide_motivo_lo_igual_no_se_toca_y_un_dia_cerrado_no_entra(): void
    {
        [$a] = $this->muestra();
        $rh = $this->usuarioCon(self::RH);
        $registro = app(RegistroAsistencia::class);
        $poner = fn (string $numero, string $fecha, string $codigo) => $registro->guardar(
            Empleado::where('matricula', $numero)->firstOrFail(), $fecha, ['codigo' => $codigo, 'fuente' => 'rh', 'departamento_id' => $a->id], $rh)['registro'];
        $registro->validar($poner('SYN-800', '2026-12-17', 'A'), $rh);
        $poner('SYN-801', '2026-12-17', 'A');

        $csv = "matricula,fecha,codigo,observaciones\nSYN-800,2026-12-17,I,Folio 77\nSYN-801,2026-12-17,A,\n";
        $this->actingAs($rh)->post('/asistencia/importar', ['archivo' => UploadedFile::fake()->createWithContent('cambios.csv', $csv)]);
        $lote = LoteAsistencia::firstOrFail();
        $this->actingAs($rh)->get(route('asistencia.importar.lote', $lote))->assertOk()
            ->assertSee('Cambia un día validado')->assertSee('Ya está así')->assertSee('Motivo del cambio');

        $this->actingAs($rh)->post(route('asistencia.importar.aplicar', $lote))->assertSessionHasErrors('motivo');
        $this->assertSame('validado', $lote->fresh()->estatus, 'Sin motivo no se aplica nada.');

        $this->actingAs($rh)->post(route('asistencia.importar.aplicar', $lote), ['motivo' => 'Incapacidad que mandó el área'])
            ->assertSessionHas('estado');
        $lote->refresh();
        $this->assertSame([1, 1], [$lote->filas_aplicadas, $lote->filas_duplicadas]);
        $cambiado = AsistenciaDiaria::with('codigo')->where('empleado_id', Empleado::where('matricula', 'SYN-800')->value('id'))->firstOrFail();
        $this->assertSame(['I', 'capturado', 'Folio 77'], [$cambiado->codigo->clave, $cambiado->estatus_validacion, $cambiado->observaciones]);
        $this->assertSame('Incapacidad que mandó el área', AsistenciaHistorial::where('asistencia_diaria_id', $cambiado->id)
            ->where('accion', 'corregido')->value('motivo'));
        $igual = AsistenciaDiaria::where('empleado_id', Empleado::where('matricula', 'SYN-801')->value('id'))->firstOrFail();
        $this->assertSame(1, AsistenciaHistorial::where('asistencia_diaria_id', $igual->id)->count(), 'Lo que ya estaba igual no se toca.');

        // Día cerrado del área: la fila no pasa la revisión.
        CierreAsistencia::create(['departamento_id' => $a->id, 'fecha' => '2026-12-18', 'estatus' => 'cerrado', 'cerrado_por' => $rh->id, 'cerrado_en' => now()]);
        $this->actingAs($rh)->post('/asistencia/importar', ['archivo' => UploadedFile::fake()->createWithContent('cerrado.csv',
            "matricula,fecha,codigo\nSYN-800,2026-12-18,A\n")]);
        $cerrado = LoteAsistencia::orderByDesc('id')->firstOrFail();
        $this->assertSame('rechazado', $cerrado->estatus);
        $this->assertStringContainsString('está cerrado', $cerrado->filas()->firstOrFail()->errores[0]);
    }

    public function test_permisos_lotes_ajenos_y_descartar(): void
    {
        [$a] = $this->muestra();
        $rh = $this->usuarioCon(self::RH);
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $soloVer = $this->usuarioCon(['asistencia.ver', 'asistencia.todas_las_areas']);

        $this->actingAs($soloVer)->get('/asistencia/importar')->assertForbidden();
        $this->actingAs($soloVer)->get('/asistencia')->assertOk()->assertDontSee('Importar archivo');
        $this->actingAs($jefe)->get('/asistencia')->assertOk()->assertSee('Importar archivo');

        $csv = "matricula,fecha,codigo\nSYN-800,2026-12-17,A\n";
        $this->actingAs($rh)->post('/asistencia/importar', ['archivo' => UploadedFile::fake()->createWithContent('rh.csv', $csv)]);
        $lote = LoteAsistencia::firstOrFail();
        $this->actingAs($jefe)->get(route('asistencia.importar.lote', $lote))->assertRedirect('/asistencia/importar')->assertSessionHas('aviso');
        $this->actingAs($jefe)->post(route('asistencia.importar.aplicar', $lote))->assertSessionHas('aviso');
        $this->actingAs($jefe)->get('/asistencia/importar')->assertOk()->assertDontSee('rh.csv');
        $this->actingAs($rh)->get('/asistencia/importar')->assertOk()->assertSee('rh.csv')->assertSee('Listo para aplicar');

        $this->actingAs($rh)->post(route('asistencia.importar.descartar', $lote))->assertRedirect('/asistencia/importar')->assertSessionHas('estado');
        $this->assertSame(['rechazado', null], [$lote->fresh()->estatus, $lote->fresh()->hash_archivo]);
        $this->assertSame(0, AsistenciaDiaria::count());
        $this->actingAs($rh)->post(route('asistencia.importar.aplicar', $lote))->assertSessionHas('aviso');
        $this->assertSame(0, AsistenciaDiaria::count(), 'Un lote descartado ya no se aplica.');
        $this->assertTrue(EventoBitacora::where('accion', 'asistencia.lote_descartado')->exists());

        // Después de descartarlo, el mismo archivo se puede volver a subir.
        $this->actingAs($rh)->post('/asistencia/importar', ['archivo' => UploadedFile::fake()->createWithContent('rh.csv', $csv)]);
        $this->assertSame('validado', LoteAsistencia::orderByDesc('id')->value('estatus'));
    }

    /** Dos áreas y tres personas sintéticas. */
    private function muestra(): array
    {
        $a = $this->area('A');
        $b = $this->area('B');
        $this->persona('SYN-800', $a);
        $this->persona('SYN-801', $a);
        $this->persona('SYN-810', $b);

        return [$a, $b];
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

        return new UploadedFile($ruta, 'asistencia.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }
}
