<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\AsistenciaHistorial;
use App\Domains\Asistencia\Models\CierreAsistencia;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Asistencia\Models\DiaFestivo;
use App\Domains\Personal\Models\Empleado;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * El mes de UNA persona y el día elegido (2026-12-15, A3a/A3b; comentario de Ivan: «si se selecciona a una persona sale la info
 * de asistencia por mes»). SOLO LEE; escribir es RegistroAsistencia (desde Web\AsistenciaController).
 *
 * Misma regla de áreas que la cuadrícula (CuadriculaAsistencia): RH ve todo; el jefe, solo lo que capturaron sus áreas.
 * Para el día elegido dice además qué puede hacer esta cuenta y por qué no (para que la pantalla lo explique en vez de un 403):
 *   capturar  asistencia.capturar + puede capturar en el área del día (la del registro, o la de adscripción si no hay registro)
 *   validar   asistencia.validar  + lo mismo, y el registro está «por validar»
 *   RH gana   si RH ya registró el día, el área no lo cambia (se guardaría como choque): se avisa antes
 *   cerrado   un día cerrado no se toca hasta reabrirlo (A3c)
 * 2026-12-16 (A3f): cada día dice además su jornada (JornadaAsistencia): el horario que le toca y por qué, si cumplió con la
 * llegada y la salida, y sus permisos por horas. Un día con llegada tarde o salida antes SIN permiso autorizado lleva aviso (no
 * cambia el código: quien valida decide).
 */
class CalendarioPersona
{
    private const ACCIONES = [
        'creado' => 'Registró', 'corregido' => 'Corrigió', 'reemplazado_rh' => 'RH reemplazó lo del área',
        'rechazado_rh' => 'Choque: RH ya tenía el día', 'quitado' => 'Quitó', 'validado' => 'Validó', 'reabierto' => 'Reabrió',
    ];

    public function __construct(private CuadriculaAsistencia $cuadricula, private JornadaAsistencia $jornada) {}

    /** ¿Esta cuenta puede ver a la persona? (RH: siempre; jefe: si sus áreas la capturaron alguna vez o está adscrita en ellas). */
    public function puedeVer(User $u, Empleado $e): bool
    {
        $areas = $this->cuadricula->areasPermitidas($u);
        if ($areas === null) {
            return true;
        }

        return AsistenciaDiaria::where('empleado_id', $e->id)->whereIn('departamento_id', $areas)->exists()
            || DB::table('nombramientos as n')->join('plazas as p', 'p.id', '=', 'n.plaza_id')
                ->where('n.empleado_id', $e->id)->whereNull('n.deleted_at')->whereIn('p.departamento_id', $areas)->exists();
    }

    /**
     * @param  string  $mes  AAAA-MM
     * @param  ?string  $dia  AAAA-MM-DD (si no es de ese mes: hoy si cae en el mes, si no el día 1)
     */
    public function mes(User $u, Empleado $e, string $mes, ?string $dia): array
    {
        $inicio = CarbonImmutable::createFromFormat('!Y-m', $mes)->startOfMonth();
        $fin = $inicio->endOfMonth();
        $hoy = now()->toDateString();
        if ($dia === null || ! str_starts_with($dia, $inicio->format('Y-m'))) {
            $dia = str_starts_with($hoy, $inicio->format('Y-m')) ? $hoy : $inicio->toDateString();
        }
        $areas = $this->cuadricula->areasPermitidas($u);
        $codigos = CodigoAsistencia::orderBy('numero')->get()->keyBy('id');

        $registros = AsistenciaDiaria::where('empleado_id', $e->id)->whereBetween('fecha', [$inicio->toDateString(), $fin->toDateString()])
            ->when($areas !== null, fn ($q) => $q->whereIn('departamento_id', $areas))
            ->get()->keyBy(fn ($r) => $r->fecha->format('Y-m-d'));
        $this->jornada->precargar([$e->id], $inicio->toDateString(), $fin->toDateString());
        $festivos = DiaFestivo::whereBetween('fecha', [$inicio->toDateString(), $fin->toDateString()])->pluck('nombre', 'fecha')
            ->mapWithKeys(fn ($n, $f) => [CarbonImmutable::parse($f)->toDateString() => $n]);

        // Semanas de lunes a domingo que cubren el mes.
        $semanas = [];
        $conteo = [];
        for ($s = $inicio->startOfWeek(CarbonInterface::MONDAY); $s->lte($fin); $s = $s->addWeek()) {
            $semana = [];
            for ($d = $s; $d->lt($s->addWeek()); $d = $d->addDay()) {
                $fecha = $d->toDateString();
                $enMes = $d->month === $inicio->month;
                $r = $enMes ? ($registros[$fecha] ?? null) : null;
                $c = $r ? $codigos[$r->codigo_asistencia_id] ?? null : null;
                if ($c) {
                    $conteo[$c->id] = ($conteo[$c->id] ?? 0) + 1;
                }
                $semana[] = ['fecha' => $fecha, 'numero' => $d->day, 'en_mes' => $enMes, 'hoy' => $fecha === $hoy,
                    'elegido' => $fecha === $dia, 'fin_de_semana' => $d->isWeekend(), 'festivo' => $festivos[$fecha] ?? null,
                    'texto' => CuadriculaAsistencia::DIAS[$d->dayOfWeek].' '.$d->day.' '.CuadriculaAsistencia::MESES[$d->month - 1],
                    'celda' => $c ? ['clave' => $c->clave, 'color' => $c->color, 'estatus' => $r->estatus_validacion, 'nombre' => $c->nombre,
                        'alerta' => ($this->jornada->evaluar($e->id, $fecha, $r->hora_llegada, $r->hora_salida)['estado'] ?? null) === 'incompleta'] : null];
            }
            $semanas[] = $semana;
        }

        $resumen = $codigos->filter(fn ($c) => isset($conteo[$c->id]))
            ->map(fn ($c) => ['clave' => $c->clave, 'nombre' => $c->nombre, 'color' => $c->color, 'total' => $conteo[$c->id]])->values()->all();

        return [
            'mes' => ['clave' => $inicio->format('Y-m'), 'texto' => ucfirst(CuadriculaAsistencia::MESES_LARGOS[$inicio->month - 1]).' '.$inicio->year,
                'anterior' => $inicio->subMonth()->format('Y-m'), 'siguiente' => $inicio->addMonth()->format('Y-m')],
            'semanas' => $semanas,
            'resumen' => $resumen,
            'dia' => $this->dia($u, $e, $dia, $registros[$dia] ?? null, $codigos),
            'codigos' => $codigos->where('activo', true)->values(),
            'area' => DB::table('nombramientos as n')->join('plazas as p', 'p.id', '=', 'n.plaza_id')->join('departamentos as d', 'd.id', '=', 'p.departamento_id')
                ->where('n.empleado_id', $e->id)->whereNull('n.deleted_at')->where('n.fecha_inicio', '<=', $fin->toDateString())
                ->where(fn ($x) => $x->whereNull('n.fecha_fin')->orWhere('n.fecha_fin', '>=', $inicio->toDateString()))
                ->orderByDesc('n.fecha_inicio')->value('d.nombre'),
        ];
    }

    /** El día elegido: su registro (si esta cuenta lo puede ver), qué se puede hacer y su historial. */
    private function dia(User $u, Empleado $e, string $fecha, ?AsistenciaDiaria $r, $codigos): array
    {
        $f = CarbonImmutable::parse($fecha);
        // Área del día: la del registro REAL (aunque esta cuenta no lo vea porque lo capturó otra área); si no hay, la de
        // adscripción de la persona ese día. Así un jefe nunca pisa, sin verlo, lo que capturó otra área.
        $real = $r ?? AsistenciaDiaria::where('empleado_id', $e->id)->where('fecha', $fecha)->first();
        $departamento = $real?->departamento_id ?? $e->departamentoEn($fecha);
        $puedeArea = $departamento !== null && $u->puedeAtenderDepartamento($departamento, true);
        $cerrado = ($real?->estatus_validacion === 'cerrado')
            || ($departamento && CierreAsistencia::where('departamento_id', $departamento)->where('fecha', $fecha)->where('estatus', 'cerrado')->exists());
        $esRh = $u->tienePermiso('asistencia.todas_las_areas');
        $deRh = $real?->fuente === 'rh' && ! $esRh;

        $motivoNo = match (true) {
            ! $u->tienePermiso('asistencia.capturar') => 'Tu cuenta solo consulta la asistencia.',
            ! $puedeArea => 'Este día es de un área que no atiendes: solo RH o el jefe de esa área lo pueden registrar.',
            $cerrado => 'El día está cerrado para esa área: hay que reabrirlo (con motivo) antes de cambiarlo.',
            $deRh => 'Este día lo registró RH: solo RH lo puede cambiar.',
            default => null,
        };

        $c = $r ? $codigos[$r->codigo_asistencia_id] ?? null : null;
        $nombres = DB::table('usuarios')->whereIn('id', array_filter([$r?->capturado_por, $r?->modificado_por, $r?->validado_por]))->pluck('nombre', 'id');

        return [
            'fecha' => $fecha,
            'texto' => ucfirst(CuadriculaAsistencia::DIAS_LARGOS[$f->dayOfWeek]).' '.$f->day.' de '.CuadriculaAsistencia::MESES_LARGOS[$f->month - 1].' de '.$f->year,
            'registro' => $r && $c ? [
                'clave' => $c->clave, 'nombre' => $c->nombre, 'color' => $c->color, 'tratamiento' => $c->tratamiento,
                'estatus' => $r->estatus_validacion, 'fuente' => $r->fuente, 'automatico' => $r->es_automatico,
                'hora_llegada' => $r->hora_llegada ? substr((string) $r->hora_llegada, 0, 5) : null,
                'hora_salida' => $r->hora_salida ? substr((string) $r->hora_salida, 0, 5) : null, 'minutos_retardo' => (int) $r->minutos_retardo,
                'observaciones' => $r->observaciones,
                'capturo' => $nombres[$r->capturado_por] ?? ($r->es_automatico ? 'El sistema' : null),
                'modifico' => $nombres[$r->modificado_por] ?? null,
                'valido' => $nombres[$r->validado_por] ?? null,
                'validado_en' => $r->validado_en?->timezone(config('app.timezone'))->format('d/m/Y H:i'),
            ] : null,
            'puede_capturar' => $motivoNo === null,
            'puede_validar' => $motivoNo === null && $r !== null && $r->estatus_validacion === 'capturado' && $u->tienePermiso('asistencia.validar'),
            'motivo_no' => $motivoNo,
            'pide_motivo' => $r !== null && $r->estatus_validacion === 'validado',
            'jornada' => $this->jornada->delDia($e->id, $fecha, $r?->hora_llegada, $r?->hora_salida),
            'puede_pedir_permiso' => $puedeArea && $u->tienePermiso('asistencia.capturar'),
            'historial' => ($r !== null || $puedeArea || $esRh) ? $this->historial($e->id, $fecha) : [],
        ];
    }

    /** Lo que pasó con ese día, lo más nuevo primero (sin datos personales: códigos, usuario, motivo). */
    private function historial(int $empleadoId, string $fecha): array
    {
        $filas = AsistenciaHistorial::where('empleado_id', $empleadoId)->where('fecha', $fecha)->orderByDesc('created_at')->orderByDesc('id')
            ->limit(30)->get();
        $usuarios = DB::table('usuarios')->whereIn('id', $filas->pluck('usuario_id')->filter()->unique())->pluck('nombre', 'id');

        return $filas->map(function (AsistenciaHistorial $h) use ($usuarios) {
                $antes = $h->datos_anteriores['codigo'] ?? null;
                $despues = $h->datos_nuevos['codigo'] ?? null;

                return [
                    'accion' => self::ACCIONES[$h->accion] ?? $h->accion,
                    'tipo' => $h->accion,
                    'cambio' => $antes && $despues && $antes !== $despues ? "{$antes} → {$despues}" : ($despues ?? $antes),
                    'motivo' => $h->motivo,
                    'usuario' => $h->usuario_id ? ($usuarios[$h->usuario_id] ?? 'Cuenta borrada') : 'El sistema',
                    'cuando' => $h->created_at?->timezone(config('app.timezone'))->format('d/m/Y H:i'),
                ];
            })->all();
    }
}
