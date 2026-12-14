<?php

namespace App\Console\Commands;

use App\Domains\Seguridad\Models\EventoBitacora;
use App\Domains\Seguridad\Services\Bitacora;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Depura la bitácora SOLO si hace falta espacio (2026-12-08; decisión de Ivan: primero se respalda, luego el superadmin la quita).
 *
 *     herd php artisan bitacora:depurar --hasta=2026-06-30 [--database=pgsql_oficial]   (🔌 túnel para la oficial)
 *
 * 1) Escribe los eventos hasta esa fecha (inclusive) en storage/app/private/bitacora/…jsonl (fuera de git) con su SHA-256.
 * 2) Pide confirmación enseñando cuántos son y la huella del archivo.
 * 3) En UNA transacción activa el permiso de depuración (SET LOCAL plantillas.depuracion), los borra y deja el evento
 *    «bitacora.depurada» con el archivo, la huella y el último hash borrado: la cadena se puede comprobar con el respaldo.
 * Copia el archivo a RespaldoPlantillas después. Sin el permiso de la transacción, la base rechaza cualquier borrado.
 */
class DepurarBitacora extends Command
{
    protected $signature = 'bitacora:depurar {--hasta= : Última fecha (AAAA-MM-DD) que se quita} {--database= : Conexión (vacío = la del .env)}';

    protected $description = 'Respalda a un archivo y quita de la base los eventos de la bitácora hasta una fecha';

    public function handle(Bitacora $bitacora): int
    {
        $hasta = (string) $this->option('hasta');
        $d = \DateTime::createFromFormat('!Y-m-d', $hasta);
        if (! $d || $d->format('Y-m-d') !== $hasta) {
            $this->error('Indica --hasta=AAAA-MM-DD.');

            return self::FAILURE;
        }
        if ($this->option('database')) {
            DB::setDefaultConnection($this->option('database'));
        }
        // 2026-12-11: sin conexión (p. ej. túnel cerrado) se explica en una línea en vez de soltar el error de PDO.
        try {
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->error('No conecta con la base: '.strtok($e->getMessage(), "\n"));
            $this->line('Para la oficial: ¿está abierto el túnel SSH (5433)? No se respaldó ni se quitó nada.');

            return self::FAILURE;
        }
        $limite = $d->modify('+1 day')->format('Y-m-d');
        $q = fn () => EventoBitacora::where('created_at', '<', $limite);
        $total = $q()->count();
        if ($total === 0) {
            $this->info('No hay eventos hasta esa fecha.');

            return self::SUCCESS;
        }

        $dir = storage_path('app/private/bitacora');
        @mkdir($dir, 0770, true);
        $archivo = $dir.'/bitacora_hasta_'.$hasta.'_'.now()->format('Ymd_His').'.jsonl';
        $fh = fopen($archivo, 'wb');
        $ultimo = null;
        $q()->orderBy('id')->chunk(1000, function ($eventos) use ($fh, &$ultimo) {
            foreach ($eventos as $e) {
                fwrite($fh, json_encode($e->getAttributes(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
                $ultimo = $e;
            }
        });
        fclose($fh);
        $huella = hash_file('sha256', $archivo);

        $this->line("Base: ".DB::connection()->getDatabaseName()." · {$total} eventos hasta {$hasta}");
        $this->line("Respaldo: {$archivo}");
        $this->line("SHA-256: {$huella}");
        if (! $this->confirm('¿Quitar esos eventos de la base? (el respaldo ya está escrito)', false)) {
            $this->line('Cancelado: no se quitó nada (el archivo de respaldo se queda).');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($q, $bitacora, $hasta, $total, $archivo, $huella, $ultimo) {
            DB::statement("SET LOCAL plantillas.depuracion = 'autorizada'");
            $q()->delete();
            DB::statement("SET LOCAL plantillas.depuracion = ''");
            $bitacora->registrar('bitacora.depurada', 'bitacora', null, ['hasta' => $hasta, 'eventos' => $total,
                'archivo' => basename($archivo), 'sha256' => $huella, 'ultimo_id' => $ultimo?->id, 'ultimo_hash' => $ultimo?->hash_evento]);
        });

        $this->info("Listo: {$total} eventos quitados. Copia el respaldo a RespaldoPlantillas.");

        return self::SUCCESS;
    }
}
