<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Personal (2026-12-08). De «etapas 1-8» (empleados_tables y nombramientos_tables) con lo que aportaba la base anterior:
 * - nombramientos: + tipo_nombramiento (definitivo/interino/temporal/eventual, arquitectura §2.4), + compensacion_mensual separada
 *   del sueldo base, + documento_fundamento (con qué se acredita el derecho a cobrar).
 * - incidencias: + folio, documento_ref, autorizado_por/autorizado_en (vacaciones, incapacidades y permisos con evidencia).
 * - usuarios.empleado_id y usuario_departamento (áreas que puede ver/capturar cada cuenta: jefes de área).
 * CURP, RFC, NSS y CLABE van cifrados con APP_KEY (cast «encrypted»); la CURP se busca y se hace única por curp_hash (HMAC).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('empleados', function (Blueprint $t) {
            $t->id();
            $t->string('numero_empleado', 20)->unique();        // matrícula institucional
            $t->text('curp');
            $t->char('curp_hash', 64)->unique();
            $t->text('rfc')->nullable();
            $t->text('nss')->nullable();
            $t->string('nombre', 100);
            $t->string('apellido_paterno', 100);
            $t->string('apellido_materno', 100)->nullable();
            $t->date('fecha_nacimiento');
            $t->char('sexo', 1);
            $t->string('email', 150)->nullable();
            $t->string('telefono', 20)->nullable();
            $t->string('calle', 150)->nullable();
            $t->string('numero_exterior', 20)->nullable();
            $t->string('numero_interior', 20)->nullable();
            $t->string('colonia', 100)->nullable();
            $t->string('codigo_postal', 5)->nullable();
            $t->string('municipio', 100)->nullable();
            $t->string('estado', 100)->nullable();
            $t->string('estatus', 20)->default('activo');      // activo | baja | licencia
            $t->timestamps();
            $t->softDeletes();
            $t->index(['apellido_paterno', 'apellido_materno', 'nombre']);
            $t->index('estatus');
        });
        DB::statement("ALTER TABLE empleados ADD CONSTRAINT empleados_estatus_chk CHECK (estatus IN ('activo','baja','licencia'))");
        DB::statement("ALTER TABLE empleados ADD CONSTRAINT empleados_sexo_chk CHECK (sexo IN ('H','M','X'))");

        Schema::create('empleado_cuentas_bancarias', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->foreignId('banco_id')->constrained('bancos');
            $t->text('clabe');                                   // cifrada
            $t->string('clabe_ultimos4', 4);                     // lo único que se enseña en pantalla
            $t->boolean('principal')->default(false);
            $t->boolean('activo')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        DB::statement('CREATE UNIQUE INDEX cuentas_principal_uq ON empleado_cuentas_bancarias (empleado_id)
            WHERE principal AND activo AND deleted_at IS NULL');

        Schema::create('empleado_dependientes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->string('nombre', 150);
            $t->string('parentesco', 30);
            $t->date('fecha_nacimiento')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('nombramientos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->foreignId('plaza_id')->constrained('plazas');
            $t->foreignId('tipo_trabajador_id')->constrained('tipos_trabajador');
            $t->foreignId('sindicato_id')->nullable()->constrained('sindicatos');
            $t->foreignId('regimen_seguridad_social_id')->constrained('regimenes_seguridad_social');
            $t->foreignId('nivel_salarial_id')->constrained('niveles_salariales');
            $t->string('tipo_nombramiento', 20)->default('definitivo'); // definitivo | interino | temporal | eventual
            $t->decimal('sueldo_mensual', 14, 2);                 // lo pactado al momento del nombramiento
            $t->decimal('compensacion_mensual', 14, 2)->default(0);
            $t->string('periodicidad', 15);                       // semanal | quincenal | mensual
            $t->date('fecha_ingreso_antiguedad');
            $t->date('fecha_inicio');
            $t->date('fecha_fin')->nullable();
            $t->string('estatus', 20)->default('vigente');        // vigente | terminado
            $t->string('documento_fundamento', 200)->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['empleado_id', 'fecha_fin']);
            $t->index('tipo_trabajador_id');
        });
        DB::statement('ALTER TABLE nombramientos ADD CONSTRAINT nombramientos_fechas_chk CHECK (fecha_fin IS NULL OR fecha_fin >= fecha_inicio)');
        DB::statement('ALTER TABLE nombramientos ADD CONSTRAINT nombramientos_importes_chk CHECK (sueldo_mensual >= 0 AND compensacion_mensual >= 0)');
        DB::statement("ALTER TABLE nombramientos ADD CONSTRAINT nombramientos_periodicidad_chk CHECK (periodicidad IN ('semanal','quincenal','mensual'))");
        // Una plaza solo tiene un nombramiento abierto a la vez
        DB::statement('CREATE UNIQUE INDEX nombramientos_plaza_vigente_uq ON nombramientos (plaza_id) WHERE fecha_fin IS NULL AND deleted_at IS NULL');

        Schema::create('movimientos_personal', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->foreignId('nombramiento_id')->nullable()->constrained('nombramientos');
            $t->string('tipo', 30);                               // alta | baja | cambio_sueldo | cambio_plaza | licencia | reingreso
            $t->date('fecha_efectiva');
            $t->text('motivo')->nullable();
            $t->string('documento_ref', 100)->nullable();
            $t->jsonb('datos')->nullable();                       // antes / después
            $t->foreignId('registrado_por')->nullable()->constrained('usuarios');
            $t->foreignId('autorizado_por')->nullable()->constrained('usuarios');
            $t->timestamps();
            $t->index(['empleado_id', 'fecha_efectiva']);
        });

        // Vacaciones, incapacidades, comisiones, permisos y días económicos por rango de fechas (hoja «Periodos» del Excel).
        Schema::create('incidencias', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->foreignId('tipo_incidencia_id')->constrained('tipos_incidencia');
            $t->date('fecha_inicio');
            $t->date('fecha_fin');
            $t->decimal('dias', 5, 2);
            $t->string('folio', 40)->nullable();
            $t->string('documento_ref', 150)->nullable();
            $t->text('observaciones')->nullable();
            $t->unsignedBigInteger('periodo_nomina_id')->nullable()->index(); // FK en la migración de nómina
            $t->foreignId('registrado_por')->nullable()->constrained('usuarios');
            $t->foreignId('autorizado_por')->nullable()->constrained('usuarios');
            $t->timestampTz('autorizado_en')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['empleado_id', 'fecha_inicio']);
        });
        DB::statement('ALTER TABLE incidencias ADD CONSTRAINT incidencias_fechas_chk CHECK (fecha_fin >= fecha_inicio AND dias >= 0)');

        Schema::table('usuarios', function (Blueprint $t) {
            $t->foreignId('empleado_id')->nullable()->after('id')->constrained('empleados')->nullOnDelete();
        });

        // Áreas autorizadas por cuenta. Un jefe de área solo ve y captura las suyas; RH y superadmin, todas (por permiso).
        Schema::create('usuario_departamento', function (Blueprint $t) {
            $t->foreignId('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $t->foreignId('departamento_id')->constrained('departamentos')->cascadeOnDelete();
            $t->boolean('puede_capturar')->default(true);
            $t->timestamps();
            $t->primary(['usuario_id', 'departamento_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usuario_departamento');
        Schema::table('usuarios', fn (Blueprint $t) => $t->dropConstrainedForeignId('empleado_id'));
        foreach (['incidencias', 'movimientos_personal', 'nombramientos', 'empleado_dependientes', 'empleado_cuentas_bancarias', 'empleados'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
