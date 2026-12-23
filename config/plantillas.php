<?php

/*
|--------------------------------------------------------------------------
| Portada / Tablero (front page) — 2026-12-07
|--------------------------------------------------------------------------
| Todo lo que la portada pinta sale de aquí, para cambiar textos, menú y datos de muestra sin tocar las vistas.
|
| MARCA VISIBLE: en el servidor del Ayuntamiento (bunker, /dev_imendoza/plantillas) el proyecto se nombra «Plantillas»,
| nunca con su nombre interno. Por eso la marca, el subtítulo y la institución salen del .env:
|   laptop:   (nada; valores de fábrica. Otra marca solo en tu laptop: PLANTILLAS_MARCA=… en tu .env, que no va a git)
|   servidor: PLANTILLAS_MARCA=Plantillas  PLANTILLAS_NOMBRE="Plantillas de personal"  (ver .env.servidor.example)
| Ninguna vista escribe el nombre interno a mano: siempre config('plantillas.marca').
|
| DATOS: la portada enseña datos de MUESTRA (sintéticos) o cuenta en la base las 4 cifras de arriba (solo conteos, ningún dato
| personal). Desde 2026-12-09 (A2) lo decide el interruptor del panel de administración (/administracion → parametros_sistema
| «tablero.datos_reales»); PLANTILLAS_TABLERO_DATOS_REALES solo cuenta si ese parámetro no existe. Si la base no responde, vuelve
| sola a la muestra. Servicio: App\Services\Tablero\Resumen.
*/

return [

    'marca'       => env('PLANTILLAS_MARCA', 'Plantillas'),
    'nombre'      => env('PLANTILLAS_NOMBRE', 'Gestión de personal y nómina'),
    'institucion' => env('PLANTILLAS_INSTITUCION', 'H. Ayuntamiento de Veracruz'),
    'entorno'     => env('PLANTILLAS_ENTORNO', 'Entorno de demostración'),
    'pie'         => env('PLANTILLAS_PIE', 'Prototipo visual · Datos sintéticos · No conectado a producción'),

    'tablero' => [
        'datos_reales' => (bool) env('PLANTILLAS_TABLERO_DATOS_REALES', false),
    ],

    /*
    | Menú lateral (layouts/app → x-ui.menu-enlace). Cada entrada:
    |   texto  lo que se lee · icono  glifo del diseño original (sin biblioteca de íconos)
    |   ruta   nombre de ruta web si ya existe la pantalla; null = módulo en preparación (avisa al tocarlo)
    |   ancla  id para el enlace mientras no hay ruta · modulo  clave del documento de arquitectura (§2.3) · api  endpoint ya existente
    |   permiso  (2026-12-09, A2) quién lo ve: null = todos, también sin sesión · '*' = cualquiera con sesión ·
    |            'clave' o ['clave', 'otra'] = quien tenga al menos uno (claves: database/seeders/CatalogosSeeder.php).
    |   Un grupo sin entradas visibles no pinta su título.
    |   sub      (2026-12-23, Alejandro) submenú: más entradas iguales, debajo de esta. Sale abierto al estar en esa sección y con su
    |            flecha desde cualquier página (public/js/tablero-ui.js, parte 15). «seccion»: rutas que cuentan como de la sección.
    */
    'menu' => [
        'Panel principal' => [
            ['texto' => 'Resumen general',   'icono' => '▦', 'ruta' => 'tablero', 'ancla' => 'inicio',       'modulo' => null,  'api' => null, 'permiso' => null],
            ['texto' => 'Recursos humanos',  'icono' => '♙', 'ruta' => null,      'ancla' => 'rh',           'modulo' => 'M03', 'api' => 'GET|POST /api/empleados', 'permiso' => 'personal.ver'],
            ['texto' => 'Asistencia',        'icono' => '◷', 'ruta' => 'asistencia', 'ancla' => 'asistencia',   'modulo' => 'M05', 'api' => 'GET|POST /api/asistencia · POST /api/asistencia/importar', 'permiso' => 'asistencia.ver',
                'seccion' => ['asistencia', 'asistencia.*', 'personal', 'personal.*'], 'sub' => [
                    ['texto' => 'Inhábiles y permisos', 'icono' => '◔', 'ruta' => 'asistencia.permisos', 'ancla' => 'permisos', 'permiso' => ['asistencia.capturar', 'asistencia.permisos_autorizar']],
                    ['texto' => 'Áreas',                'icono' => '⌂', 'ruta' => null, 'ancla' => 'areas', 'permiso' => 'personal.editar'],
                    ['texto' => 'Horarios',             'icono' => '◷', 'ruta' => 'asistencia.horarios', 'ancla' => 'horarios', 'permiso' => 'asistencia.horarios'],
                    ['texto' => 'Personas',             'icono' => '☺', 'ruta' => 'personal', 'ancla' => 'personas', 'permiso' => 'asistencia.ver'],
                    ['texto' => 'Entradas y salidas',   'icono' => '⇄', 'ruta' => null, 'ancla' => 'entradas', 'permiso' => 'asistencia.capturar'],
                    ['texto' => 'Lista de asistencia',  'icono' => '☰', 'ruta' => null, 'ancla' => 'lista', 'permiso' => 'asistencia.ver'],
                    ['texto' => 'Reportes',             'icono' => '▨', 'ruta' => null, 'ancla' => 'reportes-asistencia', 'permiso' => 'asistencia.todas_las_areas'],
                    ['texto' => 'Importar archivo',     'icono' => '⇪', 'ruta' => 'asistencia.importar', 'ancla' => 'importar', 'permiso' => 'asistencia.importar'],
                ]],
            ['texto' => 'Nómina',            'icono' => '▤', 'ruta' => null,      'ancla' => 'nomina',       'modulo' => 'M06', 'api' => 'POST /api/nominas…', 'permiso' => ['nomina.crear', 'nomina.calcular', 'nomina.autorizar']],
            ['texto' => 'Tesorería',         'icono' => '▣', 'ruta' => null,      'ancla' => 'tesoreria',    'modulo' => 'M11', 'api' => 'POST /api/tesoreria/nominas/{nomina}/dispersion', 'permiso' => 'tesoreria.dispersar'],
            ['texto' => 'CFDI / Timbrado',   'icono' => '▧', 'ruta' => null,      'ancla' => 'cfdi',         'modulo' => 'M12', 'api' => 'POST /api/cfdi/nominas/{nomina}/solicitar', 'permiso' => 'cfdi.timbrar'],
            ['texto' => 'Contabilidad',      'icono' => '▥', 'ruta' => null,      'ancla' => 'contabilidad', 'modulo' => 'M13', 'api' => 'POST /api/contabilidad/nominas/{nomina}/poliza', 'permiso' => 'contabilidad.polizar'],
        ],
        'Administración' => [
            ['texto' => 'Panel de administración',   'icono' => '◈', 'ruta' => 'administracion', 'ancla' => 'administracion', 'modulo' => 'M01', 'api' => null, 'permiso' => ['parametros.gestionar', 'usuarios.gestionar']],
            ['texto' => 'Cuentas y roles',           'icono' => '♟', 'ruta' => 'cuentas.index',  'ancla' => 'cuentas',   'modulo' => 'M01', 'api' => null, 'permiso' => 'usuarios.gestionar'],
            ['texto' => 'Reportes e indicadores',    'icono' => '▨', 'ruta' => null, 'ancla' => 'reportes',  'modulo' => 'M15', 'api' => null, 'permiso' => '*'],
            ['texto' => 'Catálogos y configuración', 'icono' => '⚙', 'ruta' => null, 'ancla' => 'catalogos', 'modulo' => 'M01/M02', 'api' => 'GET|POST /api/departamentos', 'permiso' => ['personal.editar', 'parametros.gestionar']],
            ['texto' => 'Auditoría y bitácora',      'icono' => '◉', 'ruta' => null, 'ancla' => 'auditoria', 'modulo' => 'M14', 'api' => null, 'permiso' => 'bitacora.ver'],
        ],
    ],

    /*
    | Datos de MUESTRA de la portada (sintéticos, de la maqueta original del tablero, carpeta de originales).
    | Los desarrolladores los reemplazan al conectar cada módulo; las cifras de «metricas» ya se pueden leer de la base
    | (ver arriba). Folios SYN-…: sintéticos, nunca matrículas reales.
    */
    'demo' => [
        'metricas' => [
            'plantilla'   => ['etiqueta' => 'Plantilla registrada',     'valor' => '5,250',   'nota' => 'Registros de referencia del archivo base'],
            'capturas'    => ['etiqueta' => 'Capturas de asistencia',   'valor' => '25,429',  'nota' => 'Registros históricos de referencia'],
            'incidencias' => ['etiqueta' => 'Incidencias por validar',  'valor' => '128',     'nota' => 'Requieren revisión administrativa'],
            'periodo'     => ['etiqueta' => 'Periodo de nómina',        'valor' => 'Qna. 23', 'nota' => 'Estado: preparación'],
        ],
        'semanas' => [
            ['etiqueta' => 'Sem. 18', 'asistencia' => 78, 'incidencias' => 15],
            ['etiqueta' => 'Sem. 19', 'asistencia' => 84, 'incidencias' => 12],
            ['etiqueta' => 'Sem. 20', 'asistencia' => 72, 'incidencias' => 19],
            ['etiqueta' => 'Sem. 21', 'asistencia' => 88, 'incidencias' => 10],
            ['etiqueta' => 'Sem. 22', 'asistencia' => 81, 'incidencias' => 14],
            ['etiqueta' => 'Sem. 23', 'asistencia' => 91, 'incidencias' => 8],
        ],
        'avance' => [
            ['etiqueta' => 'Validación de asistencia',  'porcentaje' => 82, 'color' => 'vino'],
            ['etiqueta' => 'Incidencias de RH',         'porcentaje' => 64, 'color' => 'dorado'],
            ['etiqueta' => 'Pre-nómina',                'porcentaje' => 48, 'color' => 'arena'],
            ['etiqueta' => 'Conciliación presupuestal', 'porcentaje' => 25, 'color' => 'vino'],
        ],
        'movimientos' => [
            ['folio' => 'SYN-0018', 'area' => 'Servicios Administrativos', 'movimiento' => 'Justificación de incidencia', 'fecha' => '04/12/2026', 'estado' => 'pendiente', 'texto' => 'Por validar'],
            ['folio' => 'SYN-0032', 'area' => 'Obras y Servicios',         'movimiento' => 'Actualización de horario',    'fecha' => '04/12/2026', 'estado' => 'ok',        'texto' => 'Autorizado'],
            ['folio' => 'SYN-0047', 'area' => 'Tesorería',                 'movimiento' => 'Revisión de pre-nómina',      'fecha' => '03/12/2026', 'estado' => 'revision',  'texto' => 'En revisión'],
            ['folio' => 'SYN-0061', 'area' => 'Atención Ciudadana',        'movimiento' => 'Registro de vacaciones',      'fecha' => '03/12/2026', 'estado' => 'ok',        'texto' => 'Autorizado'],
        ],
        'actividad' => [
            ['icono' => '✓', 'titulo' => 'Catálogo de áreas consultado', 'detalle' => 'Administrador · Hoy, 09:42 h'],
            ['icono' => '◷', 'titulo' => 'Lote de asistencia recibido',  'detalle' => 'Recursos Humanos · Hoy, 09:18 h'],
            ['icono' => '▤', 'titulo' => 'Periodo de nómina abierto',    'detalle' => 'Nómina · Ayer, 16:30 h'],
        ],
        'accesos' => [
            ['icono' => '♙', 'texto' => 'Expediente de personal', 'ancla' => 'rh'],
            ['icono' => '◷', 'texto' => 'Control de asistencia',  'ancla' => 'asistencia'],
            ['icono' => '▤', 'texto' => 'Cálculo de nómina',      'ancla' => 'nomina'],
            ['icono' => '▨', 'texto' => 'Reportes ejecutivos',    'ancla' => 'reportes'],
        ],
    ],
];
