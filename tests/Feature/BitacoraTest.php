<?php

namespace Tests\Feature;

use App\Domains\Seguridad\Models\EventoBitacora;
use App\Domains\Seguridad\Services\Bitacora;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Bitácora (2026-12-08): cadena, solo-agregar y depuración con respaldo. */
class BitacoraTest extends TestCase
{
    use RefreshDatabase;

    public function test_cada_evento_firma_al_anterior(): void
    {
        $b = app(Bitacora::class);
        $uno = $b->registrar('prueba.uno', 'prueba', 1, ['x' => 1]);
        $dos = $b->registrar('prueba.dos', 'prueba', 2, ['x' => 2], 'motivo sintetico');

        $this->assertSame($uno->hash_evento, $dos->hash_anterior);
        // Comprobar desde la base: la fecha guardada, llevada a UTC con microsegundos, es la misma que se firmó.
        $guardado = EventoBitacora::findOrFail($dos->id);
        $creado = Carbon::parse($guardado->getRawOriginal('created_at'))->utc()->format('Y-m-d\TH:i:s.u\Z');
        $this->assertSame($guardado->hash_evento, Bitacora::firmar('prueba.dos', 'prueba', '2', 'motivo sintetico', ['x' => 2],
            $guardado->hash_anterior, $creado));
    }

    public function test_la_firma_se_comprueba_desde_la_base_aunque_jsonb_cambie_el_orden_de_las_llaves(): void
    {
        // H12 (2026-12-11): llaves en un orden que jsonb cambia, también por dentro.
        $datos = ['zeta' => 1, 'alfa' => ['beta' => 2, 'a' => 1], 'lista' => [3, 1, 2], 'areas' => [7 => true, 2 => false]];
        $e = app(Bitacora::class)->registrar('prueba.orden', 'prueba', 1, $datos, 'motivo sintetico');

        $leido = EventoBitacora::findOrFail($e->id);
        $this->assertNotSame(array_keys($datos), array_keys($leido->datos), 'jsonb debía cambiar el orden (si no, esta prueba no prueba nada).');
        $this->assertSame('vigente', Bitacora::comprobar($leido));

        $this->artisan('bitacora:verificar')->expectsOutputToContain('La bitácora cuadra.')->assertExitCode(0);
    }

    public function test_un_evento_cambiado_por_debajo_de_la_aplicacion_se_detecta(): void
    {
        $b = app(Bitacora::class);
        $b->registrar('prueba.uno', 'prueba', 1, ['dias' => 1, 'motivo' => 'a']);
        $dos = $b->registrar('prueba.dos', 'prueba', 2, ['dias' => 2]);
        $b->registrar('prueba.tres', 'prueba', 3);

        // Como lo haría alguien con acceso directo a la base: apaga el candado, cambia el dato y lo vuelve a encender.
        DB::statement('ALTER TABLE bitacora_eventos DISABLE TRIGGER bitacora_eventos_solo_agregar');
        DB::table('bitacora_eventos')->where('id', $dos->id)->update(['datos' => json_encode(['dias' => 20])]);
        DB::statement('ALTER TABLE bitacora_eventos ENABLE TRIGGER bitacora_eventos_solo_agregar');

        $r = Bitacora::verificarCadena();
        $this->assertSame([$dos->id], $r['no_coincide']);
        $this->assertSame([], $r['eslabones_rotos']);
        $this->artisan('bitacora:verificar')->assertExitCode(1);
    }

    public function test_los_eventos_firmados_antes_del_cambio_se_comprueban_si_se_puede_y_nunca_salen_como_alterados(): void
    {
        // Así quedaron en la oficial los eventos de antes del 2026-12-11 (p. ej. «usuario.creado» de artisan usuarios:crear).
        $anterior = Bitacora::SIN_ANTERIOR;
        $viejos = [];
        foreach ([['prueba.una_llave', ['x' => 1]], ['prueba.varias_llaves', ['via' => 'artisan', 'email' => 'syn@example.test', 'rol' => 'superadmin']]] as [$accion, $datos]) {
            $creado = now()->utc()->format('Y-m-d\TH:i:s.u\Z');
            $hash = Bitacora::firmarAnterior($accion, 'prueba', '1', null, $datos, $anterior, $creado);
            $viejos[] = EventoBitacora::create(['accion' => $accion, 'entidad_tipo' => 'prueba', 'entidad_id' => '1', 'datos' => $datos,
                'hash_anterior' => $anterior, 'hash_evento' => $hash, 'created_at' => $creado]);
            $anterior = $hash;
        }
        app(Bitacora::class)->registrar('prueba.nueva', 'prueba', 2, ['b' => 1, 'a' => 2]);

        $r = Bitacora::verificarCadena();
        $this->assertSame(3, $r['total']);
        $this->assertSame(1, $r['anterior']);                       // una llave: jsonb no la reordena, cuadra
        $this->assertSame([$viejos[1]->id], $r['sin_comprobar']);   // varias llaves: ya no se puede comprobar
        $this->assertSame(1, $r['vigente']);
        $this->assertSame([], $r['no_coincide']);
        $this->assertSame([], $r['eslabones_rotos']);
        $this->artisan('bitacora:verificar')->assertExitCode(0);
    }

    public function test_no_se_modifica_ni_se_borra(): void
    {
        app(Bitacora::class)->registrar('prueba.uno', 'prueba', 1);
        foreach ([fn () => DB::table('bitacora_eventos')->update(['accion' => 'otra']), fn () => DB::table('bitacora_eventos')->delete()] as $f) {
            try {
                DB::transaction($f);
                $this->fail('La base debió rechazarlo.');
            } catch (QueryException $e) {
                $this->assertStringContainsString('solo-agregar', $e->getMessage());
            }
        }
    }

    public function test_depurar_respalda_primero_y_deja_constancia(): void
    {
        Carbon::setTestNow('2026-01-10 10:00:00');
        app(Bitacora::class)->registrar('prueba.vieja', 'prueba', 1);
        Carbon::setTestNow('2026-03-10 10:00:00');
        app(Bitacora::class)->registrar('prueba.reciente', 'prueba', 2);
        Carbon::setTestNow();
        $antes = glob(storage_path('app/private/bitacora/*.jsonl')) ?: [];

        $this->artisan('bitacora:depurar', ['--hasta' => '2026-01-31'])
            ->expectsConfirmation('¿Quitar esos eventos de la base? (el respaldo ya está escrito)', 'yes')
            ->assertExitCode(0);

        $this->assertFalse(EventoBitacora::where('accion', 'prueba.vieja')->exists());
        $this->assertTrue(EventoBitacora::where('accion', 'prueba.reciente')->exists());
        $constancia = EventoBitacora::where('accion', 'bitacora.depurada')->firstOrFail();
        $this->assertSame(1, $constancia->datos['eventos']);
        $nuevos = array_diff(glob(storage_path('app/private/bitacora/*.jsonl')) ?: [], $antes);
        $this->assertCount(1, $nuevos);
        $archivo = reset($nuevos);
        $this->assertSame($constancia->datos['sha256'], hash_file('sha256', $archivo));
        $this->assertStringContainsString('prueba.vieja', file_get_contents($archivo));
        @unlink($archivo);

        // Después de depurar la cadena sigue cuadrando: el primer evento que queda apunta al último borrado (constancia).
        $this->artisan('bitacora:verificar')->assertExitCode(0);
    }
}
