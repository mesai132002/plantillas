<?php
namespace App\Console\Commands;

use App\Domains\Seguridad\Models\Rol;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Validator};

/**
 * Crea una cuenta de acceso (2026-12-07). Reemplaza el paso con «tinker» del manual O (O6): el proyecto no trae laravel/tinker, y
 * tinker además guarda en su historial (y en pantalla) la contraseña escrita en el código.
 *
 *     herd php artisan usuarios:crear --database=pgsql_oficial      (la oficial, con el túnel SSH abierto; manual O, O2b)
 *     herd php artisan usuarios:crear                               (tu base personal, la del .env)
 *
 * Pregunta nombre, correo, contraseña (sin enseñarla, dos veces) y rol; enseña a qué base va a escribir y pide confirmación.
 * La contraseña se guarda cifrada (User → cast «hashed») y queda un evento «usuario.creado» en la bitácora (sin la contraseña).
 * 2026-12-08: tablas en español (usuarios, roles.clave); el rol que se ofrece primero es «superadmin».
 * Más cuentas: el mismo comando, hasta que exista la pantalla de Usuarios.
 */
class CrearUsuario extends Command
{
    protected $signature = 'usuarios:crear {--database= : Conexión de config/database.php (pgsql_oficial para la oficial; vacío = la del .env)}';

    protected $description = 'Crea una cuenta de acceso con su rol (pide la contraseña sin enseñarla)';

    public function handle(Bitacora $bitacora): int
    {
        $conexion = $this->option('database') ?: config('database.default');
        if (! config("database.connections.$conexion")) {
            $this->error("No existe la conexión «{$conexion}» en config/database.php.");
            return self::FAILURE;
        }

        // Todo (Eloquent, la bitácora, la validación «unique») va a esta conexión.
        DB::setDefaultConnection($conexion);
        try {
            $db = DB::connection()->getDatabaseName();
            DB::connection()->getPdo();
        } catch (\Throwable $e) {
            $this->error("No conecta con «{$conexion}»: ".$e->getMessage());
            $this->line('¿Está abierto el túnel SSH? (manual O, O2b). ¿Corriste config:clear después de editar el .env?');
            return self::FAILURE;
        }
        $cfg = config("database.connections.$conexion");
        $this->info("Base: {$db} · conexión {$conexion} · {$cfg['host']}:{$cfg['port']}");

        $roles = Rol::orderBy('clave')->pluck('nombre', 'clave')->all();
        if (! $roles) {
            $this->error('La base no tiene roles. Primero: db:seed --class=CatalogosSeeder (manual O, O5).');
            return self::FAILURE;
        }

        $nombre = trim((string) $this->ask('Nombre'));
        $correo = mb_strtolower(trim((string) $this->ask('Correo (será el usuario para entrar)')));
        $contrasena = (string) $this->secret('Contraseña (mínimo 12 caracteres; no se ve al escribir)');
        $repetida = (string) $this->secret('Repite la contraseña');
        $rol = $this->choice('Rol', array_keys($roles), array_key_exists('superadmin', $roles) ? 'superadmin' : null);

        $v = Validator::make(
            ['nombre' => $nombre, 'correo' => $correo, 'contrasena' => $contrasena],
            ['nombre' => 'required|max:255', 'correo' => 'required|email|max:255|unique:usuarios,email', 'contrasena' => 'required|min:12'],
            ['correo.unique' => 'Ya hay una cuenta con ese correo en esta base.', 'contrasena.min' => 'La contraseña debe tener al menos 12 caracteres.']
        );
        if ($v->fails()) {
            foreach ($v->errors()->all() as $m) {
                $this->error($m);
            }
            return self::FAILURE;
        }
        if ($contrasena !== $repetida) {
            $this->error('Las dos contraseñas no coinciden.');
            return self::FAILURE;
        }

        if (! $this->confirm("¿Crear «{$correo}» con el rol «{$rol}» en la base «{$db}»?", false)) {
            $this->line('Cancelado: no se creó nada.');
            return self::SUCCESS;
        }

        $usuario = DB::transaction(function () use ($nombre, $correo, $contrasena, $rol, $bitacora) {
            $u = User::create(['nombre' => $nombre, 'email' => $correo, 'password' => $contrasena, 'activo' => true]);
            $u->roles()->attach(Rol::where('clave', $rol)->value('id'));
            $bitacora->registrar('usuario.creado', 'usuario', $u->id, ['email' => $correo, 'rol' => $rol, 'via' => 'artisan usuarios:crear']);
            return $u;
        });

        $this->info("Listo: cuenta #{$usuario->id} «{$correo}» con el rol «{$rol}» en «{$db}».");
        return self::SUCCESS;
    }
}
