<?php

namespace App\Http\Controllers\Web;

use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Asistencia\Models\LoteAsistencia;
use App\Domains\Asistencia\Services\ImportadorAsistencia;
use App\Domains\Asistencia\Services\LectorArchivoAsistencia;
use App\Domains\Asistencia\Services\PlantillaAsistencia;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Personal\Models\LotePlantilla;
use App\Models\User;
use App\Services\SubidaPorPartes;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Importar asistencia desde un archivo (2026-12-16, A3d). Todas con el permiso «asistencia.importar».
 *
 *   GET    /asistencia/importar                       asistencia.importar            subir archivo + formato + lotes recientes
 *   POST   /asistencia/importar                       asistencia.importar.subir      lee el archivo y lo REVISA (no aplica nada)
 *   GET    /asistencia/importar/plantilla             asistencia.importar.plantilla  plantilla de Excel con listas desplegables
 *          ?formato=csv                                                              (A3f, 2026-12-16) o el CSV simple de ejemplo
 *   GET    /asistencia/importar/{lote}                asistencia.importar.lote       revisión: qué hará cada fila, o sus errores
 *          ?ver=errores|todas ?pagina=
 *   POST   /asistencia/importar/{lote}/aplicar        asistencia.importar.aplicar    aplica TODO o nada (motivo si cambia días validados)
 *   POST   /asistencia/importar/{lote}/descartar      asistencia.importar.descartar  abandona el lote sin aplicarlo
 *
 * Pasos para el usuario: 1) sube el CSV/XLSX → si falta una columna obligatoria, se dice cuál y no se guarda nada;
 * 2) revisa: cada fila con lo que hará (nuevo, cambia…) o con su error; 3) aplica todo o descarta.
 * Un lote lo ve y lo aplica quien lo subió, o quien ve todas las áreas (RH, superadmin). Las reglas están en ImportadorAsistencia.
 */
class ImportacionAsistenciaController
{
    private const POR_PAGINA = 50;

    public function __construct(private ImportadorAsistencia $importador, private LectorArchivoAsistencia $lector) {}

    public function index(Request $r): View
    {
        $u = $r->user();
        $lotes = LoteAsistencia::query()
            ->when(! $u->tienePermiso('asistencia.todas_las_areas'), fn ($q) => $q->where('subido_por', $u->id))
            ->orderByDesc('id')->limit(15)->get();

        return view('asistencia.importar', [
            'lotes' => $lotes,
            'usuarios' => User::whereIn('id', $lotes->pluck('subido_por')->filter()->unique())->pluck('nombre', 'id'),
            'comoRh' => $u->tienePermiso('asistencia.todas_las_areas'),
            'columnas' => $this->columnas(),
            'codigos' => CodigoAsistencia::where('activo', true)->orderBy('numero')->get(),
            'maxFilas' => LectorArchivoAsistencia::MAX_FILAS,
            // 2026-12-22: cargas del Excel de RH que se cortaron: [id de la subida => archivo], para seguirlas.
            'aMedias' => $u->tienePermiso('asistencia.todas_las_areas') ? app(SubidaPorPartes::class)->aMedias($u) : [],
            // 2026-12-21 (A8b): el Excel de RH desde esta página (Web\ImportacionRhController), solo RH.
            'excelRh' => $u->tienePermiso('asistencia.todas_las_areas'),
            'muyGrande' => $r->boolean('muy_grande'),
            'maxBytes' => self::maxBytes(),
            'maxTexto' => self::enMb(self::maxBytes()),
            'excelRhPersonal' => $u->tienePermiso('asistencia.todas_las_areas') && $u->tienePermiso('personal.editar'),
            'lotesPlantilla' => $u->tienePermiso('personal.editar')
                ? LotePlantilla::orderByDesc('id')->limit(5)->get(['id', 'nombre_archivo', 'fecha_corte', 'estatus', 'conteos', 'created_at']) : collect(),
        ]);
    }

    /** Lo que se puede subir de una sola vez: 5 MB, o menos si PHP no deja (de fábrica, 2 MB). El Excel de RH va en pedazos. */
    public static function maxBytes(): int
    {
        return (int) min(5 * 1024 * 1024, UploadedFile::getMaxFilesize());
    }

    private static function enMb(int $bytes): string
    {
        return rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.').' MB';
    }

    public function subir(Request $r): RedirectResponse
    {
        $r->validate(['archivo' => 'required|file|max:5120|extensions:csv,txt,xlsx'], [
            'archivo.required' => 'Elige el archivo que vas a importar.',
            'archivo.max' => $pesado = 'El archivo pesa más de '.self::enMb(self::maxBytes()).': deja solo los días que vas a registrar, o divídelo en dos.',
            'archivo.uploaded' => $pesado,   // lo rechazó PHP (upload_max_filesize)
            'archivo.extensions' => 'El archivo debe ser CSV o XLSX.',
        ]);
        $archivo = $r->file('archivo');
        $u = $r->user();
        $hash = hash_file('sha256', $archivo->getRealPath());

        if ($previo = $this->importador->loteDelArchivo($hash)) {
            return $previo->estatus === 'aplicado' || ! $this->puedeVer($u, $previo)
                ? back()->with('aviso', "Ese archivo ya se importó (lote #{$previo->id}). Si quieres corregir algo, hazlo en la asistencia o sube un archivo nuevo con las correcciones.")
                : redirect()->route('asistencia.importar.lote', $previo)->with('aviso', 'Ese archivo ya estaba en revisión: aquí está.');
        }

        try {
            $leido = $this->lector->leer($archivo->getRealPath(), $archivo->getClientOriginalExtension());
            $lote = $this->importador->revisar($leido['filas'], $u->tienePermiso('asistencia.todas_las_areas') ? 'rh' : 'area', $u,
                mb_substr($archivo->getClientOriginalName(), 0, 200), $hash);
        } catch (DomainException $e) {
            return back()->withErrors(['archivo' => $e->getMessage()]);
        }

        $mensaje = $lote->estatus === 'validado'
            ? 'Archivo revisado: '.$this->filas($lote->filas_total).' sin errores. Revisa qué hará cada una y aplícalo.'
            : 'Archivo revisado: '.$this->filas($lote->filas_con_error).' de '.number_format($lote->filas_total).' con error. No se aplicó nada.';
        if ($leido['ignoradas']) {
            $mensaje .= ' Columnas que no se usan y no se guardaron: '.implode(', ', array_slice($leido['ignoradas'], 0, 8)).'.';
        }

        return redirect()->route('asistencia.importar.lote', $lote)->with($lote->estatus === 'validado' ? 'estado' : 'aviso', $mensaje);
    }

    public function lote(Request $r, LoteAsistencia $lote): View|RedirectResponse
    {
        $u = $r->user();
        if (! $this->puedeVer($u, $lote)) {
            return redirect()->route('asistencia.importar')->with('aviso', 'Ese lote lo subió otra cuenta: solo lo ven quien lo subió y RH.');
        }
        $d = $r->validate(['ver' => 'nullable|in:errores,todas']);
        $ver = $d['ver'] ?? ($lote->filas_con_error > 0 && $lote->estatus === 'rechazado' ? 'errores' : 'todas');
        $filas = $lote->filas()->when($ver === 'errores', fn ($q) => $q->where('estatus', 'error'))
            ->orderBy('numero_fila')->paginate(self::POR_PAGINA, ['*'], 'pagina')->withQueryString();

        $previa = $lote->estatus === 'validado' ? $this->importador->vistaPrevia($lote) : null;
        $fechas = $lote->filas()->where('estatus', '!=', 'error')->get(['datos'])->pluck('datos.fecha')->filter()->sort()->values();

        return view('asistencia.lote', [
            'lote' => $lote,
            'filas' => $filas,
            'ver' => $ver,
            'previa' => $previa,
            'puedeAplicar' => $lote->estatus === 'validado',
            'usuarios' => User::whereIn('id', array_filter([$lote->subido_por, $lote->aplicado_por]))->pluck('nombre', 'id'),
            'codigos' => CodigoAsistencia::where('activo', true)->get()->keyBy('clave'),
            'urlAsistencia' => $fechas->isNotEmpty() ? $this->urlAsistencia($fechas->first()) : null,
            'rango' => $fechas->isNotEmpty() ? [$fechas->first(), $fechas->last()] : null,
        ]);
    }

    public function aplicar(Request $r, LoteAsistencia $lote): RedirectResponse
    {
        $u = $r->user();
        if (! $this->puedeVer($u, $lote)) {
            return redirect()->route('asistencia.importar')->with('aviso', 'Ese lote lo subió otra cuenta: solo lo aplican quien lo subió y RH.');
        }
        $pideMotivo = $lote->estatus === 'validado' && $this->importador->vistaPrevia($lote)['pide_motivo'];
        $d = $r->validate(['motivo' => [$pideMotivo ? 'required' : 'nullable', 'string', 'min:5', 'max:500']], [
            'motivo.required' => 'Algunas filas cambian días ya validados: escribe el motivo del cambio.',
            'motivo.min' => 'Escribe un motivo un poco más claro (al menos 5 letras).',
        ]);

        try {
            $lote = $this->importador->aplicar($lote, $u, $d['motivo'] ?? null);
        } catch (DomainException $e) {
            return redirect()->route('asistencia.importar.lote', $lote)->with('aviso', $e->getMessage());
        }

        if ($lote->estatus !== 'aplicado') {
            return redirect()->route('asistencia.importar.lote', [$lote, 'ver' => 'errores'])
                ->with('aviso', 'No se aplicó nada: al volver a revisar, '.$this->filas($lote->filas_con_error).' ya no '
                    .($lote->filas_con_error === 1 ? 'pasa' : 'pasan').' (abajo dice por qué). Corrige el archivo y súbelo otra vez.');
        }

        $partes = [$this->filas($lote->filas_aplicadas).' '.($lote->filas_aplicadas === 1 ? 'quedó registrada' : 'quedaron registradas')];
        if ($lote->filas_duplicadas) {
            $partes[] = number_format($lote->filas_duplicadas).' ya '.($lote->filas_duplicadas === 1 ? 'estaba' : 'estaban').' así';
        }
        if ($lote->conflictos) {
            $partes[] = number_format($lote->conflictos).' con RH (ver abajo)';
        }

        return redirect()->route('asistencia.importar.lote', $lote)
            ->with('estado', 'Listo: '.implode(', ', $partes).'. Lo importado queda «por validar».');
    }

    public function descartar(Request $r, LoteAsistencia $lote): RedirectResponse
    {
        if (! $this->puedeVer($r->user(), $lote)) {
            return redirect()->route('asistencia.importar')->with('aviso', 'Ese lote lo subió otra cuenta.');
        }
        try {
            $this->importador->descartar($lote, $r->user());
        } catch (DomainException $e) {
            return redirect()->route('asistencia.importar.lote', $lote)->with('aviso', $e->getMessage());
        }

        return redirect()->route('asistencia.importar')->with('estado', "Lote #{$lote->id} descartado: no se aplicó nada. El mismo archivo se puede volver a subir.");
    }

    /**
     * La plantilla (2026-12-16, A3f): un Excel con listas desplegables de persona (sus áreas), código y horas (PlantillaAsistencia).
     * ?formato=csv: el CSV simple de ejemplo, con datos sintéticos, para sistemas que solo sacan CSV (Excel lo abre bien por el BOM).
     * 2026-12-18: si PHP no tiene la extensión zip (el XLSX es un ZIP), se avisa y se ofrece el CSV en vez de un error 500.
     */
    public function plantilla(Request $r, PlantillaAsistencia $plantilla): BinaryFileResponse|StreamedResponse|RedirectResponse
    {
        if ($r->query('formato') !== 'csv' && ! class_exists(\ZipArchive::class)) {
            return redirect()->route('asistencia.importar')->with('aviso', 'El Excel no se puede generar ahora: a PHP le falta la extensión zip '
                .'(«extension=zip» en php.ini; después reiniciar el servidor). Mientras, usa la plantilla CSV: '.route('asistencia.importar.plantilla', ['formato' => 'csv']));
        }
        if ($r->query('formato') !== 'csv') {
            return response()->download($plantilla->xlsx($r->user()), 'plantilla-asistencia.xlsx',
                ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend();
        }

        return response()->streamDownload(function () {
            $h = fopen('php://output', 'w');
            fwrite($h, "\xEF\xBB\xBF");
            fputcsv($h, array_keys(LectorArchivoAsistencia::COLUMNAS), ',', '"', '');
            $hoy = now();
            // Mismo orden que LectorArchivoAsistencia::COLUMNAS: matricula, fecha, codigo, departamento_id, hora_llegada,
            // hora_salida, minutos_retardo, observaciones, clave_origen.
            fputcsv($h, ['SYN-0001', $hoy->format('Y-m-d'), 'A', '', '08:55', '16:00', '', '', ''], ',', '"', '');
            fputcsv($h, ['SYN-0002', $hoy->format('Y-m-d'), 'R', '', '09:20', '16:05', '20', '', ''], ',', '"', '');
            fputcsv($h, ['SYN-0003', $hoy->format('Y-m-d'), 'I', '', '', '', '', 'Incapacidad folio 123', ''], ',', '"', '');
            fclose($h);
        }, 'plantilla-asistencia.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function puedeVer(User $u, LoteAsistencia $lote): bool
    {
        return $lote->subido_por === $u->id || $u->tienePermiso('asistencia.todas_las_areas');
    }

    /** La cuadrícula en el periodo y el día de la primera fecha importada. */
    private function urlAsistencia(string $fecha): string
    {
        $periodo = PeriodoNomina::where('fecha_inicio', '<=', $fecha)->where('fecha_fin', '>=', $fecha)->orderByDesc('fecha_inicio')->value('id');

        return route('asistencia', array_filter(['periodo' => $periodo, 'dia' => $fecha]));
    }

    private function filas(int $n): string
    {
        return number_format($n).($n === 1 ? ' fila' : ' filas');
    }

    /** Para la ayuda «Cómo debe venir el archivo». */
    private function columnas(): array
    {
        // 2026-12-21 (A8b): con los nombres de la hoja Capturas del Excel de RH (la plantilla trae esas columnas). Los nombres
        // de antes (matricula, codigo, hora_salida…) se siguen leyendo.
        return [
            ['FECHA', true, 'El día: DD/MM/AAAA o AAAA-MM-DD', '16/12/2026'],
            ['MATRICULA', true, 'Matrícula, tal como está en el sistema', 'SYN-0001'],
            ['CLAVE o CODIGO', true, 'La letra (CLAVE) o el número (CODIGO) del código; si vienen los dos, deben coincidir', 'R · 10'],
            ['HORA_LLEGADA', false, 'Hora de llegada, HH:MM (24 horas); para «R»', '09:20'],
            ['HORA_SALIDA', false, 'Hora de salida, HH:MM (la última columna de la plantilla; el Excel de RH no la trae): con la de llegada se revisa la jornada', '16:00'],
            ['OBSERVACIONES', false, 'Notas, p. ej. el folio de una incapacidad', 'Folio 123'],
            ['AREA_CAPTURA', false, 'Vacía si captura RH; si captura un área, su nombre', ''],
            ['NOMBRE, AREA, ESTATUS, CAPTURADO_POR, GUARDADO', false, 'Solo informan (en la plantilla se llenan solas o las pone el sistema): no se guardan', ''],
        ];
    }
}
