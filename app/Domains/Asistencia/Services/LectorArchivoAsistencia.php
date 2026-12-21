<?php

namespace App\Domains\Asistencia\Services;

use DateInterval;
use DateTimeInterface;
use DomainException;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options as OpcionesXlsx;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;
use Throwable;

/**
 * Lee un archivo de asistencia (CSV o XLSX) y lo deja en filas listas para ImportadorAsistencia (2026-12-16, A3d).
 *
 * 2026-12-21 (A8): también lee la hoja Capturas del Excel de RH tal cual (MATRICULA, FECHA, CODIGO, CLAVE, HORA_LLEGADA,
 * OBSERVACIONES, AREA_CAPTURA; NOMBRE, AREA, ESTATUS, CAPTURADO_POR y GUARDADO no se guardan). La primera fila con datos son los encabezados.
 * Los encabezados se reconocen sin importar mayúsculas, acentos, espacios o guiones (ver COLUMNAS: nombre interno => alias).
 * Cuando lleguen los encabezados de RH, basta con agregarlos como alias aquí.
 *   Obligatorias: matricula, fecha, codigo.   Opcionales: departamento_id, hora_llegada, hora_salida, minutos_retardo, observaciones,
 *   clave_origen.
 * 2026-12-16 (A3f): la plantilla es un XLSX con listas desplegables; de cualquier XLSX se leen SOLO los valores de las celdas (ni
 * formatos, ni listas, ni las otras hojas). En las listas el código viene como «A · Asistió» y la persona como «SYN-0001 · nombre»:
 * se toma lo de antes del « · ».
 * Las columnas que no se reconocen NO se guardan (pueden traer nombres u otros datos personales): solo se avisa que se ignoraron.
 * Fechas: AAAA-MM-DD o DD/MM/AAAA (como las deja Excel en español), o celda de fecha en XLSX. Hora: HH:MM o celda de hora.
 * CSV: separado por coma o punto y coma (se detecta), en UTF-8 o en el formato de Excel para Windows (se convierte).
 * XLSX: la hoja «Capturas» si existe; si no, la primera.
 */
class LectorArchivoAsistencia
{
    public const MAX_FILAS = 5000;

    /** @var array<string, list<string>> */
    public const COLUMNAS = [
        // 2026-12-18 (A7, D7): «matricula» (antes numero_empleado); los encabezados viejos se siguen reconociendo.
        'matricula' => ['matricula', 'numero_empleado', 'numero de empleado', 'num empleado', 'no empleado', 'numero'],
        'fecha' => ['fecha', 'dia'],
        'codigo' => ['codigo', 'codigo de asistencia'],
        // 2026-12-21 (A8): las columnas de la hoja Capturas de RH. CLAVE es la letra del código (A, F, R…): basta con ella o con
        // CODIGO; si vienen las dos deben coincidir. AREA_CAPTURA es el NOMBRE del área que capturó (vacía = RH).
        'letra' => ['clave', 'letra', 'clave del codigo'],
        'area_captura' => ['area_captura', 'area de captura', 'area que capturo'],
        'departamento_id' => ['departamento_id', 'area_id', 'id area', 'id departamento'],
        'hora_llegada' => ['hora_llegada', 'hora de llegada', 'hora', 'llegada', 'entrada', 'hora de entrada'],
        'hora_salida' => ['hora_salida', 'hora de salida', 'salida'],
        'minutos_retardo' => ['minutos_retardo', 'minutos de retardo', 'retardo', 'minutos'],
        'observaciones' => ['observaciones', 'notas', 'nota'],
        'clave_origen' => ['clave_origen', 'clave de origen'],
    ];

    public const OBLIGATORIAS = ['matricula', 'fecha', 'codigo'];

    /** Columnas de la hoja Capturas de RH (y de la plantilla) que solo informan: no se guardan y no se avisa que se ignoraron. */
    public const INFORMATIVAS = ['nombre', 'area', 'estatus', 'capturado por', 'guardado'];

    /**
     * @return array{filas: list<array<string,string>>, columnas: list<string>, ignoradas: list<string>}
     *         filas: cada una con «_fila» (su renglón en el archivo, para que el usuario la encuentre) y solo las columnas reconocidas.
     */
    public function leer(string $ruta, string $extension): array
    {
        $extension = strtolower($extension);
        $renglones = match ($extension) {
            'csv', 'txt' => $this->renglonesCsv($ruta),
            'xlsx' => $this->renglonesXlsx($ruta),
            default => throw new DomainException('El archivo debe ser CSV o XLSX.'),
        };

        // Encabezados: el primer renglón que no esté vacío.
        $encabezados = null;
        $mapa = [];
        $ignoradas = [];
        $filas = [];
        foreach ($renglones as $numero => $valores) {
            $valores = array_map(fn ($v) => $this->texto($v), $valores);
            if (implode('', $valores) === '') {
                continue;
            }
            if ($encabezados === null) {
                $encabezados = $valores;
                foreach ($valores as $i => $titulo) {
                    $interno = $this->columna($titulo);
                    if ($interno !== null && ! in_array($interno, $mapa, true)) {
                        $mapa[$i] = $interno;
                    } elseif ($titulo !== '' && ! in_array($this->clave($titulo), self::INFORMATIVAS, true)) {
                        $ignoradas[] = $titulo;
                    }
                }
                $tiene = in_array('letra', $mapa, true) ? [...$mapa, 'codigo'] : $mapa;   // CLAVE sola también sirve de código
                $faltan = array_values(array_diff(self::OBLIGATORIAS, $tiene));
                if ($faltan) {
                    throw new DomainException('Al archivo le falta '.(count($faltan) === 1 ? 'la columna ' : 'las columnas ')
                        .$this->lista($faltan).'. La primera fila debe tener los encabezados; descarga la plantilla para ver el formato.');
                }

                continue;
            }
            if (count($filas) >= self::MAX_FILAS) {
                throw new DomainException('El archivo tiene más de '.number_format(self::MAX_FILAS).' filas: divídelo en partes.');
            }
            $fila = ['_fila' => $numero];
            foreach ($mapa as $i => $interno) {
                $fila[$interno] = $this->normalizar($interno, $valores[$i] ?? '');
            }
            if (($fila['codigo'] ?? '') === '' && ($fila['letra'] ?? '') !== '') {
                $fila['codigo'] = $fila['letra'];
            }
            $filas[] = $fila;
        }

        if ($encabezados === null) {
            throw new DomainException('El archivo está vacío.');
        }
        if (! $filas) {
            throw new DomainException('El archivo solo tiene los encabezados: no trae ninguna fila de asistencia.');
        }

        return ['filas' => $filas, 'columnas' => array_values($mapa), 'ignoradas' => $ignoradas];
    }

    /** Nombre interno de una columna a partir de su encabezado, o null si no se reconoce. */
    public function columna(string $titulo): ?string
    {
        $t = $this->clave($titulo);
        foreach (self::COLUMNAS as $interno => $alias) {
            foreach ($alias as $a) {
                if ($t === $this->clave($a)) {
                    return $interno;
                }
            }
        }

        return null;
    }

    /** «matricula, fecha y codigo» */
    private function lista(array $nombres): string
    {
        $ultimo = array_pop($nombres);

        return $nombres ? implode(', ', $nombres).' y '.$ultimo : $ultimo;
    }

    private function clave(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'º' => '', '°' => '', '.' => ' ']);

        return trim(preg_replace('/[\s_\-]+/', ' ', $s));
    }

    /** Convierte formatos comunes de Excel al que espera el importador (las fechas y horas raras se quedan y el importador las rechaza). */
    private function normalizar(string $columna, string $valor): string
    {
        if ($columna === 'fecha' && preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $valor, $m)) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        if ($columna === 'fecha' && preg_match('#^(\d{4}-\d{2}-\d{2})[ T]00:00(:00)?$#', $valor, $m)) {
            return $m[1];
        }
        if ($columna === 'fecha' && preg_match('/^\d{5}$/', $valor) && (int) $valor > 36000 && (int) $valor < 60000) {
            // Fecha de Excel guardada como número (celda con formato «General»): días desde el 30/12/1899.
            return (new \DateTimeImmutable('1899-12-30'))->modify('+'.(int) $valor.' days')->format('Y-m-d');
        }
        if (in_array($columna, ['codigo', 'matricula'], true) && str_contains($valor, ' · ')) {
            $valor = trim(explode(' · ', $valor, 2)[0]);   // de la lista desplegable de la plantilla: «A · Asistió», «SYN-0001 · nombre»
        }
        if (in_array($columna, ['hora_llegada', 'hora_salida'], true) && preg_match('/^(\d):([0-5]\d)(:[0-5]\d)?$/', $valor)) {
            return '0'.$valor;
        }
        if ($columna === 'codigo' || $columna === 'letra') {
            return strtoupper($valor);
        }

        return $valor;
    }

    /** Valor de una celda como texto (fechas → AAAA-MM-DD, horas → HH:MM, 1.0 → 1). */
    private function texto(mixed $v): string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('H:i:s') === '00:00:00' ? $v->format('Y-m-d')
                : ($v->format('Y') <= '1900' ? $v->format('H:i') : $v->format('Y-m-d H:i'));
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
        if (is_array($v)) {
            return trim(implode('', array_map(fn ($t) => is_object($t) && isset($t->text) ? $t->text : '', $v)));
        }
        if (is_object($v)) {
            return '';
        }

        return trim((string) $v);
    }

    /** @return iterable<int, list<mixed>> renglón del archivo (desde 1) => valores */
    private function renglonesCsv(string $ruta): iterable
    {
        $contenido = file_get_contents($ruta);
        if ($contenido === false) {
            throw new DomainException('No se pudo leer el archivo.');
        }
        if (str_starts_with($contenido, "\xEF\xBB\xBF")) {
            $contenido = substr($contenido, 3);
        }
        if (! mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'Windows-1252');
        }
        $primera = strtok($contenido, "\r\n") ?: '';
        $separador = substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';

        $h = fopen('php://temp', 'r+');
        fwrite($h, $contenido);
        rewind($h);
        $numero = 0;
        while (($valores = fgetcsv($h, null, $separador, '"', '')) !== false) {
            $numero++;
            yield $numero => $valores === [null] ? [] : $valores;
        }
        fclose($h);
    }

    /** @return iterable<int, list<mixed>> */
    private function renglonesXlsx(string $ruta): iterable
    {
        if (! class_exists(\ZipArchive::class)) {   // 2026-12-18: un XLSX es un ZIP; sin la extensión zip de PHP, aviso en vez de error 500
            throw new DomainException('Ahora no se pueden leer archivos XLSX: a PHP le falta la extensión zip. Guarda el archivo como CSV y súbelo, o pide que se active.');
        }
        $lector = new LectorXlsx(new OpcionesXlsx(SHOULD_PRESERVE_EMPTY_ROWS: true));
        try {
            $lector->open($ruta);
        } catch (Throwable) {
            throw new DomainException('No se pudo abrir el XLSX: revisa que sea un archivo de Excel válido y sin contraseña.');
        }
        try {
            $hoja = null;
            foreach ($lector->getSheetIterator() as $h) {
                $hoja ??= $h;
                if ($this->clave($h->getName()) === 'capturas') {
                    $hoja = $h;
                    break;
                }
            }
            if ($hoja === null) {
                return;
            }
            $numero = 0;
            foreach ($hoja->getRowIterator() as $renglon) {
                $numero++;
                // 2026-12-21: de una fórmula, su resultado (la plantilla llena NOMBRE, AREA… con fórmulas; sin resultado guardado, vacío).
                $valores = array_map(fn ($c) => $c instanceof FormulaCell ? $c->getComputedValue() : $c->getValue(), $renglon->cells);
                if ($valores) {
                    $valores += array_fill(0, max(array_keys($valores)) + 1, null);
                    ksort($valores);
                }
                yield $numero => array_values($valores);
            }
        } finally {
            $lector->close();
        }
    }
}
