<?php

namespace Tests;

use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Un Excel de RH SINTÉTICO (2026-12-21, A8): las mismas hojas y encabezados que «Base de datos · Control de Asistencia Municipal»,
 * con SYN-… y «PERSONA SINTETICA». Lo usan CargaExcelRhTest (servicios y comando) e ImportacionRhWebTest (la pantalla).
 */
trait LibroRhSintetico
{
    public const PLANTILLA_RH = ['MATRICULA', 'NOMBRE', 'NOMINA', 'DIRECCION', 'SUBDIRECCION', 'AREA', 'PUESTO', 'CATEGORIA',
        'SUELDO_MENSUAL_CON_COMPENSACION', 'SUELDO_BASE', 'COMPENSACION', 'ENTRADA', 'SALIDA', 'DESCANSO', 'HORARIO_DE',
        'ASISTENCIA_APLICADA', 'CASO_ESPECIAL', 'OBSERVACIONES_ADMIN'];

    public const CAPTURAS_RH = ['FECHA', 'MATRICULA', 'NOMBRE', 'AREA', 'CODIGO', 'CLAVE', 'ESTATUS', 'HORA_LLEGADA', 'OBSERVACIONES',
        'CAPTURADO_POR', 'AREA_CAPTURA', 'GUARDADO'];

    /** Las hojas como las trae RH, con datos sintéticos. Fila 2 = SYN-R01 … fila 5 = SYN-R04. */
    private function hojas(): array
    {
        $p = fn (string $m, string $nombre, string $nomina, string $dir, string $sub, string $area, string $puesto, string $e, string $s, string $d, string $de, string $aplicada = '') =>
            [$m, $nombre, $nomina, $dir, $sub, $area, $puesto, $puesto, '99999', '', '', $e, $s, $d, $de, $aplicada, '', ''];

        return [
            'Info' => [['DATO'], ['Base de datos · Control de Asistencia Municipal'], ['Generado: 02/12, 12:13 p.m.']],
            'Plantilla_total' => [
                self::PLANTILLA_RH,
                $p('SYN-R01', 'PERSONA SINTETICA UNO', 'Confianza', 'DIRECCION SINTETICA RH', '(Sin subdirección)', 'ÁREA SINTÉTICA UNO', 'AUXILIAR SINTETICO', '09:00', '16:00', 'S, D', 'general'),
                $p('SYN-R02', 'PERSONA SINTETICA DOS', 'Lista de raya', 'DIRECCION SINTETICA RH', 'SUBDIRECCION SINTETICA', 'AREA SINTETICA DOS', 'CHOFER SINTETICO', '08:00', '15:00', 'S, D', 'área'),
                $p('SYN-R03', 'PERSONA SINTETICA TRES', 'Mecanizada', 'DIRECCION SINTETICA RH', 'SUBDIRECCION SINTETICA', 'AREA SINTETICA DOS', 'CHOFER SINTETICO', '07:00', '15:00', 'D', 'trabajador'),
                $p('SYN-R04', 'PERSONA SINTETICA CUATRO', 'Policia', 'OTRA DIRECCION SINTETICA', '(Sin subdirección)', 'AREA SINTETICA TRES', 'POLICIA SINTETICO', '09:00', '16:00', 'S, D', 'general', 'Sí'),
            ],
            'Plantilla_por_area' => [['DIRECCION', 'SUBDIRECCION', 'AREA', 'TRABAJADORES', 'SUELDO_MENSUAL_TOTAL']],
            'Capturas' => [
                self::CAPTURAS_RH,
                ['01/12/2026', 'SYN-R01', 'PERSONA SINTETICA UNO', 'ÁREA SINTÉTICA UNO', '1', 'A', 'Asistió', '', '', 'Recursos Humanos', '', '01/12, 04:52 p.m.'],
                ['01/12/2026', 'SYN-R02', 'PERSONA SINTETICA DOS', 'AREA SINTETICA DOS', '10', 'R', 'Retardo', '09:20', '', 'Recursos Humanos', '', '01/12, 04:52 p.m.'],
                ['02/12/2026', 'SYN-R03', 'PERSONA SINTETICA TRES', 'AREA SINTETICA DOS', '1', 'A', 'Asistió', '', '', 'Área: SYN · capturista', 'AREA SINTETICA DOS', '02/12, 09:10 a.m.'],
                ['02/12/2026', 'SYN-R99', 'PERSONA SINTETICA FUERA', '', '1', 'A', 'Asistió', '', '', 'Recursos Humanos', '', '02/12, 09:10 a.m.'],
                ['03/12/2026', 'SYN-R04', 'PERSONA SINTETICA CUATRO', 'AREA SINTETICA TRES', '2', 'A', 'Falta', '', '', 'Recursos Humanos', '', '03/12, 09:10 a.m.'],
            ],
            'Horarios' => [
                ['TIPO', 'CLAVE', 'NOMBRE', 'AREA', 'ENTRADA', 'SALIDA', 'DESCANSO'],
                ['General', '', 'Todos', '', '09:00', '16:00', 'S, D'],
                ['Área', 'AREA SINTETICA DOS', '', 'AREA SINTETICA DOS', '08:00', '15:00', 'S, D'],
                ['Trabajador', 'SYN-R03', 'PERSONA SINTETICA TRES', 'AREA SINTETICA DOS', '07:00', '15:00', 'D'],
            ],
            'Festivos' => [['SIN_DATOS'], ['Sin registros guardados']],
            'Periodos' => [
                ['MATRICULA', 'NOMBRE', 'AREA', 'TIPO', 'DESDE', 'HASTA', 'FOLIO', 'REGISTRO'],
                ['SYN-R01', 'PERSONA SINTETICA UNO', 'ÁREA SINTÉTICA UNO', 'Vacaciones', '14/12/2026', '16/12/2026', '', 'Recursos Humanos'],
            ],
        ];
    }

    /** Escribe el libro en una carpeta temporal con ese nombre (el nombre trae la fecha de corte). */
    private function libro(string $nombre, array $hojas): string
    {
        $dir = sys_get_temp_dir().'/plantillas-rh-'.bin2hex(random_bytes(4));
        mkdir($dir);
        $ruta = "{$dir}/{$nombre}";
        $w = new Writer();
        $w->openToFile($ruta);
        $primera = true;
        foreach ($hojas as $hoja => $renglones) {
            if (! $primera) {
                $w->addNewSheetAndMakeItCurrent();
            }
            $w->getCurrentSheet()->setName($hoja);
            foreach ($renglones as $valores) {
                $w->addRow(Row::fromValues(array_values($valores)));
            }
            $primera = false;
        }
        $w->close();

        return $ruta;
    }

}