<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Tesorería, CFDI y contabilidad (2026-12-08). De «etapas 1-8» (tesoreria_tables, contabilidad_tables) con estado y versión de
 * layout en el lote bancario y referencia/respuesta del PAC en el CFDI (de la base anterior). Nada simula un pago dispersado ni un
 * CFDI timbrado: las tablas guardan lo que de verdad pase cuando existan el contrato del banco y del PAC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lotes_dispersion', function (Blueprint $t) {
            $t->id();
            $t->foreignId('nomina_id')->constrained('nominas');
            $t->foreignId('banco_id')->constrained('bancos');
            $t->string('estatus', 20)->default('preparado');     // preparado | generado | enviado | pagado | rechazado
            $t->string('version_layout', 40)->nullable();
            $t->unsignedInteger('registros');
            $t->decimal('total', 16, 2);
            $t->char('hash_archivo', 64)->nullable();             // SHA-256 del layout generado
            $t->foreignId('generado_por')->constrained('usuarios');
            $t->timestampTz('enviado_en')->nullable();
            $t->timestamps();
            $t->unique(['nomina_id', 'banco_id']);
        });

        Schema::create('cfdi_recibos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('recibo_id')->unique()->constrained('recibos');
            $t->string('estatus', 15)->default('pendiente');     // pendiente | timbrado | cancelado | error
            $t->uuid('uuid')->nullable()->unique();
            $t->string('referencia_pac', 120)->nullable();
            $t->longText('xml')->nullable();
            $t->jsonb('respuesta_pac')->nullable();
            $t->text('error')->nullable();
            $t->timestampTz('timbrado_en')->nullable();
            $t->timestamps();
        });

        Schema::create('cuentas_contables', function (Blueprint $t) {
            $t->id();
            $t->string('codigo', 20)->unique();
            $t->string('nombre', 150);
            $t->string('naturaleza', 10);                         // deudora | acreedora
            $t->boolean('activa')->default(true);
            $t->timestamps();
        });

        Schema::create('polizas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('nomina_id')->unique()->constrained('nominas');
            $t->date('fecha');
            $t->string('concepto', 200);
            $t->string('estatus', 15)->default('borrador');      // borrador | registrada
            $t->timestamps();
        });

        Schema::create('poliza_partidas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('poliza_id')->constrained('polizas')->cascadeOnDelete();
            $t->foreignId('cuenta_contable_id')->constrained('cuentas_contables');
            $t->decimal('debe', 16, 2)->default(0);
            $t->decimal('haber', 16, 2)->default(0);
        });
        DB::statement('ALTER TABLE poliza_partidas ADD CONSTRAINT partida_chk CHECK (debe >= 0 AND haber >= 0 AND (debe = 0 OR haber = 0))');
        // Póliza cuadrada: se revisa al terminar la transacción (disparador diferido).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION poliza_cuadra() RETURNS trigger AS $$
            BEGIN
              IF (SELECT COALESCE(SUM(debe), 0) <> COALESCE(SUM(haber), 0) FROM poliza_partidas WHERE poliza_id = NEW.poliza_id) THEN
                RAISE EXCEPTION 'Póliza % descuadrada', NEW.poliza_id;
              END IF;
              RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;
            CREATE CONSTRAINT TRIGGER poliza_cuadra_trg AFTER INSERT OR UPDATE ON poliza_partidas
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION poliza_cuadra();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS poliza_cuadra_trg ON poliza_partidas;');
        foreach (['poliza_partidas', 'polizas', 'cuentas_contables', 'cfdi_recibos', 'lotes_dispersion'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
        DB::unprepared('DROP FUNCTION IF EXISTS poliza_cuadra();');
    }
};
