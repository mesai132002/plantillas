<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Asistencia\Models\DiaFestivo;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Services\Adscripciones;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * El calendario de «Inhábiles y permisos» (2026-12-23, Alejandro). SOLO LEE.
 * Cada día del mes: cuántas personas tienen V, DE, I, C, PED, PEH o DF en su asistencia (lo que de verdad dice su día, también lo que
 * llegó con el Excel de RH). El día elegido: quiénes son, y si su permiso ya está autorizado. Cada quien ve sus áreas.
 */
class CalendarioPermisos
{
    /** Las letras que son un permiso, un periodo o un día inhábil. */
    public const LETRAS = ['V', 'DE', 'I', 'C', 'PED', 'PEH', 'DF'];

    public function __construct(private CuadriculaAsistencia $cuadricula) {}

    /** El día elegido: el pedido; si no, hoy si cae en ese mes; si no, el primero del mes. */
    public static function dia(?string $mes, ?string $dia): string
    {
        $hoy = now()->toDateString();
        if ($dia !== null && ($mes === null || str_starts_with($dia, $mes))) {
            return $dia;
        }

        return $mes === null || str_starts_with($hoy, $mes) ? $hoy : $mes.'-01';
    }

    public function mes(User $u, string $dia, ?string $letra = null, ?string $buscar = null): array
    {
        $f = CarbonImmutable::parse($dia);
        $inicio = $f->startOfMonth();
        $fin = $f->endOfMonth();
        $areas = $this->cuadricula->areasPermitidas($u);
        $codigos = CodigoAsistencia::whereIn('clave', self::LETRAS)->get()->keyBy('id');
        $base = fn (): Builder => AsistenciaDiaria::whereIn('codigo_asistencia_id', $codigos->keys())
            ->when($areas !== null, fn ($q) => $q->whereIn('asistencia_diaria.departamento_id', $areas));

        $porDia = $base()->whereBetween('fecha', [$inicio->toDateString(), $fin->toDateString()])
            ->groupBy('fecha', 'codigo_asistencia_id')->selectRaw('fecha, codigo_asistencia_id, count(*) as n')->toBase()->get()
            ->groupBy(fn ($r) => substr((string) $r->fecha, 0, 10))
            ->map(fn ($filas) => $filas->map(fn ($r) => ['clave' => $codigos[$r->codigo_asistencia_id]->clave,
                'nombre' => $codigos[$r->codigo_asistencia_id]->nombre, 'color' => $codigos[$r->codigo_asistencia_id]->color,
                'total' => (int) $r->n])->sortByDesc('total')->values()->all());
        $festivos = DiaFestivo::whereBetween('fecha', [$inicio->toDateString(), $fin->toDateString()])
            ->when($areas !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('departamento_id')->orWhereIn('departamento_id', $areas)))
            ->orderByRaw('departamento_id is null')->get(['fecha', 'nombre'])   // si hay uno general, ese nombre gana
            ->mapWithKeys(fn ($x) => [$x->fecha->toDateString() => $x->nombre]);

        $id = $codigos->firstWhere('clave', $letra)?->id;
        $personas = $base()->where('fecha', $dia)->when($id, fn ($q) => $q->where('codigo_asistencia_id', $id))
            ->join('empleados', 'empleados.id', '=', 'asistencia_diaria.empleado_id')
            ->when(filled($buscar), fn ($q) => $q->where(fn ($w) => $w->where('empleados.matricula', 'ilike', "%{$buscar}%")
                ->orWhere('empleados.nombre_completo', 'ilike', '%'.preg_replace('/\s+/u', '%', $buscar).'%')))
            ->orderBy('empleados.nombre_completo')->orderBy('empleados.matricula')
            ->select(['asistencia_diaria.*', 'empleados.matricula', 'empleados.nombre_completo'])
            ->paginate(15, ['*'], 'personas')->withQueryString();
        $delDia = $personas->getCollection();
        $permisos = Incidencia::whereIn('id', $delDia->map(fn ($r) => $r->datos_origen['incidencia_id'] ?? null)->filter()->all())->get()->keyBy('id');
        $areasPorPersona = app(Adscripciones::class)->nombresDeArea($delDia->pluck('empleado_id')->all(), $dia, $dia);
        $personas->setCollection($delDia->map(function ($r) use ($codigos, $permisos, $areasPorPersona) {
            $p = $permisos[$r->datos_origen['incidencia_id'] ?? 0] ?? null;

            return ['id' => $r->empleado_id, 'matricula' => $r->matricula, 'nombre' => $r->nombre_completo,
                'area' => $areasPorPersona[$r->empleado_id] ?? null, 'codigo' => $codigos[$r->codigo_asistencia_id],
                'estatus' => $r->estatus_validacion, 'permiso' => $p?->estado(), 'cuando' => $p?->cuando()];
        }));

        return [
            'mes' => ['clave' => $inicio->format('Y-m'), 'texto' => ucfirst(CuadriculaAsistencia::MESES_LARGOS[$inicio->month - 1]).' '.$inicio->year,
                'anterior' => $inicio->subMonth()->format('Y-m'), 'siguiente' => $inicio->addMonth()->format('Y-m')],
            'semanas' => self::semanas($inicio, $dia, $festivos->all(), fn (string $fecha) => $porDia[$fecha] ?? []),
            'dia' => ['fecha' => $dia, 'texto' => ucfirst(CuadriculaAsistencia::DIAS_LARGOS[$f->dayOfWeek]).' '.$f->day.' de '.CuadriculaAsistencia::MESES_LARGOS[$f->month - 1],
                'es_hoy' => $dia === now()->toDateString(), 'festivo' => $festivos[$dia] ?? null, 'cuentas' => $porDia[$dia] ?? []],
            'personas' => $personas, 'letra' => $id ? $letra : null, 'buscar' => $buscar,
        ];
    }

    /**
     * Las semanas (lunes a domingo) de un mes para x-ui.calendario-conteo.
     *
     * @param  array<string,string>  $festivos  fecha => nombre
     * @param  Closure(string): list<array{clave:string, nombre:string, color:string, total:int}>  $cuentas
     */
    public static function semanas(CarbonImmutable $inicio, string $elegido, array $festivos, Closure $cuentas): array
    {
        $hoy = now()->toDateString();
        $semanas = [];
        for ($s = $inicio->startOfWeek(CarbonInterface::MONDAY); $s->lte($inicio->endOfMonth()); $s = $s->addWeek()) {
            $semanas[] = array_map(function (int $i) use ($s, $inicio, $hoy, $elegido, $festivos, $cuentas) {
                $d = $s->addDays($i);
                $fecha = $d->toDateString();
                $enMes = $d->month === $inicio->month;

                return ['fecha' => $fecha, 'numero' => $d->day, 'en_mes' => $enMes, 'hoy' => $fecha === $hoy, 'elegido' => $fecha === $elegido,
                    'fin_de_semana' => $d->isWeekend(), 'festivo' => $festivos[$fecha] ?? null, 'cuentas' => $enMes ? $cuentas($fecha) : [],
                    'texto' => CuadriculaAsistencia::DIAS_LARGOS[$d->dayOfWeek].' '.$d->day.' de '.CuadriculaAsistencia::MESES_LARGOS[$d->month - 1]];
            }, range(0, 6));
        }

        return $semanas;
    }
}
