<?php

namespace Tests\Unit;

use App\Console\ProteccionBaseOficial;
use PHPUnit\Framework\TestCase;

/**
 * Candado contra borrar la base oficial (2026-12-11, H13). Solo la regla: ninguna prueba corre un comando destructivo.
 */
class ProteccionBaseOficialTest extends TestCase
{
    private const CONEXIONES = [
        'pgsql' => ['database' => 'sing_local'],
        'pgsql_oficial' => ['database' => 'plantillas'],
    ];

    private function prohibe(array $argv, string $omision = 'pgsql', array $conexiones = self::CONEXIONES): bool
    {
        return ProteccionBaseOficial::debeProhibir($argv, $omision, $conexiones);
    }

    public function test_la_base_personal_y_la_de_pruebas_quedan_libres(): void
    {
        $this->assertFalse($this->prohibe(['artisan', 'migrate:fresh', '--seed']));
        $this->assertFalse($this->prohibe(['artisan', 'db:wipe'], 'pgsql', ['pgsql' => ['database' => 'plantillas_test']]));
    }

    public function test_con_la_conexion_oficial_en_cualquier_forma_se_prohibe(): void
    {
        $this->assertTrue($this->prohibe(['artisan', 'migrate:fresh', '--database=pgsql_oficial']));
        $this->assertTrue($this->prohibe(['artisan', 'db:wipe', '--database', 'pgsql_oficial']));
        $this->assertTrue($this->prohibe(['artisan', 'migrate:rollback'], 'pgsql_oficial'));
        $this->assertTrue($this->prohibe(['artisan', 'migrate:fresh', '--database=pgsql_revision']), 'La del servidor de revisión también.');
    }

    public function test_en_el_servidor_la_base_plantillas_se_protege_aunque_la_conexion_se_llame_pgsql(): void
    {
        $this->assertTrue($this->prohibe(['artisan', 'migrate:fresh'], 'pgsql', ['pgsql' => ['database' => 'plantillas']]));
    }
}
