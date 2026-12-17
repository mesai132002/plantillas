<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Horarios por capas, hora de salida y permisos por horas (2026-12-16, A3f; decisiones de Ivan del mismo día).
 *
 *   horarios           + tipo_trabajador_id, puesto_id, empleado_id: a quién aplica. De lo más particular a lo general gana:
 *                        persona > puesto > área + tipo de trabajador > área > tipo de trabajador > general (todo vacío).
 *                        + tolerancia_salida_min: minutos antes de la hora de salida que todavía no se marcan.
 *   asistencia_diaria  + hora_salida (opcional): con la de llegada, la pantalla revisa si cumplió la jornada.
 *   incidencias        + hora_inicio / hora_fin: permiso por horas de UN día (llegar tarde o salir antes con permiso).
 *                        Lo registra el área; solo cuenta cuando RH lo autoriza (autorizado_por). Si RH lo rechaza:
 *                        rechazado_por, rechazado_en y motivo_rechazo (nunca las dos cosas).
 * Solo columnas nuevas que pueden ir vacías: no cambia nada de lo que ya hay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('horarios', function (Blueprint $t) {
            $t->foreignId('tipo_trabajador_id')->nullable()->after('departamento_id')->constrained('tipos_trabajador');
            $t->foreignId('puesto_id')->nullable()->after('tipo_trabajador_id')->constrained('puestos');
            $t->foreignId('empleado_id')->nullable()->after('puesto_id')->constrained('empleados');
            $t->unsignedSmallInteger('tolerancia_salida_min')->default(0)->after('limite_falta_min');
            $t->index(['empleado_id', 'vigente_desde']);
        });
        // Una persona o un puesto van solos; área y tipo de trabajador se pueden juntar.
        DB::statement('ALTER TABLE horarios ADD CONSTRAINT horarios_capa_chk CHECK (
            (empleado_id IS NULL OR (departamento_id IS NULL AND tipo_trabajador_id IS NULL AND puesto_id IS NULL))
            AND (puesto_id IS NULL OR (departamento_id IS NULL AND tipo_trabajador_id IS NULL)))');
        DB::statement('ALTER TABLE horarios ADD CONSTRAINT horarios_horas_chk CHECK (entrada <> salida)');

        Schema::table('asistencia_diaria', function (Blueprint $t) {
            $t->time('hora_salida')->nullable()->after('hora_llegada');
        });

        Schema::table('incidencias', function (Blueprint $t) {
            $t->time('hora_inicio')->nullable()->after('fecha_fin');
            $t->time('hora_fin')->nullable()->after('hora_inicio');
            $t->foreignId('rechazado_por')->nullable()->after('autorizado_en')->constrained('usuarios');
            $t->timestampTz('rechazado_en')->nullable()->after('rechazado_por');
            $t->text('motivo_rechazo')->nullable()->after('rechazado_en');
        });
        DB::statement('ALTER TABLE incidencias ADD CONSTRAINT incidencias_horas_chk CHECK (
            (hora_inicio IS NULL AND hora_fin IS NULL)
            OR (hora_inicio IS NOT NULL AND hora_fin IS NOT NULL AND hora_inicio < hora_fin AND fecha_inicio = fecha_fin))');
        DB::statement('ALTER TABLE incidencias ADD CONSTRAINT incidencias_decision_chk CHECK (autorizado_por IS NULL OR rechazado_por IS NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE incidencias DROP CONSTRAINT IF EXISTS incidencias_decision_chk');
        DB::statement('ALTER TABLE incidencias DROP CONSTRAINT IF EXISTS incidencias_horas_chk');
        Schema::table('incidencias', function (Blueprint $t) {
            $t->dropConstrainedForeignId('rechazado_por');
            $t->dropColumn(['hora_inicio', 'hora_fin', 'rechazado_en', 'motivo_rechazo']);
        });
        Schema::table('asistencia_diaria', fn (Blueprint $t) => $t->dropColumn('hora_salida'));
        DB::statement('ALTER TABLE horarios DROP CONSTRAINT IF EXISTS horarios_horas_chk');
        DB::statement('ALTER TABLE horarios DROP CONSTRAINT IF EXISTS horarios_capa_chk');
        Schema::table('horarios', function (Blueprint $t) {
            $t->dropIndex(['empleado_id', 'vigente_desde']);
            $t->dropConstrainedForeignId('empleado_id');
            $t->dropConstrainedForeignId('puesto_id');
            $t->dropConstrainedForeignId('tipo_trabajador_id');
            $t->dropColumn('tolerancia_salida_min');
        });
    }
};
