<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Asistencia\Models\DiaFestivo;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Models\TipoIncidencia;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Permisos y periodos (2026-12-17, A6; pedido de Alejandro y respuestas de Ivan P1–P4, P10). Pantalla: Web\PermisosController.
 *
 *   registrar    El área (jefe o capturista) o RH registra un permiso de día completo, uno por horas, vacaciones, día económico,
 *                incapacidad o comisión. Se pueden APARTAR días futuros. Cada día laborable del rango (sin los descansos de su
 *                horario —sin horario: sábado y domingo— ni festivos) queda con la letra del tipo (PED, V, DE, I, C) «por validar».
 *                El permiso por horas pone «PEH» en su día y conserva la llegada y la salida (la jornada se sigue revisando).
 *                No pisa: días cerrados, días ya validados, ni lo de RH cuando registra el área; esos días se devuelven en
 *                «omitidos» con el porqué. Si lo registra quien autoriza (RH), queda autorizado de una vez.
 *   autorizar    RH confirma. No cambia los días (ya tienen su letra).
 *   rechazar     RH rechaza (por autorizar) o anula (autorizado), con motivo. Los días que puso regresan a lo que tenían
 *                —o, si RH lo elige en uno de día completo, quedan como Falta «F»—.
 *   cancelar     Quien lo registró (o RH) mientras sigue por autorizar: los días regresan y el permiso se borra (suave).
 *   cambiarTipo  RH cambia uno de día completo a otro tipo (p. ej. el Permiso que en realidad fue Incapacidad), con motivo: sus
 *                días cambian de letra y queda autorizado.
 * Cada día que pone guarda en asistencia_diaria.datos_origen {incidencia_id, antes} (lo que tenía, para regresarlo). Un día
 * que alguien corrige a mano después pierde ese vínculo y ya no se toca. Todo pasa por RegistroAsistencia (historial con
 * motivo, RH gana, día cerrado) y cada acción deja un evento en la bitácora. NADA descuenta por sí solo (Ivan, P3): el Permiso
 * no descuenta; si no procede, RH lo cambia o lo rechaza dejando Falta.
 */
class PermisosAsistencia
{
    /** Lo que se puede registrar en la pantalla (clave de tipos_incidencia => texto). */
    public const TIPOS = [
        'PERMISO' => 'Permiso de día completo',
        'PERMISO_HORAS' => 'Permiso por horas',
        'VACACIONES' => 'Vacaciones',
        'DIA_ECONOMICO' => 'Día económico',
        'INCAPACIDAD' => 'Incapacidad',
        'COMISION' => 'Comisión',
    ];

    /** Un rango no puede pasar de estos días (una incapacidad larga se registra en partes). */
    public const MAX_DIAS = 366;

    public function __construct(private RegistroAsistencia $registro, private ResolutorHorario $horarios, private Bitacora $bitacora) {}

    /**
     * @return array{permiso:Incidencia, puestos:int, omitidos:array<string,string>}  omitidos: fecha => por qué no se tocó
     */
    public function registrar(User $u, Empleado $e, string $tipoClave, string $desde, string $hasta, ?string $horaInicio,
        ?string $horaFin, ?string $folio, string $motivo): array
    {
        $tipo = $this->tipo($tipoClave);
        $porHoras = $tipoClave === 'PERMISO_HORAS';
        if ($porHoras) {
            $hasta = $desde;
            if (! filled($horaInicio) || ! filled($horaFin) || $horaFin <= $horaInicio) {
                throw new DomainException('Un permiso por horas necesita la hora de inicio y una de fin después de ella.');
            }
        } else {
            $horaInicio = $horaFin = null;
        }
        if ($hasta < $desde) {
            throw new DomainException('La fecha «hasta» no puede ser antes de «desde».');
        }
        if (CarbonImmutable::parse($desde)->diffInDays(CarbonImmutable::parse($hasta)) + 1 > self::MAX_DIAS) {
            throw new DomainException('Un periodo no puede pasar de '.self::MAX_DIAS.' días: regístralo en partes.');
        }
        if (! $u->puedeAtenderDepartamento($e->departamentoEn($desde), true)) {
            throw new DomainException('Esa persona no está, ese día, en un área donde puedas capturar.');
        }
        $this->revisarQueNoSeEncime($e, $desde, $hasta, $horaInicio, $horaFin);
        $fechas = $porHoras ? [$desde] : $this->diasLaborables($e, $desde, $hasta);
        if ($fechas === []) {
            throw new DomainException('Entre esas fechas no hay días laborables para esa persona (son descanso o festivo).');
        }
        $autoriza = $u->tienePermiso('asistencia.permisos_autorizar');

        return DB::transaction(function () use ($u, $e, $tipo, $tipoClave, $desde, $hasta, $horaInicio, $horaFin, $folio, $motivo, $fechas, $porHoras, $autoriza) {
            $p = Incidencia::create([
                'empleado_id' => $e->id, 'tipo_incidencia_id' => $tipo->id, 'fecha_inicio' => $desde, 'fecha_fin' => $hasta,
                'hora_inicio' => $horaInicio, 'hora_fin' => $horaFin, 'dias' => $porHoras ? 0 : count($fechas),
                'folio' => filled($folio) ? trim($folio) : null, 'observaciones' => trim($motivo), 'registrado_por' => $u->id,
                'autorizado_por' => $autoriza ? $u->id : null, 'autorizado_en' => $autoriza ? now() : null,
            ]);
            [$puestos, $omitidos] = $this->ponerDias($u, $p, $e, $tipo->codigoAsistencia, $fechas, $porHoras,
                'Registro de '.mb_strtolower(self::TIPOS[$tipoClave]).' #'.$p->id);
            $this->bitacora->registrar('asistencia.permiso_registrado', 'incidencia', $p->id, [
                'empleado_id' => $e->id, 'tipo' => $tipoClave, 'desde' => $desde, 'hasta' => $hasta,
                'horas' => $porHoras ? $p->horas() : null, 'folio' => $p->folio, 'dias' => count($fechas),
                'autorizado' => $autoriza, 'dias_marcados' => $puestos, 'dias_sin_tocar' => count($omitidos),
            ]);

            return ['permiso' => $p, 'puestos' => $puestos, 'omitidos' => $omitidos];
        });
    }

    public function autorizar(User $u, Incidencia $p): void
    {
        if ($p->estado() !== 'por_autorizar') {
            throw new DomainException('Ese permiso ya fue '.($p->estado() === 'autorizado' ? 'autorizado' : 'rechazado').'.');
        }
        $p->update(['autorizado_por' => $u->id, 'autorizado_en' => now()]);
        $this->bitacora->registrar('asistencia.permiso_autorizado', 'incidencia', $p->id, $this->resumen($p));
    }

    /**
     * Rechaza (si estaba por autorizar) o anula (si ya estaba autorizado). Sus días regresan a lo que tenían o, con $comoFalta
     * (solo de día completo), quedan como «F».
     *
     * @return array{anulado:bool, hechos:int, omitidos:array<string,string>}
     */
    public function rechazar(User $u, Incidencia $p, string $motivo, bool $comoFalta = false): array
    {
        if ($p->estado() === 'rechazado') {
            throw new DomainException('Ese permiso ya fue rechazado.');
        }
        $anulado = $p->estado() === 'autorizado';
        $falta = $comoFalta && ! $p->esPorHoras() ? $this->registro->codigo('F') : null;

        return DB::transaction(function () use ($u, $p, $motivo, $anulado, $falta) {
            $p->update(['rechazado_por' => $u->id, 'rechazado_en' => now(), 'motivo_rechazo' => trim($motivo),
                'autorizado_por' => null, 'autorizado_en' => null]);
            [$hechos, $omitidos] = $this->deshacerDias($u, $p, ($anulado ? 'Se anuló' : 'Se rechazó').' el permiso #'.$p->id.': '.trim($motivo), $falta);
            $this->bitacora->registrar($anulado ? 'asistencia.permiso_anulado' : 'asistencia.permiso_rechazado', 'incidencia', $p->id,
                $this->resumen($p) + ['dias_cambiados' => $hechos, 'como_falta' => $falta !== null, 'dias_sin_tocar' => count($omitidos)], trim($motivo));

            return ['anulado' => $anulado, 'hechos' => $hechos, 'omitidos' => $omitidos];
        });
    }

    /** @return array{hechos:int, omitidos:array<string,string>} */
    public function cancelar(User $u, Incidencia $p): array
    {
        if ($p->estado() !== 'por_autorizar') {
            throw new DomainException('Solo se puede cancelar un permiso que sigue por autorizar.');
        }
        if ($p->registrado_por !== $u->id && ! $u->tienePermiso('asistencia.todas_las_areas')) {
            throw new DomainException('Solo quien lo registró (o RH) lo puede cancelar.');
        }

        return DB::transaction(function () use ($u, $p) {
            [$hechos, $omitidos] = $this->deshacerDias($u, $p, 'Se canceló el permiso #'.$p->id, null);
            $this->bitacora->registrar('asistencia.permiso_cancelado', 'incidencia', $p->id, $this->resumen($p) + ['dias_cambiados' => $hechos]);
            $p->delete();

            return ['hechos' => $hechos, 'omitidos' => $omitidos];
        });
    }

    /** @return array{hechos:int, omitidos:array<string,string>} */
    public function cambiarTipo(User $u, Incidencia $p, string $tipoClave, string $motivo): array
    {
        if ($p->esPorHoras()) {
            throw new DomainException('Un permiso por horas no se cambia de tipo: recházalo y registra lo que corresponda.');
        }
        if ($p->estado() === 'rechazado') {
            throw new DomainException('Ese permiso ya fue rechazado.');
        }
        if ($tipoClave === 'PERMISO_HORAS' || ! isset(self::TIPOS[$tipoClave])) {
            throw new DomainException('Elige un tipo de día completo.');
        }
        $nuevo = $this->tipo($tipoClave);
        $antes = $p->tipo?->clave;
        if ($antes === $tipoClave) {
            throw new DomainException('Ya es '.mb_strtolower(self::TIPOS[$tipoClave]).'.');
        }

        return DB::transaction(function () use ($u, $p, $nuevo, $tipoClave, $antes, $motivo) {
            $p->update(['tipo_incidencia_id' => $nuevo->id] + ($p->estado() === 'por_autorizar' ? ['autorizado_por' => $u->id, 'autorizado_en' => now()] : []));
            $p->setRelation('tipo', $nuevo);
            [$hechos, $omitidos] = $this->deshacerDias($u, $p, 'Se cambió el permiso #'.$p->id.' a '.mb_strtolower(self::TIPOS[$tipoClave]).': '.trim($motivo),
                $nuevo->codigoAsistencia);
            $this->bitacora->registrar('asistencia.permiso_cambiado', 'incidencia', $p->id,
                $this->resumen($p) + ['de' => $antes, 'a' => $tipoClave, 'dias_cambiados' => $hechos, 'dias_sin_tocar' => count($omitidos)], trim($motivo));

            return ['hechos' => $hechos, 'omitidos' => $omitidos];
        });
    }

    /**
     * Permisos y periodos que esta cuenta puede ver: RH todos; el jefe o el capturista, los de las personas adscritas a sus áreas
     * cuando empieza el permiso, y los que registró. (A7: la adscripción pasa al servicio de adscripciones.)
     */
    public function visibles(User $u): Builder
    {
        $q = Incidencia::query();
        if ($u->tienePermiso('asistencia.todas_las_areas')) {
            return $q;
        }
        $areas = $u->departamentos()->pluck('departamentos.id')->all();

        return $q->where(fn ($w) => $w->where('registrado_por', $u->id)
            ->orWhereExists(fn ($x) => $x->selectRaw('1')->from('nombramientos as n')->join('plazas as p', 'p.id', '=', 'n.plaza_id')
                ->whereColumn('n.empleado_id', 'incidencias.empleado_id')->whereNull('n.deleted_at')
                ->whereColumn('n.fecha_inicio', '<=', 'incidencias.fecha_inicio')
                ->where(fn ($f) => $f->whereNull('n.fecha_fin')->orWhereColumn('n.fecha_fin', '>=', 'incidencias.fecha_inicio'))
                ->whereIn('p.departamento_id', $areas)));
    }

    /** Los días laborables de la persona entre dos fechas: sin descansos de su horario (sin horario: sábado y domingo) ni festivos. */
    public function diasLaborables(Empleado $e, string $desde, string $hasta): array
    {
        $festivos = DiaFestivo::whereBetween('fecha', [$desde, $hasta])->get(['fecha', 'departamento_id'])
            ->map(fn ($f) => [CarbonImmutable::parse($f->fecha)->toDateString(), $f->departamento_id]);
        $dias = [];
        for ($d = CarbonImmutable::parse($desde); $d->lte(CarbonImmutable::parse($hasta)); $d = $d->addDay()) {
            $fecha = $d->toDateString();
            $h = $this->horarios->para($e->id, $fecha);
            $descanso = $h ? $h['horario']->esDescanso($fecha) : $d->isWeekend();
            $area = $this->horarios->contexto($e->id, $fecha)['departamento_id'];
            $festivo = $festivos->contains(fn ($f) => $f[0] === $fecha && ($f[1] === null || (int) $f[1] === $area));
            if (! $descanso && ! $festivo) {
                $dias[] = $fecha;
            }
        }

        return $dias;
    }

    private function tipo(string $clave): TipoIncidencia
    {
        $tipo = isset(self::TIPOS[$clave]) ? TipoIncidencia::with('codigoAsistencia')->where('clave', $clave)->first() : null;
        if (! $tipo || ! $tipo->codigoAsistencia) {
            throw new DomainException('Falta el tipo «'.(self::TIPOS[$clave] ?? $clave).'» o su letra en el catálogo: hay que correr CatalogosSeeder (ver el reporte).');
        }

        return $tipo;
    }

    /** Dos permisos o periodos vivos de la misma persona no se enciman (los por horas sí, en horas distintas del mismo día). */
    private function revisarQueNoSeEncime(Empleado $e, string $desde, string $hasta, ?string $horaInicio, ?string $horaFin): void
    {
        $q = Incidencia::vigentes()->with('tipo')->where('empleado_id', $e->id)->entre($desde, $hasta);
        $diaCompleto = (clone $q)->diaCompleto()->orderBy('fecha_inicio')->first();
        if ($diaCompleto) {
            throw new DomainException("Se encima con {$diaCompleto->tipo?->nombre} ({$diaCompleto->cuando()}) de esa persona.");
        }
        $porHoras = (clone $q)->porHoras()->when($horaInicio !== null, fn ($w) => $w->where('hora_inicio', '<', $horaFin)->where('hora_fin', '>', $horaInicio))
            ->orderBy('fecha_inicio')->first();
        if ($porHoras) {
            throw new DomainException($horaInicio !== null
                ? "Ya hay un permiso de {$porHoras->horas()} ese día para esa persona; se enciman."
                : "Se encima con un permiso por horas del {$porHoras->cuando()} de esa persona.");
        }
    }

    /** Pone la letra en cada día. @return array{0:int, 1:array<string,string>} */
    private function ponerDias(User $u, Incidencia $p, Empleado $e, CodigoAsistencia $codigo, array $fechas, bool $porHoras, string $motivo): array
    {
        $esRh = $u->tienePermiso('asistencia.todas_las_areas');
        $puestos = 0;
        $omitidos = [];
        foreach ($fechas as $fecha) {
            $actual = AsistenciaDiaria::with('codigo')->where('empleado_id', $e->id)->where('fecha', $fecha)->first();
            $departamento = $actual?->departamento_id ?? $e->departamentoEn($fecha);
            $porque = match (true) {
                $actual?->estatus_validacion === 'cerrado' => 'el día está cerrado',
                $actual?->estatus_validacion === 'validado' => 'ya estaba validado con «'.$actual->codigo?->clave.'» (si corresponde, cámbialo desde el día, con motivo)',
                $actual?->fuente === 'rh' && ! $esRh => 'lo registró RH',
                $departamento === null => 'ese día no tiene área',
                ! $u->puedeAtenderDepartamento($departamento, true) => 'ese día es de un área que no atiendes',
                default => null,
            };
            if ($porque !== null) {
                $omitidos[$fecha] = $porque;

                continue;
            }
            try {
                $res = $this->registro->guardar($e, $fecha, [
                    'codigo' => $codigo->clave, 'fuente' => $esRh ? 'rh' : 'area', 'departamento_id' => $departamento,
                    'hora_llegada' => $porHoras ? $actual?->hora_llegada : null, 'hora_salida' => $porHoras ? $actual?->hora_salida : null,
                    'minutos_retardo' => 0, 'observaciones' => $this->nota($p),
                    'datos_origen' => ['incidencia_id' => $p->id, 'antes' => $actual ? $this->foto($actual) : null],
                ], $u, $motivo);
            } catch (DomainException) {
                $omitidos[$fecha] = 'el día está cerrado para esa área';

                continue;
            }
            if ($res['resultado'] === 'rechazado_rh') {
                $omitidos[$fecha] = 'lo registró RH';

                continue;
            }
            $puestos++;
        }

        return [$puestos, $omitidos];
    }

    /**
     * Los días que puso este permiso (y nadie corrigió después): les pone $nuevo, o les regresa lo que tenían (si no tenían
     * nada, se quitan). @return array{0:int, 1:array<string,string>}
     */
    private function deshacerDias(User $u, Incidencia $p, string $motivo, ?CodigoAsistencia $nuevo): array
    {
        $esRh = $u->tienePermiso('asistencia.todas_las_areas');
        $empleado = $p->empleado()->firstOrFail();
        $registros = AsistenciaDiaria::where('empleado_id', $p->empleado_id)
            ->whereBetween('fecha', [$p->fecha_inicio->toDateString(), $p->fecha_fin->toDateString()])
            ->whereRaw("datos_origen->>'incidencia_id' = ?", [(string) $p->id])->orderBy('fecha')->get();
        $hechos = 0;
        $omitidos = [];
        foreach ($registros as $r) {
            $fecha = $r->fecha->format('Y-m-d');
            if ($r->fuente === 'rh' && ! $esRh) {
                $omitidos[$fecha] = 'lo cambió RH';

                continue;
            }
            $antes = $r->datos_origen['antes'] ?? null;
            try {
                if ($nuevo !== null) {
                    $conHoras = $nuevo->admiteHoras();
                    $this->registro->guardar($empleado, $fecha, [
                        'codigo' => $nuevo->clave, 'fuente' => $esRh ? 'rh' : 'area', 'departamento_id' => $r->departamento_id,
                        'hora_llegada' => $conHoras ? $r->hora_llegada : null, 'hora_salida' => $conHoras ? $r->hora_salida : null,
                        'minutos_retardo' => 0, 'observaciones' => $this->nota($p), 'datos_origen' => $r->datos_origen,
                    ], $u, $motivo);
                } elseif ($antes !== null) {
                    $this->registro->guardar($empleado, $fecha, [
                        'codigo' => $antes['codigo'], 'fuente' => $esRh ? 'rh' : 'area', 'departamento_id' => $antes['departamento_id'] ?? $r->departamento_id,
                        'hora_llegada' => $antes['hora_llegada'] ?? null, 'hora_salida' => $antes['hora_salida'] ?? null,
                        'minutos_retardo' => (int) ($antes['minutos_retardo'] ?? 0), 'es_automatico' => (bool) ($antes['es_automatico'] ?? false),
                        'observaciones' => $antes['observaciones'] ?? null, 'datos_origen' => $antes['datos_origen'] ?? null,
                    ], $u, $motivo);
                } else {
                    $this->registro->quitar($r, $u, $motivo);
                }
                $hechos++;
            } catch (DomainException $ex) {
                $omitidos[$fecha] = $ex->getMessage();
            }
        }

        return [$hechos, $omitidos];
    }

    /** Lo que tenía el día antes de que el permiso le pusiera su letra. */
    private function foto(AsistenciaDiaria $r): array
    {
        return [
            'codigo' => $r->codigo?->clave, 'fuente' => $r->fuente, 'departamento_id' => $r->departamento_id,
            'hora_llegada' => $r->hora_llegada, 'hora_salida' => $r->hora_salida, 'minutos_retardo' => (int) $r->minutos_retardo,
            'es_automatico' => (bool) $r->es_automatico, 'observaciones' => $r->observaciones, 'datos_origen' => $r->datos_origen,
        ];
    }

    /** Observaciones del día: «Vacaciones · folio X». */
    private function nota(Incidencia $p): string
    {
        $tipo = self::TIPOS[$p->tipo?->clave] ?? $p->tipo?->nombre ?? 'Permiso';

        return $tipo.($p->folio ? ' · folio '.$p->folio : '');
    }

    private function resumen(Incidencia $p): array
    {
        return ['empleado_id' => $p->empleado_id, 'tipo' => $p->tipo?->clave, 'desde' => $p->fecha_inicio->toDateString(),
            'hasta' => $p->fecha_fin->toDateString(), 'horas' => $p->esPorHoras() ? $p->horas() : null];
    }
}
