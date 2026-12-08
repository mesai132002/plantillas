<?php
namespace Tests\Feature;

use App\Models\{AuditEvent, User};
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * artisan usuarios:crear (2026-12-07; manual O, O6). En sing_test (phpunit.xml lo fuerza), con los catálogos de la oficial.
 */
class CrearUsuarioTest extends TestCase
{
    use RefreshDatabase;

    private const CORREO = 'syn.admin@example.test';

    public function test_crea_la_cuenta_con_su_rol_y_deja_rastro_en_la_bitacora(): void
    {
        $this->seed(CatalogosSeeder::class);

        $this->artisan('usuarios:crear')
            ->expectsQuestion('Nombre', 'PERSONA SINTETICA')
            ->expectsQuestion('Correo (será el usuario para entrar)', 'SYN.Admin@example.test')
            ->expectsQuestion('Contraseña (mínimo 12 caracteres; no se ve al escribir)', 'sintetica-larga-123')
            ->expectsQuestion('Repite la contraseña', 'sintetica-larga-123')
            ->expectsChoice('Rol', 'system_admin', ['system_admin'])
            ->expectsConfirmation('¿Crear «'.self::CORREO.'» con el rol «system_admin» en la base «sing_test»?', 'yes')
            ->assertExitCode(0);

        $u = User::where('email', self::CORREO)->firstOrFail();
        $this->assertTrue(Hash::check('sintetica-larga-123', $u->password), 'La contraseña debe quedar cifrada y válida.');
        $this->assertTrue($u->active);
        $this->assertSame(['system_admin'], $u->roles()->pluck('code')->all());

        $evento = AuditEvent::where('action', 'user.created')->where('entity_id', (string) $u->id)->firstOrFail();
        $this->assertStringNotContainsString('sintetica-larga-123', json_encode($evento->payload), 'La bitácora no guarda la contraseña.');
    }

    public function test_no_crea_nada_si_las_contrasenas_no_coinciden(): void
    {
        $this->seed(CatalogosSeeder::class);

        $this->artisan('usuarios:crear')
            ->expectsQuestion('Nombre', 'PERSONA SINTETICA')
            ->expectsQuestion('Correo (será el usuario para entrar)', self::CORREO)
            ->expectsQuestion('Contraseña (mínimo 12 caracteres; no se ve al escribir)', 'sintetica-larga-123')
            ->expectsQuestion('Repite la contraseña', 'otra-distinta-456')
            ->expectsChoice('Rol', 'system_admin', ['system_admin'])
            ->expectsOutput('Las dos contraseñas no coinciden.')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('users', ['email' => self::CORREO]);
    }
}
