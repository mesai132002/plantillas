<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * La base con la forma del Excel oficial de RH (2026-12-18, A7; decisiones D5, D6, D7, D12 y D14 de Ivan y sus respuestas a P13 y
 * P14). Solo agrega, afloja, renombra o MUEVE columnas: ningún dato se pierde.
 *
 *   dependencias              → direcciones (D7); departamentos.dependencia_id → direccion_id.
 *   departamentos             + nivel (subdireccion | area): Dirección › Subdirección › Área (parent_id = su subdirección);
 *                               + nombre_busqueda (MAYÚSCULAS, sin acentos ni dobles espacios; único entre las áreas vivas) para
 *                               encontrar el área por el NOMBRE que da RH.
 *   tipos_nomina (nueva)      CONFIANZA, MECANIZADA, LISTA_RAYA, POLICIA (columna NOMINA del Excel). tipos_trabajador se queda.
 *   empleados                 numero_empleado → matricula (D7); + nombre_completo (como lo da RH); nombre y apellido paterno
 *                               opcionales. CURP, RFC, NSS, nacimiento y sexo se MUEVEN a datos_personales (con sus valores).
 *   datos_personales (nueva)  D14: una por persona, todo opcional. CURP/RFC/NSS cifrados con APP_KEY (como antes) y curp_hash.
 *   puestos                   + categoria (CATEGORIA del Excel).
 *   adscripciones (nueva)     Dónde trabaja cada quien: área, puesto, tipo de nómina, tipo de trabajador (opcional), desde, hasta,
 *                               fuente y lote; ASISTENCIA_APLICADA, CASO_ESPECIAL y OBSERVACIONES_ADMIN tal cual. Una abierta por
 *                               persona. Se llena con los nombramientos que ya hay (fuente «nombramiento»).
 *   horarios                  La capa «tipo» usa el TIPO DE NÓMINA (tipo_nomina_id); tipo_trabajador_id sale. Si un horario ya
 *                               usaba un tipo de trabajador, pasa a su tipo de nómina (CONFIANZA y LISTA_RAYA); con otro tipo, la
 *                               migración se detiene y dice cuál.
 *   lotes_plantilla           + lote_plantilla_filas (nuevas): cada carga de la plantilla de RH (A8).
 *   incidencias               + datos_origen (hoja y renglón de la hoja Periodos).
 *   tiempo_extra (nueva)      D12/P14: por persona y día, minutos después de la salida y minutos que debe. Solo aviso, nunca pago.
 *   solicitudes_tiempo_extra  (nueva) la hoja Tiempo_extra: autorización previa.
 *   usuarios                  + matricula (para entrar con ella), + debe_cambiar_contrasena y la contraseña temporal (P13: la
 *                               cuenta que crea la carga no entra hasta que RH le genera una). email y password pueden ir vacíos.
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1. Direcciones
        Schema::rename('dependencias', 'direcciones');
        DB::statement('ALTER TABLE direcciones RENAME CONSTRAINT dependencias_pkey TO direcciones_pkey');
        DB::statement('ALTER INDEX IF EXISTS dependencias_clave_unique RENAME TO direcciones_clave_unique');
        DB::statement('ALTER SEQUENCE IF EXISTS dependencias_id_seq RENAME TO direcciones_id_seq');
        Schema::table('departamentos', fn (Blueprint $t) => $t->renameColumn('dependencia_id', 'direccion_id'));
        DB::statement('ALTER TABLE departamentos RENAME CONSTRAINT departamentos_dependencia_id_foreign TO departamentos_direccion_id_foreign');
        DB::statement('ALTER INDEX IF EXISTS departamentos_dependencia_id_clave_unique RENAME TO departamentos_direccion_id_clave_unique');

        // 2. Subdirección › Área
        Schema::table('departamentos', function (Blueprint $t) {
            $t->string('nivel', 15)->default('area')->after('parent_id');
            $t->string('nombre_busqueda', 200)->nullable()->after('nombre');
        });
        DB::statement("ALTER TABLE departamentos ADD CONSTRAINT departamentos_nivel_chk CHECK (nivel IN ('subdireccion','area'))");
        foreach (DB::table('departamentos')->get(['id', 'nombre']) as $d) {
            DB::table('departamentos')->where('id', $d->id)->update(['nombre_busqueda' => self::normalizar($d->nombre)]);
        }
        DB::statement("CREATE UNIQUE INDEX departamentos_area_nombre_uq ON departamentos (nombre_busqueda) WHERE nivel = 'area' AND deleted_at IS NULL");

        // 3. Tipos de nómina
        Schema::create('tipos_nomina', function (Blueprint $t) {
            $t->id();
            $t->string('clave', 30)->unique();
            $t->string('nombre', 100);
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });
        foreach ([['CONFIANZA', 'Confianza'], ['MECANIZADA', 'Mecanizada'], ['LISTA_RAYA', 'Lista de raya'], ['POLICIA', 'Policía']] as [$clave, $nombre]) {
            DB::table('tipos_nomina')->insert(['clave' => $clave, 'nombre' => $nombre, 'activo' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        // 4. Datos personales (se mueven con sus valores) y la persona como la da RH
        Schema::create('datos_personales', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->unique()->constrained('empleados');
            $t->text('curp')->nullable();                          // cifrada
            $t->char('curp_hash', 64)->nullable();
            $t->text('rfc')->nullable();                           // cifrado
            $t->text('nss')->nullable();                           // cifrado
            $t->date('fecha_nacimiento')->nullable();
            $t->char('sexo', 1)->nullable();
            $t->foreignId('capturado_por')->nullable()->constrained('usuarios');
            $t->timestamps();
        });
        DB::statement('CREATE UNIQUE INDEX datos_personales_curp_uq ON datos_personales (curp_hash) WHERE curp_hash IS NOT NULL');
        DB::statement("ALTER TABLE datos_personales ADD CONSTRAINT datos_personales_sexo_chk CHECK (sexo IS NULL OR sexo IN ('H','M','X'))");
        DB::statement('INSERT INTO datos_personales (empleado_id, curp, curp_hash, rfc, nss, fecha_nacimiento, sexo, created_at, updated_at)
            SELECT id, curp, curp_hash, rfc, nss, fecha_nacimiento, sexo, now(), now() FROM empleados');

        DB::statement('ALTER TABLE empleados DROP CONSTRAINT IF EXISTS empleados_sexo_chk');
        Schema::table('empleados', function (Blueprint $t) {
            $t->dropUnique(['curp_hash']);
            $t->dropColumn(['curp', 'curp_hash', 'rfc', 'nss', 'fecha_nacimiento', 'sexo']);
        });
        Schema::table('empleados', fn (Blueprint $t) => $t->renameColumn('numero_empleado', 'matricula'));
        DB::statement('ALTER INDEX IF EXISTS empleados_numero_empleado_unique RENAME TO empleados_matricula_unique');
        DB::statement('ALTER TABLE empleados ALTER COLUMN matricula TYPE varchar(30)');
        Schema::table('empleados', fn (Blueprint $t) => $t->string('nombre_completo', 255)->nullable()->after('matricula'));
        DB::statement("UPDATE empleados SET nombre_completo = trim(concat_ws(' ', nombre, apellido_paterno, apellido_materno))");
        DB::statement('ALTER TABLE empleados ALTER COLUMN nombre_completo SET NOT NULL');
        DB::statement('ALTER TABLE empleados ALTER COLUMN nombre DROP NOT NULL');
        DB::statement('ALTER TABLE empleados ALTER COLUMN apellido_paterno DROP NOT NULL');

        // 5. Puestos
        Schema::table('puestos', fn (Blueprint $t) => $t->string('categoria', 150)->nullable()->after('nombre'));

        // 6. Cargas de la plantilla de RH (A8)
        Schema::create('lotes_plantilla', function (Blueprint $t) {
            $t->id();
            $t->string('nombre_archivo', 200);
            $t->char('hash_archivo', 64);
            $t->date('fecha_corte')->nullable();                   // «Generado: 02/12» del Excel
            $t->string('estatus', 15)->default('revisado');        // revisado | aplicado | descartado
            $t->jsonb('conteos')->nullable();                      // altas, cambios, sin cambio, ya no viene, errores…
            $t->foreignId('subido_por')->nullable()->constrained('usuarios');
            $t->foreignId('aplicado_por')->nullable()->constrained('usuarios');
            $t->timestampTz('aplicado_en')->nullable();
            $t->timestamps();
            $t->index('hash_archivo');
        });
        DB::statement("ALTER TABLE lotes_plantilla ADD CONSTRAINT lotes_plantilla_chk CHECK (estatus IN ('revisado','aplicado','descartado'))");

        Schema::create('lote_plantilla_filas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('lote_id')->constrained('lotes_plantilla')->cascadeOnDelete();
            $t->string('hoja', 40);
            $t->unsignedInteger('numero_fila');
            $t->string('matricula', 30)->nullable();
            $t->string('accion', 20);                               // alta | cambio | sin_cambio | ya_no_viene | error
            $t->jsonb('datos')->nullable();
            $t->jsonb('errores')->nullable();
            $t->timestamps();
            $t->unique(['lote_id', 'hoja', 'numero_fila']);
            $t->index(['lote_id', 'accion']);
        });
        DB::statement("ALTER TABLE lote_plantilla_filas ADD CONSTRAINT lote_plantilla_filas_chk CHECK (accion IN ('alta','cambio','sin_cambio','ya_no_viene','error'))");

        // 7. Adscripciones (dónde trabaja hoy cada quien; el nombramiento sigue siendo de Nómina)
        Schema::create('adscripciones', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->foreignId('departamento_id')->constrained('departamentos');
            $t->foreignId('puesto_id')->nullable()->constrained('puestos');
            $t->foreignId('tipo_nomina_id')->nullable()->constrained('tipos_nomina');
            $t->foreignId('tipo_trabajador_id')->nullable()->constrained('tipos_trabajador');
            $t->date('fecha_inicio');
            $t->date('fecha_fin')->nullable();
            $t->string('fuente', 20);                               // plantilla_rh | pantalla | api | nombramiento
            $t->foreignId('lote_plantilla_id')->nullable()->constrained('lotes_plantilla');
            $t->string('asistencia_aplicada', 100)->nullable();     // tal cual del Excel, hasta que RH diga qué es
            $t->string('caso_especial', 200)->nullable();
            $t->text('observaciones_admin')->nullable();
            $t->foreignId('registrado_por')->nullable()->constrained('usuarios');
            $t->timestamps();
            $t->index(['empleado_id', 'fecha_inicio']);
            $t->index(['departamento_id', 'fecha_inicio']);
        });
        DB::statement('ALTER TABLE adscripciones ADD CONSTRAINT adscripciones_fechas_chk CHECK (fecha_fin IS NULL OR fecha_fin >= fecha_inicio)');
        DB::statement("ALTER TABLE adscripciones ADD CONSTRAINT adscripciones_fuente_chk CHECK (fuente IN ('plantilla_rh','pantalla','api','nombramiento'))");
        DB::statement('CREATE UNIQUE INDEX adscripciones_abierta_uq ON adscripciones (empleado_id) WHERE fecha_fin IS NULL');

        // Las que ya hay: de los nombramientos (las cerradas todas; de las abiertas, la más reciente de cada persona).
        $tipoNomina = "(SELECT tn.id FROM tipos_trabajador tt JOIN tipos_nomina tn ON tn.clave = tt.clave WHERE tt.id = n.tipo_trabajador_id)";
        DB::statement("INSERT INTO adscripciones (empleado_id, departamento_id, puesto_id, tipo_nomina_id, tipo_trabajador_id, fecha_inicio, fecha_fin, fuente, created_at, updated_at)
            SELECT n.empleado_id, p.departamento_id, p.puesto_id, {$tipoNomina}, n.tipo_trabajador_id, n.fecha_inicio, n.fecha_fin, 'nombramiento', now(), now()
            FROM nombramientos n JOIN plazas p ON p.id = n.plaza_id WHERE n.deleted_at IS NULL AND n.fecha_fin IS NOT NULL");
        DB::statement("INSERT INTO adscripciones (empleado_id, departamento_id, puesto_id, tipo_nomina_id, tipo_trabajador_id, fecha_inicio, fecha_fin, fuente, created_at, updated_at)
            SELECT DISTINCT ON (n.empleado_id) n.empleado_id, p.departamento_id, p.puesto_id, {$tipoNomina}, n.tipo_trabajador_id, n.fecha_inicio, NULL, 'nombramiento', now(), now()
            FROM nombramientos n JOIN plazas p ON p.id = n.plaza_id WHERE n.deleted_at IS NULL AND n.fecha_fin IS NULL
            ORDER BY n.empleado_id, n.fecha_inicio DESC, n.id DESC");

        // 8. Horarios: la capa «tipo» es el tipo de nómina
        Schema::table('horarios', fn (Blueprint $t) => $t->foreignId('tipo_nomina_id')->nullable()->after('departamento_id')->constrained('tipos_nomina'));
        $sinPar = DB::table('horarios as h')->join('tipos_trabajador as tt', 'tt.id', '=', 'h.tipo_trabajador_id')
            ->leftJoin('tipos_nomina as tn', 'tn.clave', '=', 'tt.clave')->whereNull('tn.id')->pluck('h.nombre')->all();
        if ($sinPar !== []) {
            throw new RuntimeException('Estos horarios usan un tipo de trabajador que no es tipo de nómina: '.implode(', ', $sinPar)
                .'. Termínalos o cámbialos a «Un área» antes de migrar (o pásame cuál tipo de nómina les toca).');
        }
        DB::statement('UPDATE horarios h SET tipo_nomina_id = tn.id FROM tipos_trabajador tt JOIN tipos_nomina tn ON tn.clave = tt.clave WHERE tt.id = h.tipo_trabajador_id');
        DB::statement('ALTER TABLE horarios DROP CONSTRAINT IF EXISTS horarios_capa_chk');
        Schema::table('horarios', fn (Blueprint $t) => $t->dropConstrainedForeignId('tipo_trabajador_id'));
        DB::statement('ALTER TABLE horarios ADD CONSTRAINT horarios_capa_chk CHECK (
            (empleado_id IS NULL OR (departamento_id IS NULL AND tipo_nomina_id IS NULL AND puesto_id IS NULL))
            AND (puesto_id IS NULL OR (departamento_id IS NULL AND tipo_nomina_id IS NULL)))');

        // 9. Periodos del Excel
        Schema::table('incidencias', fn (Blueprint $t) => $t->jsonb('datos_origen')->nullable()->after('observaciones'));

        // 10. Tiempo extra (solo aviso, nunca pago)
        Schema::create('tiempo_extra', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->date('fecha');
            $t->foreignId('horario_id')->nullable()->constrained('horarios');
            $t->unsignedSmallInteger('minutos_extra')->default(0);   // después de la hora de salida (P14: nunca antes de la entrada)
            $t->unsignedSmallInteger('minutos_debe')->default(0);    // llegó tarde o salió antes sin permiso autorizado
            $t->jsonb('detalle')->nullable();
            $t->timestampTz('calculado_en');
            $t->timestamps();
            $t->unique(['empleado_id', 'fecha']);
        });

        Schema::create('solicitudes_tiempo_extra', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empleado_id')->constrained('empleados');
            $t->date('fecha_inicio');
            $t->date('fecha_fin');
            $t->time('hora_inicio')->nullable();
            $t->time('hora_fin')->nullable();
            $t->unsignedSmallInteger('dias')->default(1);
            $t->text('motivo')->nullable();
            $t->string('estatus', 15)->default('solicitada');      // solicitada | autorizada | rechazada
            $t->foreignId('registrado_por')->nullable()->constrained('usuarios');
            $t->foreignId('resuelto_por')->nullable()->constrained('usuarios');
            $t->timestampTz('resuelto_en')->nullable();
            $t->text('resolucion')->nullable();
            $t->jsonb('datos_origen')->nullable();
            $t->timestamps();
            $t->index(['empleado_id', 'fecha_inicio']);
        });
        DB::statement("ALTER TABLE solicitudes_tiempo_extra ADD CONSTRAINT solicitudes_tiempo_extra_chk CHECK (fecha_fin >= fecha_inicio
            AND estatus IN ('solicitada','autorizada','rechazada'))");

        // 11. Cuentas que entran con la matrícula (P13)
        Schema::table('usuarios', function (Blueprint $t) {
            $t->string('matricula', 30)->nullable()->unique()->after('email');
            $t->boolean('debe_cambiar_contrasena')->default(false)->after('password');
            $t->timestampTz('contrasena_temporal_en')->nullable()->after('debe_cambiar_contrasena');
            $t->foreignId('contrasena_temporal_por')->nullable()->after('contrasena_temporal_en')->constrained('usuarios');
        });
        DB::statement('ALTER TABLE usuarios ALTER COLUMN email DROP NOT NULL');
        DB::statement('ALTER TABLE usuarios ALTER COLUMN password DROP NOT NULL');
        DB::statement('ALTER TABLE usuarios ADD CONSTRAINT usuarios_identidad_chk CHECK (email IS NOT NULL OR matricula IS NOT NULL)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE usuarios DROP CONSTRAINT IF EXISTS usuarios_identidad_chk');
        Schema::table('usuarios', function (Blueprint $t) {
            $t->dropConstrainedForeignId('contrasena_temporal_por');
            $t->dropColumn(['matricula', 'debe_cambiar_contrasena', 'contrasena_temporal_en']);
        });

        Schema::dropIfExists('solicitudes_tiempo_extra');
        Schema::dropIfExists('tiempo_extra');
        Schema::table('incidencias', fn (Blueprint $t) => $t->dropColumn('datos_origen'));

        DB::statement('ALTER TABLE horarios DROP CONSTRAINT IF EXISTS horarios_capa_chk');
        Schema::table('horarios', fn (Blueprint $t) => $t->foreignId('tipo_trabajador_id')->nullable()->after('departamento_id')->constrained('tipos_trabajador'));
        DB::statement('UPDATE horarios h SET tipo_trabajador_id = tt.id FROM tipos_nomina tn JOIN tipos_trabajador tt ON tt.clave = tn.clave WHERE tn.id = h.tipo_nomina_id');
        Schema::table('horarios', fn (Blueprint $t) => $t->dropConstrainedForeignId('tipo_nomina_id'));
        DB::statement('ALTER TABLE horarios ADD CONSTRAINT horarios_capa_chk CHECK (
            (empleado_id IS NULL OR (departamento_id IS NULL AND tipo_trabajador_id IS NULL AND puesto_id IS NULL))
            AND (puesto_id IS NULL OR (departamento_id IS NULL AND tipo_trabajador_id IS NULL)))');

        Schema::dropIfExists('adscripciones');
        Schema::dropIfExists('lote_plantilla_filas');
        Schema::dropIfExists('lotes_plantilla');
        Schema::table('puestos', fn (Blueprint $t) => $t->dropColumn('categoria'));

        // La persona: los datos personales regresan a empleados (las columnas quedan opcionales).
        Schema::table('empleados', fn (Blueprint $t) => $t->dropColumn('nombre_completo'));
        DB::statement('ALTER INDEX IF EXISTS empleados_matricula_unique RENAME TO empleados_numero_empleado_unique');
        Schema::table('empleados', fn (Blueprint $t) => $t->renameColumn('matricula', 'numero_empleado'));
        Schema::table('empleados', function (Blueprint $t) {
            $t->text('curp')->nullable();
            $t->char('curp_hash', 64)->nullable()->unique();
            $t->text('rfc')->nullable();
            $t->text('nss')->nullable();
            $t->date('fecha_nacimiento')->nullable();
            $t->char('sexo', 1)->nullable();
        });
        DB::statement('UPDATE empleados e SET curp = dp.curp, curp_hash = dp.curp_hash, rfc = dp.rfc, nss = dp.nss,
            fecha_nacimiento = dp.fecha_nacimiento, sexo = dp.sexo FROM datos_personales dp WHERE dp.empleado_id = e.id');
        Schema::dropIfExists('datos_personales');
        Schema::dropIfExists('tipos_nomina');

        DB::statement('DROP INDEX IF EXISTS departamentos_area_nombre_uq');
        DB::statement('ALTER TABLE departamentos DROP CONSTRAINT IF EXISTS departamentos_nivel_chk');
        Schema::table('departamentos', fn (Blueprint $t) => $t->dropColumn(['nivel', 'nombre_busqueda']));
        DB::statement('ALTER INDEX IF EXISTS departamentos_direccion_id_clave_unique RENAME TO departamentos_dependencia_id_clave_unique');
        DB::statement('ALTER TABLE departamentos RENAME CONSTRAINT departamentos_direccion_id_foreign TO departamentos_dependencia_id_foreign');
        Schema::table('departamentos', fn (Blueprint $t) => $t->renameColumn('direccion_id', 'dependencia_id'));
        DB::statement('ALTER SEQUENCE IF EXISTS direcciones_id_seq RENAME TO dependencias_id_seq');
        DB::statement('ALTER INDEX IF EXISTS direcciones_clave_unique RENAME TO dependencias_clave_unique');
        DB::statement('ALTER TABLE direcciones RENAME CONSTRAINT direcciones_pkey TO dependencias_pkey');
        Schema::rename('direcciones', 'dependencias');
    }

    /** Igual que Departamento::normalizarNombre (aquí copiado: una migración no depende del código que cambia después). */
    private static function normalizar(string $nombre): string
    {
        $s = mb_strtoupper(trim($nombre));
        $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U']);

        return preg_replace('/\s+/u', ' ', $s);
    }
};
