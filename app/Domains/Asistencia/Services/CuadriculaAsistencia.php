<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\AsistenciaHistorial;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Asistencia\Models\DiaFestivo;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Services\Adscripciones;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Consulta de la pantalla /asistencia (2026-12-14, A3a). SOLO LEE: escribir sigue siendo RegistroAsistencia.
 *
 * Qué áreas ve cada quien (la misma regla que la API, GET /api/asistencia):
 *   - Con «asistencia.todas_las_areas» (RH, superadmin, Nómina, Consulta): todas; puede filtrar por una.
 *   - Si no (jefe de área): solo sus áreas (usuario_departamento). Ve los registros que capturó su área
 *     (asistencia_diaria.departamento_id), no los de otras áreas aunque sean de la misma persona.
 *
 * Renglones = personas con algún registro del periodo en esas áreas, o adscritas a esas áreas durante el periodo (así sale también
 * quien no tiene ningún día capturado; 2026-12-18, A7: la adscripción, antes el nombramiento en una plaza). Por eso SYN-0030 (adscrita al área C) sale en el área A desde el
 * día 28 con «B»: la capturó el área A.
 *
 * Periodo: uno de periodos_nomina; sin elegir, el que contiene hoy, si no el abierto más reciente, si no el último; si no hay
 * ninguno (base oficial recién hecha), la quincena de hoy calculada.
 *
 * Día en foco (2026-12-15, comentario de Ivan): la cuadrícula se centra en un día (hoy si cae en el periodo; si el periodo ya
 * pasó, el último; si no ha empezado, el primero; o el que se elija con ?dia=). La barra de arriba cuenta ese día y deja validar
 * de una vez lo que falta. En el teléfono cada tarjeta enseña la semana de ese día.
 *
 * Filtros (2026-12-18, A7b): el selector de área viene agrupado por Dirección (areasParaFiltro trae la dirección) y hay uno de
 * TIPO DE NÓMINA: deja solo a quien tuvo en el periodo una adscripción de ese tipo (en las áreas del filtro).
 *
 * Jornada (2026-12-16, A3f): un día con horas que llegó tarde o salió antes SIN permiso autorizado lleva un punto de aviso
 * («alerta») y lo dice al pasar el cursor (JornadaAsistencia). No cambia el código.
 */
class CuadriculaAsistencia
{
    public function __construct(private JornadaAsistencia $jornada) {}

    public const POR_PAGINA = 25;

    public const DIAS = ['do', 'lu', 'ma', 'mi', 'ju', 'vi', 'sá'];

    public const MESES = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    public const MESES_LARGOS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre',
        'noviembre', 'diciembre'];

    public const DIAS_LARGOS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    /**
     * El periodo a mostrar.
     *
     * @return array{id:?int, desde:string, hasta:string, etiqueta:string}
     */
    public function periodo(?int $periodoId): array
    {
        if ($periodoId !== null) {
            return $this->dePeriodo(PeriodoNomina::findOrFail($periodoId));
        }
        $hoy = now()->toDateString();
        $p = PeriodoNomina::where('fecha_inicio', '<=', $hoy)->where('fecha_fin', '>=', $hoy)->orderByDesc('fecha_inicio')->first()
            ?? PeriodoNomina::where('estatus', 'abierto')->orderByDesc('fecha_inicio')->first()
            ?? PeriodoNomina::orderByDesc('fecha_inicio')->first();
        if ($p) {
            return $this->dePeriodo($p);
        }

        $h = CarbonImmutable::parse($hoy);
        [$desde, $hasta] = $h->day <= 15 ? [$h->startOfMonth(), $h->setDay(15)] : [$h->setDay(16), $h->endOfMonth()];

        return ['id' => null, 'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(),
            'etiqueta' => ($h->day <= 15 ? '1.ª' : '2.ª').' quincena de '.self::MESES[$h->month - 1].' '.$h->year.' ('.$this->rango($desde, $hasta).')'];
    }

    /** Los periodos para el selector (más recientes primero). */
    public function periodos(): Collection
    {
        return PeriodoNomina::orderByDesc('fecha_inicio')->limit(48)->get()
            ->map(fn (PeriodoNomina $p) => ['id' => $p->id, 'etiqueta' => $this->dePeriodo($p)['etiqueta']]);
    }

    /** ids de las áreas que puede ver; null = todas. */
    public function areasPermitidas(User $u): ?array
    {
        if ($u->tienePermiso('asistencia.todas_las_areas')) {
            return null;
        }

        return $u->departamentos()->pluck('departamentos.id')->map(fn ($id) => (int) $id)->all();
    }

    /** Las áreas del selector: todas (RH) o las suyas (jefe). */
    public function areasParaFiltro(User $u): Collection
    {
        $ids = $this->areasPermitidas($u);

        return Departamento::areas()->with('direccion:id,nombre')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->orderBy('nombre')->get(['id', 'clave', 'nombre', 'direccion_id']);
    }

    /** Las mismas áreas, para un <select>: agrupadas por Dirección (optgroup) si hay más de una. [grupo => [id => nombre]] o [id => nombre] */
    public function areasAgrupadas(User $u): array
    {
        $areas = $this->areasParaFiltro($u);
        $grupos = $areas->groupBy(fn ($a) => $a->direccion?->nombre ?? 'Sin dirección')->sortKeys()
            ->map(fn ($grupo) => $grupo->pluck('nombre', 'id')->all())->all();

        return count($grupos) > 1 ? $grupos : $areas->pluck('nombre', 'id')->all();
    }

    /**
     * Todo lo que pinta la pantalla.
     *
     * @param  array{id:?int, desde:string, hasta:string, etiqueta:string}  $periodo
     * @param  ?int  $areaId  ya revisada por quien llama (User::puedeAtenderDepartamento)
     */
    public function consultar(User $u, array $periodo, ?int $areaId, ?string $buscar, ?string $dia = null, ?int $tipoNomina = null): array
    {
        $desde = $periodo['desde'];
        $hasta = $periodo['hasta'];
        $areas = $areaId !== null ? [$areaId] : $this->areasPermitidas($u);   // null = todas
        $foco = $this->diaFoco($desde, $hasta, $dia);

        $personas = $this->personasDelFiltro($areas, $desde, $hasta, $buscar, $tipoNomina);
        /** @var LengthAwarePaginator $pagina */
        $pagina = (clone $personas)->orderBy('matricula')
            ->paginate(self::POR_PAGINA, ['empleados.id', 'matricula', 'nombre_completo'], 'pagina')
            ->withQueryString();

        $codigos = CodigoAsistencia::orderBy('numero')->get()->keyBy('id');
        $dias = $this->dias($desde, $hasta, $areas, $foco);
        $ids = $pagina->getCollection()->pluck('id')->all();

        $registros = AsistenciaDiaria::query()->whereIn('empleado_id', $ids)->whereBetween('fecha', [$desde, $hasta])
            ->when($areas !== null, fn ($q) => $q->whereIn('departamento_id', $areas))
            ->get(['id', 'empleado_id', 'fecha', 'codigo_asistencia_id', 'fuente', 'hora_llegada', 'hora_salida', 'minutos_retardo', 'es_automatico', 'estatus_validacion'])
            ->groupBy('empleado_id');
        $this->jornada->precargar($ids, $desde, $hasta);
        $adscripcion = $this->adscripcion($ids, $desde, $hasta);

        $filas = $pagina->getCollection()->map(function (Empleado $e) use ($registros, $codigos, $dias, $adscripcion) {
            $porFecha = ($registros[$e->id] ?? collect())->keyBy(fn ($r) => $r->fecha->format('Y-m-d'));
            $celdas = [];
            $porValidar = 0;
            foreach ($dias as $d) {
                $r = $porFecha[$d['fecha']] ?? null;
                $c = $r ? $codigos[$r->codigo_asistencia_id] ?? null : null;
                if ($r && $r->estatus_validacion === 'capturado') {
                    $porValidar++;
                }
                $jornada = $r && $c ? $this->jornada->evaluar($e->id, $d['fecha'], $r->hora_llegada, $r->hora_salida) : null;
                $alerta = ($jornada['estado'] ?? null) === 'incompleta';
                $celdas[$d['fecha']] = $r && $c ? [
                    'clave' => $c->clave, 'nombre' => $c->nombre, 'color' => $c->color, 'estatus' => $r->estatus_validacion,
                    'detalle' => $this->detalle($d, $c, $r).($alerta ? ' · revisar: '.mb_strtolower(implode('; ', $jornada['alertas'])) : ''),
                    'alerta' => $alerta,
                ] : null;
            }

            return ['id' => $e->id, 'numero' => $e->matricula, 'nombre' => $e->nombre_completo,
                'area' => $adscripcion[$e->id] ?? null, 'celdas' => $celdas, 'por_validar' => $porValidar];
        });

        return [
            'periodo' => $periodo,
            'dias' => $dias,
            'filas' => $filas,
            'pagina' => $pagina,
            'resumen' => $this->resumen($personas, $areas, $desde, $hasta, $codigos, $pagina->total()),
            'foco' => $this->foco($u, $foco, $desde, $hasta, $personas, $areas, $pagina->total()),
            'sin_areas' => $areas === [],
        ];
    }

    /** ids de las áreas donde puede capturar o validar; null = todas (RH, superadmin). */
    public function areasCaptura(User $u): ?array
    {
        if ($u->tienePermiso('asistencia.todas_las_areas')) {
            return null;
        }

        return $u->departamentos()->wherePivot('puede_capturar', true)->pluck('departamentos.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Los registros «por validar» de un día que esta cuenta puede validar, dentro del mismo filtro que ve (área, persona).
     * Lo usa «Validar los N del día» (Web\AsistenciaController@validarDia).
     */
    public function porValidarDelDia(User $u, string $fecha, ?int $areaId, ?string $buscar, ?int $tipoNomina = null): \Illuminate\Database\Eloquent\Collection
    {
        $areas = $areaId !== null ? [$areaId] : $this->areasPermitidas($u);
        $captura = $this->areasCaptura($u);

        return AsistenciaDiaria::where('fecha', $fecha)->where('estatus_validacion', 'capturado')
            ->when($areas !== null, fn ($q) => $q->whereIn('departamento_id', $areas))
            ->when($captura !== null, fn ($q) => $q->whereIn('departamento_id', $captura))
            ->whereIn('empleado_id', $this->personasDelFiltro($areas, $fecha, $fecha, $buscar, $tipoNomina)->select('empleados.id'))
            ->orderBy('id')->get();
    }

    /** El día en foco: el pedido si cae en el periodo; si no, hoy; si el periodo ya pasó, el último; si no ha empezado, el primero. */
    public function diaFoco(string $desde, string $hasta, ?string $dia): string
    {
        if ($dia !== null && $dia >= $desde && $dia <= $hasta) {
            return $dia;
        }
        $hoy = now()->toDateString();

        return $hoy < $desde ? $desde : ($hoy > $hasta ? $hasta : $hoy);
    }

    /** La barra del día en foco: cifras de ese día y cuántos puede validar esta cuenta. */
    private function foco(User $u, string $fecha, string $desde, string $hasta, Builder $personas, ?array $areas, int $totalPersonas): array
    {
        $delDia = AsistenciaDiaria::where('fecha', $fecha)
            ->when($areas !== null, fn ($q) => $q->whereIn('departamento_id', $areas))
            ->whereIn('empleado_id', (clone $personas)->select('empleados.id'));
        $registros = (clone $delDia)->count();
        $porValidar = (clone $delDia)->where('estatus_validacion', 'capturado');
        $captura = $this->areasCaptura($u);
        $validables = $u->tienePermiso('asistencia.validar')
            ? (clone $porValidar)->when($captura !== null, fn ($q) => $q->whereIn('departamento_id', $captura))->count() : 0;
        $f = CarbonImmutable::parse($fecha);
        $hoy = now()->toDateString();

        return [
            'fecha' => $fecha,
            'texto' => self::DIAS_LARGOS[$f->dayOfWeek].' '.$f->day.' de '.self::MESES_LARGOS[$f->month - 1],
            'corto' => self::DIAS[$f->dayOfWeek].' '.$f->day.' '.self::MESES[$f->month - 1],
            'es_hoy' => $fecha === $hoy,
            'anterior' => $fecha > $desde ? $f->subDay()->toDateString() : null,
            'siguiente' => $fecha < $hasta ? $f->addDay()->toDateString() : null,
            'hoy' => ($hoy >= $desde && $hoy <= $hasta && $hoy !== $fecha) ? $hoy : null,
            'registros' => $registros,
            'por_validar' => (clone $porValidar)->count(),
            'validables' => $validables,
            'sin_registro' => max(0, $totalPersonas - $registros),
            'semana' => 'semana del '.$f->startOfWeek(\Carbon\CarbonInterface::MONDAY)->day.' al '.$f->endOfWeek(\Carbon\CarbonInterface::SUNDAY)->day
                .' '.self::MESES[$f->endOfWeek(\Carbon\CarbonInterface::SUNDAY)->month - 1],
        ];
    }

    /** Personas del filtro (sin paginar). */
    public function personasDelFiltro(?array $areas, string $desde, string $hasta, ?string $buscar, ?int $tipoNomina = null): Builder
    {
        return Empleado::query()
            ->where(function ($w) use ($areas, $desde, $hasta) {
                $w->whereExists(fn ($q) => $q->selectRaw('1')->from('asistencia_diaria as ad')
                    ->whereColumn('ad.empleado_id', 'empleados.id')->whereBetween('ad.fecha', [$desde, $hasta])
                    ->when($areas !== null, fn ($q) => $q->whereIn('ad.departamento_id', $areas)))
                    ->orWhereExists(Adscripciones::existeEn('empleados.id', $areas, $desde, $hasta));
            })
            ->when($tipoNomina !== null, fn ($q) => $q->whereExists(Adscripciones::existeEn('empleados.id', $areas, $desde, $hasta, $tipoNomina)))
            ->buscar($buscar);
    }

    /** Los días del periodo, con fin de semana y festivo (generales o de las áreas que se ven). */
    private function dias(string $desde, string $hasta, ?array $areas, string $foco): array
    {
        $festivos = DiaFestivo::whereBetween('fecha', [$desde, $hasta])
            ->when($areas !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('departamento_id')->orWhereIn('departamento_id', $areas)))
            ->get(['fecha', 'nombre'])->mapWithKeys(fn ($f) => [CarbonImmutable::parse($f->fecha)->toDateString() => $f->nombre]);

        $semanaFoco = CarbonImmutable::parse($foco)->isoFormat('GGGG-WW');
        $hoy = now()->toDateString();
        $dias = [];
        for ($f = CarbonImmutable::parse($desde); $f->lte(CarbonImmutable::parse($hasta)); $f = $f->addDay()) {
            $fecha = $f->toDateString();
            $dias[] = ['fecha' => $fecha, 'numero' => $f->day, 'inicial' => self::DIAS[$f->dayOfWeek],
                'texto' => self::DIAS[$f->dayOfWeek].' '.$f->day.' '.self::MESES[$f->month - 1],
                'fin_de_semana' => $f->isWeekend(), 'festivo' => $festivos[$fecha] ?? null,
                'foco' => $fecha === $foco, 'hoy' => $fecha === $hoy, 'semana_foco' => $f->isoFormat('GGGG-WW') === $semanaFoco];
        }

        return $dias;
    }

    /** Área de adscripción de cada persona en el periodo (la más reciente que lo toca). */
    private function adscripcion(array $ids, string $desde, string $hasta): array
    {
        return app(Adscripciones::class)->nombresDeArea($ids, $desde, $hasta);
    }

    /** Conteos de TODO el filtro (no solo de la página). */
    private function resumen(Builder $personas, ?array $areas, string $desde, string $hasta, Collection $codigos, int $totalPersonas): array
    {
        $ids = (clone $personas)->select('empleados.id');
        $filas = AsistenciaDiaria::query()->whereBetween('fecha', [$desde, $hasta])
            ->when($areas !== null, fn ($q) => $q->whereIn('departamento_id', $areas))
            ->whereIn('empleado_id', $ids)
            ->selectRaw('codigo_asistencia_id, estatus_validacion, count(*) as total')
            ->groupBy('codigo_asistencia_id', 'estatus_validacion')->get();

        $porCodigo = $codigos->map(fn ($c) => ['clave' => $c->clave, 'nombre' => $c->nombre, 'color' => $c->color,
            'tratamiento' => $c->tratamiento, 'total' => 0, 'por_validar' => 0])->all();
        $registros = $porValidar = 0;
        foreach ($filas as $f) {
            if (! isset($porCodigo[$f->codigo_asistencia_id])) {
                continue;
            }
            $porCodigo[$f->codigo_asistencia_id]['total'] += (int) $f->total;
            $registros += (int) $f->total;
            if ($f->estatus_validacion === 'capturado') {
                $porCodigo[$f->codigo_asistencia_id]['por_validar'] += (int) $f->total;
                $porValidar += (int) $f->total;
            }
        }

        // Colisiones RH/área del periodo: el área quiso cambiar lo de RH (rechazado_rh) o RH reemplazó lo del área (reemplazado_rh).
        $colisiones = AsistenciaHistorial::whereIn('accion', ['rechazado_rh', 'reemplazado_rh'])
            ->whereBetween('fecha', [$desde, $hasta])->whereIn('empleado_id', (clone $personas)->select('empleados.id'))->count();

        $b = collect($porCodigo)->firstWhere('clave', 'B');

        return [
            'personas' => $totalPersonas,
            'registros' => $registros,
            'por_validar' => $porValidar,
            'validados' => $registros - $porValidar,
            'colisiones' => $colisiones,
            'alertas_b' => $b['total'] ?? 0,
            'codigos' => array_values($porCodigo),
        ];
    }

    /** Lo que dice la celda al pasar el cursor o con lector de pantalla. */
    private function detalle(array $dia, CodigoAsistencia $c, AsistenciaDiaria $r): string
    {
        $estatus = ['capturado' => 'por validar', 'validado' => 'validado', 'cerrado' => 'día cerrado'][$r->estatus_validacion] ?? $r->estatus_validacion;
        $fuente = ['area' => 'capturó el área', 'rh' => 'capturó RH', 'reloj' => 'del reloj', 'sistema' => 'del sistema'][$r->fuente] ?? $r->fuente;
        $retardo = $r->minutos_retardo > 0 ? " ({$r->minutos_retardo} min)" : '';

        return "{$dia['texto']}: {$c->clave} · {$c->nombre}{$retardo} · {$estatus} · {$fuente}".($r->es_automatico ? ', automático' : '');
    }

    private function dePeriodo(PeriodoNomina $p): array
    {
        $prefijo = ['quincenal' => 'Qna.', 'semanal' => 'Sem.', 'mensual' => 'Mes'][$p->periodicidad] ?? ucfirst($p->periodicidad);
        $tipo = $p->tipo !== 'ordinaria' ? ' '.str_replace('_', ' ', $p->tipo) : '';
        $desde = CarbonImmutable::parse($p->fecha_inicio);
        $hasta = CarbonImmutable::parse($p->fecha_fin);

        return ['id' => $p->id, 'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(),
            'etiqueta' => "{$prefijo} {$p->numero} · {$p->anio}{$tipo} ({$this->rango($desde, $hasta)})".($p->estatus === 'cerrado' ? ' · cerrado' : '')];
    }

    private function rango(CarbonImmutable $desde, CarbonImmutable $hasta): string
    {
        $mes = fn (CarbonImmutable $f) => self::MESES[$f->month - 1];

        return $desde->month === $hasta->month
            ? "{$desde->day}–{$hasta->day} {$mes($hasta)}"
            : "{$desde->day} {$mes($desde)}–{$hasta->day} {$mes($hasta)}";
    }
}
