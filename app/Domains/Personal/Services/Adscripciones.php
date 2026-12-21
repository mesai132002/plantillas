<?php

namespace App\Domains\Personal\Services;

use App\Domains\Personal\Models\Adscripcion;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * El ÚNICO lugar para «área, puesto y tipo de nómina de una persona en una fecha» (2026-12-18, A7). Antes cada pantalla lo sacaba
 * por su cuenta de nombramientos → plazas (ResolutorHorario, CuadriculaAsistencia, CalendarioPersona, PlantillaAsistencia, el
 * importador, Empleado::departamentoEn y los permisos de A6); ahora todos preguntan aquí, y la fuente es la tabla adscripciones
 * (lo que dice la plantilla de RH). El nombramiento sigue siendo de Nómina (plaza y sueldo).
 *
 * Consultas (solo leen):
 *   contexto($id, $fecha)          ['departamento_id', 'puesto_id', 'tipo_nomina_id'] (null si ese día no tiene adscripción)
 *   areaEn($id, $fecha)            el área
 *   precargar($ids) / historia($id) para pantallas con muchas personas (una consulta)
 *   nombresDeArea($ids, $desde, $hasta)  el nombre del área de cada persona en el rango (la más reciente)
 *   existeEn('empleados.id', $areas, $desde, $hasta[, $tipoNomina])  para whereExists: tiene adscripción en esas áreas (null =
 *                                  cualquiera) en el rango (y de ese tipo de nómina)
 * Escribir:
 *   cambiar($empleado, $datos, $desde, $fuente, $usuario)  cierra la abierta el día anterior y abre la nueva (con bitácora)
 */
class Adscripciones
{
    /** @var array<int, list<object>> empleado_id => sus adscripciones, de la más reciente a la más vieja */
    private array $historias = [];

    public function precargar(array $empleadoIds): void
    {
        $faltan = array_values(array_diff(array_unique(array_map('intval', $empleadoIds)), array_keys($this->historias)));
        if ($faltan === []) {
            return;
        }
        foreach ($faltan as $id) {
            $this->historias[$id] = [];
        }
        DB::table('adscripciones')->whereIn('empleado_id', $faltan)->orderByDesc('fecha_inicio')->orderByDesc('id')
            ->get(['empleado_id', 'departamento_id', 'puesto_id', 'tipo_nomina_id', 'tipo_trabajador_id', 'fecha_inicio', 'fecha_fin'])
            ->each(function ($a) {
                $this->historias[(int) $a->empleado_id][] = $a;
            });
    }

    /** @return list<object> */
    public function historia(int $empleadoId): array
    {
        $this->precargar([$empleadoId]);

        return $this->historias[$empleadoId];
    }

    /** @return array{departamento_id:?int, puesto_id:?int, tipo_nomina_id:?int} */
    public function contexto(int $empleadoId, string $fecha): array
    {
        foreach ($this->historia($empleadoId) as $a) {
            if (substr((string) $a->fecha_inicio, 0, 10) <= $fecha && ($a->fecha_fin === null || substr((string) $a->fecha_fin, 0, 10) >= $fecha)) {
                return ['departamento_id' => (int) $a->departamento_id, 'puesto_id' => $a->puesto_id !== null ? (int) $a->puesto_id : null,
                    'tipo_nomina_id' => $a->tipo_nomina_id !== null ? (int) $a->tipo_nomina_id : null];
            }
        }

        return ['departamento_id' => null, 'puesto_id' => null, 'tipo_nomina_id' => null];
    }

    public function areaEn(int $empleadoId, string $fecha): ?int
    {
        return $this->contexto($empleadoId, $fecha)['departamento_id'];
    }

    /**
     * Nombre del área de cada persona en el rango (la adscripción más reciente que lo toca).
     *
     * @return array<int, string>  empleado_id => nombre del área
     */
    public function nombresDeArea(array $empleadoIds, string $desde, string $hasta): array
    {
        if ($empleadoIds === []) {
            return [];
        }

        return DB::table('adscripciones as a')->join('departamentos as d', 'd.id', '=', 'a.departamento_id')
            ->whereIn('a.empleado_id', $empleadoIds)
            ->where('a.fecha_inicio', '<=', $hasta)->where(fn ($x) => $x->whereNull('a.fecha_fin')->orWhere('a.fecha_fin', '>=', $desde))
            ->orderBy('a.fecha_inicio')->orderBy('a.id')->get(['a.empleado_id', 'd.nombre'])
            ->mapWithKeys(fn ($r) => [(int) $r->empleado_id => $r->nombre])->all();
    }

    /**
     * Para whereExists: la persona de la columna $columna tuvo adscripción en esas áreas (null = cualquiera) en algún día del rango.
     * $desde o $hasta pueden ser columnas de la consulta de afuera si se pasan como ['columna' => 'incidencias.fecha_inicio'].
     */
    public static function existeEn(string $columna, ?array $areas, string|array $desde, string|array $hasta, ?int $tipoNomina = null): Closure
    {
        return function ($q) use ($columna, $areas, $desde, $hasta, $tipoNomina) {
            $q->selectRaw('1')->from('adscripciones as ads')->whereColumn('ads.empleado_id', $columna);
            is_array($hasta) ? $q->whereColumn('ads.fecha_inicio', '<=', $hasta['columna']) : $q->where('ads.fecha_inicio', '<=', $hasta);
            $q->where(fn ($x) => is_array($desde)
                ? $x->whereNull('ads.fecha_fin')->orWhereColumn('ads.fecha_fin', '>=', $desde['columna'])
                : $x->whereNull('ads.fecha_fin')->orWhere('ads.fecha_fin', '>=', $desde));
            if ($areas !== null) {
                $q->whereIn('ads.departamento_id', $areas);
            }
            if ($tipoNomina !== null) {   // 2026-12-18 (A7b): filtro «Tipo de nómina» de /asistencia
                $q->where('ads.tipo_nomina_id', $tipoNomina);
            }
        };
    }

    /**
     * Cambia la adscripción desde una fecha: la abierta termina el día anterior y empieza la nueva. Si la abierta empezó ese mismo
     * día, se corrige en su lugar. Datos: departamento_id (obligatorio), puesto_id, tipo_nomina_id, tipo_trabajador_id,
     * asistencia_aplicada, caso_especial, observaciones_admin, lote_plantilla_id.
     */
    public function cambiar(Empleado $e, array $datos, string $desde, string $fuente, ?User $usuario = null): Adscripcion
    {
        if (empty($datos['departamento_id'])) {
            throw new DomainException('Falta el área de la adscripción.');
        }
        $permitidos = array_flip(['departamento_id', 'puesto_id', 'tipo_nomina_id', 'tipo_trabajador_id', 'asistencia_aplicada',
            'caso_especial', 'observaciones_admin', 'lote_plantilla_id']);
        $datos = array_intersect_key($datos, $permitidos);

        $a = DB::transaction(function () use ($e, $datos, $desde, $fuente, $usuario) {
            $abierta = Adscripcion::where('empleado_id', $e->id)->whereNull('fecha_fin')->lockForUpdate()->first();
            if ($abierta && $abierta->fecha_inicio->toDateString() > $desde) {
                throw new DomainException("La adscripción abierta de {$e->matricula} empieza el ".$abierta->fecha_inicio->format('d/m/Y')
                    .': no se puede cambiar desde antes.');
            }
            if ($abierta && $abierta->fecha_inicio->toDateString() === $desde) {
                $abierta->update($datos + ['fuente' => $fuente]);

                return $abierta;
            }
            $abierta?->update(['fecha_fin' => CarbonImmutable::parse($desde)->subDay()->toDateString()]);

            return Adscripcion::create($datos + ['empleado_id' => $e->id, 'fecha_inicio' => $desde, 'fuente' => $fuente,
                'registrado_por' => $usuario?->id]);
        });
        unset($this->historias[$e->id]);
        app(Bitacora::class)->registrar('personal.adscripcion', 'empleado', $e->id, ['adscripcion_id' => $a->id, 'desde' => $desde,
            'fuente' => $fuente] + array_intersect_key($datos, array_flip(['departamento_id', 'puesto_id', 'tipo_nomina_id'])));

        return $a;
    }
}
