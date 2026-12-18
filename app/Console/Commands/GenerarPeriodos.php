<?php

namespace App\Console\Commands;

use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Seguridad\Services\Bitacora;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Crea las 24 quincenas ordinarias de un año en periodos_nomina (2026-12-18, A7): la 1.ª del 1 al 15 y la 2.ª del 16 al último día
 * del mes (febrero incluido), pago el último día de cada una. Es la regla PROVISIONAL hasta que Nómina diga qué pasa con el día 31
 * y con febrero («Información que se necesita» del reporte). Lo que ya existe no se toca (mismo año, número y tipo).
 *
 *     herd php artisan periodos:generar 2026                                (tu base personal, la del .env)
 *     herd php artisan periodos:generar 2026 --database=pgsql_oficial       (la oficial, con el túnel SSH abierto)
 */
class GenerarPeriodos extends Command
{
    protected $signature = 'periodos:generar {anio : Año, p. ej. 2026} {--database= : Conexión (pgsql_oficial para la oficial; vacío = la del .env)}';

    protected $description = 'Crea las 24 quincenas de un año (1-15 y 16-fin de mes); no toca las que ya existen';

    public function handle(Bitacora $bitacora): int
    {
        $anio = (int) $this->argument('anio');
        if ($anio < 2020 || $anio > 2100) {
            $this->error('El año debe estar entre 2020 y 2100.');

            return self::FAILURE;
        }
        $conexion = $this->option('database') ?: config('database.default');
        if (! config("database.connections.$conexion")) {
            $this->error("No existe la conexión «{$conexion}» en config/database.php.");

            return self::FAILURE;
        }
        DB::setDefaultConnection($conexion);
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->error("No conecta con «{$conexion}»: ".$e->getMessage());
            $this->line('¿Está abierto el túnel SSH? ¿Corriste config:clear después de editar el .env?');

            return self::FAILURE;
        }

        $creados = 0;
        DB::transaction(function () use ($anio, &$creados) {
            for ($mes = 1; $mes <= 12; $mes++) {
                $inicioMes = CarbonImmutable::create($anio, $mes, 1);
                foreach ([[$inicioMes, $inicioMes->setDay(15)], [$inicioMes->setDay(16), $inicioMes->endOfMonth()]] as $i => [$desde, $hasta]) {
                    $p = PeriodoNomina::firstOrCreate(
                        ['anio' => $anio, 'numero' => ($mes - 1) * 2 + $i + 1, 'periodicidad' => 'quincenal', 'tipo' => 'ordinaria'],
                        ['fecha_inicio' => $desde->toDateString(), 'fecha_fin' => $hasta->toDateString(), 'fecha_pago' => $hasta->toDateString(), 'estatus' => 'abierto']
                    );
                    $creados += $p->wasRecentlyCreated ? 1 : 0;
                }
            }
        });
        if ($creados > 0) {
            $bitacora->registrar('nomina.periodos_generados', 'periodo_nomina', null, ['anio' => $anio, 'creados' => $creados, 'via' => 'artisan periodos:generar']);
        }

        $this->info("Listo: {$creados} quincena(s) nueva(s) de {$anio} en «".DB::connection()->getDatabaseName().'»; '.(24 - $creados).' ya estaban.');

        return self::SUCCESS;
    }
}
