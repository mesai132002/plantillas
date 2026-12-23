<?php

namespace App\Http\Controllers\Web;

use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\LotePlantilla;
use App\Domains\Personal\Services\CargaCapturasRh;
use App\Domains\Personal\Services\CargaPlantillaRh;
use App\Domains\Personal\Services\LibroExcelRh;
use App\Models\User;
use App\Services\SubidaPorPartes;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * El Excel de RH desde la pantalla de importar (2026-12-21, A8b; Ivan: «que carguen el mismo tipo de Excel que nos dieron, uno para
 * actualizar el personal y otro para las asistencias, en /asistencia/importar»). Solo RH (ve todas las áreas). Mismo servicio que el
 * comando plantillas:cargar-excel-rh.
 *
 *   POST /asistencia/importar/rh/partes                       .rh.partes               un pedazo de 1 MB del archivo (JS, parte 10)
 *   POST /asistencia/importar/rh/personal                     .rh.personal.subir       revisa Plantilla_total, Horarios y Periodos
 *   GET  /asistencia/importar/rh/personal/{lote}              .rh.personal             la revisión (o lo que pasó, si ya se aplicó)
 *   POST /asistencia/importar/rh/personal/{lote}/aplicar      .rh.personal.aplicar     todo o nada (+ periodos y comprobación)
 *   POST /asistencia/importar/rh/personal/{lote}/descartar    .rh.personal.descartar
 *   POST /asistencia/importar/rh/asistencias                  .rh.asistencias.subir    revisa la hoja Capturas: cuántas son nuevas
 *   GET  /asistencia/importar/rh/asistencias/{subida}         .rh.asistencias          la revisión o el resultado
 *   POST /asistencia/importar/rh/asistencias/{subida}/aplicar .rh.asistencias.aplicar  carga SOLO las diferencias, por validar, por partes
 *   POST /asistencia/importar/rh/asistencias/{subida}/descartar
 * Todas con «asistencia.importar» (grupo de rutas) y además: ver todas las áreas; el personal, también «personal.editar».
 * El archivo se guarda solo mientras dura la revisión (storage/app/privado, fuera de git) y se borra al aplicar o descartar.
 * PHP deja subir 2 MB: el archivo llega en pedazos (SubidaPorPartes). Un Excel chico también puede llegar entero (sin JavaScript).
 * 2026-12-22 (Ivan: que RH pueda cargar el Excel completo desde aquí): al revisar se compara con la base y se guardan solo las
 * diferencias, en partes de CargaCapturasRh::POR_PARTE; «Cargar» las manda una por petición (JS, parte 11), con su avance. Sirve igual
 * para la primera carga (25,000 capturas) que para un Excel actualizado, y si se corta, sigue donde iba.
 */
class ImportacionRhController
{
    /** Sin JavaScript: cuánto trabaja una petición antes de enseñar el avance (nginx corta a los 60 s). */
    private const SEGUNDOS = 25;

    public function __construct(private SubidaPorPartes $subidas) {}

    public function partes(Request $r): JsonResponse
    {
        if (! $r->user()->tienePermiso('asistencia.todas_las_areas')) {
            return response()->json(['ok' => false, 'error' => 'Solo RH sube el Excel de RH.'], 403);
        }
        try {
            $completo = $this->subidas->agregar($r->user(), (string) $r->header('X-Subida'), (int) $r->header('X-Parte'),
                (int) $r->header('X-Partes'), rawurldecode((string) $r->header('X-Nombre')), $r->getContent());
        } catch (DomainException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'completo' => $completo, 'subida' => $r->header('X-Subida')]);
    }

    // ─────────────── Actualizar el personal (Plantilla_total, Horarios, Periodos) ───────────────

    public function personalSubir(Request $r, LibroExcelRh $lector, CargaPlantillaRh $carga): RedirectResponse
    {
        $u = $this->soloRh($r, personal: true);
        $this->holgura();
        ['id' => $id, 'ruta' => $ruta, 'nombre' => $nombre] = $this->recibido($r, 'personal');
        try {
            // En la PRIMERA carga también la hoja Capturas: la más vieja dice desde qué año valen las adscripciones (2026-12-22);
            // sin ella, un Excel de enero dejaría sin área las capturas del año anterior.
            $libro = $lector->leer($ruta, $nombre, ['Plantilla_total', 'Horarios', 'Periodos', ...(CargaPlantillaRh::esPrimeraCarga() ? ['Capturas'] : [])]);
            $desde = CargaPlantillaRh::desdePorOmision($libro);
            $rev = $carga->revisar($libro, $u, $nombre, hash_file('sha256', $ruta), $desde);
        } catch (DomainException $e) {
            $this->subidas->borrar($u, $id);

            return redirect()->route('asistencia.importar')->withErrors(['personal' => $e->getMessage()]);
        }
        $lote = $rev['lote'];
        $lote->update(['conteos' => $lote->conteos + ['desde' => $desde, 'avisos' => array_slice($rev['avisos'], 0, 100)]]);
        if (! $rev['errores']) {
            rename($ruta, $this->rutaLote($lote));   // se guarda para aplicar; se borra al aplicar o descartar
        }
        $this->subidas->borrar($u, $id);

        return redirect()->route('asistencia.importar.rh.personal', $lote)->with($rev['errores'] ? 'aviso' : 'estado', $rev['errores']
            ? count($rev['errores']).' error(es) en el archivo: abajo dice cuáles. No se aplicó nada.'
            : 'Archivo revisado sin errores. Revisa lo que va a cambiar y aplícalo.');
    }

    public function personal(Request $r, LotePlantilla $lote): View
    {
        $this->soloRh($r, personal: true);
        $filas = fn (string $accion, int $max) => $lote->filas()->where('accion', $accion)->orderBy('hoja')->orderBy('numero_fila')->limit($max)->get();

        return view('asistencia.importar-rh-personal', [
            'lote' => $lote,
            'conteos' => $lote->conteos ?? [],
            'errores' => $filas('error', 200),
            'altas' => $lote->filas()->where('accion', 'alta')->where('hoja', 'Plantilla_total')->orderBy('numero_fila')->limit(100)->get(),
            'cambios' => $lote->filas()->where('accion', 'cambio')->where('hoja', 'Plantilla_total')->orderBy('numero_fila')->limit(200)->get(),
            'yaNoVienen' => $filas('ya_no_viene', 300),
            'puedeAplicar' => $lote->estatus === 'revisado' && ($lote->conteos['personas']['error'] ?? 0) === 0
                && ! $lote->filas()->where('accion', 'error')->exists() && is_file($this->rutaLote($lote)),
        ]);
    }

    public function personalAplicar(Request $r, LotePlantilla $lote, LibroExcelRh $lector, CargaPlantillaRh $carga): RedirectResponse
    {
        $u = $this->soloRh($r, personal: true);
        $this->holgura();
        $ruta = $this->rutaLote($lote);
        if ($lote->estatus !== 'revisado' || ! is_file($ruta)) {
            return redirect()->route('asistencia.importar.rh.personal', $lote)->with('aviso', 'Esta revisión ya no se puede aplicar: sube el archivo otra vez.');
        }
        try {
            $libro = $lector->leer($ruta, $lote->nombre_archivo, ['Plantilla_total', 'Horarios', 'Periodos']);
            $plan = $carga->planDe($libro, $lote->conteos['desde'] ?? CargaPlantillaRh::desdePorOmision($libro));
            $guardados = array_intersect_key($lote->conteos ?? [], array_flip(['personas', 'organizacion', 'horarios', 'periodos']));
            // jsonb guarda las llaves en su propio orden: se comparan sin importar el orden (2026-12-21).
            if (self::ordenado($guardados) !== self::ordenado(array_intersect_key($plan['conteos'], $guardados))) {
                $lote->update(['estatus' => 'descartado']);
                @unlink($ruta);

                return redirect()->route('asistencia.importar')->with('aviso', 'La base cambió desde la revisión (alguien cargó o cambió algo): '
                    .'sube el archivo otra vez para revisarlo con lo de ahora. No se aplicó nada.');
            }
            $res = $carga->aplicar($lote, $plan, $u);
        } catch (DomainException $e) {
            return redirect()->route('asistencia.importar.rh.personal', $lote)->with('aviso', 'No se aplicó nada: '.$e->getMessage());
        }
        @unlink($ruta);
        $p = $res['conteos']['personas'];

        return redirect()->route('asistencia.importar.rh.personal', $lote)->with('estado', 'Personal actualizado: '
            .number_format($p['alta']).' alta(s), '.number_format($p['cambio']).' cambio(s), '.number_format($res['cuentas']).' cuenta(s) nueva(s). '
            .($res['comprobacion']['distintas'] ? 'Revisa abajo la comprobación de horarios.' : 'Cada persona quedó con el horario que dice el Excel.'));
    }

    public function personalDescartar(Request $r, LotePlantilla $lote): RedirectResponse
    {
        $this->soloRh($r, personal: true);
        if ($lote->estatus === 'revisado') {
            $lote->update(['estatus' => 'descartado']);
        }
        @unlink($this->rutaLote($lote));

        return redirect()->route('asistencia.importar')->with('estado', 'Revisión descartada: no se cambió nada del personal.');
    }

    // ─────────────── Actualizar las asistencias (hoja Capturas) ───────────────

    /** Lee la hoja una vez, la compara con la base y guarda solo las diferencias, en partes. El Excel ya no hace falta: se borra. */
    public function asistenciasSubir(Request $r, LibroExcelRh $lector, CargaCapturasRh $carga): RedirectResponse
    {
        $u = $this->soloRh($r);
        $this->holgura();
        ['id' => $id, 'ruta' => $ruta, 'nombre' => $nombre] = $this->recibido($r, 'asistencias');
        if (! Empleado::exists()) {
            $this->subidas->borrar($u, $id);

            return redirect()->route('asistencia.importar')->withErrors(['asistencias' => 'Todavía no hay personas en el sistema: primero sube el Excel en «actualizar el personal» y aplícalo; después, las asistencias.']);
        }
        try {
            $capturas = $lector->leer($ruta, $nombre, ['Capturas'])['hojas']['Capturas'];
            $fechas = $this->rango($capturas);
            $resumen = $carga->preparar($capturas);
        } catch (DomainException $e) {
            $this->subidas->borrar($u, $id);

            return redirect()->route('asistencia.importar')->withErrors(['asistencias' => $e->getMessage()]);
        }
        unset($capturas);
        $n = 0;
        foreach ($resumen['grupos'] as $llave => $g) {
            foreach (array_chunk($g['filas'], CargaCapturasRh::POR_PARTE) as $filas) {
                $this->subidas->guardarParte($u, $id, ++$n, ['fuente' => $g['fuente'], 'mes' => $g['mes'], 'filas' => $filas]);
            }
            $resumen['grupos'][$llave]['filas'] = count($g['filas']);
        }
        $resumen['grupos'] = array_values($resumen['grupos']);
        $this->subidas->guardarDatos($u, $id, 'revision', ['nombre' => $nombre, 'resumen' => $resumen, 'fechas' => $fechas, 'partes' => $n]);
        $this->subidas->borrarArchivo($u, $id);

        return redirect()->route('asistencia.importar.rh.asistencias', $id);
    }

    public function asistencias(Request $r, string $subida): View|RedirectResponse
    {
        $u = $this->soloRh($r);
        $revision = $this->subidas->datos($u, $subida, 'revision');
        if (! $revision) {
            return redirect()->route('asistencia.importar')->with('aviso', 'Esa revisión ya no está (se borra al día siguiente): sube el archivo otra vez.');
        }
        $resultado = $this->subidas->datos($u, $subida, 'resultado');
        $suma = fn (string $campo) => array_sum(array_column($revision['resumen']['grupos'], $campo));

        return view('asistencia.importar-rh-asistencias', [
            'subida' => $subida,
            'revision' => $revision,
            'resultado' => $resultado,
            'progreso' => $resultado ? null : $this->subidas->datos($u, $subida, 'progreso'),
            'nuevas' => $suma('nuevas'),
            'cambian' => $suma('cambian'),
            'choques' => $suma('choques'),
            'porCargar' => $suma('filas'),
            'puedeAplicar' => ! $resultado && $this->subidas->partes($u, $subida) !== [],
            'urlAsistencia' => $this->urlAsistencia($revision['fechas'][1] ?? null),
        ]);
    }

    /**
     * Carga lo que falta. Con JavaScript (parte 11, Accept: application/json) una parte por petición, para que ninguna tarde y se vea el
     * avance; sin JavaScript, las que quepan en SEGUNDOS y la página ofrece seguir. Si se corta, se repite sin duplicar nada.
     * Respuesta JSON: {ok, listo, hechas, partes, capturas, total, mes, url} · 409 {ocupado:true}: la petición anterior sigue trabajando.
     */
    public function asistenciasAplicar(Request $r, string $subida, CargaCapturasRh $carga): RedirectResponse|JsonResponse
    {
        $u = $this->soloRh($r);
        $this->holgura();
        $json = $r->expectsJson();
        $pagina = route('asistencia.importar.rh.asistencias', $subida);
        if (! $this->subidas->datos($u, $subida, 'revision')) {
            $porQue = 'Ese archivo ya no está (se borra al día siguiente): súbelo otra vez; lo que ya se cargó no se repite.';

            return $json ? response()->json(['ok' => false, 'error' => $porQue], 404) : redirect()->route('asistencia.importar')->with('aviso', $porQue);
        }
        $hasta = microtime(true) + self::SEGUNDOS;
        try {
            $e = $this->subidas->conCandado($u, $subida, function () use ($u, $subida, $carga, $json, $hasta) {
                do {
                    $e = $this->cargarSiguiente($u, $subida, $carga);
                } while (! $json && ! $e['listo'] && microtime(true) < $hasta);

                return $e;
            });
        } catch (DomainException $ex) {
            $porQue = 'La carga se detuvo: '.$ex->getMessage();

            return $json ? response()->json(['ok' => false, 'error' => $porQue], 422) : redirect($pagina)->with('aviso', $porQue);
        }
        if ($e === null) {
            return $json ? response()->json(['ok' => false, 'ocupado' => true], 409)
                : redirect($pagina)->with('aviso', 'Esta carga ya está corriendo (en otra pestaña, o la petición anterior no ha terminado). Espera un momento y recarga la página.');
        }
        if ($e['listo']) {
            $res = $this->subidas->datos($u, $subida, 'resultado');
            $cargadas = array_sum(array_column($res['lotes'], 'aplicadas'));
            $conErrores = array_filter($res['lotes'], fn ($l) => $l['errores']);
            $r->session()->flash($conErrores || $res['faltaron'] ? 'aviso' : 'estado', match (true) {
                $res['faltaron'] > 0 => 'Se cargaron '.number_format($cargadas).' capturas, pero parte del archivo ya se había borrado (pasó más de un día): súbelo otra vez y entra solo lo que falta.',
                $conErrores !== [] => number_format($cargadas).' captura(s) cargadas; algunas no entraron (abajo dice cuáles y por qué). Al corregirlas, sube el archivo otra vez: solo entran esas.',
                default => 'Listo: '.number_format($cargadas).' captura(s) cargadas, «por validar».',
            });
        } elseif (! $json) {
            $r->session()->flash('aviso', 'Van '.number_format($e['capturas']).' de '.number_format($e['total']).' capturas. Presiona «Seguir cargando» para continuar.');
        }

        return $json ? response()->json(['ok' => true, 'url' => $pagina] + $e) : redirect($pagina);
    }

    /**
     * La siguiente parte (o cerrar la carga si ya no hay). Lo hecho se anota ANTES de borrar la parte; si se corta entre cargar y anotar,
     * CargaCapturasRh::cargarParte reconoce el lote ya aplicado.
     *
     * @return array{listo:bool, hechas:int, partes:int, capturas:int, total:int, mes:?string}
     */
    private function cargarSiguiente(User $u, string $subida, CargaCapturasRh $carga): array
    {
        $revision = $this->subidas->datos($u, $subida, 'revision');
        $total = array_sum(array_column($revision['resumen']['grupos'], 'filas'));
        $p = $this->subidas->datos($u, $subida, 'progreso') ?? ['ultima' => 0, 'hechas' => 0, 'capturas' => 0, 'mes' => null, 'lotes' => []];
        $pendientes = $this->subidas->partes($u, $subida);
        while ($pendientes && $pendientes[0] <= $p['ultima']) {
            $this->subidas->borrarParte($u, $subida, array_shift($pendientes));   // ya estaba anotada
        }
        if ($pendientes && ! $this->subidas->datos($u, $subida, 'resultado')) {
            $n = array_shift($pendientes);
            $parte = $this->subidas->leerParte($u, $subida, $n);
            $l = $carga->cargarParte($parte['filas'], $parte['fuente'], $parte['mes'], $u, $revision['nombre'], $subida, $n, $revision['partes']);
            $p = ['ultima' => $n, 'hechas' => $p['hechas'] + 1, 'capturas' => $p['capturas'] + count($parte['filas']), 'mes' => $parte['mes'],
                'lotes' => self::sumarLote($p['lotes'], $parte['fuente'], $parte['mes'], $l)];
            $this->subidas->guardarDatos($u, $subida, 'progreso', $p);
            $this->subidas->borrarParte($u, $subida, $n);
        }
        if (! $pendientes && ! $this->subidas->datos($u, $subida, 'resultado')) {
            $this->subidas->guardarDatos($u, $subida, 'resultado', ['lotes' => array_values($p['lotes']), 'faltaron' => max(0, $revision['partes'] - $p['hechas'])]);
        }

        return ['listo' => ! $pendientes, 'hechas' => $p['hechas'], 'partes' => $revision['partes'], 'capturas' => $p['capturas'], 'total' => $total, 'mes' => $p['mes']];
    }

    /** Varias partes del mismo mes y fuente se enseñan en un solo renglón. */
    private static function sumarLote(array $lotes, string $fuente, string $mes, array $l): array
    {
        $llave = "{$mes}|{$fuente}";
        $x = $lotes[$llave] ?? ['mes' => $mes, 'fuente' => $fuente, 'lotes' => 0, 'rechazados' => [], 'aplicadas' => 0, 'duplicadas' => 0, 'conflictos' => 0, 'filas' => 0, 'errores' => []];
        foreach (['aplicadas', 'duplicadas', 'conflictos', 'filas'] as $campo) {
            $x[$campo] += $l[$campo];
        }
        $x['lotes'] += $l['id'] ? 1 : 0;
        if ($l['estatus'] !== 'aplicado' && $l['id']) {
            $x['rechazados'][] = $l['id'];
        }
        $x['errores'] = array_slice([...$x['errores'], ...$l['errores']], 0, 40);

        $lotes[$llave] = $x;

        return $lotes;
    }

    public function asistenciasDescartar(Request $r, string $subida): RedirectResponse
    {
        $this->subidas->borrar($this->soloRh($r), $subida);

        return redirect()->route('asistencia.importar')->with('estado', 'Archivo descartado: no se cargó nada.');
    }

    // ─────────────── ayudas ───────────────

    private function soloRh(Request $r, bool $personal = false): User
    {
        $u = $r->user();
        abort_unless($u->tienePermiso('asistencia.todas_las_areas') && (! $personal || $u->tienePermiso('personal.editar')), 403);

        return $u;
    }

    /** El archivo de la petición: una subida por partes ya completa («subida») o uno chico que llegó entero («archivo»). */
    private function recibido(Request $r, string $campo): array
    {
        $u = $r->user();
        if (filled($r->input('subida'))) {
            $a = $this->subidas->archivo($u, (string) $r->input('subida'));
            if (! $a) {
                throw ValidationException::withMessages([$campo => 'El archivo no terminó de subir: elígelo otra vez.'])->redirectTo(route('asistencia.importar'));
            }

            return ['id' => (string) $r->input('subida')] + $a;
        }
        $f = $r->file('archivo');
        if (! $f || ! $f->isValid()) {
            $mensaje = $f && in_array($f->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? 'El archivo pesa más de lo que deja subir el servidor de una vez: recarga la página para que se suba en partes.'
                : 'Elige el Excel de RH (.xlsx).';
            throw ValidationException::withMessages([$campo => $mensaje])->redirectTo(route('asistencia.importar'));
        }
        if (strtolower($f->getClientOriginalExtension()) !== 'xlsx') {
            throw ValidationException::withMessages([$campo => 'El Excel de RH debe ser .xlsx.'])->redirectTo(route('asistencia.importar'));
        }
        $id = $this->subidas->guardarEntero($u, $f->getRealPath(), $f->getClientOriginalName());

        return ['id' => $id] + $this->subidas->archivo($u, $id);
    }

    /** El mismo arreglo con sus llaves en orden, en todos los niveles. */
    private static function ordenado(array $a): array
    {
        ksort($a);

        return array_map(fn ($v) => is_array($v) ? self::ordenado($v) : $v, $a);
    }

    private function rutaLote(LotePlantilla $lote): string
    {
        $dir = storage_path('app/privado/excel-rh');
        if (! is_dir($dir)) {
            mkdir($dir, 0770, true);
        }

        return "{$dir}/lote-{$lote->id}.xlsx";
    }

    /** Leer y revisar el Excel de RH tarda más que una página normal. */
    private function holgura(): void
    {
        @set_time_limit(600);
        if (ini_get('memory_limit') !== '-1') {
            @ini_set('memory_limit', '1024M');
        }
    }

    /** @return array{0:?string, 1:?string} primera y última fecha de la hoja Capturas */
    private function rango(array $capturas): array
    {
        $fechas = array_filter(array_map(fn ($c) => CargaPlantillaRh::fecha((string) ($c['FECHA'] ?? '')), $capturas));

        return $fechas ? [min($fechas), max($fechas)] : [null, null];
    }

    private function urlAsistencia(?string $fecha): ?string
    {
        if (! $fecha) {
            return null;
        }
        $periodo = PeriodoNomina::where('fecha_inicio', '<=', $fecha)->where('fecha_fin', '>=', $fecha)->orderByDesc('fecha_inicio')->value('id');

        return route('asistencia', array_filter(['periodo' => $periodo, 'dia' => $fecha]));
    }
}
