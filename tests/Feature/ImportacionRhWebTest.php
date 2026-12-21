<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\LotePlantilla;
use App\Domains\Seguridad\Models\Rol;
use App\Models\User;
use App\Services\SubidaPorPartes;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\LibroRhSintetico;
use Tests\TestCase;

/**
 * A8b (2026-12-21): el Excel de RH desde /asistencia/importar: «actualizar el personal» y «actualizar las asistencias», el archivo
 * en pedazos (PHP deja subir 2 MB) y que solo RH lo vea. Libro sintético (SYN-…).
 */
class ImportacionRhWebTest extends TestCase
{
    use LibroRhSintetico;
    use RefreshDatabase;

    private User $rh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-21 10:00:00');
        $this->seed(CatalogosSeeder::class);
        $this->rh = User::create(['nombre' => 'RH SINTETICO', 'email' => 'syn.rh@example.test', 'password' => 'sintetica-larga-123', 'activo' => true]);
        $this->rh->roles()->attach(Rol::where('clave', 'rh')->value('id'));
    }

    protected function tearDown(): void
    {
        // Los archivos que dejó la prueba en storage/app/privado (la base se deshace sola; los archivos no).
        foreach (glob(SubidaPorPartes::carpeta()."/{$this->rh->id}-*") ?: [] as $f) {
            @unlink($f);
        }
        foreach (LotePlantilla::pluck('id') as $id) {
            @unlink(storage_path("app/privado/excel-rh/lote-{$id}.xlsx"));
        }
        parent::tearDown();
    }

    public function test_rh_actualiza_el_personal_revisa_aplica_y_ve_lo_que_paso(): void
    {
        $this->actingAs($this->rh)->get('/asistencia/importar')->assertOk()
            ->assertSee('Excel de RH: actualizar el personal')->assertSee('Excel de RH: actualizar las asistencias');

        $r = $this->actingAs($this->rh)->post('/asistencia/importar/rh/personal', ['archivo' => $this->subible()]);
        $lote = LotePlantilla::latest('id')->firstOrFail();
        $r->assertRedirect(route('asistencia.importar.rh.personal', $lote))->assertSessionHas('estado');
        $this->assertSame([0, 'revisado'], [Empleado::count(), $lote->estatus], 'Revisar no cambia nada.');

        $this->actingAs($this->rh)->get(route('asistencia.importar.rh.personal', $lote))->assertOk()
            ->assertSee('Qué va a pasar')->assertSee('Personas nuevas')->assertSee('Aplicar al personal');

        $this->actingAs($this->rh)->post(route('asistencia.importar.rh.personal.aplicar', $lote))
            ->assertRedirect(route('asistencia.importar.rh.personal', $lote))->assertSessionHas('estado');
        $this->assertSame([4, 'aplicado'], [Empleado::count(), $lote->fresh()->estatus]);
        $this->assertSame(0, AsistenciaDiaria::where('fuente', '!=', 'rh')->count(), 'El personal no carga capturas (solo los días del periodo).');
        $this->actingAs($this->rh)->get(route('asistencia.importar.rh.personal', $lote))->assertOk()
            ->assertSee('Aplicado')->assertSee('el mismo horario y capa que el Excel')->assertDontSee('Aplicar al personal');
        $this->assertFileDoesNotExist(storage_path("app/privado/excel-rh/lote-{$lote->id}.xlsx"), 'El Excel no se queda guardado.');
    }

    public function test_el_archivo_llega_en_pedazos_y_se_vuelve_a_juntar(): void
    {
        $ruta = $this->libro('Base_datos_asistencia_2026-12-02.xlsx', $this->hojas());
        $bytes = file_get_contents($ruta);
        $id = str_repeat('ab', 16);
        $mitad = intdiv(strlen($bytes), 2);
        foreach ([substr($bytes, 0, $mitad), substr($bytes, $mitad)] as $i => $pedazo) {
            $this->actingAs($this->rh)->call('POST', '/asistencia/importar/rh/partes', [], [], [], [
                'HTTP_X_SUBIDA' => $id, 'HTTP_X_PARTE' => (string) $i, 'HTTP_X_PARTES' => '2', 'HTTP_X_NOMBRE' => rawurlencode(basename($ruta)),
                'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json',
            ], $pedazo)->assertOk()->assertJson(['ok' => true, 'completo' => $i === 1]);
        }
        $this->assertSame($bytes, file_get_contents(SubidaPorPartes::carpeta()."/{$this->rh->id}-{$id}.xlsx"));

        $this->actingAs($this->rh)->post('/asistencia/importar/rh/personal', ['subida' => $id])->assertSessionHas('estado');
        $this->assertSame('Base_datos_asistencia_2026-12-02.xlsx', LotePlantilla::latest('id')->value('nombre_archivo'));

        // Pedazos fuera de orden o que no son un Excel: no.
        $this->actingAs($this->rh)->call('POST', '/asistencia/importar/rh/partes', [], [], [], [
            'HTTP_X_SUBIDA' => str_repeat('cd', 16), 'HTTP_X_PARTE' => '1', 'HTTP_X_PARTES' => '2', 'HTTP_ACCEPT' => 'application/json',
        ], 'xx')->assertStatus(422)->assertJson(['ok' => false]);
        $this->actingAs($this->rh)->call('POST', '/asistencia/importar/rh/partes', [], [], [], [
            'HTTP_X_SUBIDA' => str_repeat('ef', 16), 'HTTP_X_PARTE' => '0', 'HTTP_X_PARTES' => '1', 'HTTP_ACCEPT' => 'application/json',
        ], 'no es un excel')->assertStatus(422)->assertJsonFragment(['error' => 'El archivo no es un Excel (.xlsx).']);
    }

    public function test_rh_actualiza_las_asistencias_y_un_excel_actualizado_solo_carga_lo_nuevo(): void
    {
        $this->cargarPersonal();

        $url = $this->actingAs($this->rh)->post('/asistencia/importar/rh/asistencias', ['archivo' => $this->subible()])
            ->assertRedirect()->headers->get('Location');
        $this->assertMatchesRegularExpression('#/asistencia/importar/rh/asistencias/[a-f0-9]{32}$#', $url);
        $this->actingAs($this->rh)->get($url)->assertOk()->assertSee('Qué se va a cargar')->assertSee('Cargar 3 capturas nuevas')
            ->assertSee('la matrícula no existe');
        $this->assertSame(0, AsistenciaDiaria::whereNotNull('lote_id')->count(), 'Revisar no carga nada.');

        $this->actingAs($this->rh)->post("{$url}/aplicar")->assertRedirect($url)->assertSessionHas('estado');
        $this->assertSame(3, AsistenciaDiaria::whereNotNull('lote_id')->count());
        $this->actingAs($this->rh)->get($url)->assertOk()->assertSee('Cargado')->assertSee('Ver en la asistencia');

        // El mismo Excel otra vez (o uno actualizado): lo que ya está no se repite.
        $hojas = $this->hojas();
        $hojas['Capturas'][] = ['04/12/2026', 'SYN-R01', 'PERSONA SINTETICA UNO', 'ÁREA SINTÉTICA UNO', '8', 'D', 'Descanso', '', '', 'Recursos Humanos', '', '04/12, 09:00 a.m.'];
        $this->followingRedirects()->actingAs($this->rh)->post('/asistencia/importar/rh/asistencias', ['archivo' => $this->subible($hojas)])
            ->assertOk()->assertSee('Cargar 1 captura nueva')->assertSee('3 ya estaban en el sistema');
    }

    public function test_solo_rh_ve_y_usa_el_excel_de_rh(): void
    {
        $a = $this->area('A');
        $jefe = $this->usuarioCon(['asistencia.ver', 'asistencia.importar', 'asistencia.capturar'], [$a]);

        $this->actingAs($jefe)->get('/asistencia/importar')->assertOk()->assertDontSee('Excel de RH: actualizar');
        $this->actingAs($jefe)->post('/asistencia/importar/rh/personal', ['archivo' => $this->subible()])->assertForbidden();
        $this->actingAs($jefe)->post('/asistencia/importar/rh/asistencias', ['archivo' => $this->subible()])->assertForbidden();
        $this->actingAs($jefe)->call('POST', '/asistencia/importar/rh/partes', [], [], [], ['HTTP_ACCEPT' => 'application/json'], 'x')->assertForbidden();
        $this->assertSame(0, LotePlantilla::count());
    }

    // ─────────────── ayudas ───────────────

    private function subible(?array $hojas = null): UploadedFile
    {
        $ruta = $this->libro('Base_datos_asistencia_2026-12-02.xlsx', $hojas ?? $this->hojas());

        return new UploadedFile($ruta, basename($ruta), 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function cargarPersonal(): void
    {
        $this->actingAs($this->rh)->post('/asistencia/importar/rh/personal', ['archivo' => $this->subible()]);
        $this->actingAs($this->rh)->post(route('asistencia.importar.rh.personal.aplicar', LotePlantilla::latest('id')->firstOrFail()));
        $this->assertSame(4, Empleado::count());
    }
}
