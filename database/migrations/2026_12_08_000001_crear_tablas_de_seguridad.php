<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Seguridad y auditoría (2026-12-08). Reemplaza a «users», «roles», «permissions», «audit_events» y compañía: desde esta
 * fecha TODAS las tablas tienen nombre en español (también las de Laravel: ver config/auth.php, config/database.php → migraciones
 * y AppServiceProvider → tokens_acceso).
 *
 * - usuarios: cuentas (empleado_id se agrega en la migración de personal, cuando ya existe «empleados»).
 * - roles / permisos / rol_usuario / permiso_rol: permisos propios (sin paquetes externos), middleware «permiso:…».
 * - usuario_departamento: qué áreas puede ver o capturar cada cuenta (jefes de área). Se crea en la migración de personal.
 * - parametros_sistema: valores que cambia un administrador sin tocar código (p. ej. mostrar datos reales en la portada).
 * - bitacora_eventos: de SOLO-AGREGAR, cada evento firma al anterior (HMAC). El disparador impide modificar o borrar; la única
 *   excepción es la depuración autorizada (artisan bitacora:depurar), que primero respalda a un archivo y solo entonces borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usuarios', function (Blueprint $t) {
            $t->id();
            $t->string('nombre');
            $t->string('email')->unique();
            $t->string('password');
            $t->boolean('activo')->default(true);
            $t->rememberToken();
            $t->timestampTz('ultimo_acceso_en')->nullable();
            $t->timestamps();
        });

        // Tokens de la API (Sanctum). Modelo: App\Domains\Seguridad\Models\TokenAcceso.
        Schema::create('tokens_acceso', function (Blueprint $t) {
            $t->id();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });

        Schema::create('restablecimientos_contrasena', function (Blueprint $t) {
            $t->string('email')->primary();
            $t->string('token');
            $t->timestamp('created_at')->nullable();
        });

        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 40)->unique();
            $t->string('nombre', 120);
            $t->text('descripcion')->nullable();
            $t->timestamps();
        });

        Schema::create('permisos', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 60)->unique();
            $t->text('descripcion')->nullable();
            $t->timestamps();
        });

        Schema::create('rol_usuario', function (Blueprint $t) {
            $t->foreignId('rol_id')->constrained('roles')->cascadeOnDelete();
            $t->foreignId('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $t->primary(['rol_id', 'usuario_id']);
        });

        Schema::create('permiso_rol', function (Blueprint $t) {
            $t->foreignId('permiso_id')->constrained('permisos')->cascadeOnDelete();
            $t->foreignId('rol_id')->constrained('roles')->cascadeOnDelete();
            $t->primary(['permiso_id', 'rol_id']);
        });

        Schema::create('parametros_sistema', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 80)->unique();
            $t->jsonb('valor');
            $t->text('descripcion')->nullable();
            $t->string('fuente', 200)->nullable();              // fundamento o quién lo autorizó
            $t->foreignId('actualizado_por')->nullable()->constrained('usuarios')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('bitacora_eventos', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->foreignId('usuario_id')->nullable()->constrained('usuarios')->nullOnDelete();
            $t->string('accion', 100);
            $t->string('entidad_tipo', 100);
            $t->string('entidad_id', 100)->nullable();
            $t->text('motivo')->nullable();
            $t->jsonb('datos')->nullable();
            $t->char('hash_anterior', 64);
            $t->char('hash_evento', 64);
            // Precisión 6 (2026-12-09): Laravel crea timestamptz(0) por omisión y PostgreSQL redondeaba los microsegundos de la
            // fecha firmada; así la cadena no se podía volver a comprobar desde la base (salió en BitacoraTest).
            $t->timestampTz('created_at', 6);
            $t->index(['entidad_tipo', 'entidad_id']);
            $t->index('created_at');
        });

        // Tablas de solo-agregar (bitacora_eventos, asistencia_historial). Borrar solo se permite dentro de la transacción de
        // «bitacora:depurar», que antes escribe el respaldo y activa SET LOCAL plantillas.depuracion = 'autorizada'.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION rechazar_cambios_solo_agregar() RETURNS trigger AS $$
            BEGIN
              IF TG_OP = 'DELETE' AND current_setting('plantillas.depuracion', true) = 'autorizada' THEN
                RETURN OLD;
              END IF;
              RAISE EXCEPTION '% es de solo-agregar: no se modifica ni se borra', TG_TABLE_NAME;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER bitacora_eventos_solo_agregar BEFORE UPDATE OR DELETE ON bitacora_eventos
              FOR EACH ROW EXECUTE FUNCTION rechazar_cambios_solo_agregar();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS bitacora_eventos_solo_agregar ON bitacora_eventos;');
        foreach (['bitacora_eventos', 'parametros_sistema', 'permiso_rol', 'rol_usuario', 'permisos', 'roles',
            'restablecimientos_contrasena', 'tokens_acceso', 'usuarios'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS rechazar_cambios_solo_agregar();');
    }
};
