<?php

namespace Tests\Feature;

use App\Domains\Seguridad\Models\EventoBitacora;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Inicio de sesión web (2026-12-09, A2): entrar, salir, límite de intentos, cuentas inactivas y menú según permisos.
 * Todo sintético (TestCase::usuarioCon: contraseña «sintetica-larga-123»).
 */
class SesionWebTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'sintetica-larga-123';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
    }

    public function test_entra_con_su_correo_y_ve_su_nombre_y_su_menu(): void
    {
        $u = $this->usuarioCon(['nomina.crear']);

        $this->get('/entrar')->assertOk()->assertSee('Entrar');
        $this->post('/entrar', ['email' => mb_strtoupper($u->email), 'password' => self::CLAVE])
            ->assertRedirect(route('tablero'));

        $this->assertAuthenticatedAs($u);
        $this->assertNotNull($u->fresh()->ultimo_acceso_en);
        $this->assertSame(1, EventoBitacora::where('accion', 'sesion.iniciada')->where('entidad_id', (string) $u->id)->count());

        $this->get('/')->assertOk()
            ->assertSee($u->nombre)
            ->assertSee('Salir')
            ->assertSee('data-aviso="Nómina · módulo en preparación"', false)   // tiene nomina.crear
            ->assertDontSee('data-aviso="Tesorería · módulo en preparación"', false)
            ->assertDontSee('Cuentas y roles')
            ->assertSee('aria-current="page"', false);
    }

    public function test_contrasena_mala_o_cuenta_inactiva_no_entran_y_el_mensaje_no_dice_cual(): void
    {
        $u = $this->usuarioCon([]);
        $inactiva = $this->usuarioCon([]);
        $inactiva->forceFill(['activo' => false])->save();

        $this->post('/entrar', ['email' => $u->email, 'password' => 'otra-cosa-larga'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $mensaje = session('errors')->first('email');

        $this->post('/entrar', ['email' => $inactiva->email, 'password' => self::CLAVE])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertSame($mensaje, session('errors')->first('email'));

        $this->post('/entrar', ['email' => 'nadie@example.test', 'password' => self::CLAVE])->assertSessionHasErrors('email');
        $this->assertSame($mensaje, session('errors')->first('email'));
    }

    public function test_cinco_intentos_fallidos_bloquean_aunque_despues_ponga_la_buena(): void
    {
        $u = $this->usuarioCon([]);
        for ($i = 0; $i < 5; $i++) {
            $this->post('/entrar', ['email' => $u->email, 'password' => 'equivocada-'.$i]);
        }

        $this->post('/entrar', ['email' => $u->email, 'password' => self::CLAVE])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringContainsString('Demasiados intentos', session('errors')->first('email'));
        $this->assertSame(1, EventoBitacora::where('accion', 'sesion.bloqueada')->count());
    }

    public function test_salir_cierra_la_sesion_y_sin_sesion_el_panel_manda_a_entrar(): void
    {
        $u = $this->usuarioCon(['parametros.gestionar']);
        $this->actingAs($u)->post('/salir')->assertRedirect(route('tablero'));
        $this->assertGuest();

        $this->get('/administracion')->assertRedirect(route('entrar'));
        $this->get('/mi-cuenta')->assertRedirect(route('entrar'));
        $this->get('/')->assertOk()->assertSee(route('entrar'), false)
            ->assertDontSee('data-aviso="Nómina · módulo en preparación"', false);
    }

    public function test_una_cuenta_desactivada_sale_en_la_siguiente_pagina(): void
    {
        $u = $this->usuarioCon(['asistencia.ver']);
        $this->actingAs($u)->get('/mi-cuenta')->assertOk()->assertSee($u->email);

        $u->forceFill(['activo' => false])->save();

        $this->get('/mi-cuenta')->assertRedirect(route('entrar'));
        $this->assertGuest();
    }
}
