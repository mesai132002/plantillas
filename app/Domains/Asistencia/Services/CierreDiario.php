<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\AsistenciaHistorial;
use App\Domains\Asistencia\Models\CierreAsistencia;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Cierre del día por área (2026-12-15, A3c). Tabla cierres_asistencia (una fila por área y día; estatus cerrado | reabierto).
 *
 * CERRAR (permiso asistencia.cerrar + poder capturar en el área):
 *   - Solo si el área tiene registros ese día y TODOS están validados (lo «por validar» se valida antes: «Validar los N del día»).
 *     Las personas sin registro no lo impiden, pero la pantalla las cuenta y lo dice antes de confirmar.
 *   - Los registros pasan a «cerrado» (RegistroAsistencia ya no deja cambiarlos), se guarda cuántos eran y su huella SHA-256, y
 *     queda «asistencia.dia_cerrado» en la bitácora.
 * REABRIR (permiso asistencia.reabrir + poder capturar en el área), siempre con motivo:
 *   - No si la nómina de un periodo que incluye ese día ya está autorizada o cerrada (cambiaría lo que ya se pagó).
 *   - Los registros regresan a «validado» (siguen contando para la nómina hasta que alguien los cambie), cada uno deja «reabierto»
 *     con el motivo en asistencia_historial, y queda «asistencia.dia_reabierto» en la bitácora.
 * Cerrar y reabrir lo tienen RH, superadmin y, desde el 2026-12-16 (Ivan), el jefe de área en SUS áreas (CatalogosSeeder).
 */
class CierreDiario
{
    public function __construct(private Bitacora $bitacora, private CuadriculaAsistencia $cuadricula) {}

    /**
     * El estado del día en cada área que esta cuenta ve (la elegida, o las suyas / todas con registros ese día o con cierre).
     *
     * @return list<array{departamento_id:int, area:string, registros:int, por_validar:int, cerrado:bool, cerro:?string,
     *                    cerrado_en:?string, reabierto:bool, motivo_reapertura:?string, puede_cerrar:bool, puede_reabrir:bool, falta:?string}>
     */
    public function estado(User $u, string $fecha, ?int $areaId): array
    {
        $areas = $areaId !== null ? [$areaId] : $this->cuadricula->areasPermitidas($u);
        $conteos = AsistenciaDiaria::where('fecha', $fecha)->whereNotNull('departamento_id')
            ->when($areas !== null, fn ($q) => $q->whereIn('departamento_id', $areas))
            ->selectRaw("departamento_id, count(*) as registros, count(*) filter (where estatus_validacion = 'capturado') as por_validar")
            ->groupBy('departamento_id')->get()->keyBy('departamento_id');
        $cierres = CierreAsistencia::where('fecha', $fecha)->when($areas !== null, fn ($q) => $q->whereIn('departamento_id', $areas))
            ->get()->keyBy('departamento_id');
        $ids = $conteos->keys()->merge($cierres->keys())->unique()->all();
        if ($ids === []) {
            return [];
        }
        $nombres = Departamento::whereIn('id', $ids)->pluck('nombre', 'id');
        $usuarios = DB::table('usuarios')->whereIn('id', $cierres->pluck('cerrado_por')->filter())->pluck('nombre', 'id');
        $puedeCerrar = $u->tienePermiso('asistencia.cerrar');
        $puedeReabrir = $u->tienePermiso('asistencia.reabrir');

        return collect($ids)->map(function ($id) use ($u, $conteos, $cierres, $nombres, $usuarios, $puedeCerrar, $puedeReabrir) {
            $c = $conteos[$id] ?? null;
            $cierre = $cierres[$id] ?? null;
            $cerrado = $cierre?->estatus === 'cerrado';
            $registros = (int) ($c->registros ?? 0);
            $porValidar = (int) ($c->por_validar ?? 0);
            $suArea = $u->puedeAtenderDepartamento((int) $id, true);

            return [
                'departamento_id' => (int) $id,
                'area' => $nombres[$id] ?? 'Área '.$id,
                'registros' => $registros,
                'por_validar' => $porValidar,
                'cerrado' => $cerrado,
                'cerro' => $cerrado ? ($usuarios[$cierre->cerrado_por] ?? null) : null,
                'cerrado_en' => $cerrado ? $cierre->cerrado_en?->timezone(config('app.timezone'))->format('d/m/Y H:i') : null,
                'reabierto' => $cierre?->estatus === 'reabierto',
                'motivo_reapertura' => $cierre?->estatus === 'reabierto' ? $cierre->motivo_reapertura : null,
                'puede_cerrar' => ! $cerrado && $puedeCerrar && $suArea && $registros > 0 && $porValidar === 0,
                'puede_reabrir' => $cerrado && $puedeReabrir && $suArea,
                'falta' => $cerrado ? null : ($registros === 0 ? 'Sin registros ese día.' : ($porValidar > 0 ? "Faltan {$porValidar} por validar." : null)),
            ];
        })->sortBy('area')->values()->all();
    }

    public function cerrar(User $u, int $departamentoId, string $fecha): CierreAsistencia
    {
        $this->revisarPermiso($u, 'asistencia.cerrar', $departamentoId, 'cerrar');

        return DB::transaction(function () use ($u, $departamentoId, $fecha) {
            $cierre = CierreAsistencia::where('departamento_id', $departamentoId)->where('fecha', $fecha)->lockForUpdate()->first();
            if ($cierre?->estatus === 'cerrado') {
                throw new DomainException('Ese día ya estaba cerrado para esa área.');
            }
            $registros = AsistenciaDiaria::where('departamento_id', $departamentoId)->where('fecha', $fecha)->lockForUpdate()->orderBy('id')->get();
            if ($registros->isEmpty()) {
                throw new DomainException('El área no tiene registros ese día: no hay nada que cerrar.');
            }
            $pendientes = $registros->where('estatus_validacion', 'capturado')->count();
            if ($pendientes > 0) {
                throw new DomainException("Faltan {$pendientes} por validar: valídalos antes de cerrar el día.");
            }
            $huella = hash('sha256', json_encode($registros->map(fn (AsistenciaDiaria $r) => [$r->id, $r->empleado_id, $r->codigo_asistencia_id,
                (int) $r->minutos_retardo, $r->validado_por])->all()));
            AsistenciaDiaria::whereIn('id', $registros->pluck('id'))->update(['estatus_validacion' => 'cerrado', 'updated_at' => now()]);

            $cierre ??= new CierreAsistencia(['departamento_id' => $departamentoId, 'fecha' => $fecha]);
            $cierre->fill(['estatus' => 'cerrado', 'registros' => $registros->count(), 'huella' => $huella,
                'cerrado_por' => $u->id, 'cerrado_en' => now()])->save();
            $this->bitacora->registrar('asistencia.dia_cerrado', 'cierre_asistencia', $cierre->id,
                ['departamento_id' => $departamentoId, 'fecha' => $fecha, 'registros' => $registros->count(), 'huella' => $huella]);

            return $cierre;
        });
    }

    public function reabrir(User $u, int $departamentoId, string $fecha, string $motivo): CierreAsistencia
    {
        $this->revisarPermiso($u, 'asistencia.reabrir', $departamentoId, 'reabrir');
        if (mb_strlen(trim($motivo)) < 5) {
            throw new DomainException('Para reabrir un día escribe el motivo.');
        }

        return DB::transaction(function () use ($u, $departamentoId, $fecha, $motivo) {
            $cierre = CierreAsistencia::where('departamento_id', $departamentoId)->where('fecha', $fecha)->lockForUpdate()->first();
            if ($cierre?->estatus !== 'cerrado') {
                throw new DomainException('Ese día no está cerrado para esa área.');
            }
            $nomina = DB::table('nominas as n')->join('periodos_nomina as p', 'p.id', '=', 'n.periodo_nomina_id')
                ->where('p.fecha_inicio', '<=', $fecha)->where('p.fecha_fin', '>=', $fecha)
                ->whereIn('n.estatus', ['autorizada', 'cerrada'])->exists();
            if ($nomina) {
                throw new DomainException('La nómina del periodo de ese día ya está autorizada o cerrada: el día no se puede reabrir.');
            }

            $registros = AsistenciaDiaria::where('departamento_id', $departamentoId)->where('fecha', $fecha)
                ->where('estatus_validacion', 'cerrado')->lockForUpdate()->orderBy('id')->get();
            AsistenciaDiaria::whereIn('id', $registros->pluck('id'))->update(['estatus_validacion' => 'validado', 'updated_at' => now()]);
            foreach ($registros as $r) {
                AsistenciaHistorial::create(['asistencia_diaria_id' => $r->id, 'empleado_id' => $r->empleado_id, 'fecha' => $fecha,
                    'accion' => 'reabierto', 'datos_anteriores' => ['estatus_validacion' => 'cerrado'],
                    'datos_nuevos' => ['estatus_validacion' => 'validado'], 'motivo' => trim($motivo), 'usuario_id' => $u->id, 'created_at' => now()]);
            }
            $cierre->update(['estatus' => 'reabierto', 'reabierto_por' => $u->id, 'reabierto_en' => now(), 'motivo_reapertura' => trim($motivo)]);
            $this->bitacora->registrar('asistencia.dia_reabierto', 'cierre_asistencia', $cierre->id,
                ['departamento_id' => $departamentoId, 'fecha' => $fecha, 'registros' => $registros->count()], trim($motivo));

            return $cierre;
        });
    }

    private function revisarPermiso(User $u, string $permiso, int $departamentoId, string $verbo): void
    {
        if (! $u->tienePermiso($permiso)) {
            throw new DomainException("Tu cuenta no puede {$verbo} días.");
        }
        if (! $u->puedeAtenderDepartamento($departamentoId, true)) {
            throw new DomainException("No puedes {$verbo} días de esa área.");
        }
    }
}
