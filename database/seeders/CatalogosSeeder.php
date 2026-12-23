<?php

namespace Database\Seeders;

use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Personal\Models\Banco;
use App\Domains\Personal\Models\RegimenSeguridadSocial;
use App\Domains\Personal\Models\TipoIncidencia;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Personal\Models\TipoTrabajador;
use App\Domains\Seguridad\Models\ParametroSistema;
use App\Domains\Seguridad\Models\Permiso;
use App\Domains\Seguridad\Models\Rol;
use Illuminate\Database\Seeder;

/**
 * SOLO catálogos (2026-12-08, tablas en español). Es lo único que se siembra en la base OFICIAL (192.168.5.197, «plantillas»):
 *     herd php artisan db:seed --class=CatalogosSeeder --database=pgsql_oficial     (🔌 túnel)
 * Se puede correr varias veces: crea lo que falte, actualiza nombres y vuelve a poner los permisos de cada rol tal como están aquí
 * (si algún día se cambian desde una pantalla, quitar el «sync» de abajo). Los parámetros solo se crean si no existen.
 * Valores INICIALES: validar con RH, Jurídico, Tesorería y Contabilidad antes de producción (los «SINTÉTICO» sobre todo).
 */
class CatalogosSeeder extends Seeder
{
    public const PERMISOS = [
        'personal.ver' => 'Consultar áreas y personas',
        'personal.editar' => 'Dar de alta áreas, personas y nombramientos',
        'asistencia.ver' => 'Consultar asistencia (de sus áreas)',
        'asistencia.capturar' => 'Poner, cambiar o quitar registros de asistencia (de sus áreas)',
        'asistencia.importar' => 'Importar archivos de asistencia',
        'asistencia.validar' => 'Validar registros: desde ahí cuentan para la nómina',
        'asistencia.cerrar' => 'Cerrar el día de un área',
        'asistencia.reabrir' => 'Reabrir un día cerrado (con motivo)',
        'asistencia.todas_las_areas' => 'Ver y capturar todas las áreas; lo que captura cuenta como RH',
        'asistencia.horarios' => 'Poner y cambiar horarios (general, por tipo de trabajador, área, puesto o persona)',
        'asistencia.permisos_autorizar' => 'Autorizar, rechazar o cambiar permisos y periodos (permisos, vacaciones, incapacidades…)',
        'nomina.crear' => 'Crear la nómina de un periodo',
        'nomina.calcular' => 'Calcular o recalcular (versión nueva) una nómina',
        'nomina.enviar' => 'Enviar una nómina calculada a revisión',
        'nomina.autorizar' => 'Autorizar una nómina (no la propia)',
        'nomina.cerrar' => 'Cerrar una nómina autorizada',
        'tesoreria.dispersar' => 'Preparar la dispersión bancaria',
        'cfdi.timbrar' => 'Solicitar el timbrado de recibos',
        'contabilidad.polizar' => 'Solicitar la póliza contable',
        'usuarios.gestionar' => 'Crear cuentas, asignar roles y áreas, cambiar contraseñas de otros',
        // 2026-12-18 (A7b, D15): RH genera la contraseña temporal de la cuenta de un trabajador (entra con su matrícula y no tiene rol).
        'usuarios.contrasena_temporal' => 'Crear la cuenta de un trabajador y darle una contraseña temporal (entra con su matrícula)',
        'parametros.gestionar' => 'Cambiar parámetros del sistema (p. ej. datos reales en la portada)',
        'bitacora.ver' => 'Consultar la bitácora',
        'bitacora.depurar' => 'Respaldar y depurar la bitácora (solo si falta espacio)',
    ];

    public function run(): void
    {
        foreach (self::PERMISOS as $clave => $descripcion) {
            Permiso::updateOrCreate(['clave' => $clave], ['descripcion' => $descripcion]);
        }

        // 2026-12-11 y 2026-12-14 (Ivan): el superadmin tiene todos los permisos: valida, autoriza y cierra nóminas, dispersa,
        // timbra y poliza. La separación de funciones sigue: quien crea o calcula una nómina no la autoriza.
        $todos = array_keys(self::PERMISOS);
        $roles = [
            'superadmin' => ['Superadministrador', 'Todos los permisos; no autoriza la nómina que él mismo creó o calculó.', $todos],
            // 2026-12-16 (A3f, Ivan): RH pone los horarios y autoriza los permisos por horas que registra el área.
            'rh' => ['Recursos Humanos', 'Personal, nombramientos y asistencia de todas las áreas; valida y cierra; horarios; autoriza permisos y periodos.',
                ['personal.ver', 'personal.editar', 'asistencia.ver', 'asistencia.capturar', 'asistencia.importar', 'asistencia.validar',
                    'asistencia.cerrar', 'asistencia.reabrir', 'asistencia.todas_las_areas', 'asistencia.horarios', 'asistencia.permisos_autorizar',
                    'usuarios.contrasena_temporal']],
            // 2026-12-16 (Ivan): el jefe también cierra y reabre (con motivo) el día de SUS áreas.
            'jefe_area' => ['Jefe de área', 'Captura, corrige, valida, cierra y reabre la asistencia de sus áreas (usuario_departamento); queda quién lo hizo.',
                ['asistencia.ver', 'asistencia.capturar', 'asistencia.importar', 'asistencia.validar', 'asistencia.cerrar', 'asistencia.reabrir']],
            // 2026-12-17 (A6, Ivan, P10): como en el sistema de RH. Captura, importa y registra permisos de SUS áreas
            // (usuario_departamento); no valida ni cierra: eso lo hacen el jefe o RH.
            'capturista_area' => ['Capturista de área', 'Captura e importa la asistencia y registra permisos de sus áreas; no valida ni cierra.',
                ['asistencia.ver', 'asistencia.capturar', 'asistencia.importar']],
            'analista_nomina' => ['Nómina', 'Crea, calcula y envía la nómina.',
                ['personal.ver', 'asistencia.ver', 'asistencia.todas_las_areas', 'nomina.crear', 'nomina.calcular', 'nomina.enviar']],
            'autorizador' => ['Autorizador institucional', 'Autoriza y cierra la nómina que preparó otra persona.',
                ['personal.ver', 'asistencia.ver', 'asistencia.todas_las_areas', 'nomina.autorizar', 'nomina.cerrar']],
            'tesoreria' => ['Tesorería', 'Dispersión y timbrado.', ['tesoreria.dispersar', 'cfdi.timbrar']],
            'contabilidad' => ['Contabilidad', 'Pólizas y consulta de la bitácora.', ['contabilidad.polizar', 'bitacora.ver']],
            'consulta' => ['Consulta', 'Solo lectura.', ['personal.ver', 'asistencia.ver', 'asistencia.todas_las_areas']],
        ];
        foreach ($roles as $clave => [$nombre, $descripcion, $permisos]) {
            $rol = Rol::updateOrCreate(['clave' => $clave], ['nombre' => $nombre, 'descripcion' => $descripcion]);
            $rol->permisos()->sync(Permiso::whereIn('clave', $permisos)->pluck('id'));
        }

        // Los 11 códigos del sistema de asistencia de RH (mismo número y letra que su Excel) + los permisos (A6, pedido de Alejandro;
        // Ivan: «P» sigue siendo Pendiente, como en RH): el 12 «PED» de día completo y el 13 «PEH» por horas (2026-12-18: el 12 se
        // llamaba «PE»; va por número, así que se renombra solo y sus días lo siguen). Nada descuenta mientras el registro no esté
        // VALIDADO, y un Permiso no descuenta nunca por sí solo: si no procede, RH lo cambia (I, V, DE, C o F).
        $codigos = [
            [1, 'A', 'Asistió', 'Jornada acreditada', 'ok', true, false, false, false],
            [2, 'F', 'Falta', 'Revisión de RH', 'alerta', false, true, false, false],
            [3, 'I', 'Incapacidad', 'Validación documental', 'arena', false, false, false, true],
            [4, 'C', 'Comisión', 'Justificación', 'dorado', true, false, false, true],
            [5, 'P', 'Pendiente', 'No calcular todavía', 'neutro', false, false, false, false],
            [6, 'DF', 'Día festivo', 'Regla de calendario', 'neutro', false, false, false, false],
            [7, 'B', 'Ya no está en departamento', 'Validar movimiento (alerta de adscripción, no es baja)', 'alerta', false, false, false, false],
            [8, 'D', 'Descanso 6° y 7° día', 'Regla de horario', 'neutro', false, false, false, false],
            [9, 'V', 'Vacaciones', 'Validar autorización', 'dorado', false, false, false, true],
            [10, 'R', 'Retardo', 'Aplicar regla autorizada', 'dorado', true, false, true, false],
            [11, 'DE', 'Día económico', 'Validar autorización', 'dorado', false, false, false, true],
            [12, 'PED', 'Permiso de día completo', 'Aviso al área y a RH; RH lo confirma o lo cambia (I, V, DE, C o F)', 'vino', false, false, false, false],
            [13, 'PEH', 'Permiso por horas', 'Llegó tarde o salió antes con aviso; RH lo confirma (la jornada se sigue revisando)', 'vino', false, false, false, false],
        ];
        foreach ($codigos as [$numero, $clave, $nombre, $tratamiento, $color, $asiste, $descuenta, $retardo, $documento]) {
            CodigoAsistencia::updateOrCreate(['numero' => $numero], ['clave' => $clave, 'nombre' => $nombre, 'tratamiento' => $tratamiento,
                'color' => $color, 'cuenta_como_asistencia' => $asiste, 'descuenta_en_nomina' => $descuenta, 'cuenta_como_retardo' => $retardo,
                'requiere_documento' => $documento, 'activo' => true]);
        }

        // De «etapas 1-8» (validar con RH/Jurídico).
        foreach ([['SINDICALIZADO', 'Sindicalizado'], ['CONFIANZA', 'Confianza'], ['LISTA_RAYA', 'Lista de raya'], ['EVENTUAL', 'Eventual'],
            ['HONORARIOS_ASIMILADOS', 'Honorarios asimilados a salarios']] as [$clave, $nombre]) {
            TipoTrabajador::updateOrCreate(['clave' => $clave], ['nombre' => $nombre]);
        }
        // 2026-12-18 (A7, D5): la columna NOMINA del Excel de RH. Va en la adscripción y es la capa «tipo» de los horarios.
        foreach ([['CONFIANZA', 'Confianza'], ['MECANIZADA', 'Mecanizada'], ['LISTA_RAYA', 'Lista de raya'], ['POLICIA', 'Policía']] as [$clave, $nombre]) {
            TipoNomina::updateOrCreate(['clave' => $clave], ['nombre' => $nombre]);
        }
        foreach ([['IMSS', 'Instituto Mexicano del Seguro Social'], ['IPE', 'Instituto de Pensiones del Estado'],
            ['SIN_SS', 'Sin seguridad social']] as [$clave, $nombre]) {
            RegimenSeguridadSocial::updateOrCreate(['clave' => $clave], ['nombre' => $nombre]);
        }
        // Claves del catálogo c_Banco del SAT (verificar contra el catálogo vigente).
        foreach ([['002', 'BANAMEX'], ['012', 'BBVA MÉXICO'], ['014', 'SANTANDER'], ['021', 'HSBC'], ['036', 'INBURSA'],
            ['044', 'SCOTIABANK'], ['072', 'BANORTE']] as [$clave, $nombre]) {
            Banco::updateOrCreate(['clave_sat' => $clave], ['nombre' => $nombre]);
        }
        $codigo = fn (?string $c) => $c ? CodigoAsistencia::where('clave', $c)->value('id') : null;
        foreach ([
            ['FALTA', 'Falta injustificada', null, false, true],
            ['PERMISO_CON_GOCE', 'Permiso con goce de sueldo', null, true, false],
            ['PERMISO_SIN_GOCE', 'Permiso sin goce de sueldo', null, false, true],
            ['LICENCIA_SIN_GOCE', 'Licencia sin goce de sueldo', null, false, true],
            ['INCAPACIDAD', 'Incapacidad médica', 'I', true, false],   // regla de pago según régimen: por definir
            ['VACACIONES', 'Vacaciones', 'V', true, false],
            ['COMISION', 'Comisión', 'C', true, false],
            ['DIA_ECONOMICO', 'Día económico', 'DE', true, false],
            ['DIA_INHABIL', 'Día inhábil', 'DF', true, false],   // 2026-12-23: lo pone RH, a una persona, un área o todas
            // A6: los permisos ponen su letra en el día (Ivan, P2: también el de horas) y nunca descuentan solos (P3). 2026-12-18:
            // «PED» el de día completo y «PEH» el de horas (antes los dos «PE»).
            ['PERMISO', 'Permiso (día completo)', 'PED', true, false],
            ['PERMISO_HORAS', 'Permiso por horas (llegar tarde o salir antes)', 'PEH', true, false],
        ] as [$clave, $nombre, $c, $goce, $afecta]) {
            TipoIncidencia::updateOrCreate(['clave' => $clave], ['nombre' => $nombre, 'codigo_asistencia_id' => $codigo($c),
                'con_goce_sueldo' => $goce, 'afecta_pago' => $afecta]);
        }

        // Parámetros: solo si no existen (después los cambia un administrador; nunca se pisan aquí).
        foreach ([
            ['tablero.datos_reales', false, 'La portada muestra datos reales (true) o de muestra (false), para cualquiera que la abra', null],
            ['asistencia.retardos_por_falta', 3, 'Cada cuántos retardos VALIDADOS se descuenta un día (0 = no se descuentan)', 'SINTÉTICO (etapas 1-8): validar con RH y el reglamento'],
            ['nomina.dias_base_mes', 30, 'Días del mes para el sueldo diario (sueldo mensual ÷ días)', 'Validar con Nómina y el reglamento'],
            // 2026-12-18 (A7, P14): solo cuenta quedarse DESPUÉS de la salida; siempre es aviso, nunca pago (RH ajusta).
            ['asistencia.tiempo_extra_desde_min', 15, 'Minutos después de la hora de salida desde los que se avisa tiempo extra (solo aviso, nunca pago)', 'Ivan, 2026-12-18 (P14): solo después de la salida; validar con RH'],
        ] as [$clave, $valor, $descripcion, $fuente]) {
            ParametroSistema::firstOrCreate(['clave' => $clave], ['valor' => ['valor' => $valor], 'descripcion' => $descripcion, 'fuente' => $fuente]);
        }
    }
}
