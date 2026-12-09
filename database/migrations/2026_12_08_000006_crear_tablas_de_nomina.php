<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Nómina (2026-12-08). Base: «etapas 1-8» (nomina_tables) con lo que aportaba la base anterior y las reglas del proyecto:
 * - conceptos_nomina versionados por vigencia (antes payroll_concepts; en «etapas» los conceptos estaban en código).
 * - nominas con VERSIÓN: recalcular no borra; la anterior queda «reemplazada» y se prepara una nueva (Ivan, 2026-12-08).
 *   Una sola versión vigente por periodo (índice parcial). Estados: borrador → calculada → enviada → autorizada → cerrada.
 * - Separación de funciones también en la base: quien crea o calcula no autoriza (CHECK).
 * - Lo cerrado no se toca (disparadores): una nómina cerrada o reemplazada no cambia y ninguna se borra; sus recibos y líneas solo
 *   se escriben mientras la nómina está en «borrador».
 * - recibos con «snapshot» (nombramiento y sueldo usados) y los días/faltas/retardos VALIDADOS que se tomaron en cuenta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('periodos_nomina', function (Blueprint $t) {
            $t->id();
            $t->smallInteger('anio');
            $t->smallInteger('numero');
            $t->string('periodicidad', 15);                      // semanal | quincenal | mensual
            $t->string('tipo', 20)->default('ordinaria');        // ordinaria | extraordinaria | aguinaldo | prima_vacacional
            $t->date('fecha_inicio');
            $t->date('fecha_fin');
            $t->date('fecha_pago');
            $t->string('estatus', 15)->default('abierto');       // abierto | cerrado
            $t->timestamps();
            $t->unique(['anio', 'numero', 'periodicidad', 'tipo']);
        });
        DB::statement('ALTER TABLE periodos_nomina ADD CONSTRAINT periodos_fechas_chk CHECK (fecha_fin >= fecha_inicio)');
        Schema::table('incidencias', fn (Blueprint $t) => $t->foreign('periodo_nomina_id')->references('id')->on('periodos_nomina'));

        Schema::create('conceptos_nomina', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 30);
            $t->string('nombre', 150);
            $t->string('naturaleza', 15);                        // percepcion | deduccion
            $t->string('metodo_calculo', 30);                    // fijo | porcentaje_sueldo | sueldo_por_dias_pagados
            $t->decimal('valor', 18, 6)->default(0);
            $t->boolean('gravable')->default(false);
            $t->string('partida_presupuestal', 50)->nullable();
            $t->string('fundamento', 200)->nullable();
            $t->date('vigente_desde');
            $t->date('vigente_hasta')->nullable();
            $t->boolean('activo')->default(true);
            $t->timestamps();
            $t->unique(['clave', 'vigente_desde']);
        });
        DB::statement("ALTER TABLE conceptos_nomina ADD CONSTRAINT conceptos_chk CHECK (naturaleza IN ('percepcion','deduccion')
            AND (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde))");

        Schema::create('nominas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('periodo_nomina_id')->constrained('periodos_nomina');
            $t->unsignedSmallInteger('version')->default(1);
            $t->string('estatus', 15)->default('borrador');      // borrador | calculada | enviada | autorizada | cerrada | reemplazada
            $t->unsignedInteger('total_empleados')->default(0);
            $t->decimal('total_percepciones', 16, 2)->default(0);
            $t->decimal('total_deducciones', 16, 2)->default(0);
            $t->decimal('total_neto', 16, 2)->default(0);
            $t->foreignId('creada_por')->constrained('usuarios');
            $t->foreignId('calculada_por')->nullable()->constrained('usuarios');
            $t->foreignId('enviada_por')->nullable()->constrained('usuarios');
            $t->foreignId('autorizada_por')->nullable()->constrained('usuarios');
            $t->foreignId('cerrada_por')->nullable()->constrained('usuarios');
            $t->timestampTz('calculada_en')->nullable();
            $t->timestampTz('enviada_en')->nullable();
            $t->timestampTz('autorizada_en')->nullable();
            $t->timestampTz('cerrada_en')->nullable();
            $t->foreignId('reemplaza_a_id')->nullable()->constrained('nominas'); // la versión anterior (que quedó «reemplazada»)
            $t->text('motivo_reemplazo')->nullable();
            $t->timestamps();
            $t->unique(['periodo_nomina_id', 'version']);
        });
        DB::statement("ALTER TABLE nominas ADD CONSTRAINT nominas_estatus_chk CHECK (estatus IN
            ('borrador','calculada','enviada','autorizada','cerrada','reemplazada'))");
        DB::statement("CREATE UNIQUE INDEX nominas_periodo_vigente_uq ON nominas (periodo_nomina_id) WHERE estatus <> 'reemplazada'");
        DB::statement('ALTER TABLE nominas ADD CONSTRAINT nominas_sod_chk CHECK (autorizada_por IS NULL OR
            (autorizada_por <> creada_por AND (calculada_por IS NULL OR autorizada_por <> calculada_por)))');

        Schema::create('recibos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('nomina_id')->constrained('nominas');
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->foreignId('nombramiento_id')->constrained('nombramientos');
            $t->decimal('dias_pagados', 5, 2);
            $t->unsignedSmallInteger('faltas_validadas')->default(0);
            $t->unsignedSmallInteger('retardos_validados')->default(0);
            $t->decimal('total_percepciones', 14, 2);
            $t->decimal('total_deducciones', 14, 2);
            $t->decimal('neto', 14, 2);
            $t->jsonb('snapshot');
            $t->timestamps();
            $t->unique(['nomina_id', 'nombramiento_id']);
        });
        DB::statement('ALTER TABLE recibos ADD CONSTRAINT recibos_neto_chk CHECK (neto = total_percepciones - total_deducciones AND neto >= 0)');

        Schema::create('recibo_lineas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('recibo_id')->constrained('recibos');
            $t->foreignId('concepto_nomina_id')->nullable()->constrained('conceptos_nomina');
            $t->string('concepto_clave', 30);
            $t->string('descripcion', 150);
            $t->string('naturaleza', 15);
            $t->decimal('base', 14, 4)->default(0);
            $t->decimal('cantidad', 10, 4)->default(1);
            $t->decimal('importe', 14, 2);
            $t->timestamps();
            $t->index(['recibo_id', 'concepto_clave']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION proteger_nominas() RETURNS trigger AS $$
            BEGIN
              IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'Una nómina no se borra: se reemplaza por una nueva versión';
              END IF;
              IF OLD.estatus IN ('cerrada', 'reemplazada') THEN
                RAISE EXCEPTION 'La nómina % (versión %) está %: no se modifica', OLD.id, OLD.version, OLD.estatus;
              END IF;
              RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER nominas_proteger BEFORE UPDATE OR DELETE ON nominas FOR EACH ROW EXECUTE FUNCTION proteger_nominas();

            CREATE OR REPLACE FUNCTION proteger_recibos() RETURNS trigger AS $$
            DECLARE v_estatus text;
            BEGIN
              IF TG_TABLE_NAME = 'recibos' THEN
                SELECT n.estatus INTO v_estatus FROM nominas n WHERE n.id = COALESCE(NEW.nomina_id, OLD.nomina_id);
              ELSE
                SELECT n.estatus INTO v_estatus FROM recibos r JOIN nominas n ON n.id = r.nomina_id
                 WHERE r.id = COALESCE(NEW.recibo_id, OLD.recibo_id);
              END IF;
              IF v_estatus IS DISTINCT FROM 'borrador' THEN
                RAISE EXCEPTION 'Los recibos solo se escriben con la nómina en borrador (está %)', v_estatus;
              END IF;
              IF TG_OP = 'DELETE' THEN RETURN OLD; END IF;
              RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            CREATE TRIGGER recibos_proteger BEFORE INSERT OR UPDATE OR DELETE ON recibos FOR EACH ROW EXECUTE FUNCTION proteger_recibos();
            CREATE TRIGGER recibo_lineas_proteger BEFORE INSERT OR UPDATE OR DELETE ON recibo_lineas FOR EACH ROW EXECUTE FUNCTION proteger_recibos();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS recibo_lineas_proteger ON recibo_lineas; DROP TRIGGER IF EXISTS recibos_proteger ON recibos;
            DROP TRIGGER IF EXISTS nominas_proteger ON nominas;');
        Schema::table('incidencias', fn (Blueprint $t) => $t->dropForeign(['periodo_nomina_id']));
        foreach (['recibo_lineas', 'recibos', 'nominas', 'conceptos_nomina', 'periodos_nomina'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS proteger_recibos(); DROP FUNCTION IF EXISTS proteger_nominas();');
    }
};
