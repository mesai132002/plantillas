<?php

namespace App\Console\Commands;

use App\Domains\Seguridad\Services\Bitacora;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Comprueba la bitácora completa leyendo solo la base (2026-12-11, hallazgo H12). No cambia nada.
 *
 *     herd php artisan bitacora:verificar                              (tu base, la del .env)
 *     herd php artisan bitacora:verificar --database=pgsql_oficial     (la oficial, 🔌 túnel)
 *
 * Revisa que cada evento apunte al anterior y que su firma cuadre con el APP_KEY de ESTE .env (el mismo de donde se escribió:
 * hallazgo H11). Termina con error si hay eslabones rotos o firmas que no coinciden. Reglas: Bitacora::verificarCadena().
 */
class VerificarBitacora extends Command
{
    protected $signature = 'bitacora:verificar {--database= : Conexión de config/database.php (pgsql_oficial para la oficial; vacío = la del .env)}';

    protected $description = 'Comprueba la cadena y las firmas de la bitácora (solo lectura)';

    public function handle(): int
    {
        if ($this->option('database')) {
            DB::setDefaultConnection($this->option('database'));
        }
        $this->line('Base: '.DB::connection()->getDatabaseName().' · conexión '.DB::getDefaultConnection());
        // 2026-12-11: sin conexión (p. ej. túnel cerrado) se explica en una línea en vez de soltar el error de PDO.
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->error('No conecta con la base: '.strtok($e->getMessage(), "\n"));
            $this->line('Para la oficial: ¿está abierto el túnel SSH (5433)? Ver «¿Cuándo abro el túnel?» en el reporte. No se revisó nada.');

            return self::FAILURE;
        }

        $r = Bitacora::verificarCadena();
        $ids = fn (array $l) => $l ? implode(', ', array_slice($l, 0, 20)).(count($l) > 20 ? ' …' : '') : '—';

        $this->table(['Revisión', 'Eventos'], [
            ['Total', $r['total']],
            ['Firma vigente, cuadra', $r['vigente']],
            ['Firma de antes del 2026-12-11, cuadra', $r['anterior']],
            ['Firma de antes, varias llaves: sin comprobar (H12)', count($r['sin_comprobar'])],
            ['Firma que NO coincide', count($r['no_coincide'])],
            ['Eslabón roto (no apunta al anterior)', count($r['eslabones_rotos'])],
        ]);

        if ($r['sin_comprobar']) {
            $this->line('Sin comprobar (ids): '.$ids($r['sin_comprobar']));
        }
        if ($r['no_coincide'] || $r['eslabones_rotos']) {
            $this->error('La bitácora NO cuadra. No coincide: '.$ids($r['no_coincide']).' · Eslabones rotos: '.$ids($r['eslabones_rotos']));
            $this->line('Antes de pensar en una alteración: ¿el APP_KEY de este .env es el mismo con el que se escribió? (H11)');

            return self::FAILURE;
        }

        $this->info('La bitácora cuadra.');

        return self::SUCCESS;
    }
}
