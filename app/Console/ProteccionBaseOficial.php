<?php

namespace App\Console;

/**
 * Candado contra borrar la base OFICIAL (2026-12-11, H13). Lo aplica AppServiceProvider al arrancar un comando de artisan.
 *
 * Si el comando va a la conexión «pgsql_oficial» o «pgsql_revision» (2026-12-23, la del servidor de revisión), o a cualquier conexión cuya base se llame «plantillas» (la del servidor),
 * Laravel se niega a correr db:wipe, migrate:fresh, migrate:refresh, migrate:reset y migrate:rollback
 * (DB::prohibitDestructiveCommands; responde «This command is prohibited from running in this environment.»).
 * Siguen permitidos migrate, db:seed --class=CatalogosSeeder, usuarios:crear, bitacora:verificar y bitacora:depurar (que respalda).
 * Las pruebas (plantillas_test) y tu base personal (sing_local) no se tocan.
 *
 * ¿Hay que deshacer una migración en la oficial? No con rollback: una migración NUEVA que haga el cambio contrario, probada antes
 * en tu personal, con su respaldo (pg_dump) como cualquier cambio de estructura.
 */
class ProteccionBaseOficial
{
    public const CONEXIONES = ['pgsql_oficial', 'pgsql_revision'];
    public const BASE_OFICIAL = 'plantillas';

    /**
     * @param  list<string>  $argv  argumentos de la consola ($_SERVER['argv'])
     * @param  array<string, array>  $conexiones  config('database.connections')
     */
    public static function debeProhibir(array $argv, string $conexionPorOmision, array $conexiones): bool
    {
        $conexion = self::conexionPedida($argv) ?? $conexionPorOmision;
        $base = $conexiones[$conexion]['database'] ?? null;

        return in_array($conexion, self::CONEXIONES, true) || $base === self::BASE_OFICIAL;
    }

    /** «--database=X» o «--database X»; null si el comando no la indica. */
    private static function conexionPedida(array $argv): ?string
    {
        $argv = array_values($argv);
        foreach ($argv as $i => $arg) {
            if (str_starts_with((string) $arg, '--database=')) {
                return substr($arg, strlen('--database='));
            }
            if ($arg === '--database' && isset($argv[$i + 1])) {
                return (string) $argv[$i + 1];
            }
        }

        return null;
    }
}
