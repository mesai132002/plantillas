<?php

namespace App\Domains\Personal\Services;

use App\Domains\Asistencia\Models\Horario;
use App\Domains\Asistencia\Services\PermisosAsistencia;
use App\Domains\Asistencia\Services\ResolutorHorario;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Direccion;
use App\Domains\Organizacion\Models\Puesto;
use App\Domains\Personal\Models\Adscripcion;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Models\LotePlantilla;
use App\Domains\Personal\Models\TipoIncidencia;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * La plantilla de RH a la base (2026-12-21, A8; D5, D6, D9 y D15 de Ivan). Lee lo que dejó LibroExcelRh. Dos pasos, como el
 * importador de asistencia:
 *
 *   revisar()  Sin tocar nada de la plantilla: qué pasa con cada renglón de Plantilla_total (alta, cambio —y qué cambia—, sin cambio,
 *              error), quién «ya no viene» (tenía adscripción de una plantilla anterior y ya no está: SOLO AVISO, nunca baja), qué
 *              direcciones, subdirecciones, áreas y puestos son nuevos, qué pasa con cada horario (hoja Horarios) y cada periodo
 *              (hoja Periodos). Guarda el lote (lotes_plantilla, estatus «revisado») y sus renglones (lote_plantilla_filas).
 *              Un solo error en Plantilla_total, Horarios o Periodos y el lote no se aplica (todo o nada).
 *   aplicar()  En UNA transacción: direcciones › subdirecciones › áreas y puestos; personas (alta o cambio de nombre); su adscripción
 *              (fuente «plantilla_rh», desde la fecha que se diga: la primera carga cubre todo el año de las capturas, las siguientes
 *              desde la fecha de corte); la cuenta de quien no tenga (D6/D15: con su matrícula, sin rol y SIN contraseña —no entra
 *              hasta que RH le genere una temporal—); y los horarios (General, Área, Trabajador). Después, los periodos uno por uno
 *              con PermisosAsistencia (los registra quien corre la carga; si es RH o superadmin, quedan autorizados) y la
 *              comprobación: ResolutorHorario debe dar a cada persona el horario y la capa que dice su renglón (ENTRADA, SALIDA,
 *              DESCANSO, HORARIO_DE).
 * Lo que ya está igual no se toca: se puede repetir con el mismo archivo o con uno nuevo. «Ya no viene» solo mira adscripciones que
 * puso una plantilla de RH (fuente plantilla_rh): las de la muestra sintética (pantalla) nunca cuentan. Tolerancias de los horarios:
 * las de siempre (10 y 30 min) hasta que RH diga otras.
 * Las capturas (hoja Capturas) las carga CargaCapturasRh, con el importador de asistencia.
 */
class CargaPlantillaRh
{
    /** NOMINA del Excel (sin acentos, en mayúsculas) => clave de tipos_nomina */
    public const NOMINAS = ['CONFIANZA' => 'CONFIANZA', 'MECANIZADA' => 'MECANIZADA', 'LISTA DE RAYA' => 'LISTA_RAYA', 'POLICIA' => 'POLICIA'];

    /** HORARIO_DE (Plantilla_total) y TIPO (Horarios) => capa de horarios */
    public const CAPAS = ['GENERAL' => 'general', 'AREA' => 'area', 'TRABAJADOR' => 'persona'];

    /** TIPO de la hoja Periodos => clave de tipos_incidencia */
    public const PERIODOS = ['VACACIONES' => 'VACACIONES', 'DIA ECONOMICO' => 'DIA_ECONOMICO', 'INCAPACIDAD' => 'INCAPACIDAD',
        'COMISION' => 'COMISION', 'PERMISO' => 'PERMISO', 'PERMISO DE DIA COMPLETO' => 'PERMISO'];

    public const SIN_SUBDIRECCION = '(Sin subdirección)';

    private const DIAS = ['LUNES' => 'L', 'MARTES' => 'M', 'MIERCOLES' => 'X', 'JUEVES' => 'J', 'VIERNES' => 'V', 'SABADO' => 'S', 'DOMINGO' => 'D'];

    public function __construct(private Adscripciones $adscripciones, private Bitacora $bitacora) {}

    /**
     * @param  array{corte:?string, hojas:array<string,list<array>>}  $libro  lo que regresa LibroExcelRh::leer
     * @return array{lote:LotePlantilla, conteos:array, errores:list<string>, avisos:list<string>, plan:array}
     */
    public function revisar(array $libro, User $u, string $nombreArchivo, string $hash, string $desde): array
    {
        $corte = $libro['corte'] ?? null;
        if (! $corte) {
            throw new DomainException('No se sabe la fecha de corte del archivo: ni su nombre («…_2026-12-02.xlsx») ni la hoja Info («Generado: 02/12») la traen.');
        }
        $plan = $this->planear($libro, $corte, $desde);

        $lote = DB::transaction(function () use ($plan, $u, $nombreArchivo, $hash, $corte) {
            LotePlantilla::where('hash_archivo', $hash)->where('estatus', 'revisado')->update(['estatus' => 'descartado']);
            $lote = LotePlantilla::create(['nombre_archivo' => mb_substr($nombreArchivo, 0, 200), 'hash_archivo' => $hash,
                'fecha_corte' => $corte, 'estatus' => 'revisado', 'conteos' => $plan['conteos'], 'subido_por' => $u->id]);
            $ahora = now();
            $filas = [];
            foreach ($plan['renglones'] as $r) {
                $filas[] = ['lote_id' => $lote->id, 'hoja' => $r['hoja'], 'numero_fila' => $r['fila'], 'matricula' => $r['matricula'],
                    'accion' => $r['accion'], 'datos' => json_encode($r['datos'], JSON_UNESCAPED_UNICODE),
                    'errores' => $r['errores'] ? json_encode($r['errores'], JSON_UNESCAPED_UNICODE) : null, 'created_at' => $ahora, 'updated_at' => $ahora];
            }
            foreach (array_chunk($filas, 500) as $parte) {
                DB::table('lote_plantilla_filas')->insert($parte);
            }

            return $lote;
        });
        $this->bitacora->registrar('personal.plantilla_revisada', 'lote_plantilla', $lote->id, ['archivo' => $lote->nombre_archivo,
            'corte' => $corte] + $plan['conteos']['personas']);

        return ['lote' => $lote, 'conteos' => $plan['conteos'], 'errores' => $plan['errores'], 'avisos' => $plan['avisos'], 'plan' => $plan];
    }

    /**
     * Aplica un lote revisado con el plan que dio revisar(). Todo o nada (la plantilla y los horarios); después los periodos y la
     * comprobación de horarios.
     *
     * @return array{conteos:array, cuentas:int, horarios:array<string,int>, periodos:array<string,int>, avisos:list<string>,
     *               comprobacion:array{revisadas:int, distintas:list<string>}}
     */
    public function aplicar(LotePlantilla $lote, array $plan, User $u): array
    {
        if ($plan['errores']) {
            throw new DomainException('El archivo tiene '.count($plan['errores']).' error(es): corrígelos y vuelve a cargarlo. No se aplicó nada.');
        }
        $desde = $plan['desde'];
        $corte = $plan['corte'];

        $ids = DB::transaction(function () use ($lote, $plan, $u, $desde) {
            $l = LotePlantilla::whereKey($lote->id)->lockForUpdate()->firstOrFail();
            if ($l->estatus !== 'revisado') {
                throw new DomainException("Este lote ya no se puede aplicar: está «{$l->estatus}».");
            }
            $org = $this->aplicarOrganizacion($plan);
            $empleados = $this->aplicarPersonas($plan, $org, $l, $u, $desde);
            $cuentas = $this->crearCuentas($plan, $empleados);
            $horarios = $this->aplicarHorarios($plan, $org, $empleados, $desde, $plan['corte']);
            $l->update(['estatus' => 'aplicado', 'aplicado_por' => $u->id, 'aplicado_en' => now(),
                'conteos' => $plan['conteos'] + ['aplicado' => ['cuentas_nuevas' => $cuentas, 'horarios' => $horarios]]]);

            return ['empleados' => $empleados, 'cuentas' => $cuentas, 'horarios' => $horarios];
        });
        $this->adscripciones = app()->make(Adscripciones::class);   // la memoria de adscripciones de antes ya no sirve

        $this->bitacora->registrar('personal.plantilla_aplicada', 'lote_plantilla', $lote->id, ['corte' => $corte, 'desde' => $desde,
            'cuentas_nuevas' => $ids['cuentas']] + $plan['conteos']['personas'] + ['horarios' => $ids['horarios']]);
        if ($ids['cuentas'] > 0) {
            $this->bitacora->registrar('usuario.cuentas_de_plantilla', 'lote_plantilla', $lote->id, ['cuentas' => $ids['cuentas'],
                'roles' => [], 'sin_contrasena' => true, 'via' => 'carga de la plantilla de RH']);
        }

        [$periodos, $avisos] = $this->aplicarPeriodos($plan, $ids['empleados'], $u, $lote);
        $comprobacion = $this->comprobarHorarios($plan, $ids['empleados'], $corte);

        // Lo que pasó queda en el lote (la pantalla lo enseña después de aplicar).
        $lote->refresh();
        $lote->update(['conteos' => $lote->conteos + ['resultado' => ['cuentas_nuevas' => $ids['cuentas'], 'horarios' => $ids['horarios'],
            'periodos' => $periodos, 'avisos' => array_slice($avisos, 0, 50), 'comprobadas' => $comprobacion['revisadas'],
            'distintas' => array_slice($comprobacion['distintas'], 0, 20), 'total_distintas' => count($comprobacion['distintas'])]]]);

        return ['conteos' => $plan['conteos'], 'cuentas' => $ids['cuentas'], 'horarios' => $ids['horarios'], 'periodos' => $periodos,
            'avisos' => $avisos, 'comprobacion' => $comprobacion];
    }

    /** El plan de un archivo sin guardar lote (la pantalla lo vuelve a armar al aplicar, para no guardar el plan entero). */
    public function planDe(array $libro, string $desde): array
    {
        if (! ($libro['corte'] ?? null)) {
            throw new DomainException('No se sabe la fecha de corte del archivo.');
        }

        return $this->planear($libro, $libro['corte'], $desde);
    }

    /**
     * Desde cuándo valen las adscripciones y horarios nuevos: en la PRIMERA carga, el 1 de enero del año de la captura más vieja (o
     * del corte), para que las capturas viejas caigan en su área; después, la fecha de corte.
     */
    public static function desdePorOmision(array $libro): string
    {
        if (! self::esPrimeraCarga()) {
            return $libro['corte'];
        }
        $fechas = array_filter(array_map(fn ($r) => self::fecha((string) ($r['FECHA'] ?? '')), $libro['hojas']['Capturas'] ?? []));

        return substr($fechas ? min($fechas) : $libro['corte'], 0, 4).'-01-01';
    }

    /** Todavía no se aplica ninguna plantilla de RH en esta base. */
    public static function esPrimeraCarga(): bool
    {
        return ! LotePlantilla::where('estatus', 'aplicado')->exists();
    }

    // ───────────────────────────── revisar ─────────────────────────────

    private function planear(array $libro, string $corte, string $desde): array
    {
        $plantilla = $libro['hojas']['Plantilla_total'] ?? [];
        $tipos = TipoNomina::pluck('id', 'clave');
        $empleados = Empleado::withTrashed()->get(['id', 'matricula', 'nombre_completo', 'estatus', 'deleted_at'])->keyBy('matricula');
        $abiertas = Adscripcion::whereNull('fecha_fin')->get()->keyBy('empleado_id');
        $areasDb = Departamento::areas()->with('direccion:id,nombre', 'padre:id,nombre')->get()->keyBy('nombre_busqueda');
        $areaPorId = $areasDb->keyBy('id');
        $direccionesDb = Direccion::get(['id', 'nombre'])->keyBy(fn ($d) => self::norma($d->nombre));
        $puestosDb = Puesto::get(['id', 'nombre'])->keyBy(fn ($p) => self::norma($p->nombre));

        $errores = [];
        $avisos = [];
        $renglones = [];
        $personas = [];        // matrícula => datos limpios del renglón (para aplicar)
        $vistas = [];          // matrícula => fila (repetidas)
        $areaEn = [];          // AREA normalizada => [DIRECCION, SUBDIRECCION] (una área en una sola dirección)
        $nuevas = ['direcciones' => [], 'subdirecciones' => [], 'areas' => [], 'puestos' => [], 'areas_movidas' => []];
        $c = array_fill_keys(['alta', 'cambio', 'sin_cambio', 'error', 'ya_no_viene'], 0);

        foreach ($plantilla as $r) {
            $fila = $r['_fila'];
            $m = trim((string) ($r['MATRICULA'] ?? ''));
            $e = [];
            $nombre = trim((string) ($r['NOMBRE'] ?? ''));
            $dir = trim((string) ($r['DIRECCION'] ?? ''));
            $sub = trim((string) ($r['SUBDIRECCION'] ?? '')) ?: self::SIN_SUBDIRECCION;
            $area = trim((string) ($r['AREA'] ?? ''));
            $puesto = trim((string) ($r['PUESTO'] ?? ''));
            $nomina = self::NOMINAS[self::norma((string) ($r['NOMINA'] ?? ''))] ?? null;
            if ($m === '') {
                $e[] = 'Falta la MATRICULA.';
            } elseif (mb_strlen($m) > 30) {
                $e[] = 'La MATRICULA pasa de 30 caracteres.';
            } elseif (isset($vistas[$m])) {
                $e[] = "La matrícula {$m} ya viene en la fila {$vistas[$m]}.";
            }
            foreach (['NOMBRE' => $nombre, 'DIRECCION' => $dir, 'AREA' => $area, 'PUESTO' => $puesto] as $col => $valor) {
                if ($valor === '') {
                    $e[] = "Falta {$col}.";
                }
            }
            if ($nomina === null) {
                $e[] = 'NOMINA desconocida: «'.($r['NOMINA'] ?? '').'» (Confianza, Mecanizada, Lista de raya o Policía).';
            }
            foreach (['ENTRADA', 'SALIDA'] as $col) {
                if (filled($r[$col] ?? null) && self::hora((string) $r[$col]) === null) {
                    $e[] = "{$col} inválida: «{$r[$col]}» (HH:MM).";
                }
            }
            if (filled($r['DESCANSO'] ?? null) && self::descanso((string) $r['DESCANSO']) === null) {
                $e[] = "DESCANSO inválido: «{$r['DESCANSO']}» (días como «S, D»).";
            }
            if (filled($r['HORARIO_DE'] ?? null) && ! isset(self::CAPAS[self::norma((string) $r['HORARIO_DE'])])) {
                $e[] = "HORARIO_DE desconocido: «{$r['HORARIO_DE']}» (general, área o trabajador).";
            }
            $areaN = self::norma($area);
            if ($area !== '' && $dir !== '') {
                $donde = [self::norma($dir), self::norma($sub)];
                if (isset($areaEn[$areaN]) && $areaEn[$areaN] !== $donde) {
                    $e[] = "El área «{$area}» viene en otra dirección o subdirección en otro renglón: un área va en un solo lugar.";
                }
                $areaEn[$areaN] ??= $donde;
            }

            $datos = ['matricula' => $m, 'nombre' => $nombre, 'nomina' => $nomina, 'direccion' => $dir, 'subdireccion' => $sub,
                'area' => $area, 'puesto' => $puesto, 'categoria' => trim((string) ($r['CATEGORIA'] ?? '')) ?: $puesto,
                'asistencia_aplicada' => self::opcional($r['ASISTENCIA_APLICADA'] ?? null, 100),
                'caso_especial' => self::opcional($r['CASO_ESPECIAL'] ?? null, 200),
                'observaciones_admin' => self::opcional($r['OBSERVACIONES_ADMIN'] ?? null, 2000),
                'entrada' => self::hora((string) ($r['ENTRADA'] ?? '')), 'salida' => self::hora((string) ($r['SALIDA'] ?? '')),
                'descanso' => self::descanso((string) ($r['DESCANSO'] ?? '')), 'horario_de' => self::CAPAS[self::norma((string) ($r['HORARIO_DE'] ?? ''))] ?? null];
            if ($m !== '' && ! isset($vistas[$m])) {
                $vistas[$m] = $fila;
            }
            if ($e) {
                $c['error']++;
                $errores[] = "Plantilla_total, fila {$fila}: ".implode(' ', $e);
                $renglones[] = ['hoja' => 'Plantilla_total', 'fila' => $fila, 'matricula' => $m ?: null, 'accion' => 'error', 'datos' => $datos, 'errores' => $e];

                continue;
            }

            // Organización nueva
            $dirN = self::norma($dir);
            if (! isset($direccionesDb[$dirN])) {
                $nuevas['direcciones'][$dirN] = $dir;
            }
            $nuevas['subdirecciones'][$dirN.'|'.self::norma($sub)] ??= [$dir, $sub];
            $areaDb = $areasDb[$areaN] ?? null;
            if (! $areaDb) {
                $nuevas['areas'][$areaN] = [$dir, $sub, $area];
            } elseif (self::norma((string) $areaDb->direccion?->nombre) !== $dirN || self::norma((string) $areaDb->padre?->nombre) !== self::norma($sub)) {
                $nuevas['areas_movidas'][$areaN] = [$dir, $sub, $area];
            }
            if (! isset($puestosDb[self::norma($puesto)])) {
                $nuevas['puestos'][self::norma($puesto)] = [$puesto, $datos['categoria']];
            }

            // Persona: alta, cambio o sin cambio
            $emp = $empleados[$m] ?? null;
            $cambios = [];
            if ($emp) {
                if (self::norma((string) $emp->nombre_completo) !== self::norma($nombre)) {
                    $cambios[] = 'nombre';
                }
                if ($emp->estatus !== 'activo' || $emp->deleted_at !== null) {
                    $cambios[] = 'estatus';
                }
                $ab = $abiertas[$emp->id] ?? null;
                if (! $ab) {
                    $cambios[] = 'sin adscripción';
                } else {
                    $areaActual = $areaPorId[$ab->departamento_id] ?? null;
                    if (! $areaActual || $areaActual->nombre_busqueda !== $areaN) {
                        $cambios[] = 'área';
                    }
                    if (! $ab->puesto_id || ($puestosDb[self::norma($puesto)]->id ?? null) !== (int) $ab->puesto_id) {
                        $cambios[] = 'puesto';
                    }
                    if ((int) $ab->tipo_nomina_id !== (int) ($tipos[$nomina] ?? 0)) {
                        $cambios[] = 'tipo de nómina';
                    }
                    foreach (['asistencia_aplicada', 'caso_especial', 'observaciones_admin'] as $col) {
                        if ((string) $ab->{$col} !== (string) $datos[$col]) {
                            $cambios[] = str_replace('_', ' ', $col);
                        }
                    }
                }
            }
            $accion = ! $emp ? 'alta' : ($cambios ? 'cambio' : 'sin_cambio');
            $c[$accion]++;
            $personas[$m] = $datos + ['accion' => $accion, 'cambios' => $cambios, 'fila' => $fila];
            $renglones[] = ['hoja' => 'Plantilla_total', 'fila' => $fila, 'matricula' => $m, 'accion' => $accion,
                'datos' => $datos + ($cambios ? ['cambios' => $cambios] : []), 'errores' => null];
        }

        // «Ya no viene»: tenía adscripción abierta de una plantilla de RH y no está en este archivo. Solo aviso.
        $yaNo = Adscripcion::whereNull('fecha_fin')->where('fuente', 'plantilla_rh')->with('empleado:id,matricula,nombre_completo,estatus')->get()
            ->filter(fn ($a) => $a->empleado && $a->empleado->estatus === 'activo' && ! isset($vistas[$a->empleado->matricula]));
        $n = 0;
        foreach ($yaNo as $a) {
            $c['ya_no_viene']++;
            $renglones[] = ['hoja' => 'ya_no_viene', 'fila' => ++$n, 'matricula' => $a->empleado->matricula, 'accion' => 'ya_no_viene',
                'datos' => ['matricula' => $a->empleado->matricula, 'nombre' => $a->empleado->nombre_completo], 'errores' => null];
        }
        if ($c['ya_no_viene']) {
            $avisos[] = "{$c['ya_no_viene']} persona(s) de la plantilla anterior ya no vienen: solo es aviso; nadie se da de baja solo (RH revisa cada caso).";
        }

        [$horarios, $hc, $he] = $this->planearHorarios($libro['hojas']['Horarios'] ?? [], $personas, $empleados, $areasDb, $areaEn);
        [$periodos, $pc, $pe, $pa] = $this->planearPeriodos($libro['hojas']['Periodos'] ?? [], $personas, $empleados);
        $errores = [...$errores, ...$he, ...$pe];
        $avisos = [...$avisos, ...$pa];
        foreach ($horarios as $h) {
            $renglones[] = ['hoja' => 'Horarios', 'fila' => $h['fila'], 'matricula' => $h['capa'] === 'persona' ? $h['clave'] : null,
                'accion' => $h['errores'] ? 'error' : 'alta', 'datos' => array_diff_key($h, ['errores' => 1]), 'errores' => $h['errores'] ?: null];
        }
        foreach ($periodos as $p) {
            $renglones[] = ['hoja' => 'Periodos', 'fila' => $p['fila'], 'matricula' => $p['matricula'],
                'accion' => $p['errores'] ? 'error' : ($p['ya_esta'] ? 'sin_cambio' : 'alta'), 'datos' => array_diff_key($p, ['errores' => 1]),
                'errores' => $p['errores'] ?: null];
        }

        return [
            'corte' => $corte,
            'desde' => $desde,
            'personas' => $personas,
            'nuevas' => $nuevas,
            'horarios' => array_values(array_filter($horarios, fn ($h) => ! $h['errores'])),
            'periodos' => array_values(array_filter($periodos, fn ($p) => ! $p['errores'] && ! $p['ya_esta'])),
            'renglones' => $renglones,
            'errores' => $errores,
            'avisos' => $avisos,
            'conteos' => [
                'personas' => $c,
                'organizacion' => ['direcciones_nuevas' => count($nuevas['direcciones']),
                    'subdirecciones_nuevas' => count(array_filter($nuevas['subdirecciones'], fn ($s, $k) => ! $this->subdireccionExiste($k, $direccionesDb), ARRAY_FILTER_USE_BOTH)),
                    'areas_nuevas' => count($nuevas['areas']), 'areas_movidas' => count($nuevas['areas_movidas']), 'puestos_nuevos' => count($nuevas['puestos'])],
                'horarios' => $hc,
                'periodos' => $pc,
            ],
        ];
    }

    /** @return array{0:list<array>, 1:array<string,int>, 2:list<string>} */
    private function planearHorarios(array $hoja, array $personas, $empleados, $areasDb, array $areaEn): array
    {
        $out = [];
        $c = ['general' => 0, 'area' => 0, 'persona' => 0, 'error' => 0];
        $errores = [];
        foreach ($hoja as $r) {
            $e = [];
            $capa = self::CAPAS[self::norma((string) ($r['TIPO'] ?? ''))] ?? null;
            $entrada = self::hora((string) ($r['ENTRADA'] ?? ''));
            $salida = self::hora((string) ($r['SALIDA'] ?? ''));
            $descanso = self::descanso((string) ($r['DESCANSO'] ?? '')) ?? (filled($r['DESCANSO'] ?? null) ? null : '');
            $clave = trim((string) ($r['CLAVE'] ?? ''));
            $area = trim((string) ($r['AREA'] ?? ''));
            if ($capa === null) {
                $e[] = 'TIPO desconocido: «'.($r['TIPO'] ?? '').'» (General, Área o Trabajador).';
            }
            if ($entrada === null || $salida === null || $salida <= $entrada) {
                $e[] = 'ENTRADA y SALIDA deben ser horas (HH:MM) y la salida después de la entrada.';
            }
            if ($descanso === null) {
                $e[] = 'DESCANSO inválido: «'.($r['DESCANSO'] ?? '').'».';
            }
            if ($capa === 'area') {
                $nombre = $area !== '' ? $area : $clave;
                if ($nombre === '' || (! isset($areaEn[self::norma($nombre)]) && ! isset($areasDb[self::norma($nombre)]))) {
                    $e[] = "El área «{$nombre}» no viene en la plantilla ni existe.";
                }
                $clave = $nombre;
            }
            if ($capa === 'persona' && ($clave === '' || (! isset($personas[$clave]) && ! isset($empleados[$clave])))) {
                $e[] = "La matrícula «{$clave}» no viene en la plantilla ni existe.";
            }
            if ($e) {
                $c['error']++;
                $errores[] = "Horarios, fila {$r['_fila']}: ".implode(' ', $e);
            } else {
                $c[$capa]++;
            }
            $out[] = ['fila' => $r['_fila'], 'capa' => $capa, 'clave' => $clave, 'entrada' => $entrada, 'salida' => $salida,
                'descanso' => $descanso, 'errores' => $e];
        }

        return [$out, $c, $errores];
    }

    /** @return array{0:list<array>, 1:array<string,int>, 2:list<string>, 3:list<string>} [filas, conteos, errores, avisos] */
    private function planearPeriodos(array $hoja, array $personas, $empleados): array
    {
        $out = [];
        $c = ['nuevos' => 0, 'ya_estan' => 0, 'se_enciman' => 0, 'error' => 0];
        $errores = [];
        $avisos = [];
        $rangos = [];   // matrícula => [[desde, hasta, fila], …] de las filas buenas que van antes
        $tipos = TipoIncidencia::pluck('id', 'clave');
        foreach ($hoja as $r) {
            $e = [];
            $m = trim((string) ($r['MATRICULA'] ?? ''));
            $tipo = self::PERIODOS[self::norma((string) ($r['TIPO'] ?? ''))] ?? null;
            $desde = self::fecha((string) ($r['DESDE'] ?? ''));
            $hasta = self::fecha((string) ($r['HASTA'] ?? ''));
            if ($m === '' || (! isset($personas[$m]) && ! isset($empleados[$m]))) {
                $e[] = "La matrícula «{$m}» no viene en la plantilla ni existe.";
            }
            if ($tipo === null || ! isset($tipos[$tipo])) {
                $e[] = 'TIPO desconocido: «'.($r['TIPO'] ?? '').'» (Vacaciones, Día económico, Incapacidad, Comisión o Permiso).';
            }
            if ($desde === null || $hasta === null || $hasta < $desde) {
                $e[] = 'DESDE y HASTA deben ser fechas (DD/MM/AAAA) y HASTA no antes de DESDE.';
            } elseif (CarbonImmutable::parse($desde)->diffInDays(CarbonImmutable::parse($hasta)) + 1 > PermisosAsistencia::MAX_DIAS) {
                $e[] = 'El periodo pasa de '.PermisosAsistencia::MAX_DIAS.' días.';
            }
            $yaEsta = false;
            if (! $e && isset($empleados[$m])) {
                $yaEsta = Incidencia::vigentes()->where('empleado_id', $empleados[$m]->id)->where('tipo_incidencia_id', $tipos[$tipo])
                    ->where('fecha_inicio', $desde)->where('fecha_fin', $hasta)->exists();
            }
            // 2026-12-21: el Excel real trae periodos de la misma persona que se enciman (p. ej. una incapacidad del 16 al 31 y
            // vacaciones del 27 al 29). El sistema no deja dos encimados: se registra el primero y RH dice cuál vale. Solo aviso.
            $encima = null;
            if (! $e) {
                foreach ($rangos[$m] ?? [] as [$d, $h, $f]) {
                    if ($desde <= $h && $hasta >= $d) {
                        $encima = $f;
                        break;
                    }
                }
            }
            if ($e) {
                $c['error']++;
                $errores[] = "Periodos, fila {$r['_fila']}: ".implode(' ', $e);
            } elseif ($encima !== null && ! $yaEsta) {
                $c['se_enciman']++;
                $avisos[] = "Periodos, fila {$r['_fila']} ({$m}): se encima con la fila {$encima} de la misma persona; no se registra (RH dice cuál vale).";
            } else {
                $c[$yaEsta ? 'ya_estan' : 'nuevos']++;
                $rangos[$m][] = [$desde, $hasta, $r['_fila']];
            }
            $out[] = ['fila' => $r['_fila'], 'matricula' => $m, 'tipo' => $tipo, 'desde' => $desde, 'hasta' => $hasta,
                'folio' => self::opcional($r['FOLIO'] ?? null, 40), 'ya_esta' => $yaEsta || $encima !== null, 'encimado' => $encima, 'errores' => $e];
        }

        return [$out, $c, $errores, $avisos];
    }

    // ───────────────────────────── aplicar ─────────────────────────────

    /** @return array{direcciones:array<string,int>, subdirecciones:array<string,int>, areas:array<string,int>, puestos:array<string,int>} */
    private function aplicarOrganizacion(array $plan): array
    {
        $clave = $this->generadorDeClaves();
        $direcciones = Direccion::get(['id', 'nombre'])->mapWithKeys(fn ($d) => [self::norma($d->nombre) => $d->id])->all();
        foreach ($plan['nuevas']['direcciones'] as $n => $nombre) {
            $direcciones[$n] ??= Direccion::create(['clave' => $clave('direccion'), 'nombre' => mb_substr($nombre, 0, 150)])->id;
        }
        $subdirecciones = Departamento::where('nivel', Departamento::SUBDIRECCION)->get(['id', 'direccion_id', 'nombre'])
            ->mapWithKeys(fn ($s) => [$s->direccion_id.'|'.self::norma($s->nombre) => $s->id])->all();
        $porNombreSub = fn (string $dir, string $sub) => $direcciones[self::norma($dir)].'|'.self::norma($sub);
        foreach ($plan['nuevas']['subdirecciones'] as [$dir, $sub]) {
            $k = $porNombreSub($dir, $sub);
            $subdirecciones[$k] ??= Departamento::create(['direccion_id' => $direcciones[self::norma($dir)], 'clave' => $clave('subdireccion'),
                'nombre' => mb_substr($sub, 0, 150), 'nivel' => Departamento::SUBDIRECCION])->id;
        }
        $areas = Departamento::areas()->pluck('id', 'nombre_busqueda')->all();
        foreach ($plan['nuevas']['areas'] as $n => [$dir, $sub, $nombre]) {
            $areas[$n] ??= Departamento::create(['direccion_id' => $direcciones[self::norma($dir)], 'parent_id' => $subdirecciones[$porNombreSub($dir, $sub)],
                'clave' => $clave('area'), 'nombre' => mb_substr($nombre, 0, 150), 'nivel' => Departamento::AREA])->id;
        }
        foreach ($plan['nuevas']['areas_movidas'] as $n => [$dir, $sub]) {
            Departamento::whereKey($areas[$n])->update(['direccion_id' => $direcciones[self::norma($dir)], 'parent_id' => $subdirecciones[$porNombreSub($dir, $sub)]]);
        }
        $puestos = Puesto::get(['id', 'nombre'])->mapWithKeys(fn ($p) => [self::norma($p->nombre) => $p->id])->all();
        foreach ($plan['nuevas']['puestos'] as $n => [$nombre, $categoria]) {
            $puestos[$n] ??= Puesto::create(['clave' => $clave('puesto'), 'nombre' => mb_substr($nombre, 0, 150), 'categoria' => mb_substr($categoria, 0, 150)])->id;
        }

        return ['direcciones' => $direcciones, 'subdirecciones' => $subdirecciones, 'areas' => $areas, 'puestos' => $puestos];
    }

    /** @return array<string,int> matrícula => empleado_id (todas las de la plantilla) */
    private function aplicarPersonas(array $plan, array $org, LotePlantilla $lote, User $u, string $desde): array
    {
        $tipos = TipoNomina::pluck('id', 'clave');
        $ahora = now();
        $altas = array_filter($plan['personas'], fn ($p) => $p['accion'] === 'alta');
        foreach (array_chunk($altas, 500, true) as $parte) {
            DB::table('empleados')->insert(array_map(fn ($p) => ['matricula' => $p['matricula'], 'nombre_completo' => mb_substr($p['nombre'], 0, 255),
                'estatus' => 'activo', 'created_at' => $ahora, 'updated_at' => $ahora], array_values($parte)));
        }
        // array_keys: una matrícula como «9990000001» es llave entera en PHP; a la base siempre va como texto.
        $ids = Empleado::withTrashed()->whereIn('matricula', self::matriculas($plan['personas']))->pluck('id', 'matricula')->all();

        $adscripcion = fn (array $p) => [
            'departamento_id' => $org['areas'][self::norma($p['area'])], 'puesto_id' => $org['puestos'][self::norma($p['puesto'])],
            'tipo_nomina_id' => $tipos[$p['nomina']], 'asistencia_aplicada' => $p['asistencia_aplicada'], 'caso_especial' => $p['caso_especial'],
            'observaciones_admin' => $p['observaciones_admin'], 'lote_plantilla_id' => $lote->id,
        ];
        $filas = [];
        foreach ($altas as $m => $p) {
            $filas[] = $adscripcion($p) + ['empleado_id' => $ids[$m], 'fecha_inicio' => $desde, 'fuente' => 'plantilla_rh',
                'registrado_por' => $u->id, 'created_at' => $ahora, 'updated_at' => $ahora];
        }
        foreach (array_chunk($filas, 500) as $parte) {
            DB::table('adscripciones')->insert($parte);
        }

        foreach (array_filter($plan['personas'], fn ($p) => $p['accion'] === 'cambio') as $m => $p) {
            $e = Empleado::withTrashed()->findOrFail($ids[$m]);
            if (array_intersect($p['cambios'], ['nombre', 'estatus'])) {
                $e->forceFill(['nombre_completo' => mb_substr($p['nombre'], 0, 255), 'estatus' => 'activo', 'deleted_at' => null])->save();
            }
            if (array_diff($p['cambios'], ['nombre', 'estatus'])) {
                $abierta = Adscripcion::where('empleado_id', $e->id)->whereNull('fecha_fin')->first();
                $cuando = $abierta && $abierta->fecha_inicio->toDateString() > $desde ? $abierta->fecha_inicio->toDateString() : $desde;
                $this->adscripciones->cambiar($e, $adscripcion($p), $cuando, 'plantilla_rh', $u);
            }
        }

        return $ids;
    }

    /** D6/D15: la cuenta de quien no tenga. Con su matrícula, sin rol y sin contraseña. @return int cuentas nuevas */
    private function crearCuentas(array $plan, array $ids): int
    {
        $ya = DB::table('usuarios')->whereIn('empleado_id', array_values($ids))->pluck('empleado_id')->flip();
        $matriculas = DB::table('usuarios')->whereNotNull('matricula')->whereIn('matricula', self::matriculas($ids))->pluck('matricula')->flip();
        $ahora = now();
        $filas = [];
        foreach ($plan['personas'] as $m => $p) {
            if (! isset($ya[$ids[$m]]) && ! isset($matriculas[$m])) {
                $filas[] = ['nombre' => mb_substr($p['nombre'], 0, 150), 'matricula' => $p['matricula'], 'empleado_id' => $ids[$m], 'activo' => true,
                    'debe_cambiar_contrasena' => false, 'created_at' => $ahora, 'updated_at' => $ahora];
            }
        }
        foreach (array_chunk($filas, 500) as $parte) {
            DB::table('usuarios')->insert($parte);
        }

        return count($filas);
    }

    /** @return array{nuevos:int, cambiados:int, iguales:int} */
    private function aplicarHorarios(array $plan, array $org, array $ids, string $desde, string $corte): array
    {
        $c = ['nuevos' => 0, 'cambiados' => 0, 'iguales' => 0];
        foreach ($plan['horarios'] as $h) {
            $donde = match ($h['capa']) {
                'general' => ['departamento_id' => null, 'empleado_id' => null],
                'area' => ['departamento_id' => $org['areas'][self::norma($h['clave'])] ?? Departamento::areaPorNombre($h['clave'])?->id, 'empleado_id' => null],
                'persona' => ['departamento_id' => null, 'empleado_id' => $ids[$h['clave']] ?? Empleado::where('matricula', $h['clave'])->value('id')],
            };
            $actual = Horario::query()->whereNull('tipo_nomina_id')->whereNull('puesto_id')
                ->where(fn ($q) => $donde['departamento_id'] ? $q->where('departamento_id', $donde['departamento_id']) : $q->whereNull('departamento_id'))
                ->where(fn ($q) => $donde['empleado_id'] ? $q->where('empleado_id', $donde['empleado_id']) : $q->whereNull('empleado_id'))
                ->where('vigente_desde', '<=', $corte)->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $corte))
                ->orderByDesc('vigente_desde')->orderByDesc('id')->first();
            $valores = ['entrada' => $h['entrada'], 'salida' => $h['salida'], 'descanso' => $h['descanso']];
            if ($actual && substr((string) $actual->entrada, 0, 5) === $h['entrada'] && substr((string) $actual->salida, 0, 5) === $h['salida']
                && self::descanso((string) $actual->descanso) === $h['descanso']) {
                $c['iguales']++;

                continue;
            }
            $fundamento = "Excel de RH (Horarios, fila {$h['fila']}; corte {$plan['corte']})";
            if ($actual && $actual->vigente_desde->toDateString() >= $desde) {
                $actual->update($valores + ['vigente_desde' => $desde, 'fundamento' => $fundamento]);
                $c['cambiados']++;

                continue;
            }
            if ($actual) {
                $actual->update(['vigente_hasta' => CarbonImmutable::parse($desde)->subDay()->toDateString()]);
                $c['cambiados']++;
            } else {
                $c['nuevos']++;
            }
            Horario::create($donde + $valores + ['tipo_nomina_id' => null, 'puesto_id' => null, 'nombre' => match ($h['capa']) {
                'general' => 'GENERAL (RH)',
                'area' => mb_substr('ÁREA (RH) · '.$h['clave'], 0, 80),
                'persona' => 'HORARIO PROPIO (RH)',
            }, 'vigente_desde' => $desde, 'fundamento' => $fundamento]);
        }

        return $c;
    }

    /** @return array{0:array<string,int>, 1:list<string>} */
    private function aplicarPeriodos(array $plan, array $ids, User $u, LotePlantilla $lote): array
    {
        $servicio = app(PermisosAsistencia::class);
        $c = ['registrados' => 0, 'no_registrados' => 0];
        $avisos = [];
        foreach ($plan['periodos'] as $p) {
            $e = Empleado::find($ids[$p['matricula']] ?? Empleado::where('matricula', $p['matricula'])->value('id'));
            try {
                $r = $servicio->registrar($u, $e, $p['tipo'], $p['desde'], $p['hasta'], null, null, $p['folio'], "Excel de RH (Periodos, fila {$p['fila']})");
                $r['permiso']->update(['datos_origen' => ['hoja' => 'Periodos', 'fila' => $p['fila'], 'lote_plantilla_id' => $lote->id]]);
                $c['registrados']++;
            } catch (DomainException $ex) {
                $c['no_registrados']++;
                $avisos[] = "Periodos, fila {$p['fila']} ({$p['matricula']}): no se registró: ".$ex->getMessage();
            }
        }

        return [$c, $avisos];
    }

    /**
     * Que el sistema dé a cada persona el mismo horario y capa que dice su renglón (ENTRADA, SALIDA, DESCANSO y HORARIO_DE).
     *
     * @return array{revisadas:int, distintas:list<string>}
     */
    public function comprobarHorarios(array $plan, array $ids, string $fecha): array
    {
        $resolutor = app()->make(ResolutorHorario::class, ['adscripciones' => app()->make(Adscripciones::class)]);
        $resolutor->precargar(array_values($ids));
        $capaRh = ['persona' => 'trabajador', 'area' => 'área', 'general' => 'general'];
        $revisadas = 0;
        $distintas = [];
        foreach ($plan['personas'] as $m => $p) {
            if ($p['entrada'] === null && $p['horario_de'] === null) {
                continue;
            }
            $revisadas++;
            $r = $resolutor->para($ids[$m], $fecha);
            $h = $r['horario'] ?? null;
            $da = $h ? substr((string) $h->entrada, 0, 5).'–'.substr((string) $h->salida, 0, 5).' '.self::descanso((string) $h->descanso).' ('.($capaRh[$r['capa']] ?? $r['capa']).')' : 'sin horario';
            $dice = ($p['entrada'] ?? '?').'–'.($p['salida'] ?? '?').' '.($p['descanso'] ?? '?').' ('.($capaRh[$p['horario_de']] ?? '?').')';
            if ($da !== $dice) {
                $distintas[] = "{$m} (fila {$p['fila']}): el Excel dice {$dice}; el sistema da {$da}";
            }
        }

        return ['revisadas' => $revisadas, 'distintas' => $distintas];
    }

    // ───────────────────────────── ayudas ─────────────────────────────

    /** Claves nuevas: RH-D001 (dirección), RH-S001 (subdirección), RH-A001 (área), RH-P0001 (puesto). */
    private function generadorDeClaves(): \Closure
    {
        $siguiente = [];
        $prefijos = ['direccion' => ['RH-D', 3], 'subdireccion' => ['RH-S', 3], 'area' => ['RH-A', 3], 'puesto' => ['RH-P', 4]];
        $maximo = function (string $tabla, string $prefijo): int {
            return (int) DB::table($tabla)->where('clave', 'like', $prefijo.'%')->pluck('clave')
                ->map(fn ($c) => (int) substr($c, strlen($prefijo)))->max();
        };

        return function (string $que) use (&$siguiente, $prefijos, $maximo) {
            [$prefijo, $digitos] = $prefijos[$que];
            $tabla = match ($que) {
                'direccion' => 'direcciones',
                'puesto' => 'puestos',
                default => 'departamentos',
            };
            $siguiente[$que] ??= $maximo($tabla, $prefijo);

            return $prefijo.str_pad((string) ++$siguiente[$que], $digitos, '0', STR_PAD_LEFT);
        };
    }

    private function subdireccionExiste(string $llave, $direccionesDb): bool
    {
        [$dir, $sub] = explode('|', $llave, 2);
        $d = $direccionesDb[$dir] ?? null;

        return $d && Departamento::where('nivel', Departamento::SUBDIRECCION)->where('direccion_id', $d->id)
            ->get(['nombre'])->contains(fn ($s) => self::norma($s->nombre) === $sub);
    }

    /** Mayúsculas, sin acentos, sin espacios dobles (como Departamento::normalizarNombre). */
    public static function norma(string $s): string
    {
        return Departamento::normalizarNombre($s);
    }

    /** «9:00», «09:00», «09:00:00» → «09:00»; null si no es hora. */
    public static function hora(string $s): ?string
    {
        $s = trim($s);
        if (! preg_match('/^(\d{1,2}):([0-5]\d)(:[0-5]\d)?$/', $s, $m) || (int) $m[1] > 23) {
            return null;
        }

        return sprintf('%02d:%s', (int) $m[1], $m[2]);
    }

    /** «S, D», «s,d», «Sábado y domingo» → «S,D» (en orden L M X J V S D); «» → «»; null si no se entiende. */
    public static function descanso(string $s): ?string
    {
        $s = self::norma(str_replace([',', ';', '/'], ' ', $s));
        if ($s === '' || $s === 'NINGUNO') {
            return '';
        }
        $letras = [];
        foreach (preg_split('/\s+/', str_replace(' Y ', ' ', " {$s} ")) as $parte) {
            if ($parte === '' || $parte === 'Y') {
                continue;
            }
            $letra = strlen($parte) === 1 && str_contains('LMXJVSD', $parte) ? $parte : (self::DIAS[$parte] ?? null);
            if ($letra === null) {
                return null;
            }
            $letras[$letra] = true;
        }

        return implode(',', array_values(array_filter(['L', 'M', 'X', 'J', 'V', 'S', 'D'], fn ($l) => isset($letras[$l]))));
    }

    /** «22/09/2026» o «2026-09-22» → «2026-09-22»; null si no es fecha. */
    public static function fecha(string $s): ?string
    {
        $s = trim($s);
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $s, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        if (preg_match('#^(\d{4})-(\d{2})-(\d{2})#', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "{$m[1]}-{$m[2]}-{$m[3]}";
        }

        return null;
    }

    /** Las llaves (matrículas) como texto: PHP vuelve entera la llave «9990000001». @return list<string> */
    private static function matriculas(array $porMatricula): array
    {
        return array_map('strval', array_keys($porMatricula));
    }

    private static function opcional(mixed $v, int $largo): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, $largo);
    }
}
