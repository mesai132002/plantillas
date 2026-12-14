<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Estructura organizacional y plazas (2026-12-08), de la versión «etapas 1-8» (organizacion_tables) con dos agregados:
 * niveles_salariales.fundamento (de dónde sale el sueldo: tabulador, presupuesto) y departamentos.responsable (texto, sin datos
 * personales: el puesto del jefe de área). Persona (empleados), plaza (plazas) y adscripción (nombramientos) nunca son lo mismo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dependencias', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 20)->unique();
            $t->string('nombre', 150);
            $t->boolean('activo')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('departamentos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('dependencia_id')->constrained('dependencias');
            $t->foreignId('parent_id')->nullable()->constrained('departamentos');
            $t->string('clave', 20);
            $t->string('nombre', 150);
            $t->string('responsable', 150)->nullable();          // puesto, no nombre de persona
            $t->boolean('activo')->default(true);
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['dependencia_id', 'clave']);
        });

        Schema::create('puestos', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 20)->unique();
            $t->string('nombre', 150);
            $t->unsignedSmallInteger('nivel_jerarquico')->default(0);
            $t->boolean('es_confianza')->default(false);
            $t->boolean('activo')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });

        // Tabulador con vigencia: un cambio de sueldo es un renglón nuevo, nunca se reescribe el anterior.
        Schema::create('niveles_salariales', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 20);
            $t->string('descripcion', 150)->nullable();
            $t->decimal('sueldo_mensual', 14, 2);
            $t->date('vigente_desde');
            $t->date('vigente_hasta')->nullable();
            $t->string('fundamento', 200)->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['clave', 'vigente_desde']);
        });
        DB::statement('ALTER TABLE niveles_salariales ADD CONSTRAINT niveles_vigencia_chk
            CHECK (vigente_hasta IS NULL OR vigente_hasta >= vigente_desde)');

        Schema::create('plazas', function (Blueprint $t) {
            $t->id();
            $t->string('clave_presupuestal', 40)->unique();
            $t->foreignId('puesto_id')->constrained('puestos');
            $t->foreignId('departamento_id')->constrained('departamentos');
            $t->foreignId('nivel_salarial_id')->constrained('niveles_salariales');
            $t->string('estatus', 20)->default('vacante');       // ocupada | vacante | congelada
            $t->timestamps();
            $t->softDeletes();
            $t->index('estatus');
        });
        DB::statement("ALTER TABLE plazas ADD CONSTRAINT plazas_estatus_chk CHECK (estatus IN ('ocupada','vacante','congelada'))");
    }

    public function down(): void
    {
        foreach (['plazas', 'niveles_salariales', 'puestos', 'departamentos', 'dependencias'] as $tabla) {
            Schema::dropIfExists($tabla);
        }
    }
};
