<?php

namespace Tests\Feature;

use App\Domains\Seguridad\Models\EventoBitacora;
use App\Domains\Seguridad\Models\ParametroSistema;
use App\Domains\Seguridad\Models\Rol;
use App\Models\User;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Panel de administración (2026-12-09, A2): interruptor de la portada, cuentas con roles y áreas, contraseñas y candados.
 * Todo sintético. Ningún evento de la bitácora debe llevar una contraseña.
 */
class AdministracionWebTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CatalogosSeeder::class);
    }

    public function test_el_interruptor_cambia_la_portada_para_todos_y_queda_en_la_bitacora(): void
    {
        $admin = $this->usuarioCon(['parametros.gestionar']);
        $this->get('/')->assertOk()->assertSee('Datos de muestra');

        $this->actingAs($admin)->get('/administracion')->assertOk()->assertSee('Mostrar datos reales');
        $this->put('/administracion/datos-reales', ['datos_reales' => 1, 'motivo' => 'Prueba sintética'])
            ->assertRedirect(route('administracion'));

        $this->assertTrue(ParametroSistema::valor('tablero.datos_reales'));
        $e = EventoBitacora::where('accion', 'parametro.cambiado')->sole();
        // assertEquals (no assertSame): jsonb de PostgreSQL guarda las llaves en otro orden.
        $this->assertEquals(['clave' => 'tablero.datos_reales', 'antes' => false, 'despues' => true], $e->datos);
        $this->assertSame('Prueba sintética', $e->motivo);
        $this->assertSame($admin->id, $e->usuario_id);

        // Sin sesión también: la portada ya cuenta en la base (no hay periodo abierto en la base de pruebas).
        $this->post('/salir');
        $this->get('/')->assertOk()->assertDontSee('Datos de muestra')->assertSee('Sin abrir');
    }

    public function test_sin_permiso_no_entra_al_panel_ni_a_las_cuentas(): void
    {
        $u = $this->usuarioCon(['asistencia.ver', 'asistencia.capturar']);

        $this->actingAs($u)->get('/administracion')->assertForbidden();
        $this->put('/administracion/datos-reales', ['datos_reales' => 1])->assertForbidden();
        $this->get('/administracion/cuentas')->assertForbidden();
        $this->post('/administracion/cuentas', [])->assertForbidden();
        $this->assertFalse(ParametroSistema::valor('tablero.datos_reales'));
    }

    public function test_alta_de_un_jefe_de_area_con_su_area_y_su_rol(): void
    {
        $admin = $this->usuarioCon(['usuarios.gestionar']);
        $area = $this->area('A1');
        $jefe = Rol::where('clave', 'jefe_area')->value('id');

        $this->actingAs($admin)->get('/administracion/cuentas/nueva')->assertOk()->assertSee($area->nombre);
        $this->post('/administracion/cuentas', [
            'nombre' => 'JEFE SINTETICO', 'email' => 'Jefe.Sintetico@Example.test',
            'password' => 'otra-sintetica-456', 'password_confirmation' => 'otra-sintetica-456',
            'activo' => '1', 'roles' => [$jefe], 'areas' => [$area->id], 'captura' => [$area->id],
        ])->assertSessionHasNoErrors();

        $nuevo = User::where('email', 'jefe.sintetico@example.test')->sole();
        $this->assertTrue($nuevo->activo);
        $this->assertTrue(Hash::check('otra-sintetica-456', $nuevo->password));
        $this->assertSame(['jefe_area'], $nuevo->roles()->pluck('clave')->all());
        $this->assertTrue($nuevo->puedeAtenderDepartamento($area->id, true));
        $this->assertTrue($nuevo->tienePermiso('asistencia.capturar'));

        $e = EventoBitacora::where('accion', 'usuario.creado')->where('entidad_id', (string) $nuevo->id)->sole();
        $this->assertStringNotContainsString('otra-sintetica-456', json_encode($e->datos));

        $this->get('/administracion/cuentas?buscar=jefe')->assertOk()->assertSee('jefe.sintetico@example.test');

        // Quitarle «captura»: sigue viendo su área pero ya no captura; el cambio queda en la bitácora.
        $this->put("/administracion/cuentas/{$nuevo->id}", [
            'nombre' => 'JEFE SINTETICO', 'email' => 'jefe.sintetico@example.test', 'activo' => '1',
            'roles' => [$jefe], 'areas' => [$area->id],
        ])->assertSessionHasNoErrors();
        $this->assertTrue($nuevo->puedeAtenderDepartamento($area->id));
        $this->assertFalse($nuevo->puedeAtenderDepartamento($area->id, true));
        $this->assertSame(1, EventoBitacora::where('accion', 'usuario.actualizado')->where('entidad_id', (string) $nuevo->id)->count());
    }

    public function test_el_superadmin_cambia_el_area_mal_registrada_de_un_jefe(): void
    {
        $admin = $this->usuarioCon(['usuarios.gestionar']);
        [$mal, $bien, $otra] = [$this->area('A1'), $this->area('A2'), $this->area('A3')];
        $jefe = $this->usuarioCon(['asistencia.ver', 'asistencia.capturar'], [$mal]);

        $this->actingAs($admin)->get("/administracion/cuentas/{$jefe->id}/editar")->assertOk()
            ->assertSee('Área a cargo')->assertSee('Cambiar área')->assertSee($mal->nombre);
        $this->put("/administracion/cuentas/{$jefe->id}/area", ['area_de' => $mal->id, 'area_a' => $bien->id])
            ->assertRedirect(route('cuentas.edit', $jefe))->assertSessionHas('estado');
        $this->assertSame([$bien->id], $jefe->departamentos()->pluck('departamentos.id')->all());
        $this->assertTrue($jefe->puedeAtenderDepartamento($bien->id, true), 'Conserva si podía capturar.');
        $this->assertEquals(['de' => $mal->id, 'a' => $bien->id, 'puede_capturar' => true],
            EventoBitacora::where('accion', 'usuario.area_cambiada')->where('entidad_id', (string) $jefe->id)->sole()->datos);

        // Página vieja (ya no atiende esa área), área repetida o que no existe: no cambia nada.
        $this->put("/administracion/cuentas/{$jefe->id}/area", ['area_de' => $mal->id, 'area_a' => $otra->id])->assertSessionHasErrors('area_de');
        $this->put("/administracion/cuentas/{$jefe->id}/area", ['area_de' => $bien->id, 'area_a' => $bien->id])->assertSessionHasErrors('area_a');
        $this->put("/administracion/cuentas/{$jefe->id}/area", ['area_de' => $bien->id, 'area_a' => 999999])->assertSessionHasErrors('area_a');
        $this->actingAs($jefe)->put("/administracion/cuentas/{$jefe->id}/area", ['area_de' => $bien->id, 'area_a' => $otra->id])->assertForbidden();
        $this->assertSame([$bien->id], $jefe->departamentos()->pluck('departamentos.id')->all());
    }

    public function test_contrasena_nueva_para_otra_cuenta_borra_sus_tokens_y_no_queda_en_la_bitacora(): void
    {
        $admin = $this->usuarioCon(['usuarios.gestionar']);
        $otro = $this->usuarioCon([]);
        $otro->createToken('prueba');

        $this->actingAs($admin)->put("/administracion/cuentas/{$otro->id}/contrasena", ['password' => 'corta', 'password_confirmation' => 'corta'])
            ->assertSessionHasErrors('password');

        $this->put("/administracion/cuentas/{$otro->id}/contrasena", ['password' => 'nueva-sintetica-789', 'password_confirmation' => 'nueva-sintetica-789'])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('nueva-sintetica-789', $otro->fresh()->password));
        $this->assertSame(0, $otro->tokens()->count());
        $e = EventoBitacora::where('accion', 'usuario.contrasena_restablecida')->sole();
        $this->assertStringNotContainsString('nueva-sintetica-789', json_encode($e->datos));
    }

    public function test_candados_siempre_queda_un_superadmin_activo_y_nadie_se_deja_fuera(): void
    {
        $superadmin = User::create(['nombre' => 'SUPERADMIN SINTETICO', 'email' => 'super@example.test', 'password' => 'sintetica-larga-123', 'activo' => true]);
        $rolSuper = Rol::where('clave', 'superadmin')->value('id');
        $superadmin->roles()->attach($rolSuper);
        $datos = ['nombre' => 'SUPERADMIN SINTETICO', 'email' => 'super@example.test'];

        // A sí mismo: ni desactivarse ni quitarse el rol.
        $this->actingAs($superadmin)->put("/administracion/cuentas/{$superadmin->id}", $datos + ['activo' => '0', 'roles' => [$rolSuper]])
            ->assertSessionHasErrors('activo');
        $this->put("/administracion/cuentas/{$superadmin->id}", $datos + ['activo' => '1', 'roles' => []])
            ->assertSessionHasErrors('roles');

        // Otra cuenta con usuarios.gestionar tampoco puede dejar el sistema sin superadmin activo.
        $otro = $this->usuarioCon(['usuarios.gestionar']);
        $this->actingAs($otro)->put("/administracion/cuentas/{$superadmin->id}", $datos + ['activo' => '0', 'roles' => [$rolSuper]])
            ->assertSessionHasErrors('roles');

        $this->assertTrue($superadmin->fresh()->activo);
        $this->assertSame([$rolSuper], $superadmin->roles()->pluck('roles.id')->all());
        $this->assertSame(0, EventoBitacora::where('accion', 'usuario.actualizado')->count());
    }

    public function test_cada_quien_cambia_su_contrasena_con_la_actual(): void
    {
        $u = $this->usuarioCon([]);

        $this->actingAs($u)->put('/mi-cuenta/contrasena', ['actual' => 'no-es-esta-123', 'password' => 'mia-sintetica-0001', 'password_confirmation' => 'mia-sintetica-0001'])
            ->assertSessionHasErrors('actual');
        $this->put('/mi-cuenta/contrasena', ['actual' => 'sintetica-larga-123', 'password' => 'mia-sintetica-0001', 'password_confirmation' => 'mia-sintetica-0001'])
            ->assertRedirect(route('mi-cuenta'));

        $this->assertTrue(Hash::check('mia-sintetica-0001', $u->fresh()->password));
        $this->assertSame(1, EventoBitacora::where('accion', 'usuario.contrasena_cambiada')->where('entidad_id', (string) $u->id)->count());
    }
}
