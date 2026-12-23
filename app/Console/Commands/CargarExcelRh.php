<?php

namespace App\Console\Commands;

use App\Domains\Personal\Services\CargaCapturasRh;
use App\Domains\Personal\Services\CargaPlantillaRh;
use App\Domains\Personal\Services\LibroExcelRh;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Carga el Excel de RH a una base (2026-12-21, A8; D8, D9). Lo corre Ivan, primero en su base personal y luego 🔌 en la oficial
 * (con pg_dump antes). Nunca se guarda el Excel ni se copia a ningún lado: se lee y se carga.
 *
 *     herd php artisan plantillas:cargar-excel-rh "C:/ruta/Base_datos_asistencia_2026-12-02.xlsx" --revisar
 *     herd php artisan plantillas:cargar-excel-rh "C:/ruta/Base_datos_asistencia_2026-12-02.xlsx" --aplicar
 *     (… --database=pgsql_oficial para la oficial)
 *
 * --revisar (o sin opción): dice qué haría, sin cambiar la plantilla (sí guarda el lote revisado, para la bitácora).
 * --aplicar: revisa y, si no hay errores y confirmas, aplica en este orden: plantilla (direcciones › subdirecciones › áreas,
 *   puestos, personas, adscripciones, cuentas sin contraseña) → horarios → periodos → comprobación de horarios → capturas
 *   (POR VALIDAR). La plantilla y los horarios van juntos (todo o nada); cada lote de capturas también. Se puede repetir: lo
 *   que ya está igual no se toca y las capturas ya cargadas no entran dos veces.
 * --desde=AAAA-MM-DD  desde cuándo valen las adscripciones y horarios nuevos. Por omisión: en la PRIMERA carga, el 1 de enero
 *   del año de la captura más vieja (para que las capturas viejas caigan en su área); después, la fecha de corte.
 * --corte=AAAA-MM-DD  si el nombre del archivo no la trae («…_2026-12-02.xlsx»).
 * --usuario=          correo o matrícula de quien carga (RH o superadmin); por omisión, el primer superadmin activo.
 * --sin-capturas      solo plantilla, horarios y periodos (las capturas, otro día: son miles y por el túnel tardan).
 */
class CargarExcelRh extends Command
{
    protected $signature = 'plantillas:cargar-excel-rh
        {archivo : Ruta del Excel de RH (.xlsx)}
        {--revisar : Solo decir qué haría}
        {--aplicar : Revisar y, si no hay errores, aplicar}
        {--database= : Conexión (pgsql_oficial para la oficial; vacío = la del .env)}
        {--usuario= : Correo o matrícula de quien carga (RH o superadmin)}
        {--desde= : Desde cuándo valen las adscripciones y horarios (AAAA-MM-DD)}
        {--corte= : Fecha de corte del archivo (AAAA-MM-DD), si su nombre no la trae}
        {--sin-capturas : No cargar la hoja Capturas}';

    protected $description = 'Carga el Excel de RH (plantilla, horarios, periodos y capturas) a la base';

    public function handle(LibroExcelRh $lector): int
    {
        // 2026-12-21: con 128 MB, las 25,429 capturas agotaron la memoria. Ahora van por mes, y la carga pide hasta 1 GB.
        $limite = ini_get('memory_limit');
        if ($limite !== '-1' && $this->bytes((string) $limite) < 1024 ** 3) {
            ini_set('memory_limit', '1024M');
        }
        $conexion = $this->option('database') ?: config('database.default');
        if (! config("database.connections.$conexion")) {
            $this->error("No existe la conexión «{$conexion}» en config/database.php.");

            return self::FAILURE;
        }
        DB::setDefaultConnection($conexion);
        try {
            $base = DB::connection()->getDatabaseName();
            DB::connection()->getPdo();
        } catch (Throwable $e) {
            $this->error("No conecta con «{$conexion}»: ".$e->getMessage());
            $this->line('¿Está abierto el túnel SSH? ¿Corriste config:clear después de editar el .env?');

            return self::FAILURE;
        }

        $ruta = (string) $this->argument('archivo');
        if (! is_file($ruta)) {
            $this->error("No encuentro el archivo «{$ruta}».");

            return self::FAILURE;
        }
        $u = $this->usuario();
        if (! $u) {
            $this->error('No encontré quién carga: usa --usuario=correo (una cuenta activa de RH o superadmin).');

            return self::FAILURE;
        }
        if (! $u->tienePermiso('asistencia.todas_las_areas') || ! $u->tienePermiso('personal.editar')) {
            $this->error("La cuenta {$this->quien($u)} no puede cargar la plantilla (necesita los permisos de RH).");

            return self::FAILURE;
        }

        $this->info("Base: {$base} · conexión {$conexion} · carga: {$this->quien($u)}");
        $this->line('Leyendo el archivo… (puede tardar un poco)');
        try {
            $libro = $lector->leer($ruta, basename($ruta));
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        if ($this->option('corte')) {
            $libro['corte'] = $this->fechaOpcion('corte');
            if (! $libro['corte']) {
                return self::FAILURE;
            }
        }
        if (! $libro['corte']) {
            $this->error('No sé la fecha de corte del archivo: dila con --corte=AAAA-MM-DD.');

            return self::FAILURE;
        }
        $desde = $this->option('desde') ? $this->fechaOpcion('desde') : CargaPlantillaRh::desdePorOmision($libro);
        if (! $desde) {
            return self::FAILURE;
        }
        foreach ($libro['faltan'] as $hoja) {
            $this->warn("El archivo no trae la hoja «{$hoja}»: esa parte no se carga.");
        }
        $this->line("Corte: {$libro['corte']} · adscripciones y horarios nuevos valen desde {$desde}");

        $hash = hash_file('sha256', $ruta);
        $carga = app(CargaPlantillaRh::class);
        try {
            $revision = $carga->revisar($libro, $u, basename($ruta), $hash, $desde);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->resumen($revision, $libro);

        if ($revision['errores']) {
            $this->newLine();
            $this->error(count($revision['errores']).' error(es). Corrígelos en el Excel y vuelve a correr el comando. No se aplicó nada.');
            foreach (array_slice($revision['errores'], 0, 40) as $e) {
                $this->line('  · '.$e);
            }
            if (count($revision['errores']) > 40) {
                $this->line('  … y '.(count($revision['errores']) - 40).' más (están en el lote #'.$revision['lote']->id.').');
            }

            return self::FAILURE;
        }
        if (! $this->option('aplicar')) {
            $this->newLine();
            $this->info('Sin errores. Para cargarlo, el mismo comando con --aplicar (lote revisado #'.$revision['lote']->id.').');

            return self::SUCCESS;
        }

        $capturas = $this->option('sin-capturas') ? 0 : count($libro['hojas']['Capturas'] ?? []);
        if (! $this->confirm("¿Aplicar la plantilla en «{$base}»".($capturas ? ' y cargar '.number_format($capturas).' capturas (por validar)' : '').'?', false)) {
            $this->line('Cancelado: la plantilla no se aplicó (el lote revisado queda en la bitácora).');

            return self::SUCCESS;
        }

        $this->line('Aplicando la plantilla, los horarios y los periodos…');
        try {
            $r = $carga->aplicar($revision['lote'], $revision['plan'], $u);
        } catch (Throwable $e) {
            $this->error('No se aplicó nada de la plantilla: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info('Plantilla aplicada (lote #'.$revision['lote']->id.').');
        $this->table(['Qué', 'Cuántos'], [
            ['Cuentas nuevas (entran con su matrícula cuando RH les dé una contraseña temporal)', $r['cuentas']],
            ['Horarios nuevos · cambiados · iguales', "{$r['horarios']['nuevos']} · {$r['horarios']['cambiados']} · {$r['horarios']['iguales']}"],
            ['Periodos registrados · no registrados', "{$r['periodos']['registrados']} · {$r['periodos']['no_registrados']}"],
        ]);
        foreach ($r['avisos'] as $a) {
            $this->warn('  · '.$a);
        }
        $comp = $r['comprobacion'];
        if ($comp['distintas']) {
            $this->warn("Comprobación de horarios: {$comp['revisadas']} personas revisadas; a ".count($comp['distintas']).' el sistema les da otro horario que el Excel:');
            foreach (array_slice($comp['distintas'], 0, 20) as $d) {
                $this->line('  · '.$d);
            }
        } else {
            $this->info("Comprobación de horarios: a las {$comp['revisadas']} personas el sistema les da el mismo horario y capa que el Excel. ✔");
        }

        if ($capturas) {
            $filas = $libro['hojas']['Capturas'];
            unset($libro, $revision, $r);   // lo de la plantilla ya no hace falta: memoria para las capturas
            gc_collect_cycles();
            $this->newLine();
            $this->line('Cargando '.number_format($capturas).' capturas (por validar), un lote por mes… por el túnel puede tardar varios minutos.');
            $c = app(CargaCapturasRh::class)->cargar($filas, $u, basename($ruta), $hash, false, fn (array $l) => $this->line(sprintf(
                '  %s %s: %s filas → %s%s', $l['mes'], $l['fuente'] === 'rh' ? 'RH' : 'áreas', number_format($l['filas']), $l['estatus'],
                $l['aplicadas'] ? ' ('.number_format($l['aplicadas']).' cargadas)' : '')));
            $this->capturas($c);

            return collect($c['lotes'])->contains(fn ($l) => $l['estatus'] === 'rechazado') ? self::FAILURE : self::SUCCESS;
        }

        return self::SUCCESS;
    }

    private function resumen(array $rev, array $libro): void
    {
        $p = $rev['conteos']['personas'];
        $o = $rev['conteos']['organizacion'];
        $h = $rev['conteos']['horarios'];
        $pe = $rev['conteos']['periodos'];
        $this->newLine();
        $this->table(['Plantilla_total', 'Cuántas'], [
            ['Personas nuevas (alta)', $p['alta']], ['Con cambios', $p['cambio']], ['Sin cambio', $p['sin_cambio']],
            ['Con error', $p['error']], ['Ya no vienen (solo aviso, nadie se da de baja)', $p['ya_no_viene']],
            ['Direcciones nuevas', $o['direcciones_nuevas']], ['Subdirecciones nuevas', $o['subdirecciones_nuevas']],
            ['Áreas nuevas · movidas de dirección', "{$o['areas_nuevas']} · {$o['areas_movidas']}"], ['Puestos nuevos', $o['puestos_nuevos']],
        ]);
        $cambios = collect($rev['plan']['personas'])->where('accion', 'cambio')->flatMap(fn ($x) => $x['cambios'])->countBy()->sortDesc();
        if ($cambios->isNotEmpty()) {
            $this->line('  Qué cambia: '.$cambios->map(fn ($n, $que) => "{$que} {$n}")->implode(' · '));
        }
        $this->table(['Horarios', 'General', 'Área', 'Trabajador', 'Con error'], [['', $h['general'], $h['area'], $h['persona'], $h['error']]]);
        $this->table(['Periodos', 'Nuevos', 'Ya estaban', 'Se enciman con otro (RH dirá)', 'Con error'],
            [['', $pe['nuevos'], $pe['ya_estan'], $pe['se_enciman'], $pe['error']]]);

        $capturas = $libro['hojas']['Capturas'] ?? [];
        if ($capturas && ! $this->option('sin-capturas')) {
            $conocidas = array_flip(array_keys($rev['plan']['personas']));
            $deArea = count(array_filter($capturas, fn ($r) => trim((string) ($r['AREA_CAPTURA'] ?? '')) !== ''));
            $fuera = array_unique(array_map(fn ($r) => trim((string) ($r['MATRICULA'] ?? '')),
                array_filter($capturas, fn ($r) => ! isset($conocidas[trim((string) ($r['MATRICULA'] ?? ''))]))));
            $this->table(['Capturas', 'Total', 'De RH', 'De un área', 'De personas que no vienen en la plantilla'],
                [['', count($capturas), count($capturas) - $deArea, $deArea, count($fuera) ? count($fuera).' persona(s)' : '0']]);
            if ($fuera) {
                $this->line('  Sus capturas no se cargan (RH dirá): '.implode(', ', array_slice($fuera, 0, 10)).(count($fuera) > 10 ? '…' : ''));
            }
        }
        foreach ($rev['avisos'] as $a) {
            $this->warn('  · '.$a);
        }
    }

    private function capturas(array $c): void
    {
        $suma = fn (string $fuente, string $campo) => collect($c['lotes'])->where('fuente', $fuente)->sum($campo);
        $lotes = fn (string $fuente) => collect($c['lotes'])->where('fuente', $fuente)->countBy('estatus')->map(fn ($n, $e) => "{$n} {$e}")->implode(', ');
        $this->table(['Capturas', 'Filas', 'Lotes (uno por mes)', 'Cargadas', 'Ya estaban', 'RH ganó'], [
            ['De RH', $suma('rh', 'filas'), $lotes('rh'), $suma('rh', 'aplicadas'), $suma('rh', 'duplicadas'), $suma('rh', 'conflictos')],
            ['De un área', $suma('area', 'filas'), $lotes('area'), $suma('area', 'aplicadas'), $suma('area', 'duplicadas'), $suma('area', 'conflictos')],
        ]);
        if ($c['ya_cargadas']) {
            $this->line('  Ya cargadas antes (no se vuelven a cargar): '.number_format($c['ya_cargadas']));
        }
        if ($c['corregidas_aqui']) {
            $this->line('  Corregidas en el sistema después de cargarse (se respetan): '.number_format($c['corregidas_aqui']));
        }
        if ($c['apartadas']) {
            $this->warn('Apartadas (no se cargaron; siguen en el Excel): '.collect($c['apartadas'])->map(fn ($n, $porQue) => "{$porQue}: {$n}")->implode(' · '));
            foreach ($c['ejemplos'] as $e) {
                $this->line('  · '.$e);
            }
        }
        foreach ($c['lotes'] as $l) {
            foreach ($l['errores'] as $e) {
                $this->error('  · '.$e);
            }
        }
        if (collect($c['lotes'])->contains(fn ($l) => $l['estatus'] === 'rechazado')) {
            $this->error('Un lote de capturas no se cargó (todo o nada): corrige lo de arriba (p. ej. reabrir un día cerrado) y vuelve a correr el comando; lo que ya está no se repite.');
        } else {
            $this->info('Capturas cargadas: quedan POR VALIDAR (D8). «Lo que falta» en /asistencia dice qué validar y cerrar.');
        }
    }

    private function usuario(): ?User
    {
        $quien = trim((string) $this->option('usuario'));
        if ($quien !== '') {
            return User::where('activo', true)->where(fn ($q) => $q->whereRaw('lower(email) = ?', [mb_strtolower($quien)])->orWhere('matricula', $quien))->first();
        }

        return User::where('activo', true)->whereHas('roles', fn ($q) => $q->where('clave', 'superadmin'))->orderBy('id')->first();
    }

    /** «128M» → 134217728 */
    private function bytes(string $v): int
    {
        $n = (int) $v;

        return match (strtoupper(substr(trim($v), -1))) {
            'G' => $n * 1024 ** 3,
            'M' => $n * 1024 ** 2,
            'K' => $n * 1024,
            default => $n,
        };
    }

    private function quien(User $u): string
    {
        return $u->email ?? $u->matricula ?? "#{$u->id}";
    }

    private function fechaOpcion(string $opcion): ?string
    {
        $v = (string) $this->option($opcion);
        $d = \DateTime::createFromFormat('!Y-m-d', $v);
        if (! $d || $d->format('Y-m-d') !== $v) {
            $this->error("--{$opcion} debe ser una fecha AAAA-MM-DD.");

            return null;
        }

        return $v;
    }
}
