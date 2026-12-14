<?php

namespace App\Domains\Nomina\Services;

use App\Domains\Nomina\Models\ConceptoNomina;
use App\Domains\Nomina\Models\Nomina;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Personal\Enums\Periodicidad;
use App\Domains\Seguridad\Models\ParametroSistema;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Ciclo de una nómina (2026-12-08): crear → calcular → enviar → autorizar → cerrar. Reemplaza a PayrollEngine/PayrollController.
 *
 * - Recalcular NO borra: la versión calculada queda «reemplazada» (con sus recibos) y se calcula una versión nueva (Ivan, 2026-12-08).
 *   Una nómina enviada, autorizada o cerrada ya no se recalcula; la base lo impide también (disparadores de la migración de nómina).
 * - Asistencia: solo cuenta lo VALIDADO (faltas = códigos con «descuenta_en_nomina», retardos = «cuenta_como_retardo») y las
 *   incidencias sin goce AUTORIZADAS. Lo que el sistema marcó solo y nadie revisó no descuenta.
 * - Importes con BCMath (cadenas, nunca float). Conceptos versionados por vigencia (conceptos_nomina):
 *     fijo                     valor
 *     porcentaje_sueldo        (sueldo + compensación mensual) × valor / 100
 *     sueldo_por_dias_pagados  (sueldo + compensación mensual) × valor / 100 ÷ días base del mes × días pagados
 *   ISR, cuotas y demás van en tablas con vigencia (pendiente: fase Nómina); aquí no se escribe ninguna tasa.
 * - Separación de funciones: quien crea o calcula no autoriza (aquí y en el CHECK nominas_sod_chk).
 */
class NominaService
{
    public function __construct(private DiasPagadosCalculador $dias, private Bitacora $bitacora) {}

    public function crear(PeriodoNomina $periodo, User $usuario): Nomina
    {
        if ($periodo->estatus !== 'abierto') {
            throw new DomainException('El periodo está cerrado.');
        }
        if ($periodo->nominas()->where('estatus', '<>', 'reemplazada')->exists()) {
            throw new DomainException('Ese periodo ya tiene una nómina vigente: recalcúlala en lugar de crear otra.');
        }
        $n = Nomina::create(['periodo_nomina_id' => $periodo->id, 'version' => 1, 'estatus' => 'borrador', 'creada_por' => $usuario->id]);
        $this->bitacora->registrar('nomina.creada', 'nomina', $n->id, ['periodo_nomina_id' => $periodo->id, 'version' => 1]);

        return $n;
    }

    public function calcular(Nomina $nomina, User $usuario, ?string $motivo = null): Nomina
    {
        $periodo = $nomina->periodo;
        if ($periodo->estatus !== 'abierto') {
            throw new DomainException('El periodo está cerrado.');
        }
        if (! in_array($nomina->estatus, ['borrador', 'calculada'], true)) {
            throw new DomainException("La nómina está «{$nomina->estatus}»: ya no se recalcula.");
        }

        return DB::transaction(function () use ($nomina, $periodo, $usuario, $motivo) {
            $objetivo = $nomina;
            if ($nomina->estatus === 'calculada') {
                // Nueva versión: la anterior se conserva tal cual, marcada como reemplazada.
                $nomina->update(['estatus' => 'reemplazada']);
                $objetivo = Nomina::create([
                    'periodo_nomina_id' => $periodo->id,
                    'version' => (int) Nomina::where('periodo_nomina_id', $periodo->id)->max('version') + 1,
                    'estatus' => 'borrador', 'creada_por' => $nomina->creada_por,
                    'reemplaza_a_id' => $nomina->id, 'motivo_reemplazo' => $motivo ?? 'Recálculo',
                ]);
            }

            $totales = $this->calcularRecibos($objetivo, $periodo);
            $objetivo->update($totales + ['estatus' => 'calculada', 'calculada_por' => $usuario->id, 'calculada_en' => now()]);
            $this->bitacora->registrar('nomina.calculada', 'nomina', $objetivo->id,
                ['version' => $objetivo->version, 'reemplaza_a' => $nomina->id !== $objetivo->id ? $nomina->id : null] + $totales, $motivo);

            return $objetivo->fresh();
        });
    }

    public function enviar(Nomina $n, User $usuario): Nomina
    {
        return $this->mover($n, $usuario, 'calculada', 'enviada', 'nomina.enviada');
    }

    public function autorizar(Nomina $n, User $usuario): Nomina
    {
        if ($usuario->id === $n->creada_por || $usuario->id === $n->calculada_por) {
            throw new DomainException('Separación de funciones: quien crea o calcula la nómina no la autoriza.');
        }

        return $this->mover($n, $usuario, 'enviada', 'autorizada', 'nomina.autorizada');
    }

    public function cerrar(Nomina $n, User $usuario): Nomina
    {
        return $this->mover($n, $usuario, 'autorizada', 'cerrada', 'nomina.cerrada');
    }

    private function mover(Nomina $n, User $usuario, string $desde, string $hacia, string $accion): Nomina
    {
        if ($n->estatus !== $desde) {
            throw new DomainException("La nómina está «{$n->estatus}»; para pasar a «{$hacia}» debe estar «{$desde}».");
        }
        $campo = ['enviada' => 'enviada', 'autorizada' => 'autorizada', 'cerrada' => 'cerrada'][$hacia];
        $n->update(['estatus' => $hacia, "{$campo}_por" => $usuario->id, "{$campo}_en" => now()]);
        $this->bitacora->registrar($accion, 'nomina', $n->id, ['version' => $n->version]);

        return $n;
    }

    /** Redondeo a centavos, mitad hacia arriba (BCMath trunca si no). */
    private static function redondear(string $v): string
    {
        return bcadd($v, bccomp($v, '0', 6) >= 0 ? '0.005' : '-0.005', 2);
    }

    /** Escribe los recibos de una nómina en borrador y devuelve sus totales. */
    private function calcularRecibos(Nomina $nomina, PeriodoNomina $p): array
    {
        $inicio = $p->fecha_inicio->format('Y-m-d');
        $fin = $p->fecha_fin->format('Y-m-d');
        $diasPeriodo = Periodicidad::from($p->periodicidad)->diasPeriodo();
        $retardosPorFalta = (int) ParametroSistema::valor('asistencia.retardos_por_falta', 0);
        $diasBaseMes = (string) ParametroSistema::valor('nomina.dias_base_mes', 30);

        $conceptos = ConceptoNomina::where('activo', true)->where('vigente_desde', '<=', $fin)
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $inicio))
            ->orderBy('naturaleza', 'desc')->orderBy('clave')->get();

        // Asistencia VALIDADA del periodo, por persona (una consulta).
        $asistencia = DB::table('asistencia_diaria as a')->join('codigos_asistencia as c', 'c.id', '=', 'a.codigo_asistencia_id')
            ->whereBetween('a.fecha', [$inicio, $fin])->whereIn('a.estatus_validacion', ['validado', 'cerrado'])
            ->selectRaw('a.empleado_id, count(*) filter (where c.descuenta_en_nomina) as faltas, count(*) filter (where c.cuenta_como_retardo) as retardos')
            ->groupBy('a.empleado_id')->get()->keyBy('empleado_id');
        $sinGoce = DB::table('incidencias as i')->join('tipos_incidencia as t', 't.id', '=', 'i.tipo_incidencia_id')
            ->where('t.afecta_pago', true)->where('t.con_goce_sueldo', false)->whereNull('i.deleted_at')->whereNotNull('i.autorizado_por')
            ->whereBetween('i.fecha_inicio', [$inicio, $fin])
            ->selectRaw('i.empleado_id, sum(i.dias) as dias')->groupBy('i.empleado_id')->pluck('dias', 'empleado_id');

        $nombramientos = DB::table('nombramientos as n')
            ->join('tipos_trabajador as tt', 'tt.id', '=', 'n.tipo_trabajador_id')
            ->join('plazas as pz', 'pz.id', '=', 'n.plaza_id')
            ->whereNull('n.deleted_at')->where('n.periodicidad', $p->periodicidad)
            ->where('n.fecha_inicio', '<=', $fin)->where(fn ($q) => $q->whereNull('n.fecha_fin')->orWhere('n.fecha_fin', '>=', $inicio))
            ->select('n.*', 'tt.clave as tipo_trabajador', 'pz.clave_presupuestal', 'pz.departamento_id')
            ->orderBy('n.id')->get();

        $tp = $td = '0.00';
        foreach ($nombramientos as $n) {
            $a = $asistencia[$n->empleado_id] ?? null;
            $faltas = (int) ($a->faltas ?? 0);
            $retardos = (int) ($a->retardos ?? 0);
            $sg = (string) ($sinGoce[$n->empleado_id] ?? '0');
            $diasPagados = $this->dias->calcular($diasPeriodo, $faltas, $retardos, $sg, $retardosPorFalta);
            $baseMensual = bcadd((string) $n->sueldo_mensual, (string) $n->compensacion_mensual, 2);

            $percepciones = $deducciones = '0.00';
            $lineas = [];
            foreach ($conceptos as $c) {
                $valor = (string) $c->valor;
                $importe = match ($c->metodo_calculo) {
                    'fijo' => bcadd($valor, '0', 2),
                    'porcentaje_sueldo' => self::redondear(bcdiv(bcmul($baseMensual, $valor, 6), '100', 6)),
                    'sueldo_por_dias_pagados' => self::redondear(bcmul(bcdiv(bcmul($baseMensual, $valor, 6), bcmul('100', $diasBaseMes, 6), 10), $diasPagados, 6)),
                    default => throw new DomainException("Método de cálculo no soportado: {$c->metodo_calculo} ({$c->clave})."),
                };
                if ($c->naturaleza === 'percepcion') {
                    $percepciones = bcadd($percepciones, $importe, 2);
                } else {
                    $deducciones = bcadd($deducciones, $importe, 2);
                }
                $lineas[] = ['concepto_nomina_id' => $c->id, 'concepto_clave' => $c->clave, 'descripcion' => $c->nombre,
                    'naturaleza' => $c->naturaleza, 'base' => $c->metodo_calculo === 'fijo' ? '0' : $baseMensual,
                    'cantidad' => $c->metodo_calculo === 'sueldo_por_dias_pagados' ? $diasPagados : '1', 'importe' => $importe];
            }
            $neto = bcsub($percepciones, $deducciones, 2);
            if (bccomp($neto, '0', 2) < 0) {
                throw new DomainException("Neto negativo en el nombramiento {$n->id}: revisar conceptos.");
            }

            $reciboId = DB::table('recibos')->insertGetId([
                'nomina_id' => $nomina->id, 'empleado_id' => $n->empleado_id, 'nombramiento_id' => $n->id,
                'dias_pagados' => $diasPagados, 'faltas_validadas' => $faltas, 'retardos_validados' => $retardos,
                'total_percepciones' => $percepciones, 'total_deducciones' => $deducciones, 'neto' => $neto,
                'snapshot' => json_encode([
                    'nombramiento_id' => $n->id, 'plaza' => $n->clave_presupuestal, 'departamento_id' => $n->departamento_id,
                    'tipo_trabajador' => $n->tipo_trabajador, 'tipo_nombramiento' => $n->tipo_nombramiento,
                    'sueldo_mensual' => (string) $n->sueldo_mensual, 'compensacion_mensual' => (string) $n->compensacion_mensual,
                    'periodicidad' => $n->periodicidad, 'dias_periodo' => $diasPeriodo, 'dias_sin_goce' => $sg,
                    'retardos_por_falta' => $retardosPorFalta, 'dias_base_mes' => $diasBaseMes,
                ], JSON_UNESCAPED_UNICODE),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($lineas) {
                DB::table('recibo_lineas')->insert(array_map(fn ($l) => $l + ['recibo_id' => $reciboId, 'created_at' => now(), 'updated_at' => now()], $lineas));
            }
            $tp = bcadd($tp, $percepciones, 2);
            $td = bcadd($td, $deducciones, 2);
        }

        return ['total_empleados' => count($nombramientos), 'total_percepciones' => $tp, 'total_deducciones' => $td, 'total_neto' => bcsub($tp, $td, 2)];
    }
}
