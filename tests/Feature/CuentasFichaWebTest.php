<?php

namespace Tests\Feature;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Direccion;
use App\Domains\Personal\Models\Adscripcion;
use App\Domains\Personal\Models\DatoPersonal;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Seguridad\Models\EventoBitacora;
use App\Domains\Seguridad\Models\Rol;
use App\Domains\Seguridad\Services\Cuentas;
use App\Console\Commands\CuentasDemo;
use App\Models\User;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * A7b (2026-12-18): entrar con la matrícula, contraseña temporal (D15), ficha de la persona (D5), filtros de /asistencia por
 * Dirección y tipo de nómina, y las cuentas demo para la prueba en vivo (cuentas:demo). Todo sintético (SYN-…).
 */
class CuentasFichaWebTest extends TestCase
{
    use RefreshDatabase;

    private const RH = ['asistencia.ver', 'asistencia.todas_las_areas', 'personal.ver', 'usuarios.contrasena_temporal'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-18 10:00:00');
        $this->seed(CatalogosSeeder::class);
    }

    /** La contraseña temporal que enseña la página (una sola vez). */
    private function claveDe(string $html): string
    {
        $this->assertSame(1, preg_match('/ui-clave-temporal">([A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4})</', $html, $m), 'La página enseña la contraseña temporal.');

        return $m[1];
    }

    public function test_rh_crea_la_cuenta_del_trabajador_y_con_la_temporal_entra_con_su_matricula_y_debe_cambiarla(): void
    {
        $e = $this->persona('SYN-B01', $this->area('A'));
        $rh = $this->usuarioCon(self::RH);

        $this->actingAs($rh)->get("/personal/{$e->id}")->assertOk()->assertSee('No tiene cuenta')->assertSee('Crear cuenta y contraseña temporal');
        $html = $this->actingAs($rh)->post("/personal/{$e->id}/cuenta")->assertOk()->assertSee('Contraseña temporal')->getContent();
        $clave = $this->claveDe($html);
        $cuenta = User::where('matricula', 'SYN-B01')->firstOrFail();
        $this->assertSame([[], $e->id, true], [$cuenta->roles()->pluck('clave')->all(), $cuenta->empleado_id, $cuenta->debe_cambiar_contrasena]);
        $evento = EventoBitacora::where('accion', 'usuario.contrasena_temporal')->where('entidad_id', (string) $cuenta->id)->firstOrFail();
        $this->assertStringNotContainsString($clave, json_encode($evento->datos), 'La bitácora nunca guarda la contraseña.');
        $this->post('/salir');

        // Entra con su matrícula y la temporal → solo «Mi cuenta» hasta cambiarla.
        $this->post('/entrar', ['email' => 'SYN-B01', 'password' => $clave])->assertRedirect(route('mi-cuenta'));
        $this->assertAuthenticatedAs($cuenta);
        $this->get('/')->assertRedirect(route('mi-cuenta'));
        $this->get('/mi-cuenta')->assertOk()->assertSee('Contraseña temporal:')->assertSee('matrícula SYN-B01');
        $this->put('/mi-cuenta/contrasena', ['actual' => $clave, 'password' => 'mi-clave-sintetica-1', 'password_confirmation' => 'mi-clave-sintetica-1'])
            ->assertRedirect(route('mi-cuenta'));
        $this->assertFalse($cuenta->fresh()->debe_cambiar_contrasena);
        $this->get('/')->assertOk();
    }

    public function test_sin_contrasena_o_con_la_temporal_vencida_no_entra(): void
    {
        $e = $this->persona('SYN-B02', $this->area('A'));
        $rh = $this->usuarioCon(self::RH);
        $cuenta = app(Cuentas::class)->crearDeTrabajador($e, $rh);

        $this->post('/entrar', ['email' => 'SYN-B02', 'password' => 'cualquier-cosa-larga'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $clave = app(Cuentas::class)->contrasenaTemporal($cuenta, $rh);
        $cuenta->forceFill(['contrasena_temporal_en' => now()->subDays(Cuentas::DIAS_TEMPORAL + 1)])->save();
        $this->post('/entrar', ['email' => 'SYN-B02', 'password' => $clave])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringContainsString('venció', session('errors')->first('email'));
    }

    public function test_rh_no_da_temporal_a_una_cuenta_con_roles_y_el_superadmin_si(): void
    {
        $e = $this->persona('SYN-B03', $this->area('A'));
        $jefe = User::create(['nombre' => 'JEFE SINTETICO', 'matricula' => 'SYN-B03', 'password' => 'sintetica-larga-123', 'activo' => true]);
        $jefe->roles()->attach(Rol::where('clave', 'jefe_area')->value('id'));
        $rh = $this->usuarioCon(self::RH);

        $this->actingAs($rh)->get("/personal/{$e->id}")->assertOk()->assertDontSee('Generar contraseña temporal');
        $this->actingAs($rh)->post("/personal/{$e->id}/cuenta")->assertRedirect(route('personal.ficha', $e))->assertSessionHas('aviso');
        $this->assertTrue(Hash::check('sintetica-larga-123', $jefe->fresh()->password), 'Su contraseña no cambió.');

        $super = $this->usuarioCon(['usuarios.gestionar']);
        $this->claveDe($this->actingAs($super)->post("/administracion/cuentas/{$jefe->id}/temporal")->assertOk()->getContent());
        $this->assertTrue($jefe->fresh()->debe_cambiar_contrasena);
        $this->actingAs($super)->post("/administracion/cuentas/{$super->id}/temporal")->assertSessionHasErrors('cuenta');   // a sí mismo, no
    }

    public function test_la_ficha_dice_donde_trabaja_su_horario_y_su_historia_y_cada_quien_ve_lo_suyo(): void
    {
        [$a, $b] = [$this->area('A'), $this->area('B')];
        $e = $this->persona('SYN-B04', $a);
        $otra = $this->persona('SYN-B05', $b);
        DatoPersonal::create(['empleado_id' => $e->id, 'curp' => 'XAXX900101HVZXXXC3', 'sexo' => 'M']);
        $rh = $this->usuarioCon(self::RH);
        $jefe = $this->usuarioCon(['asistencia.ver'], [$a]);

        $this->actingAs($rh)->get("/personal/{$e->id}")->assertOk()
            ->assertSee('Dónde trabaja hoy')->assertSee('DIRECCION SINTETICA')->assertSee('AREA SINTETICA A')->assertSee('PUESTO SINTETICO')
            ->assertSee('Confianza')->assertSee('Historia de adscripciones')->assertSee('Todo el Ayuntamiento')
            ->assertSee('XAXX••••••••••••C3')->assertDontSee('XAXX900101HVZXXXC3')->assertSee('Mujer');
        $this->actingAs($jefe)->get("/personal/{$e->id}")->assertOk()->assertSee('AREA SINTETICA A')->assertDontSee('Datos personales');
        $this->actingAs($jefe)->get("/personal/{$otra->id}")->assertRedirect(route('personal'))->assertSessionHas('aviso');

        // Buscar: la matrícula exacta abre la ficha; un nombre, la lista (el jefe solo ve a los suyos).
        $this->actingAs($rh)->get('/personal?buscar=SYN-B04')->assertRedirect(route('personal.ficha', $e));
        $this->actingAs($jefe)->get('/personal?buscar=SINTETICA')->assertOk()->assertSee('SYN-B04')->assertDontSee('SYN-B05');
        $this->actingAs($jefe)->get('/personal?buscar=SYN-B05')->assertOk()->assertSee('No encontré a nadie');

        // Sin buscar, la lista (2026-12-21): RH a todas; el jefe, su personal de hoy.
        $this->actingAs($rh)->get('/personal')->assertOk()->assertSee('Todas las personas')->assertSee('SYN-B04')->assertSee('SYN-B05');
        $this->actingAs($jefe)->get('/personal')->assertOk()->assertSee('Tu personal de hoy')->assertSee('SYN-B04')->assertDontSee('SYN-B05');
    }

    public function test_asistencia_filtra_por_tipo_de_nomina_y_agrupa_las_areas_por_direccion(): void
    {
        $a = $this->area('A');
        $otraDir = Direccion::create(['clave' => 'SYN2', 'nombre' => 'OTRA DIRECCION SINTETICA']);
        Departamento::create(['direccion_id' => $otraDir->id, 'clave' => 'X', 'nombre' => 'AREA SINTETICA X']);
        $this->persona('SYN-B06', $a);
        $lista = $this->persona('SYN-B07', $a);
        $tipoLista = TipoNomina::where('clave', 'LISTA_RAYA')->value('id');
        Adscripcion::where('empleado_id', $lista->id)->update(['tipo_nomina_id' => $tipoLista]);
        $rh = $this->usuarioCon(self::RH);

        $this->actingAs($rh)->get('/asistencia')->assertOk()->assertSee('<optgroup label="DIRECCION SINTETICA">', false)
            ->assertSee('<optgroup label="OTRA DIRECCION SINTETICA">', false)->assertSee('Tipo de nómina')->assertSee('SYN-B06')->assertSee('SYN-B07');
        $this->actingAs($rh)->get("/asistencia?tipo={$tipoLista}")->assertOk()->assertSee('SYN-B07')->assertDontSee('SYN-B06');
    }

    public function test_cuentas_demo_las_crea_con_una_misma_contrasena_y_las_apaga(): void
    {
        $a = $this->area('A');
        $pregunta = 'Contraseña para las 5 cuentas (mínimo 12 caracteres; no se ve al escribir)';

        $this->artisan('cuentas:demo', ['--area' => 'area sintetica a'])
            ->expectsQuestion($pregunta, 'demo-sintetica-2026')
            ->expectsQuestion('Repite la contraseña', 'demo-sintetica-2026')
            ->expectsConfirmation('¿Crear o activar las 5 cuentas demo en «plantillas_test» con esa contraseña? (jefe y capturista en «AREA SINTETICA A»)', 'yes')
            ->assertExitCode(0);

        $cuentas = User::whereIn('email', array_keys(CuentasDemo::CUENTAS))->get()->keyBy('email');
        $this->assertCount(5, $cuentas);
        foreach (CuentasDemo::CUENTAS as $correo => [, $rol]) {
            $this->assertTrue($cuentas[$correo]->activo && Hash::check('demo-sintetica-2026', $cuentas[$correo]->password), $correo);
            $this->assertSame([$rol], $cuentas[$correo]->roles()->pluck('clave')->all(), $correo);
        }
        $this->assertSame([$a->id], $cuentas['jefe.demo@example.test']->departamentos()->pluck('departamentos.id')->all());
        $this->assertStringNotContainsString('demo-sintetica-2026', json_encode(EventoBitacora::where('accion', 'usuario.demo_activadas')->firstOrFail()->datos));

        // La contraseña pública de la muestra no se acepta.
        $this->artisan('cuentas:demo')->expectsQuestion($pregunta, 'ChangeMe-Local-Only!')->expectsQuestion('Repite la contraseña', 'ChangeMe-Local-Only!')
            ->expectsOutputToContain('Esa es la contraseña de la muestra')->assertExitCode(1);

        $correos = array_keys(CuentasDemo::CUENTAS);
        sort($correos);
        $this->artisan('cuentas:demo', ['--apagar' => true])
            ->expectsConfirmation('¿Desactivar 5 cuenta(s) demo en «plantillas_test»? ('.implode(', ', $correos).')', 'yes')
            ->assertExitCode(0);
        $this->assertSame(0, User::whereIn('email', $correos)->where('activo', true)->count());
        $this->assertTrue(EventoBitacora::where('accion', 'usuario.demo_apagadas')->exists());

        // Sin --area (en Windows `herd php` pierde el «=» de --area="…"), la pregunta y basta con parte del nombre.
        $this->artisan('cuentas:demo')
            ->expectsQuestion($pregunta, 'demo-sintetica-2026')
            ->expectsQuestion('Repite la contraseña', 'demo-sintetica-2026')
            ->expectsQuestion('Área de jefe.demo y capturista.demo (nombre o parte de él; Enter = ninguna)', 'sintética a')
            ->expectsConfirmation('¿Crear o activar las 5 cuentas demo en «plantillas_test» con esa contraseña? (jefe y capturista en «AREA SINTETICA A»)', 'no')
            ->expectsOutput('Cancelado: no se cambió nada.')
            ->assertExitCode(0);
        $this->assertSame(0, User::whereIn('email', $correos)->where('activo', true)->count());
    }
}
