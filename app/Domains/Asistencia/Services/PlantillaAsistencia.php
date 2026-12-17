<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Personal\Models\Empleado;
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
use OpenSpout\Writer\XLSX\Validation\Rules\WholeNumberValidationRule;
use OpenSpout\Writer\XLSX\Validation\ValidationDisplay;
use OpenSpout\Writer\XLSX\Validation\ValidationOperator;
use OpenSpout\Writer\XLSX\Writer;

/**
 * La plantilla de Excel para importar asistencia (2026-12-16, A3f; Ivan pidió listas desplegables y estilo en vez de un CSV «plano»).
 *
 * Hojas:
 *   Capturas       la que se llena y se sube. Encabezado guinda fijo; listas desplegables de persona (las de tus áreas), código y
 *                  horas (cada 15 min, se puede escribir otra); fecha y minutos con revisión; ayuda al entrar a cada columna.
 *   Instrucciones  cómo llenarla, con un ejemplo.
 *   Códigos        los códigos con su nombre y tratamiento.
 *   Listas         (oculta) lo que alimenta las listas.
 * Al subirla, LectorArchivoAsistencia lee SOLO los valores de «Capturas» (de «SYN-0001 · nombre» y «A · Asistió» toma lo de antes
 * del « · »): los colores, las listas y las otras hojas no importan.
 */
class PlantillaAsistencia
{
    public const FILAS = 500;

    private const VINO = '5C113C';

    public const ENCABEZADOS = ['Número de empleado', 'Fecha', 'Código', 'Hora de llegada', 'Hora de salida', 'Minutos de retardo', 'Observaciones'];

    /** Escribe la plantilla en un archivo temporal y regresa su ruta. */
    public function xlsx(User $u): string
    {
        return $this->escribir($this->personas($u), CodigoAsistencia::where('activo', true)->orderBy('numero')->get()
            ->map(fn (CodigoAsistencia $c) => [$c->clave, $c->nombre, $c->tratamiento])->all());
    }

    /**
     * @param  list<string>  $personas  «número · nombre»
     * @param  list<array{0:string,1:string,2:?string}>  $codigos  [clave, nombre, tratamiento]
     */
    public function escribir(array $personas, array $codigos): string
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
        if ($personas !== []) {
            $opciones->addValidation(0, 2, 0, $ultima, new ListValidationRule(new CellReference(0, 2, 0, count($personas) + 1, true, 'Listas')),
                $ayuda('Persona', 'Elige de la lista (solo las de tus áreas) o escribe el número de empleado.',
                    'Esa persona no está en la lista de tus áreas.'));
        }
        $opciones->addValidation(1, 2, 1, $ultima, new DateValidationRule(ValidationOperator::Between,
            new DateTimeImmutable('2020-01-01'), new DateTimeImmutable('2040-12-31')),
            $ayuda('Fecha', 'El día, como 16/12/2026.', 'Escribe una fecha válida, como 16/12/2026.'));
        $opciones->addValidation(2, 2, 2, $ultima, new ListValidationRule(new CellReference(1, 2, 1, count($codigos) + 1, true, 'Listas')),
            $ayuda('Código', 'Elige el código del día (la hoja «Códigos» explica cada uno).', 'Elige un código de la lista.'));
        foreach ([3 => 'llegada', 4 => 'salida'] as $columna => $cual) {
            $opciones->addValidation($columna, 2, $columna, $ultima, new ListValidationRule(new CellReference(2, 2, 2, count($horas) + 1, true, 'Listas')),
                $ayuda("Hora de {$cual}", 'Elige de la lista o escribe la hora, como 08:05 (formato de 24 horas).',
                    'No está en la lista: si es una hora válida (HH:MM), acéptala.', ErrorStyle::Information));
        }
        $opciones->addValidation(5, 2, 5, $ultima, new WholeNumberValidationRule(ValidationOperator::Between, 0, 1440),
            $ayuda('Minutos de retardo', 'Solo para «R»: los minutos tarde (número entero).', 'Escribe un número entero de 0 a 1440.'));

        $ruta = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        $escritor = new Writer($opciones);
        $escritor->openToFile($ruta);

        $borde = new Border(new BorderPart(BorderName::BOTTOM, 'B19657'));
        $titulo = new Style(fontBold: true, fontColor: 'FFFFFF', backgroundColor: self::VINO, border: $borde,
            cellVerticalAlignment: CellVerticalAlignment::CENTER, shouldWrapText: true);
        $subtitulo = new Style(fontBold: true, fontColor: self::VINO, fontSize: 13);
        $suave = new Style(fontColor: '6F6468', shouldWrapText: true);

        // 1. Capturas
        $hoja = $escritor->getCurrentSheet();
        $hoja->setName('Capturas');
        $hoja->setSheetView(new SheetView(freezeRow: 2));
        foreach ([1 => 34, 2 => 14, 3 => 30, 4 => 16, 5 => 16, 6 => 18, 7 => 44] as $col => $ancho) {
            $hoja->setColumnWidth($ancho, $col);
        }
        $escritor->addRow(Row::fromValuesWithStyle(self::ENCABEZADOS, $titulo, 30));

        // 2. Instrucciones
        $hoja = $escritor->addNewSheetAndMakeItCurrent();
        $hoja->setName('Instrucciones');
        $hoja->setColumnWidth(110, 1);
        $escritor->addRow(Row::fromValuesWithStyle(['Cómo llenar la plantilla de asistencia'], $subtitulo, 24));
        foreach ([
            '1. Llena la hoja «Capturas»: un renglón por persona y día. No cambies los encabezados del renglón 1.',
            '2. Número de empleado, Fecha y Código son obligatorios. Las demás columnas son opcionales.',
            '3. Usa las listas desplegables (persona, código y horas) o escribe el dato. Al entrar a una celda aparece una ayuda.',
            '4. Hora de llegada y de salida en formato de 24 horas (08:05, 15:30). Con las dos, la pantalla revisa si cumplió su jornada.',
            '5. Minutos de retardo solo para «R». Observaciones: folio del justificante, oficio, etc.',
            '6. Guarda el archivo y súbelo en Asistencia → Importar archivo. Primero se revisa; nada cambia hasta que tú aplicas.',
            'Del archivo solo se leen los valores de la hoja «Capturas»: puedes cambiar colores o anchos sin problema.',
            'Si un renglón tiene un error, no se aplica nada y la pantalla dice cuál renglón y por qué.',
        ] as $linea) {
            $escritor->addRow(Row::fromValuesWithStyle([$linea], $suave));
        }
        $escritor->addRow(Row::fromValues(['']));
        $escritor->addRow(Row::fromValuesWithStyle(['Ejemplo de un renglón (datos inventados):'], $subtitulo));
        $escritor->addRow(Row::fromValuesWithStyle([implode('  |  ', self::ENCABEZADOS)], $titulo));
        $escritor->addRow(Row::fromValues(['SYN-0001 · PERSONA SINTETICA 01  |  16/12/2026  |  R · Retardo  |  09:20  |  16:00  |  20  |  Tráfico en la avenida']));

        // 3. Códigos
        $hoja = $escritor->addNewSheetAndMakeItCurrent();
        $hoja->setName('Códigos');
        foreach ([1 => 10, 2 => 34, 3 => 46] as $col => $ancho) {
            $hoja->setColumnWidth($ancho, $col);
        }
        $escritor->addRow(Row::fromValuesWithStyle(['Clave', 'Nombre', 'Tratamiento'], $titulo, 22));
        foreach ($codigos as [$clave, $nombre, $tratamiento]) {
            $escritor->addRow(Row::fromValues([$clave, $nombre, (string) $tratamiento]));
        }

        // 4. Listas (oculta)
        $hoja = $escritor->addNewSheetAndMakeItCurrent();
        $hoja->setName('Listas');
        $hoja->setIsVisible(false);
        $escritor->addRow(Row::fromValues(['Personas', 'Códigos', 'Horas']));
        $n = max(count($personas), count($codigos), count($horas));
        for ($i = 0; $i < $n; $i++) {
            $escritor->addRow(Row::fromValues([
                $personas[$i] ?? '',
                isset($codigos[$i]) ? $codigos[$i][0].' · '.$codigos[$i][1] : '',
                $horas[$i] ?? '',
            ]));
        }

        $escritor->close();

        return $ruta;
    }

    /**
     * «SYN-0001 · PERSONA SINTETICA 01» de las personas en las que esta cuenta puede capturar (nombramiento vigente en los últimos
     * 45 días). RH: todas.
     *
     * @return list<string>
     */
    public function personas(User $u): array
    {
        $areas = $u->tienePermiso('asistencia.todas_las_areas') ? null
            : $u->departamentos()->wherePivot('puede_capturar', true)->pluck('departamentos.id')->all();
        $desde = now()->subDays(45)->toDateString();

        return Empleado::query()
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('nombramientos as n')->join('plazas as p', 'p.id', '=', 'n.plaza_id')
                ->whereColumn('n.empleado_id', 'empleados.id')->whereNull('n.deleted_at')
                ->where(fn ($x) => $x->whereNull('n.fecha_fin')->orWhere('n.fecha_fin', '>=', $desde))
                ->when($areas !== null, fn ($q) => $q->whereIn('p.departamento_id', $areas)))
            ->orderBy('numero_empleado')->limit(LectorArchivoAsistencia::MAX_FILAS)
            ->get(['id', 'numero_empleado', 'nombre', 'apellido_paterno', 'apellido_materno'])
            ->map(fn (Empleado $e) => $e->numero_empleado.' · '.$e->nombre_completo)->all();
    }
}
