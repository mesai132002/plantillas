<?php

namespace App\Console\Commands;

use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Seguridad\Models\Rol;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cuentas demo de cada tipo de usuario para enseñar el sistema (2026-12-18, A7b; D15, P15 de Ivan: la misma contraseña para todas
 * mientras dure la prueba en vivo). Crea o reactiva rh.demo, jefe.demo, capturista.demo, nomina.demo y autoriza.demo
 * (@example.test); el superadmin que ya existe no se toca. La contraseña la escribes tú al correrlo (no se enseña y no queda en
 * ningún archivo ni en la bitácora); no puede ser la de la muestra del README. jefe.demo y capturista.demo atienden el área que
 * digas: te lo pregunta al correrlo (nombre o parte de él); --area también sirve, pero en Windows `herd php` pierde el «=» de
 * --area="…", así que mejor contestar la pregunta. Al terminar la prueba: --apagar las desactiva (no se borran: quedan en la bitácora).
 *
 *     herd php artisan cuentas:demo --database=pgsql_oficial          (🔌 la oficial; te pregunta contraseña y área)
 *     herd php artisan cuentas:demo --database=pgsql_oficial --apagar
 *     herd php artisan cuentas:demo                                   (tu personal)
 */
class CuentasDemo extends Command
{
    /** correo => [nombre, rol] */
    public const CUENTAS = [
        'rh.demo@example.test' => ['RH DEMO', 'rh'],
        'jefe.demo@example.test' => ['JEFE DE AREA DEMO', 'jefe_area'],
        'capturista.demo@example.test' => ['CAPTURISTA DEMO', 'capturista_area'],
        'nomina.demo@example.test' => ['NOMINA DEMO', 'analista_nomina'],
        'autoriza.demo@example.test' => ['AUTORIZADOR DEMO', 'autorizador'],
    ];

    /** Las que atienden un área. */
    private const CON_AREA = ['jefe.demo@example.test', 'capturista.demo@example.test'];

    /** La contraseña de la muestra sintética (README, DatosSinteticosSeeder): pública, nunca para la prueba con datos reales. */
    private const PUBLICA = 'ChangeMe-Local-Only!';

    protected $signature = 'cuentas:demo
        {--database= : Conexión (pgsql_oficial para la oficial; vacío = la del .env)}
        {--area= : Nombre o clave del área de jefe.demo y capturista.demo (sin ella, te la pregunta)}
        {--apagar : Desactiva las cuentas demo (al terminar la prueba)}';

    protected $description = 'Crea o reactiva las cuentas demo de cada tipo de usuario con una misma contraseña, o las apaga';

    public function handle(Bitacora $bitacora): int
    {
        $conexion = $this->option('database') ?: config('database.default');
        if (! config("database.connections.$conexion")) {
            $this->error("No existe la conexión «{$conexion}» en config/database.php.");

            return self::FAILURE;
        }
        DB::setDefaultConnection($conexion);
        try {
            $base = DB::connection()->getDatabaseName();
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->error("No conecta con «{$conexion}»: ".$e->getMessage());
            $this->line('¿Está abierto el túnel SSH? ¿Corriste config:clear después de editar el .env?');

            return self::FAILURE;
        }
        $this->info("Base: {$base} · conexión {$conexion}");

        return $this->option('apagar') ? $this->apagar($bitacora, $base) : $this->activar($bitacora, $base);
    }

    private function apagar(Bitacora $bitacora, string $base): int
    {
        $cuentas = User::whereIn('email', array_keys(self::CUENTAS))->where('activo', true)->orderBy('email')->get();
        if ($cuentas->isEmpty()) {
            $this->line('No hay cuentas demo activas: nada que apagar.');

            return self::SUCCESS;
        }
        if (! $this->confirm('¿Desactivar '.$cuentas->count()." cuenta(s) demo en «{$base}»? (".$cuentas->pluck('email')->implode(', ').')', false)) {
            $this->line('Cancelado: no se cambió nada.');

            return self::SUCCESS;
        }
        DB::transaction(function () use ($cuentas, $bitacora) {
            foreach ($cuentas as $u) {
                $u->forceFill(['activo' => false, 'remember_token' => Str::random(60)])->save();
                $u->tokens()->delete();
            }
            $bitacora->registrar('usuario.demo_apagadas', 'usuario', null, ['cuentas' => $cuentas->pluck('email')->all(), 'via' => 'artisan cuentas:demo --apagar']);
        });
        $this->info('Listo: '.$cuentas->count().' cuenta(s) demo desactivadas. Sus sesiones terminan en la siguiente página.');

        return self::SUCCESS;
    }

    private function activar(Bitacora $bitacora, string $base): int
    {
        $roles = Rol::whereIn('clave', array_column(self::CUENTAS, 1))->pluck('id', 'clave');
        if ($roles->count() < count(self::CUENTAS)) {
            $this->error('Faltan roles en esta base. Primero: db:seed --class=CatalogosSeeder.');

            return self::FAILURE;
        }
        $contrasena = (string) $this->secret('Contraseña para las 5 cuentas (mínimo 12 caracteres; no se ve al escribir)');
        $repetida = (string) $this->secret('Repite la contraseña');
        if (mb_strlen($contrasena) < 12) {
            $this->error('La contraseña debe tener al menos 12 caracteres.');

            return self::FAILURE;
        }
        if ($contrasena !== $repetida) {
            $this->error('Las dos contraseñas no coinciden.');

            return self::FAILURE;
        }
        if ($contrasena === self::PUBLICA) {
            $this->error('Esa es la contraseña de la muestra (está en el README y en git): elige otra para la prueba.');

            return self::FAILURE;
        }

        // 2026-12-21: en Windows, `herd php …` pierde el «=» de --area="…" («The "--area ÁREA DEMO A" option does not exist»).
        // Por eso, sin --area, el área se pregunta aquí: nombre completo o parte de él, con o sin acentos.
        $texto = filled($this->option('area')) ? (string) $this->option('area')
            : (string) $this->ask('Área de jefe.demo y capturista.demo (nombre o parte de él; Enter = ninguna)', '');
        $area = null;
        if (trim($texto) !== '') {
            $area = $this->buscarArea(trim($texto));
            if (! $area) {
                return self::FAILURE;
            }
        }

        $donde =$area ? "jefe y capturista en «{$area->nombre}»" : 'jefe y capturista sin área nueva (se quedan con las que tengan)';
        if (! $this->confirm('¿Crear o activar las 5 cuentas demo en «'.$base."» con esa contraseña? ({$donde})", false)) {
            $this->line('Cancelado: no se cambió nada.');

            return self::SUCCESS;
        }

        $filas = DB::transaction(function () use ($roles, $area, $contrasena, $bitacora) {
            $filas = [];
            foreach (self::CUENTAS as $correo => [$nombre, $rol]) {
                $u = User::firstOrNew(['email' => $correo]);
                $nueva = ! $u->exists;
                $u->forceFill(['nombre' => $nombre, 'password' => $contrasena, 'activo' => true, 'debe_cambiar_contrasena' => false,
                    'remember_token' => Str::random(60)])->save();
                $u->tokens()->delete();
                $u->roles()->sync([$roles[$rol]]);
                if ($area && in_array($correo, self::CON_AREA, true)) {
                    $u->departamentos()->sync([$area->id => ['puede_capturar' => true]]);
                }
                $filas[] = [$correo, $rol, $u->departamentos()->pluck('nombre')->implode(', ') ?: ($rol === 'rh' ? 'todas (por su rol)' : '—'), $nueva ? 'creada' : 'activada'];
            }
            $bitacora->registrar('usuario.demo_activadas', 'usuario', null, ['cuentas' => array_keys(self::CUENTAS),
                'area_id' => $area?->id, 'via' => 'artisan cuentas:demo']);

            return $filas;
        });

        $this->table(['Cuenta', 'Rol', 'Áreas', ''], $filas);
        $this->info('Listo. Todas entran con la contraseña que escribiste. Al terminar la prueba: cuentas:demo --apagar'
            .($this->option('database') ? ' --database='.$this->option('database') : ''));

        return self::SUCCESS;
    }

    /** El área por nombre exacto o clave; si no, por parte del nombre (una → esa; varias → a elegir; ninguna o demasiadas → error). */
    private function buscarArea(string $texto): ?Departamento
    {
        $area = Departamento::areaPorNombre($texto) ?? Departamento::areas()->where('clave', $texto)->first();
        if ($area) {
            return $area;
        }
        $parte = addcslashes(Departamento::normalizarNombre($texto), '%_\\');
        $hay = Departamento::areas()->with('direccion', 'padre')->where('nombre_busqueda', 'like', "%{$parte}%")
            ->orderBy('nombre')->limit(41)->get();
        if ($hay->isEmpty()) {
            $this->error("No encontré ningún área con «{$texto}».");

            return null;
        }
        if ($hay->count() > 40) {
            $this->error("Hay más de 40 áreas con «{$texto}»: escribe una parte más larga del nombre.");

            return null;
        }
        if ($hay->count() === 1) {
            return $hay->first();
        }
        $opciones = $hay->mapWithKeys(fn (Departamento $d) => [$d->id => $d->ruta()])->all();
        $elegida = $this->choice('Hay '.$hay->count()." áreas con «{$texto}». ¿Cuál?", array_values($opciones));

        return $hay->firstWhere('id', array_search($elegida, $opciones, true));
    }
}
