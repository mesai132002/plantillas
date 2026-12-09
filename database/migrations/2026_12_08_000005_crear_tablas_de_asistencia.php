<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Asistencia (2026-12-08). Base: «etapas 1-8» (horarios, checadas, asistencia_diaria) + lo que pide la arquitectura §3.2 D y §5:
 *
 *   horarios               entrada/salida/descanso por área, con tolerancia y límite de retardo (antes escritos en config/nomina.php)
 *   dias_festivos          código DF; para todo el Ayuntamiento (departamento_id null) o un área
 *   lotes_asistencia       cada archivo o envío: fuente, huella SHA-256 (el mismo archivo no entra dos veces), estado, quién y cuándo
 *   lote_asistencia_filas  área de revisión: cada fila con sus errores; o se aplica todo el lote o nada
 *   checadas               marcas del reloj (persona + hora, sin duplicar al reimportar)
 *   asistencia_diaria      UN registro consolidado por persona y día (como «etapas»), con quién capturó, quién lo movió al último,
 *                          la fuente que ganó (RH gana sobre el área), si lo generó el sistema, y su validación
 *   asistencia_historial   cada alta, cambio, reemplazo de RH, validación o borrado con los datos ANTERIORES completos, motivo y
 *                          usuario. De solo-agregar (mismo disparador que la bitácora). Resuelve el Hallazgo 12.
 *   cierres_asistencia     cierre del día por área; reabrir pide motivo
 *
 * Regla (Ivan, 2026-12-08): el sistema marca solo (retardo, falta por llegar tarde, descanso, festivo), pero un registro solo cuenta
 * para la nómina cuando un usuario autorizado lo VALIDÓ; RH y los jefes de área pueden poner, quitar o mover registros, y todo queda
 * en el historial.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('horarios', function (Blueprint $t) {
            $t->id();
            $t->foreignId('departamento_id')->nullable()->constrained('departamentos'); // null = horario general
            $t->string('nombre', 80);
            $t->time('entrada');
            $t->time('salida');
            $t->string('descanso', 20)->default('S,D');            // días de descanso: L,M,X,J,V,S,D
            $t->unsignedSmallInteger('tolerancia_min')->default(10);
            $t->unsignedSmallInteger('limite_falta_min')->default(30); // más tarde que esto se marca F (validable)
            $t->date('vigente_desde');
            $t->date('vigente_hasta')->nullable();
            $t->string('fundamento', 200)->nullable();
            $t->timestamps();
            $t->index(['departamento_id', 'vigente_desde']);
        });
        DB::statement('ALTER TABLE horarios ADD CONSTRAINT horarios_chk CHECK (limite_falta_min >= tolerancia_min
            AND (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde))');

        Schema::create('dias_festivos', function (Blueprint $t) {
            $t->id();
            $t->date('fecha');
            $t->string('nombre', 120);
            $t->foreignId('departamento_id')->nullable()->constrained('departamentos');
            $t->string('fundamento', 200)->nullable();
            $t->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX dias_festivos_uq ON dias_festivos (fecha, COALESCE(departamento_id, 0))');

        Schema::create('lotes_asistencia', function (Blueprint $t) {
            $t->id();
            $t->string('fuente', 20);                               // area | rh | reloj | api
            $t->string('nombre_archivo', 200)->nullable();
            $t->char('hash_archivo', 64)->nullable()->unique();
            $t->string('estatus', 15)->default('recibido');         // recibido | validado | aplicado | rechazado
            $t->unsignedInteger('filas_total')->default(0);
            $t->unsignedInteger('filas_aplicadas')->default(0);
            $t->unsignedInteger('filas_duplicadas')->default(0);
            $t->unsignedInteger('filas_con_error')->default(0);
            $t->unsignedInteger('conflictos')->default(0);
            $t->foreignId('subido_por')->nullable()->constrained('usuarios');
            $t->foreignId('aplicado_por')->nullable()->constrained('usuarios');
            $t->timestampTz('aplicado_en')->nullable();
            $t->timestamps();
        });
        DB::statement("ALTER TABLE lotes_asistencia ADD CONSTRAINT lotes_asistencia_chk CHECK (fuente IN ('area','rh','reloj','api')
            AND estatus IN ('recibido','validado','aplicado','rechazado'))");

        Schema::create('lote_asistencia_filas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lote_id')->constrained('lotes_asistencia')->cascadeOnDelete();
            $t->unsignedInteger('numero_fila');
            $t->jsonb('datos');                                     // la fila como llegó (sin nombres: matrícula, fecha, código…)
            $t->jsonb('errores')->nullable();
            $t->string('estatus', 15)->default('pendiente');        // pendiente | valida | error | duplicada | aplicada | conflicto
            $t->timestamps();
            $t->unique(['lote_id', 'numero_fila']);
        });

        Schema::create('checadas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->timestampTz('marca_en');
            $t->string('origen', 20)->default('reloj');             // reloj | manual | importacion
            $t->foreignId('lote_id')->nullable()->constrained('lotes_asistencia')->nullOnDelete();
            $t->timestamps();
            $t->unique(['empleado_id', 'marca_en']);
        });

        Schema::create('asistencia_diaria', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->date('fecha');
            $t->foreignId('codigo_asistencia_id')->constrained('codigos_asistencia');
            $t->string('fuente', 10);                               // area | rh | reloj | sistema
            $t->foreignId('departamento_id')->nullable()->constrained('departamentos'); // área que capturó
            $t->time('hora_llegada')->nullable();
            $t->unsignedSmallInteger('minutos_retardo')->default(0);
            $t->boolean('es_automatico')->default(false);           // lo propuso el sistema (descanso, festivo, reloj)
            $t->string('estatus_validacion', 12)->default('capturado'); // capturado | validado | cerrado
            $t->text('observaciones')->nullable();
            $t->string('clave_origen', 128)->nullable()->unique();  // idempotencia: la misma fila no entra dos veces
            $t->foreignId('lote_id')->nullable()->constrained('lotes_asistencia')->nullOnDelete();
            $t->foreignId('capturado_por')->nullable()->constrained('usuarios');
            $t->foreignId('modificado_por')->nullable()->constrained('usuarios'); // el último que lo movió
            $t->foreignId('validado_por')->nullable()->constrained('usuarios');
            $t->timestampTz('validado_en')->nullable();
            $t->jsonb('datos_origen')->nullable();
            $t->timestamps();
            $t->unique(['empleado_id', 'fecha']);
            $t->index(['fecha', 'departamento_id']);
            $t->index(['estatus_validacion', 'fecha']);
        });
        DB::statement("ALTER TABLE asistencia_diaria ADD CONSTRAINT asistencia_diaria_chk CHECK (
            fuente IN ('area','rh','reloj','sistema') AND estatus_validacion IN ('capturado','validado','cerrado')
            AND (estatus_validacion = 'capturado' OR validado_por IS NOT NULL))");

        Schema::create('asistencia_historial', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('asistencia_diaria_id')->nullable()->index(); // sin FK: el registro puede haberse quitado
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->date('fecha');
            $t->string('accion', 20);                               // creado | reemplazado_rh | corregido | quitado | validado | reabierto
            $t->jsonb('datos_anteriores')->nullable();
            $t->jsonb('datos_nuevos')->nullable();
            $t->text('motivo')->nullable();
            $t->foreignId('usuario_id')->nullable()->constrained('usuarios');
            $t->timestampTz('created_at', 6);   // microsegundos: ordena bien varios cambios del mismo segundo
            $t->index(['empleado_id', 'fecha']);
        });
        DB::unprepared('CREATE TRIGGER asistencia_historial_solo_agregar BEFORE UPDATE OR DELETE ON asistencia_historial
            FOR EACH ROW EXECUTE FUNCTION rechazar_cambios_solo_agregar();');

        Schema::create('cierres_asistencia', function (Blueprint $t) {
            $t->id();
            $t->foreignId('departamento_id')->constrained('departamentos');
            $t->date('fecha');
            $t->string('estatus', 10)->default('cerrado');          // cerrado | reabierto
            $t->unsignedInteger('registros')->default(0);
            $t->char('huella', 64)->nullable();                    // SHA-256 de los registros del día al cerrar
            $t->foreignId('cerrado_por')->constrained('usuarios');
            $t->timestampTz('cerrado_en');
            $t->foreignId('reabierto_por')->nullable()->constrained('usuarios');
            $t->timestampTz('reabierto_en')->nullable();
            $t->text('motivo_reapertura')->nullable();
            $t->timestamps();
            $t->unique(['departamento_id', 'fecha']);
        });
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS asistencia_historial_solo_agregar ON asistencia_historial;');
        foreach (['cierres_asistencia', 'asistencia_historial', 'asistencia_diaria', 'checadas', 'lote_asistencia_filas',
            'lotes_asistencia', 'dias_festivos', 'horarios'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
