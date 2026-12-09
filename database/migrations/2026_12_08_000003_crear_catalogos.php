<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Catálogos (2026-12-08). De «etapas 1-8» (catalogos_personal_tables) más codigos_asistencia, que en «etapas» era una lista fija
 * de 10 letras en un CHECK (faltaba la B). Aquí es una tabla: los 11 códigos del sistema de asistencia actual, y uno nuevo no
 * necesita migración. Valores iniciales: database/seeders/CatalogosSeeder.php (validar con RH/Jurídico/Tesorería).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipos_trabajador', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 30)->unique();
            $t->string('nombre', 100);
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });

        Schema::create('sindicatos', function (Blueprint $t) {
            $t->id();
            $t->string('nombre', 150);
            $t->string('rfc', 13)->nullable();
            $t->decimal('cuota_porcentaje', 5, 2)->default(0);
            $t->boolean('activo')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('regimenes_seguridad_social', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 30)->unique();
            $t->string('nombre', 150);
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });

        Schema::create('bancos', function (Blueprint $t) {
            $t->id();
            $t->string('clave_sat', 3)->unique();
            $t->string('nombre', 100);
            $t->string('layout_dispersion', 50)->nullable();
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });

        // Los 11 códigos (A, F, I, C, P, DF, B, D, V, R, DE). «descuenta_en_nomina»: si un registro VALIDADO con este código se
        // toma en cuenta al calcular días pagados (hoy solo F). «cuenta_como_retardo»: R (cada N retardos validados = 1 día,
        // N en parametros_sistema). Nada descuenta mientras el registro no esté validado por un usuario autorizado.
        Schema::create('codigos_asistencia', function (Blueprint $t) {
            $t->id();
            $t->unsignedSmallInteger('numero')->unique();      // 1..11, el número del sistema actual
            $t->string('clave', 3)->unique();                   // A, F, I, C, P, DF, B, D, V, R, DE
            $t->string('nombre', 100);
            $t->string('tratamiento', 150)->nullable();         // «Validar autorización», «Regla de calendario»…
            $t->string('color', 20)->default('arena');          // para la pantalla: vino|dorado|arena|ok|alerta|neutro
            $t->boolean('cuenta_como_asistencia')->default(false);
            $t->boolean('descuenta_en_nomina')->default(false);
            $t->boolean('cuenta_como_retardo')->default(false);
            $t->boolean('requiere_documento')->default(false);
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });

        Schema::create('tipos_incidencia', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 30)->unique();
            $t->string('nombre', 100);
            $t->foreignId('codigo_asistencia_id')->nullable()->constrained('codigos_asistencia'); // V, I, C, DE… que pone en el día
            $t->boolean('con_goce_sueldo')->default(false);
            $t->boolean('afecta_pago')->default(true);
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['tipos_incidencia', 'codigos_asistencia', 'bancos', 'regimenes_seguridad_social', 'sindicatos', 'tipos_trabajador'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
