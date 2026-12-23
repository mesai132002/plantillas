<?php

namespace App\Domains\Personal\Services;

use DateInterval;
use DateTimeInterface;
use DomainException;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options as OpcionesXlsx;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;
use Throwable;

/**
 * Lee el Excel de RH («Base de datos · Control de Asistencia Municipal», Base_datos_asistencia_AAAA-MM-DD.xlsx; 2026-12-21, A8).
 * Solo lee; lo que se hace con cada hoja lo decide CargaPlantillaRh.
 *
 * Hojas que se leen y SOLO estas columnas (encabezado sin importar mayúsculas, acentos ni espacios; ver HOJAS):
 *   Plantilla_total  la plantilla: persona, NOMINA, Dirección › Subdirección › Área, puesto, horario efectivo y de qué capa viene
 *   Horarios         General / Área / Trabajador
 *   Periodos         vacaciones, días económicos, incapacidades
 *   Capturas         lo que RH y las áreas capturaron (va al importador de asistencia)
 *   Info             «Generado: 02/12, …» (fecha de corte)
 * Las columnas de SUELDO no se leen nunca (vienen vacías, y aunque vinieran: la plantilla no autoriza sueldos). NOMBRE solo se lee
 * de Plantilla_total. Las demás hojas (Plantilla_por_area, Resumen_dia_area, Tiempo_extra, Usuarios, Reportes) no se leen.
 * Cada renglón sale como ['_fila' => su número en la hoja, 'COLUMNA' => 'texto', …]; los renglones vacíos se saltan.
 */
class LibroExcelRh
{
    /** @var array<string, list<string>> hoja => columnas que se leen */
    public const HOJAS = [
        'Plantilla_total' => ['MATRICULA', 'NOMBRE', 'NOMINA', 'DIRECCION', 'SUBDIRECCION', 'AREA', 'PUESTO', 'CATEGORIA', 'ENTRADA',
            'SALIDA', 'DESCANSO', 'HORARIO_DE', 'ASISTENCIA_APLICADA', 'CASO_ESPECIAL', 'OBSERVACIONES_ADMIN'],
        'Horarios' => ['TIPO', 'CLAVE', 'AREA', 'ENTRADA', 'SALIDA', 'DESCANSO'],
        'Periodos' => ['MATRICULA', 'AREA', 'TIPO', 'DESDE', 'HASTA', 'FOLIO'],
        'Capturas' => ['FECHA', 'MATRICULA', 'AREA', 'CODIGO', 'CLAVE', 'HORA_LLEGADA', 'OBSERVACIONES', 'CAPTURADO_POR', 'AREA_CAPTURA', 'GUARDADO',
            'HORA_SALIDA'],   // la última: solo la trae nuestra plantilla (2026-12-22)
    ];

    /** Sin estas columnas, la hoja no sirve. */
    public const OBLIGATORIAS = [
        'Plantilla_total' => ['MATRICULA', 'NOMBRE', 'NOMINA', 'DIRECCION', 'AREA', 'PUESTO'],
        'Horarios' => ['TIPO', 'ENTRADA', 'SALIDA'],
        'Periodos' => ['MATRICULA', 'TIPO', 'DESDE', 'HASTA'],
        'Capturas' => ['FECHA', 'MATRICULA'],
    ];

    /**
     * @return array{corte: ?string, hojas: array<string, list<array<string,mixed>>>, faltan: list<string>}
     *         corte: AAAA-MM-DD (del nombre del archivo o de «Generado: DD/MM» de la hoja Info), o null si no se supo.
     *         faltan: hojas que no vienen (Plantilla_total es obligatoria: sin ella, excepción).
     */
    public function leer(string $ruta, ?string $nombreArchivo = null, ?array $soloHojas = null): array
    {
        // $soloHojas (2026-12-21, pantalla): p. ej. ['Plantilla_total', 'Horarios', 'Periodos'] para no recorrer las 25,000 capturas.
        if (! class_exists(\ZipArchive::class)) {
            throw new DomainException('A PHP le falta la extensión zip: no se puede leer un XLSX. Reinicia Herd (o actívala) y vuelve a intentar.');
        }
        $lector = new LectorXlsx(new OpcionesXlsx(SHOULD_PRESERVE_EMPTY_ROWS: true));
        try {
            $lector->open($ruta);
        } catch (Throwable) {
            throw new DomainException('No se pudo abrir el archivo: revisa que sea el Excel de RH (.xlsx) y que no tenga contraseña.');
        }

        $hojas = [];
        $info = [];
        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                $nombre = $this->nombreHoja($hoja->getName());
                if ($nombre === 'Info') {
                    foreach ($hoja->getRowIterator() as $renglon) {
                        $info[] = implode(' ', array_map(fn ($v) => $this->texto($v), self::valores($renglon)));
                    }

                    continue;
                }
                if ($nombre !== null && ($soloHojas === null || in_array($nombre, $soloHojas, true))) {
                    $hojas[$nombre] = $this->renglones($hoja->getRowIterator(), $nombre);
                }
            }
        } finally {
            $lector->close();
        }

        $buscadas = $soloHojas ?? array_keys(self::HOJAS);
        $principal = in_array('Plantilla_total', $buscadas, true) ? 'Plantilla_total' : ($buscadas[0] ?? 'Plantilla_total');
        if (! isset($hojas[$principal])) {
            throw new DomainException("El archivo no trae la hoja «{$principal}»: ¿es el Excel de RH?");
        }

        return ['corte' => $this->corte($nombreArchivo ?? basename($ruta), $info), 'hojas' => $hojas,
            'faltan' => array_values(array_diff($buscadas, array_keys($hojas)))];
    }

    /** Los valores de un renglón; de una fórmula, su resultado guardado (sin resultado: vacío). */
    private static function valores($renglon): array
    {
        return array_map(fn ($c) => $c instanceof FormulaCell ? $c->getComputedValue() : $c->getValue(), $renglon->cells);
    }

    /** «MATRÍCULA», «Matricula », «hora llegada» → «MATRICULA», «HORA_LLEGADA». */
    public static function encabezado(string $titulo): string
    {
        $s = mb_strtoupper(trim($titulo));
        $s = strtr($s, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U']);

        return trim(preg_replace('/[\s\-\.]+/u', '_', $s), '_');
    }

    /** El nombre de la hoja como está en HOJAS (o «Info»), sin importar mayúsculas ni espacios; null si no se lee. */
    private function nombreHoja(string $nombre): ?string
    {
        $buscado = self::encabezado($nombre);
        foreach ([...array_keys(self::HOJAS), 'Info'] as $h) {
            if (self::encabezado($h) === $buscado) {
                return $h;
            }
        }

        return null;
    }

    /** @return list<array<string,mixed>> */
    private function renglones(iterable $iterador, string $hoja): array
    {
        $mapa = null;
        $filas = [];
        $numero = 0;
        foreach ($iterador as $renglon) {
            $numero++;
            $valores = array_map(fn ($v) => $this->texto($v), self::valores($renglon));
            if (implode('', $valores) === '') {
                continue;
            }
            if ($mapa === null) {
                $mapa = [];
                foreach ($valores as $i => $titulo) {
                    $col = self::encabezado($titulo);
                    if (in_array($col, self::HOJAS[$hoja], true) && ! in_array($col, $mapa, true)) {
                        $mapa[$i] = $col;   // SUELDO_* y cualquier otra columna: no se leen
                    }
                }
                $faltan = array_values(array_diff(self::OBLIGATORIAS[$hoja], $mapa));
                if ($faltan) {
                    throw new DomainException("A la hoja «{$hoja}» le falta".(count($faltan) === 1 ? ' la columna ' : 'n las columnas ').implode(', ', $faltan).'.');
                }

                continue;
            }
            $fila = ['_fila' => $numero];
            foreach ($mapa as $i => $col) {
                $fila[$col] = $valores[$i] ?? '';
            }
            $filas[] = $fila;
        }

        return $filas;
    }

    /** Fecha de corte: «_2026-12-02» en el nombre del archivo; si no, «Generado: 02/12» de Info con el año de hoy (o el anterior). */
    private function corte(string $nombreArchivo, array $info): ?string
    {
        if (preg_match('/(\d{4})-(\d{2})-(\d{2})/', $nombreArchivo, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }
        foreach ($info as $linea) {
            if (preg_match('#Generado:\s*(\d{1,2})/(\d{1,2})#u', $linea, $m) && checkdate((int) $m[2], (int) $m[1], (int) date('Y'))) {
                $fecha = sprintf('%04d-%02d-%02d', (int) date('Y'), (int) $m[2], (int) $m[1]);

                return $fecha > date('Y-m-d') ? sprintf('%04d-%02d-%02d', (int) date('Y') - 1, (int) $m[2], (int) $m[1]) : $fecha;
            }
        }

        return null;
    }

    /** Valor de una celda como texto (fechas → DD/MM/AAAA como las escribe RH, horas → HH:MM, 1.0 → 1). */
    private function texto(mixed $v): string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('H:i:s') === '00:00:00' ? $v->format('d/m/Y')
                : ($v->format('Y') <= '1900' ? $v->format('H:i') : $v->format('d/m/Y H:i'));
        }
        if ($v instanceof DateInterval) {
            return sprintf('%02d:%02d', $v->h + $v->d * 24, $v->i);
        }
        if (is_float($v)) {
            return floor($v) == $v ? (string) (int) $v : (string) $v;
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_object($v) || is_array($v)) {
            return '';
        }

        return trim(preg_replace('/\s+/u', ' ', (string) $v));
    }
}
