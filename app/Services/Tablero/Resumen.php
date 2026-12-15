<?php

namespace App\Services\Tablero;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Seguridad\Models\ParametroSistema;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Datos de la portada (Tablero). 2026-12-07; 2026-12-08: cuenta en las tablas en español.
 *
 * Parte de la MUESTRA de config/plantillas.php → demo. Solo con el interruptor del panel encendido (datosReales()) cuenta en la base las 4 cifras de
 * arriba (conteos, ningún dato personal). Si la base no responde o faltan tablas, se queda con la muestra y lo anota en
 * storage/logs: la portada nunca da error 500 por la base.
 *
 * 2026-12-14 (H15): con datos reales también salen de la base las dos gráficas: «Comportamiento de asistencia» (semanas()) y
 * «Avance de procesos» (avance()); antes seguían con los porcentajes de muestra sin decirlo. «Movimientos recientes» y
 * «Actividad del sistema» siguen de muestra y lo dicen en su pista.
 *
 * Para conectar más bloques (movimientos, actividad…): reemplazar aquí su entrada de $datos con la consulta real y dejar la
 * muestra como respaldo, igual que con las métricas.
 */
class Resumen
{
    public const PARAMETRO = 'tablero.datos_reales';

    /**
     * ¿La portada cuenta en la base? (2026-12-09, A2). Manda el interruptor del panel (/administracion → parametros_sistema
     * «tablero.datos_reales»). El .env (PLANTILLAS_TABLERO_DATOS_REALES) solo cuenta si ese parámetro no existe o la base no responde.
     */
    public static function datosReales(): bool
    {
        return (bool) ParametroSistema::valor(self::PARAMETRO, (bool) config('plantillas.tablero.datos_reales'));
    }

    public function datos(): array
    {
        $datos = config('plantillas.demo') + self::PISTAS_MUESTRA;
        $datos['es_muestra'] = true;

        if (! self::datosReales()) {
            return $datos;
        }

        try {
            $m = &$datos['metricas'];

            $m['plantilla']['valor'] = number_format(Empleado::where('estatus', 'activo')->count());
            $m['plantilla']['nota']  = 'Personas activas registradas';

            $m['capturas']['valor'] = number_format(AsistenciaDiaria::count());
            $m['capturas']['nota']  = 'Registros de asistencia guardados';

            // Por validar (2026-12-08): capturados (sin validar) con código distinto de «A». Solo lo validado cuenta para la nómina.
            $m['incidencias']['valor'] = number_format(
                AsistenciaDiaria::where('estatus_validacion', 'capturado')
                    ->whereHas('codigo', fn ($q) => $q->where('clave', '!=', 'A'))
                    ->count()
            );

            $periodo = PeriodoNomina::where('estatus', 'abierto')->orderByDesc('fecha_inicio')->first();
            $m['periodo']['valor'] = $periodo ? sprintf('Qna. %d · %d', $periodo->numero, $periodo->anio) : 'Sin abrir';
            $m['periodo']['nota']  = $periodo ? 'Estado: abierto' : 'No hay periodo abierto';

            unset($m);
            $datos['semanas'] = $this->semanas();
            $datos['pista_semanas'] = $datos['semanas']
                ? 'De la base: % de los días laborables de cada semana (sin descansos ni festivos)'
                : 'De la base: todavía no hay registros de asistencia';
            [$datos['avance'], $datos['pista_avance']] = $this->avance($periodo);
            $datos['es_muestra'] = false;
        } catch (\Throwable $e) {
            Log::warning('Tablero: se usan datos de muestra porque la base no respondió.', ['error' => $e->getMessage()]);
            $datos = config('plantillas.demo') + self::PISTAS_MUESTRA + ['es_muestra' => true];
        }

        return $datos;
    }

    private const PISTAS_MUESTRA = [
        'pista_semanas' => 'Vista ilustrativa por semana · datos sintéticos',
        'pista_avance' => 'Seguimiento operativo del periodo · datos de muestra',
    ];

    /**
     * Las 6 semanas que terminan en la última fecha con asistencia: % de días laborables con asistencia (códigos que cuentan como
     * asistencia: A, C, R) y % con algo distinto de «A» (faltas, retardos, incidencias, alertas). Sin descansos (D) ni festivos (DF).
     */
    private function semanas(): array
    {
        $ultima = AsistenciaDiaria::max('fecha');
        if (! $ultima) {
            return [];
        }
        $fin = CarbonImmutable::parse($ultima)->endOfWeek(CarbonInterface::SUNDAY);
        $inicio = $fin->subWeeks(5)->startOfWeek(CarbonInterface::MONDAY);   // como date_trunc('week'): lunes

        $filas = DB::table('asistencia_diaria as a')->join('codigos_asistencia as c', 'c.id', '=', 'a.codigo_asistencia_id')
            ->whereBetween('a.fecha', [$inicio->toDateString(), $fin->toDateString()])
            ->whereNotIn('c.clave', ['D', 'DF'])
            ->selectRaw("to_char(date_trunc('week', a.fecha), 'IYYY-IW') as semana, count(*) as laborables,
                count(*) filter (where c.cuenta_como_asistencia) as asistio, count(*) filter (where c.clave <> 'A') as incidencias")
            ->groupBy('semana')->get()->keyBy('semana');

        $semanas = [];
        for ($s = $inicio; $s->lte($fin); $s = $s->addWeek()) {
            $f = $filas[$s->format('o-W')] ?? null;
            $total = $f ? max(1, (int) $f->laborables) : 1;
            $semanas[] = ['etiqueta' => 'Sem. '.$s->isoWeek(),
                'asistencia' => $f ? (int) round(100 * $f->asistio / $total) : 0,
                'incidencias' => $f ? (int) round(100 * $f->incidencias / $total) : 0];
        }

        return $semanas;
    }

    /**
     * Avance del periodo abierto (o del último con asistencia): días validados y días de área cerrados. Los demás avances
     * (incidencias de RH, pre-nómina, conciliación) aparecen cuando existan esas pantallas.
     *
     * @return array{0: array, 1: string}
     */
    private function avance(?PeriodoNomina $periodo): array
    {
        $periodo ??= PeriodoNomina::orderByDesc('fecha_inicio')->first();
        if (! $periodo) {
            return [[], 'De la base: no hay periodo de nómina'];
        }
        $rango = [$periodo->fecha_inicio->toDateString(), $periodo->fecha_fin->toDateString()];
        $registros = AsistenciaDiaria::whereBetween('fecha', $rango);
        $total = (clone $registros)->count();
        $validados = (clone $registros)->whereIn('estatus_validacion', ['validado', 'cerrado'])->count();
        $diasArea = DB::query()->fromSub((clone $registros)->whereNotNull('departamento_id')->select('departamento_id', 'fecha')->distinct(), 'd')->count();
        $cerrados = DB::table('cierres_asistencia')->whereBetween('fecha', $rango)->where('estatus', 'cerrado')->count();
        $porciento = fn (int $parte, int $todo) => $todo > 0 ? (int) min(100, round(100 * $parte / $todo)) : 0;

        return [[
            ['etiqueta' => 'Validación de asistencia', 'porcentaje' => $porciento($validados, $total), 'color' => 'vino'],
            ['etiqueta' => 'Días de área cerrados', 'porcentaje' => $porciento($cerrados, $diasArea), 'color' => 'dorado'],
        ], sprintf('De la base: Qna. %d · %d · %s de %s días validados', $periodo->numero, $periodo->anio,
            number_format($validados), number_format($total))];
    }
}
