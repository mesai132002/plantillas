<?php

namespace Database\Seeders;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\Checada;
use App\Domains\Asistencia\Models\DiaFestivo;
use App\Domains\Asistencia\Models\Horario;
use App\Domains\Asistencia\Services\ClasificadorAsistencia;
use App\Domains\Asistencia\Services\PermisosAsistencia;
use App\Domains\Asistencia\Services\ResolutorHorario;
use App\Domains\Asistencia\Services\RegistroAsistencia;
use App\Domains\Nomina\Models\ConceptoNomina;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Direccion;
use App\Domains\Organizacion\Models\NivelSalarial;
use App\Domains\Organizacion\Models\Plaza;
use App\Domains\Organizacion\Models\Puesto;
use App\Domains\Personal\Models\Adscripcion;
use App\Domains\Personal\Models\DatoPersonal;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Models\Nombramiento;
use App\Domains\Personal\Models\RegimenSeguridadSocial;
use App\Domains\Personal\Models\TipoIncidencia;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Personal\Models\TipoTrabajador;
use App\Domains\Seguridad\Models\Rol;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Datos de MUESTRA, 100 % sintéticos (2026-12-08; reemplaza la muestra de «etapas 1-8», que usaba nombres de Faker parecidos a
 * personas reales). SOLO en tu base personal: se niega si APP_ENV no es «local», si la conexión es «pgsql_oficial» o si la base se
 * llama «plantillas» (la oficial).
 *
 * Crea: 1 dirección y 3 áreas DEMO, 30 plazas y 30 «PERSONA SINTETICA 01…30» (SYN-0001…, CURP con la forma de las genéricas XAXX…),
 * horario general 09:00-16:00 (sáb y dom descanso), el festivo del 25 de diciembre, vacaciones autorizadas de SYN-0005, la quincena
 * 2026-24 (16-31 dic) con checadas y la asistencia que propone el clasificador (la primera semana ya validada por RH), dos conceptos
 * de nómina y cuentas de prueba: admin.demo, rh.demo, jefe.demo (área DEMO-A), nomina.demo y autoriza.demo @example.test,
 * todas con la contraseña de la cuenta demo del README. Se puede correr otra vez: lo que ya existe no se duplica.
 * 2026-12-16 (A3f): capas de horario (ÁREA DEMO C 08:00-15:00; SYN-0007 10:00-17:00), hora de salida en cada día, algunas salidas
 * antes de hora y dos permisos por horas (SYN-0003 el 17, autorizado; SYN-0012 el 18, por autorizar). Las horas de salida y las
 * salidas antes solo salen en una base recién hecha (migrate:fresh --seed); capas y permisos se agregan también al volver a correrlo.
 * 2026-12-17 (A6): cuenta capturista.demo (rol «Capturista de área», ÁREA DEMO A), un Permiso de día completo de SYN-0008 el 29
 * (por autorizar) y vacaciones apartadas de SYN-0010 del 4 al 8 de enero de 2027 (autorizadas). Solo en una base recién hecha.
 * 2026-12-18 (A7): con la forma del Excel de RH. DIRECCIÓN DEMO › SUBDIRECCIÓN DEMO › ÁREA DEMO A/B/C; cada persona con matrícula,
 * nombre completo y su ADSCRIPCIÓN (área, puesto con categoría, tipo de nómina: Confianza, Mecanizada o Lista de raya); datos
 * personales (CURP sintética, nacimiento, sexo) solo de SYN-0001…0020, para que se vea que son opcionales. El nombramiento (plaza y
 * sueldo) sigue, para la nómina de muestra.
 */
class DatosSinteticosSeeder extends Seeder
{
    public function run(): void
    {
        $conexion = DB::getDefaultConnection();
        if (! app()->environment('local') || $conexion === 'pgsql_oficial' || DB::connection()->getDatabaseName() === 'plantillas') {
            $this->command?->warn('DatosSinteticosSeeder: no se corre aquí (solo en tu base personal con APP_ENV=local).');

            return;
        }

        mt_srand(2026);
        $contrasena = 'ChangeMe-Local-Only!';
        $usuario = fn (string $correo, string $nombre, string $rol) => tap(
            User::firstOrCreate(['email' => $correo], ['nombre' => $nombre, 'password' => $contrasena, 'activo' => true]),
            fn (User $u) => $u->roles()->syncWithoutDetaching([Rol::where('clave', $rol)->value('id')])
        );
        $admin = $usuario('admin.demo@example.test', 'ADMINISTRADOR DEMO', 'superadmin');
        $rh = $usuario('rh.demo@example.test', 'RH DEMO', 'rh');
        $jefe = $usuario('jefe.demo@example.test', 'JEFE DE AREA DEMO', 'jefe_area');
        $usuario('nomina.demo@example.test', 'NOMINA DEMO', 'analista_nomina');
        $usuario('autoriza.demo@example.test', 'AUTORIZADOR DEMO', 'autorizador');
        $capturista = Rol::where('clave', 'capturista_area')->exists()   // 2026-12-17 (A6): si ya corrió el CatalogosSeeder nuevo
            ? $usuario('capturista.demo@example.test', 'CAPTURISTA DEMO', 'capturista_area') : null;

        $direccion = Direccion::firstOrCreate(['clave' => 'DEMO'], ['nombre' => 'DIRECCIÓN DEMO (SINTETICA)']);
        $subdireccion = Departamento::updateOrCreate(['direccion_id' => $direccion->id, 'clave' => 'DEMO-S1'],
            ['nombre' => 'SUBDIRECCIÓN DEMO', 'nivel' => Departamento::SUBDIRECCION]);
        $areas = [];
        foreach (['A', 'B', 'C'] as $l) {
            $areas[] = Departamento::updateOrCreate(['direccion_id' => $direccion->id, 'clave' => "DEMO-{$l}"],
                ['nombre' => "ÁREA DEMO {$l}", 'responsable' => 'JEFATURA DEMO', 'nivel' => Departamento::AREA, 'parent_id' => $subdireccion->id]);
        }
        $jefe->departamentos()->syncWithoutDetaching([$areas[0]->id => ['puede_capturar' => true]]);
        $capturista?->departamentos()->syncWithoutDetaching([$areas[0]->id => ['puede_capturar' => true]]);
        $puesto = Puesto::updateOrCreate(['clave' => 'DEMO-AUX'], ['nombre' => 'AUXILIAR DEMO', 'categoria' => 'AUXILIAR DEMO']);
        $nivel = NivelSalarial::firstOrCreate(['clave' => 'DEMO-N1', 'vigente_desde' => '2026-01-01'],
            ['descripcion' => 'NIVEL DEMO', 'sueldo_mensual' => '15000.00', 'fundamento' => 'SINTÉTICO']);
        Horario::firstOrCreate(['departamento_id' => null, 'vigente_desde' => '2026-01-01'],
            ['nombre' => 'GENERAL DEMO', 'entrada' => '09:00', 'salida' => '16:00', 'descanso' => 'S,D', 'tolerancia_min' => 10,
                'limite_falta_min' => 30, 'fundamento' => 'SINTÉTICO: validar con RH']);
        Horario::firstOrCreate(['departamento_id' => $areas[2]->id, 'tipo_nomina_id' => null, 'vigente_desde' => '2026-01-01'],
            ['nombre' => 'ÁREA C MATUTINO (DEMO)', 'entrada' => '08:00', 'salida' => '15:00', 'descanso' => 'S,D', 'tolerancia_min' => 10,
                'limite_falta_min' => 30, 'tolerancia_salida_min' => 5, 'fundamento' => 'SINTÉTICO: validar con RH']);
        DiaFestivo::firstOrCreate(['fecha' => '2026-12-25', 'departamento_id' => null], ['nombre' => 'NAVIDAD (DEMO)', 'fundamento' => 'SINTÉTICO']);

        $tipos = TipoTrabajador::pluck('id', 'clave');
        $nominas = TipoNomina::pluck('id', 'clave');
        $regimen = RegimenSeguridadSocial::where('clave', 'IPE')->value('id');
        $empleados = [];
        for ($i = 1; $i <= 30; $i++) {
            $area = $areas[intdiv($i - 1, 10)];
            $e = Empleado::firstOrCreate(['matricula' => sprintf('SYN-%04d', $i)], [
                'nombre_completo' => sprintf('PERSONA SINTETICA %02d', $i),
                'nombre' => 'PERSONA', 'apellido_paterno' => 'SINTETICA', 'apellido_materno' => sprintf('%02d', $i), 'estatus' => 'activo',
            ]);
            if ($i <= 20) {   // datos personales opcionales (D14): solo algunos
                DatoPersonal::firstOrCreate(['empleado_id' => $e->id], ['curp' => 'XAXX900101'.($i % 2 ? 'H' : 'M').'VZXXX'.chr(65 + intdiv($i, 10)).($i % 10),
                    'fecha_nacimiento' => '1990-01-01', 'sexo' => $i % 2 ? 'H' : 'M']);
            }
            $tipo = ['SINDICALIZADO', 'CONFIANZA', 'LISTA_RAYA'][$i % 3];
            Adscripcion::firstOrCreate(['empleado_id' => $e->id, 'fecha_inicio' => '2026-01-01'], [
                'departamento_id' => $area->id, 'puesto_id' => $puesto->id, 'tipo_nomina_id' => $nominas[['MECANIZADA', 'CONFIANZA', 'LISTA_RAYA'][$i % 3]],
                'tipo_trabajador_id' => $tipos[$tipo], 'fuente' => 'pantalla',
            ]);
            $plaza = Plaza::firstOrCreate(['clave_presupuestal' => sprintf('DEMO-PZ-%03d', $i)],
                ['puesto_id' => $puesto->id, 'departamento_id' => $area->id, 'nivel_salarial_id' => $nivel->id, 'estatus' => 'ocupada']);
            Nombramiento::firstOrCreate(['empleado_id' => $e->id, 'plaza_id' => $plaza->id], [
                'tipo_trabajador_id' => $tipos[$tipo], 'regimen_seguridad_social_id' => $regimen,
                'nivel_salarial_id' => $nivel->id, 'tipo_nombramiento' => 'definitivo', 'sueldo_mensual' => (string) (12000 + $i * 300),
                'compensacion_mensual' => '0', 'periodicidad' => 'quincenal', 'fecha_ingreso_antiguedad' => '2020-01-01',
                'fecha_inicio' => '2026-01-01', 'estatus' => 'vigente', 'documento_fundamento' => 'SINTÉTICO',
            ]);
            $empleados[$i] = [$e, $area];
        }

        Horario::firstOrCreate(['empleado_id' => $empleados[7][0]->id, 'vigente_desde' => '2026-01-01'],
            ['nombre' => 'HORARIO ESPECIAL (DEMO)', 'entrada' => '10:00', 'salida' => '17:00', 'descanso' => 'S,D', 'tolerancia_min' => 10,
                'limite_falta_min' => 30, 'tolerancia_salida_min' => 5, 'fundamento' => 'SINTÉTICO']);
        if ($permisoHoras = TipoIncidencia::where('clave', 'PERMISO_HORAS')->value('id')) {
            Incidencia::firstOrCreate(['empleado_id' => $empleados[3][0]->id, 'tipo_incidencia_id' => $permisoHoras, 'fecha_inicio' => '2026-12-17'],
                ['fecha_fin' => '2026-12-17', 'hora_inicio' => '15:00', 'hora_fin' => '16:00', 'dias' => 0, 'folio' => 'SYN-PH-0001',
                    'observaciones' => 'Cita médica (DEMO)', 'registrado_por' => $jefe->id, 'autorizado_por' => $rh->id, 'autorizado_en' => now()]);
            Incidencia::firstOrCreate(['empleado_id' => $empleados[12][0]->id, 'tipo_incidencia_id' => $permisoHoras, 'fecha_inicio' => '2026-12-18'],
                ['fecha_fin' => '2026-12-18', 'hora_inicio' => '09:00', 'hora_fin' => '10:00', 'dias' => 0,
                    'observaciones' => 'Trámite personal (DEMO)', 'registrado_por' => $rh->id]);
        }

        $vacaciones = TipoIncidencia::where('clave', 'VACACIONES')->first();
        Incidencia::firstOrCreate(['empleado_id' => $empleados[5][0]->id, 'tipo_incidencia_id' => $vacaciones->id, 'fecha_inicio' => '2026-12-22'],
            ['fecha_fin' => '2026-12-24', 'dias' => 3, 'folio' => 'SYN-VAC-0001', 'registrado_por' => $rh->id, 'autorizado_por' => $rh->id, 'autorizado_en' => now()]);

        PeriodoNomina::firstOrCreate(['anio' => 2026, 'numero' => 24, 'periodicidad' => 'quincenal', 'tipo' => 'ordinaria'],
            ['fecha_inicio' => '2026-12-16', 'fecha_fin' => '2026-12-31', 'fecha_pago' => '2026-12-31', 'estatus' => 'abierto']);
        ConceptoNomina::firstOrCreate(['clave' => 'SUELDO', 'vigente_desde' => '2026-01-01'], ['nombre' => 'Sueldo (días pagados)',
            'naturaleza' => 'percepcion', 'metodo_calculo' => 'sueldo_por_dias_pagados', 'valor' => 100, 'gravable' => true, 'fundamento' => 'SINTÉTICO']);
        ConceptoNomina::firstOrCreate(['clave' => 'DED-DEMO', 'vigente_desde' => '2026-01-01'], ['nombre' => 'Deducción demostrativa',
            'naturaleza' => 'deduccion', 'metodo_calculo' => 'fijo', 'valor' => 250, 'fundamento' => 'SINTÉTICO']);
        foreach ([['5111', 'Sueldos y salarios (DEMO)', 'deudora'], ['2111', 'ISR retenido por pagar (DEMO)', 'acreedora'],
            ['2113', 'Otras deducciones por pagar (DEMO)', 'acreedora'], ['1112', 'Bancos (DEMO)', 'deudora']] as [$c, $n, $nat]) {
            DB::table('cuentas_contables')->updateOrInsert(['codigo' => $c], ['nombre' => $n, 'naturaleza' => $nat, 'created_at' => now(), 'updated_at' => now()]);
        }

        if (AsistenciaDiaria::where('fecha', '>=', '2026-12-16')->where('fecha', '<=', '2026-12-31')->exists()) {
            return;   // la asistencia de muestra ya está
        }
        $registro = app(RegistroAsistencia::class);
        $resolutor = app(ResolutorHorario::class);
        $hhmm = fn (int $m) => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $minutos = fn (string $h) => (int) substr($h, 0, 2) * 60 + (int) substr($h, 3, 2);
        for ($dia = 16; $dia <= 31; $dia++) {
            $fecha = "2026-12-{$dia}";
            $festivo = DiaFestivo::where('fecha', $fecha)->exists();
            foreach ($empleados as $i => [$e, $area]) {
                // El horario de cada persona (capas): general, el del área C o el suyo propio.
                $horario = $resolutor->para($e->id, $fecha)['horario'];
                $clasificador = new ClasificadorAsistencia($horario->tolerancia_min, $horario->limite_falta_min);
                $entrada = substr((string) $horario->entrada, 0, 5);
                $checadas = [];
                if (! $horario->esDescanso($fecha) && ! $festivo && mt_rand(0, 19) !== 0) {
                    $checadas[] = $hhmm($minutos($entrada) + [0, 0, 0, 5, 18, 45][mt_rand(0, 5)]);
                    if (mt_rand(0, 24) !== 0) {
                        $antes = mt_rand(0, 14) === 0 ? 40 : 0;   // de vez en cuando sale antes (la pantalla lo avisa)
                        if ($i === 3 && $dia === 17) {
                            $antes = 60;   // sale a las 15:00 con permiso autorizado
                        }
                        $checadas[] = $hhmm($minutos(substr((string) $horario->salida, 0, 5)) - $antes + mt_rand(0, 9));
                    }
                }
                foreach ($checadas as $h) {
                    Checada::firstOrCreate(['empleado_id' => $e->id, 'marca_en' => "{$fecha} {$h}:00-06:00"], ['origen' => 'reloj']);
                }
                $incidencia = ($i === 5 && $dia >= 22 && $dia <= 24) ? 'V' : null;
                // SYN-0030 (área C) aparece desde el 28 en la lista del área A: el clasificador propone B (alerta, no baja).
                $areaCaptura = ($i === 30 && $dia >= 28) ? $areas[0] : $area;
                [$clave, $retardo] = $clasificador->clasificar($entrada, $checadas, $horario->esDescanso($fecha), $festivo, $incidencia, $areaCaptura->id !== $area->id);
                $r = $registro->guardar($e, $fecha, ['codigo' => $clave, 'fuente' => 'reloj', 'departamento_id' => $areaCaptura->id,
                    'hora_llegada' => $checadas[0] ?? null, 'hora_salida' => $checadas[1] ?? null, 'minutos_retardo' => $retardo, 'es_automatico' => true,
                    'clave_origen' => "SYN-RELOJ-{$e->matricula}-{$fecha}"], $admin);
                if ($dia <= 22 && $r['registro']) {
                    $registro->validar($r['registro'], $rh);   // la primera semana ya revisada por RH
                }
            }
        }

        // 2026-12-17 (A6): un Permiso de día completo que registra el jefe (queda por autorizar y pone «PED» el 29) y vacaciones
        // que RH aparta en enero (días futuros, ya autorizadas). Por el servicio, como en la pantalla.
        if (TipoIncidencia::where('clave', 'PERMISO')->exists()) {
            $permisos = app(PermisosAsistencia::class);
            $permisos->registrar($jefe, $empleados[8][0], 'PERMISO', '2026-12-29', '2026-12-29', null, null, null, 'Trámite personal (DEMO)');
            $permisos->registrar($rh, $empleados[10][0], 'VACACIONES', '2027-01-04', '2027-01-08', null, null, 'SYN-VAC-0002', 'Primer periodo vacacional (DEMO)');
        }
    }
}
