<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Services\Adscripciones;
use App\Models\User;
use DateTimeImmutable;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Border;
use OpenSpout\Common\Entity\Style\BorderName;
use OpenSpout\Common\Entity\Style\BorderPart;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Validation\CellReference;
use OpenSpout\Writer\XLSX\Validation\ErrorStyle;
use OpenSpout\Writer\XLSX\Validation\Rules\DateValidationRule;
use OpenSpout\Writer\XLSX\Validation\Rules\ListValidationRule;
use OpenSpout\Writer\XLSX\Validation\ValidationDisplay;
use OpenSpout\Writer\XLSX\Validation\ValidationOperator;
use OpenSpout\Writer\XLSX\Writer;

/**
 * La plantilla de Excel para registrar asistencia (2026-12-16, A3f; Ivan pidió listas desplegables y estilo en vez de un CSV «plano»).
 * 2026-12-21 (A8b, Ivan: «un xlsx con las columnas del Excel de RH para que solo registren asistencia y lo carguen»): la hoja
 * «Capturas» tiene las 12 columnas de la hoja Capturas del Excel de RH, en el mismo orden (ENCABEZADOS). Se llenan FECHA,
 * MATRICULA, CLAVE, HORA_LLEGADA (solo «R»), OBSERVACIONES y, si captura un área, AREA_CAPTURA. NOMBRE, AREA, CODIGO y ESTATUS
 * salen solas con fórmulas (de la matrícula y de la clave); CAPTURADO_POR y GUARDADO las pone el sistema (se dejan vacías).
 *
 * 2026-12-22 (Ivan): columna fija HORA_SALIDA, la 13.ª. Va al final y no junto a HORA_LLEGADA para que las 12 de RH sigan en su lugar
 * (se puede pegar un pedazo de su Excel). El Excel de RH no la trae; si viene, se lee.
 *
 * Hojas:
 *   Capturas       la que se llena y se sube. Encabezado guinda fijo; listas de matrícula (las personas de tus áreas), clave,
 *                  hora y área de captura; fecha con revisión; ayuda al entrar a cada columna; las columnas automáticas en gris.
 *   Instrucciones  cómo llenarla, con un ejemplo.
 *   Códigos        número, clave, nombre y tratamiento de cada código.
 *   Listas         (oculta) lo que alimenta las listas y las fórmulas: A matrícula, B nombre, C área; E clave, F número, G nombre;
 *                  I áreas; J horas.
 * Se sube en Asistencia → Importar (cualquier cuenta que importa, o RH con «Actualizar las asistencias»). Al subirla se leen los
 * valores (de una fórmula, su resultado): LectorArchivoAsistencia y LibroExcelRh entienden estas columnas.
 */
class PlantillaAsistencia
{
    public const FILAS = 500;

    private const VINO = '5C113C';

    public const ENCABEZADOS = ['FECHA', 'MATRICULA', 'NOMBRE', 'AREA', 'CODIGO', 'CLAVE', 'ESTATUS', 'HORA_LLEGADA', 'OBSERVACIONES',
        'CAPTURADO_POR', 'AREA_CAPTURA', 'GUARDADO', 'HORA_SALIDA'];

    /** Escribe la plantilla en un archivo temporal y regresa su ruta. */
    public function xlsx(User $u): string
    {
        return $this->escribir($this->personas($u), CodigoAsistencia::where('activo', true)->orderBy('numero')->get()
            ->map(fn (CodigoAsistencia $c) => [$c->clave, $c->nombre, $c->tratamiento, $c->numero])->all(), $this->areas($u));
    }

    /**
     * @param  list<array{0:string,1:string,2:string}>  $personas  [matrícula, nombre, área de hoy]
     * @param  list<array{0:string,1:string,2:?string,3:int}>  $codigos  [clave, nombre, tratamiento, número]
     * @param  list<string>  $areas  nombres de las áreas (para AREA_CAPTURA)
     */
    public function escribir(array $personas, array $codigos, array $areas = []): string
    {
        $horas = [];
        for ($m = 5 * 60; $m < 24 * 60; $m += 15) {
            $horas[] = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        }

        $opciones = new Options();
        $ultima = self::FILAS + 1;
        $ayuda = fn (string $titulo, string $texto, string $error, ErrorStyle $estilo = ErrorStyle::Stop) => new ValidationDisplay(
            allowBlank: true, showInputMessage: true, showErrorMessage: true, errorStyle: $estilo,
            promptTitle: $titulo, prompt: $texto, errorTitle: 'Revisa el dato', error: $error);
        $opciones->addValidation(0, 2, 0, $ultima, new DateValidationRule(ValidationOperator::Between,
            new DateTimeImmutable('2020-01-01'), new DateTimeImmutable('2040-12-31')),
            $ayuda('FECHA', 'El día, como 16/12/2026.', 'Escribe una fecha válida, como 16/12/2026.'));
        if ($personas !== []) {
            $opciones->addValidation(1, 2, 1, $ultima, new ListValidationRule(new CellReference(0, 2, 0, count($personas) + 1, true, 'Listas')),
                $ayuda('MATRICULA', 'Elige de la lista (las personas de tus áreas) o escribe la matrícula. NOMBRE y AREA se llenan solos.',
                    'Esa matrícula no está en la lista de tus áreas.', ErrorStyle::Warning));
        }
        $opciones->addValidation(5, 2, 5, $ultima, new ListValidationRule(new CellReference(4, 2, 4, count($codigos) + 1, true, 'Listas')),
            $ayuda('CLAVE', 'La letra del código (A, F, R…; la hoja «Códigos» explica cada uno). CODIGO y ESTATUS se llenan solos.', 'Elige una clave de la lista.'));
        $opciones->addValidation(7, 2, 7, $ultima, new ListValidationRule(new CellReference(9, 2, 9, count($horas) + 1, true, 'Listas')),
            $ayuda('HORA_LLEGADA', 'Solo para «R»: la hora en que llegó, como 09:20 (24 horas).',
                'No está en la lista: si es una hora válida (HH:MM), acéptala.', ErrorStyle::Information));
        $opciones->addValidation(12, 2, 12, $ultima, new ListValidationRule(new CellReference(9, 2, 9, count($horas) + 1, true, 'Listas')),
            $ayuda('HORA_SALIDA', 'Opcional: la hora en que salió, como 16:00 (24 horas). Con la de llegada se revisa si cumplió su jornada.',
                'No está en la lista: si es una hora válida (HH:MM), acéptala.', ErrorStyle::Information));
        if ($areas !== []) {
            $opciones->addValidation(10, 2, 10, $ultima, new ListValidationRule(new CellReference(8, 2, 8, count($areas) + 1, true, 'Listas')),
                $ayuda('AREA_CAPTURA', 'Vacía si captura RH. Si captura un área, el nombre de esa área.', 'Elige un área de la lista.'));
        }

        $ruta = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        $escritor = new Writer($opciones);
        $escritor->openToFile($ruta);

        $borde = new Border(new BorderPart(BorderName::BOTTOM, 'B19657'));
        $titulo = new Style(fontBold: true, fontColor: 'FFFFFF', backgroundColor: self::VINO, border: $borde,
            cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true);
        $subtitulo = new Style(fontBold: true, fontColor: self::VINO, fontSize: 13);
        $suave = new Style(fontColor: '6F6468', shouldWrapText: true);
        $automatica = new Style(fontColor: '6F6468', backgroundColor: 'F3EFF1');

        // 1. Capturas: encabezado y 500 renglones con las fórmulas de las columnas automáticas
        $hoja = $escritor->getCurrentSheet();
        $hoja->setName('Capturas');
        $hoja->setSheetView(new SheetView(freezeRow: 2));
        foreach ([1 => 13, 2 => 16, 3 => 36, 4 => 30, 5 => 9, 6 => 9, 7 => 22, 8 => 15, 9 => 34, 10 => 16, 11 => 28, 12 => 14, 13 => 15] as $col => $ancho) {
            $hoja->setColumnWidth($ancho, $col);
        }
        $escritor->addRow(Row::fromValuesWithStyle(self::ENCABEZADOS, $titulo, 30));
        $grises = [2 => $automatica, 3 => $automatica, 4 => $automatica, 6 => $automatica, 9 => $automatica, 11 => $automatica];
        for ($n = 2; $n <= $ultima; $n++) {
            $persona = fn (int $col) => "=IF(\$B{$n}=\"\",\"\",IFERROR(VLOOKUP(\$B{$n}&\"\",Listas!\$A:\$C,{$col},FALSE),\"\"))";
            $codigo = fn (int $col) => "=IF(\$F{$n}=\"\",\"\",IFERROR(VLOOKUP(\$F{$n},Listas!\$E:\$G,{$col},FALSE),\"\"))";
            $escritor->addRow(Row::fromValuesWithStyles(['', '', $persona(2), $persona(3), $codigo(2), '', $codigo(3), '', '', '', '', '', ''], $grises));
        }

        // 2. Instrucciones
        $hoja = $escritor->addNewSheetAndMakeItCurrent();
        $hoja->setName('Instrucciones');
        $hoja->setColumnWidth(120, 1);
        $escritor->addRow(Row::fromValuesWithStyle(['Cómo llenar la plantilla de asistencia'], $subtitulo, 24));
        foreach ([
            '1. Llena la hoja «Capturas»: un renglón por persona y día. Tiene las columnas de la hoja Capturas del Excel de RH y, al final, HORA_SALIDA; no cambies los encabezados.',
            '2. Escribe FECHA (16/12/2026), MATRICULA y CLAVE (la letra del código: A, F, R…). Son obligatorias.',
            '3. NOMBRE, AREA, CODIGO y ESTATUS se llenan solos (columnas en gris). Si NOMBRE queda vacío, esa matrícula no está en tus áreas.',
            '4. HORA_LLEGADA solo para «R» (retardo), en formato de 24 horas: 09:20. OBSERVACIONES: folio del justificante, oficio, etc.',
            '5. AREA_CAPTURA: vacía si captura RH; si captura un área, el nombre de esa área (de la lista). CAPTURADO_POR y GUARDADO déjalas vacías: las pone el sistema.',
            '6. HORA_SALIDA (la última columna) es opcional, en formato de 24 horas: 16:00. Con las dos horas, la pantalla revisa si cumplió su jornada.',
            '7. Guarda el archivo y súbelo en Asistencia → Importar archivo. Primero se revisa; nada cambia hasta que tú lo aplicas.',
            'Se leen solo los valores de la hoja «Capturas»: puedes cambiar colores o anchos sin problema. Si un renglón tiene un error, la pantalla dice cuál y por qué.',
        ] as $linea) {
            $escritor->addRow(Row::fromValuesWithStyle([$linea], $suave));
        }
        $escritor->addRow(Row::fromValues(['']));
        $escritor->addRow(Row::fromValuesWithStyle(['Ejemplo de un renglón (datos inventados):'], $subtitulo));
        $escritor->addRow(Row::fromValuesWithStyle([implode('  |  ', self::ENCABEZADOS)], $titulo));
        $escritor->addRow(Row::fromValues(['16/12/2026  |  SYN-0001  |  PERSONA SINTETICA 01  |  ÁREA DEMO A  |  10  |  R  |  Retardo  |  09:20  |  Tráfico en la avenida  |    |    |    |  16:00'],
            detectFormulas: false));

        // 3. Códigos
        $hoja = $escritor->addNewSheetAndMakeItCurrent();
        $hoja->setName('Códigos');
        foreach ([1 => 10, 2 => 10, 3 => 34, 4 => 50] as $col => $ancho) {
            $hoja->setColumnWidth($ancho, $col);
        }
        $escritor->addRow(Row::fromValuesWithStyle(['CODIGO', 'CLAVE', 'ESTATUS', 'Tratamiento'], $titulo, 22));
        foreach ($codigos as [$clave, $nombre, $tratamiento, $numero]) {
            $escritor->addRow(Row::fromValues([$numero, $clave, $nombre, (string) $tratamiento], detectFormulas: false));
        }

        // 4. Listas (oculta)
        $hoja = $escritor->addNewSheetAndMakeItCurrent();
        $hoja->setName('Listas');
        $hoja->setIsVisible(false);
        $escritor->addRow(Row::fromValues(['MATRICULA', 'NOMBRE', 'AREA', '', 'CLAVE', 'CODIGO', 'ESTATUS', '', 'AREAS', 'HORAS']));
        $n = max(count($personas), count($codigos), count($horas), count($areas));
        for ($i = 0; $i < $n; $i++) {
            $escritor->addRow(Row::fromValues([
                $personas[$i][0] ?? '', $personas[$i][1] ?? '', $personas[$i][2] ?? '', '',
                $codigos[$i][0] ?? '', isset($codigos[$i]) ? $codigos[$i][3] : '', $codigos[$i][1] ?? '', '',
                $areas[$i] ?? '', $horas[$i] ?? '',
            ], detectFormulas: false));   // un nombre que empiece con «=» no debe volverse fórmula
        }

        $escritor->close();

        return $ruta;
    }

    /**
     * [matrícula, nombre, área de hoy] de las personas en las que esta cuenta puede capturar (adscritas a sus áreas en los últimos
     * 45 días; 2026-12-18, A7: antes el nombramiento). RH: todas.
     *
     * @return list<array{0:string,1:string,2:string}>
     */
    public function personas(User $u): array
    {
        $areas = $this->areasDeCaptura($u);
        $desde = now()->subDays(45)->toDateString();
        $personas = Empleado::query()
            ->whereExists(Adscripciones::existeEn('empleados.id', $areas, $desde, '9999-12-31'))
            ->orderBy('matricula')->limit(20000)
            ->get(['id', 'matricula', 'nombre_completo']);
        $hoy = now()->toDateString();
        $nombres = [];
        foreach ($personas->chunk(2000) as $parte) {
            $nombres += app(Adscripciones::class)->nombresDeArea($parte->pluck('id')->all(), $desde, $hoy);
        }

        return $personas->map(fn (Empleado $e) => [(string) $e->matricula, $e->nombre_completo, $nombres[$e->id] ?? ''])->all();
    }

    /** @return list<string> las áreas en las que puede capturar (RH: todas) */
    private function areas(User $u): array
    {
        $ids = $this->areasDeCaptura($u);

        return Departamento::areas()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('nombre')->pluck('nombre')->all();
    }

    /** @return ?list<int> null = todas */
    private function areasDeCaptura(User $u): ?array
    {
        return $u->tienePermiso('asistencia.todas_las_areas') ? null
            : $u->departamentos()->wherePivot('puede_capturar', true)->pluck('departamentos.id')->all();
    }
}
