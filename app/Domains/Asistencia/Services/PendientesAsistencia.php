<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Personal\Models\Incidencia;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * «Lo que falta» (2026-12-17, A6; Ivan, P7: «siempre pon qué falta y por qué ese usuario debe validar o cerrar días, para que se
 * vuelva costumbre mantener en orden la nómina»). Solo lee. Lo enseña x-ui.pendientes arriba de /asistencia y de
 * /asistencia/permisos. Cada aviso dice qué falta, POR QUÉ importa y a dónde ir; solo sale lo que esa cuenta puede hacer:
 *   1. Permisos y periodos por autorizar (quien autoriza) o esperando a RH (quien los registró).
 *   2. Días con «PED» o «PEH» sin un permiso autorizado de su letra que los cubra (RH: confirmar o cambiar; el área: registrarlo).
 *   3. Registros por validar del periodo hasta hoy (quien valida) o esperando validación (el capturista).
 *   4. Días ya pasados con todo validado y sin cerrar (quien cierra).
 * A3e-2 agregará la fecha límite del reporte de incidencias.
 *
 * @phpstan-type Aviso array{tipo:string, titulo:string, porque:string, enlace:?array{0:string,1:string}}
 */
class PendientesAsistencia
{
    public function __construct(private PermisosAsistencia $permisos, private CuadriculaAsistencia $cuadricula) {}

    /**
     * @param  array{id:?int, desde:string, hasta:string, etiqueta:string}  $periodo
     * @return list<array{tipo:string, titulo:string, porque:string, enlace:?array}>
     */
    public function para(User $u, array $periodo, ?int $areaId = null): array
    {
        $avisos = [];
        $areas = $areaId !== null ? [$areaId] : $this->cuadricula->areasCaptura($u);   // null = todas
        $hoy = now()->toDateString();
        $hasta = min($periodo['hasta'], $hoy);
        $enPeriodo = fn (string $fecha) => route('asistencia', array_filter(['periodo' => $periodo['id'], 'area' => $areaId, 'dia' => $fecha]));
        $esRh = $u->tienePermiso('asistencia.permisos_autorizar');
        $captura = $u->tienePermiso('asistencia.capturar');

        // 1. Permisos y periodos
        if ($esRh) {
            $n = $this->permisos->visibles($u)->whereNull('autorizado_por')->whereNull('rechazado_por')->count();
            if ($n > 0) {
                $avisos[] = ['tipo' => 'revision', 'titulo' => $this->contar($n, 'permiso o periodo por autorizar', 'permisos y periodos por autorizar'),
                    'porque' => 'Sus días ya tienen la letra, pero no están confirmados hasta que RH los autoriza. Un Permiso no descuenta solo: si no procede, cámbialo o recházalo.',
                    'enlace' => ['Revisarlos', route('asistencia.permisos')]];
            }
        } elseif ($captura) {
            $n = Incidencia::where('registrado_por', $u->id)->whereNull('autorizado_por')->whereNull('rechazado_por')->count();
            if ($n > 0) {
                $avisos[] = ['tipo' => 'pendiente', 'titulo' => $this->contar($n, 'permiso tuyo espera a RH', 'permisos tuyos esperan a RH'),
                    'porque' => 'RH los autoriza o los rechaza. Mientras, sus días dicen la letra «por validar».',
                    'enlace' => ['Verlos', route('asistencia.permisos')]];
            }
        }

        // 2. Días con Permiso sin un permiso autorizado
        if ($captura && $periodo['desde'] <= $periodo['hasta']) {
            $sinPermiso = AsistenciaDiaria::query()->join('codigos_asistencia as c', 'c.id', '=', 'asistencia_diaria.codigo_asistencia_id')
                ->whereIn('c.clave', CodigoAsistencia::PERMISOS)->whereBetween('asistencia_diaria.fecha', [$periodo['desde'], $periodo['hasta']])
                ->when($areas !== null, fn ($q) => $q->whereIn('asistencia_diaria.departamento_id', $areas))
                // Lo cubre un permiso autorizado de su misma letra (PED con uno de día completo, PEH con uno por horas; 2026-12-18).
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('incidencias as i')
                    ->join('tipos_incidencia as t', 't.id', '=', 'i.tipo_incidencia_id')
                    ->whereColumn('t.codigo_asistencia_id', 'asistencia_diaria.codigo_asistencia_id')->whereNull('i.deleted_at')->whereNotNull('i.autorizado_por')
                    ->whereColumn('i.empleado_id', 'asistencia_diaria.empleado_id')
                    ->whereColumn('i.fecha_inicio', '<=', 'asistencia_diaria.fecha')->whereColumn('i.fecha_fin', '>=', 'asistencia_diaria.fecha'));
            $n = (clone $sinPermiso)->count();
            if ($n > 0) {
                $primero = (clone $sinPermiso)->min('asistencia_diaria.fecha');
                $avisos[] = ['tipo' => 'revision', 'titulo' => $this->contar($n, 'día con Permiso sin autorizar', 'días con Permiso sin autorizar'),
                    'porque' => $esRh
                        ? 'Confírmalo autorizando su permiso, o cambia el día a Incapacidad, Vacaciones, Día económico, Comisión o Falta: sin eso no queda claro si se paga.'
                        : 'Si no lo registraste en «Inhábiles y permisos», regístralo para que RH lo autorice; si no fue permiso, corrige el día.',
                    'enlace' => ['Ver el primero', $enPeriodo(substr((string) $primero, 0, 10))]];
            }
        }

        if ($periodo['desde'] > $hasta) {
            return $avisos;   // el periodo todavía no empieza
        }

        // 3. Por validar (hasta hoy)
        $porValidar = AsistenciaDiaria::where('estatus_validacion', 'capturado')->whereBetween('fecha', [$periodo['desde'], $hasta])
            ->when($areas !== null, fn ($q) => $q->whereIn('departamento_id', $areas));
        $n = (clone $porValidar)->count();
        if ($n > 0 && $u->tienePermiso('asistencia.validar')) {
            $avisos[] = ['tipo' => 'pendiente', 'titulo' => $this->contar($n, 'registro por validar', 'registros por validar').' en el periodo',
                'porque' => 'Solo lo validado cuenta para la nómina: sin validar, una falta no se descuenta y un día no se paga como debe. Valida día por día con «Validar los N del día».',
                'enlace' => ['Ir al primer día', $enPeriodo(substr((string) (clone $porValidar)->min('fecha'), 0, 10))]];
        } elseif ($n > 0 && $captura) {
            $avisos[] = ['tipo' => 'pendiente', 'titulo' => $this->contar($n, 'registro espera validación', 'registros esperan validación'),
                'porque' => 'Los valida el jefe de área o RH; tu cuenta captura pero no valida. Avísales si ya está todo.', 'enlace' => null];
        }

        // 4. Días pasados listos para cerrar
        $ayer = min($periodo['hasta'], now()->subDay()->toDateString());
        if ($u->tienePermiso('asistencia.cerrar') && $periodo['desde'] <= $ayer) {
            $listos = DB::table('asistencia_diaria as a')->whereBetween('a.fecha', [$periodo['desde'], $ayer])->whereNotNull('a.departamento_id')
                ->when($areas !== null, fn ($q) => $q->whereIn('a.departamento_id', $areas))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('cierres_asistencia as ci')->whereColumn('ci.departamento_id', 'a.departamento_id')
                    ->whereColumn('ci.fecha', 'a.fecha')->where('ci.estatus', 'cerrado'))
                ->groupBy('a.departamento_id', 'a.fecha')
                ->havingRaw("count(*) filter (where a.estatus_validacion = 'capturado') = 0 and count(*) filter (where a.estatus_validacion = 'validado') > 0")
                ->select('a.departamento_id', 'a.fecha');
            $n = DB::query()->fromSub($listos, 'x')->count();
            if ($n > 0) {
                $avisos[] = ['tipo' => 'pendiente', 'titulo' => $this->contar($n, 'día de área listo para cerrar', 'días de área listos para cerrar'),
                    'porque' => 'Ya está todo validado. Cerrar el día lo deja fijo para la nómina: nadie lo cambia sin reabrirlo con motivo.',
                    'enlace' => ['Ir al primero', $enPeriodo(substr((string) DB::query()->fromSub($listos, 'x')->min('fecha'), 0, 10))]];
            }
        }

        return $avisos;
    }

    private function contar(int $n, string $uno, string $varios): string
    {
        return $n === 1 ? "1 {$uno}" : number_format($n).' '.$varios;
    }
}
