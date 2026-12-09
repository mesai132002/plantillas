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
    }
}
