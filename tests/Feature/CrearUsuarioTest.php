<?php

namespace Tests\Feature;

use App\Domains\Seguridad\Models\EventoBitacora;
use App\Domains\Seguridad\Models\Rol;
use App\Models\User;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * artisan usuarios:crear (2026-12-07; 2026-12-08 con tablas en español). En plantillas_test (phpunit.xml la fuerza),
 * con los catálogos de la oficial.
 */
class CrearUsuarioTest extends TestCase
{
    use RefreshDatabase;

    private const CORREO = 'syn.admin@example.test';

    /** Roles que siempre deben existir; el menú ofrece todos los del catálogo (2026-12-18: se agregó capturista_area). */
    private const ROLES_BASE = ['analista_nomina', 'autorizador', 'capturista_area', 'consulta', 'contabilidad', 'jefe_area', 'rh', 'superadmin', 'tesoreria'];

    /** Lo que el comando debe ofrecer: el catálogo sembrado, en orden de clave. */
    private function roles(): array
    {
        $roles = Rol::orderBy('clave')->pluck('clave')->all();
        foreach (self::ROLES_BASE as $clave) {
            $this->assertContains($clave, $roles, "El catálogo debe traer el rol «{$clave}».");
        }

        return $roles;
    }

    public function test_crea_la_cuenta_con_su_rol_y_deja_rastro_en_la_bitacora(): void
    {
        $this->seed(CatalogosSeeder::class);

        $this->artisan('usuarios:crear')
            ->expectsQuestion('Nombre', 'PERSONA SINTETICA')
            ->expectsQuestion('Correo (será el usuario para entrar)', 'SYN.Admin@example.test')
            ->expectsQuestion('Contraseña (mínimo 12 caracteres; no se ve al escribir)', 'sintetica-larga-123')
            ->expectsQuestion('Repite la contraseña', 'sintetica-larga-123')
            ->expectsChoice('Rol', 'superadmin', $this->roles())
            ->expectsConfirmation('¿Crear «'.self::CORREO.'» con el rol «superadmin» en la base «plantillas_test»?', 'yes')
            ->assertExitCode(0);

        $u = User::where('email', self::CORREO)->firstOrFail();
        $this->assertTrue(Hash::check('sintetica-larga-123', $u->password), 'La contraseña debe quedar cifrada y válida.');
        $this->assertTrue($u->activo);
        $this->assertSame(['superadmin'], $u->roles()->pluck('clave')->all());

        $evento = EventoBitacora::where('accion', 'usuario.creado')->where('entidad_id', (string) $u->id)->firstOrFail();
        $this->assertStringNotContainsString('sintetica-larga-123', json_encode($evento->datos), 'La bitácora no guarda la contraseña.');
    }

    public function test_no_crea_nada_si_las_contrasenas_no_coinciden(): void
    {
        $this->seed(CatalogosSeeder::class);

        $this->artisan('usuarios:crear')
            ->expectsQuestion('Nombre', 'PERSONA SINTETICA')
            ->expectsQuestion('Correo (será el usuario para entrar)', self::CORREO)
            ->expectsQuestion('Contraseña (mínimo 12 caracteres; no se ve al escribir)', 'sintetica-larga-123')
            ->expectsQuestion('Repite la contraseña', 'otra-distinta-456')
            ->expectsChoice('Rol', 'superadmin', $this->roles())
            ->expectsOutput('Las dos contraseñas no coinciden.')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('usuarios', ['email' => self::CORREO]);
    }
}
