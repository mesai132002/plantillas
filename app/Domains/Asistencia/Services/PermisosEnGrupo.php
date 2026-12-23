<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\DiaFestivo;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Personal\Services\Adscripciones;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use App\Services\SubidaPorPartes;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;

/**
 * El mismo permiso o día inhábil para muchas personas (2026-12-23, Alejandro e Ivan). Pantalla: Web\PermisosController (…/grupo/…).
 *
 *   preparar   resuelve a quiénes: una lista de matrículas, o un área y/o tipo de nómina (RH sin elegir ninguno = todas). No escribe
 *              en la base: guarda lo pedido en un archivo temporal de esa cuenta (SubidaPorPartes; se borra al día siguiente).
 *   revision   lo que se enseña antes de aceptar: cuántas personas, qué días ya tienen registro y no se tocan.
 *   avanzar    registra a cada persona con PermisosAsistencia::registrar (mismas reglas, historial y bitácora que de una en una),
 *              unos segundos por petición, y anota hasta dónde llegó: si se corta, sigue ahí y nadie se repite.
 *   accion     autorizar, rechazar (o anular) o cancelar TODO el grupo, también por partes.
 *
 * Cada persona tiene SU permiso (incidencias) con datos_origen.grupo: por eso se puede cambiar o quitar a una sola («esta persona sí
 * vino ese día») desde su día, sin tocar a las demás. Un día inhábil para todas o para un área completa se anota además en
 * dias_festivos, para que los calendarios lo digan y unas vacaciones que lo crucen no lo cuenten; al anular el grupo se quita.
 */
class PermisosEnGrupo
{
    /** Cuánto trabaja una petición (la pantalla pide la siguiente; nginx corta a los 60 s). */
    private const SEGUNDOS = 8;

    /** Matrículas que se aceptan en una lista. */
    public const MAX_LISTA = 1000;

    public function __construct(private PermisosAsistencia $permisos, private CuadriculaAsistencia $cuadricula,
        private SubidaPorPartes $guardado, private Bitacora $bitacora) {}

    /**
     * @param  array{tipo:string, desde:string, hasta:string, hora_inicio:?string, hora_fin:?string, folio:?string, motivo:string,
     *               quien:string, matriculas?:?string, area?:?int, tipo_nomina?:?int}  $d  quien: lista | filtro
     * @return string  id del grupo
     */
    public function preparar(User $u, array $d): string
    {
        $esRh = $u->tienePermiso('asistencia.todas_las_areas');
        if ($d['tipo'] === 'DIA_INHABIL' && ! $esRh) {
            throw new DomainException('Los días inhábiles los pone RH.');
        }
        if (CarbonImmutable::parse($d['desde'])->diffInDays(CarbonImmutable::parse($d['hasta'])) + 1 > PermisosAsistencia::MAX_DIAS) {
            throw new DomainException('Un periodo no puede pasar de '.PermisosAsistencia::MAX_DIAS.' días: regístralo en partes.');
        }
        $captura = $this->cuadricula->areasCaptura($u);   // null = todas
        $area = $d['quien'] === 'filtro' ? ($d['area'] ?? null) : null;
        $tipoNomina = $d['quien'] === 'filtro' ? ($d['tipo_nomina'] ?? null) : null;
        if ($area !== null && ! $u->puedeAtenderDepartamento($area, true)) {
            throw new DomainException('No puedes registrar permisos en esa área.');
        }
        $enAreas = fn (Builder $q) => $q->whereExists(Adscripciones::existeEn('empleados.id', $area !== null ? [$area] : $captura,
            $d['desde'], $d['desde'], $tipoNomina));

        $noEstan = $ajenas = [];
        if ($d['quien'] === 'lista') {
            $matriculas = self::separar((string) ($d['matriculas'] ?? ''));
            if (count($matriculas) > self::MAX_LISTA) {
                throw new DomainException('Son más de '.number_format(self::MAX_LISTA).' matrículas: usa el filtro por área o tipo de nómina, o hazlo en partes.');
            }
            $existen = Empleado::whereIn('matricula', $matriculas)->pluck('matricula')->all();
            $propias = $enAreas(Empleado::whereIn('matricula', $matriculas))->orderBy('matricula')->pluck('matricula', 'id');
            $noEstan = array_values(array_diff($matriculas, $existen));
            $ajenas = array_values(array_diff($existen, $propias->all()));
            $ids = $propias->keys()->all();
            $quien = count($ids).' '.(count($ids) === 1 ? 'matrícula' : 'matrículas').' de tu lista';
        } else {
            $ids = $enAreas(Empleado::where('estatus', '!=', 'baja'))->orderBy('matricula')->pluck('id')->all();
            $quien = implode(' · ', array_filter([$area ? Departamento::whereKey($area)->value('nombre') : null,
                $tipoNomina ? TipoNomina::whereKey($tipoNomina)->value('nombre') : null])) ?: ($esRh ? 'Todas las personas' : 'Todo tu personal');
        }
        if ($ids === []) {
            throw new DomainException('No hay nadie a quien registrar: '.($d['quien'] === 'lista'
                ? 'ninguna de esas matrículas existe o está en un área donde puedas capturar.' : 'ese día no hay personas con ese filtro.'));
        }

        $this->guardado->limpiarViejas();
        $grupo = bin2hex(random_bytes(16));
        $this->guardado->guardarDatos($u, $grupo, 'grupo', [
            'tipo' => $d['tipo'], 'desde' => $d['desde'], 'hasta' => $d['hasta'], 'hora_inicio' => $d['hora_inicio'] ?? null,
            'hora_fin' => $d['hora_fin'] ?? null, 'folio' => $d['folio'] ?? null, 'motivo' => trim($d['motivo']), 'quien' => $quien,
            'area' => $area, 'en_calendario' => $d['tipo'] === 'DIA_INHABIL' && $d['quien'] === 'filtro' && $tipoNomina === null,
            'ids' => array_map('intval', $ids), 'no_estan' => $noEstan, 'ajenas' => $ajenas,
        ]);

        return $grupo;
    }

    /** Lo pedido y su avance (de esa cuenta), o null si ya se borró. */
    public function leer(User $u, string $grupo): ?array
    {
        $g = $this->guardado->datos($u, $grupo, 'grupo');

        return $g ? $g + ['avance' => $this->guardado->datos($u, $grupo, 'avance')] : null;
    }

    public function descartar(User $u, string $grupo): void
    {
        $this->guardado->borrar($u, $grupo);
    }

    /** @return array{registros:array<string,int>, encimadas:int}  días que ya tienen registro, por letra; personas con otro permiso */
    public function revision(array $g): array
    {
        return [
            'registros' => AsistenciaDiaria::join('codigos_asistencia as c', 'c.id', '=', 'asistencia_diaria.codigo_asistencia_id')
                ->whereIn('empleado_id', $g['ids'])->whereBetween('fecha', [$g['desde'], $g['hasta']])
                ->groupBy('c.clave')->orderByRaw('count(*) desc')->selectRaw('c.clave, count(*) as n')->pluck('n', 'clave')->all(),
            'encimadas' => Incidencia::vigentes()->diaCompleto()->whereIn('empleado_id', $g['ids'])->entre($g['desde'], $g['hasta'])
                ->whereHas('tipo', fn ($t) => $t->where('clave', $g['tipo'] === 'DIA_INHABIL' ? '=' : '!=', 'DIA_INHABIL'))
                ->distinct()->count('empleado_id'),
        ];
    }

    /**
     * Registra a las siguientes personas.
     *
     * @return ?array{listo:bool, capturas:int, total:int}  null = otra petición lo está haciendo
     */
    public function avanzar(User $u, string $grupo): ?array
    {
        return $this->guardado->conCandado($u, $grupo, function () use ($u, $grupo) {
            $g = $this->guardado->datos($u, $grupo, 'grupo') ?? throw new DomainException('Este registro ya no está: vuelve a hacerlo.');
            $a = $this->guardado->datos($u, $grupo, 'avance');
            if ($a === null) {
                $a = ['hechas' => 0, 'registradas' => 0, 'dias' => 0, 'sin_tocar' => 0, 'omitidas' => 0, 'ejemplos' => [],
                    'festivos' => $g['en_calendario'] ? $this->ponerEnCalendario($g) : []];
                $this->guardado->guardarDatos($u, $grupo, 'avance', $a);
                $this->bitacora->registrar('asistencia.permiso_grupo', 'grupo_permisos', $grupo, ['tipo' => $g['tipo'], 'desde' => $g['desde'],
                    'hasta' => $g['hasta'], 'area_id' => $g['area'], 'personas' => count($g['ids'])], $g['motivo']);
            }
            $hasta = microtime(true) + self::SEGUNDOS;
            $origen = array_filter(['grupo' => $grupo, 'festivos' => $a['festivos']]);
            // Si la petición anterior se cortó sin anotar, estas personas ya quedaron.
            $yaEstan = Incidencia::delGrupo($grupo)->pluck('empleado_id')->flip();
            while ($a['hechas'] < count($g['ids']) && microtime(true) < $hasta) {
                $ids = array_slice($g['ids'], $a['hechas'], 50);
                $personas = Empleado::whereIn('id', $ids)->get()->keyBy('id');
                $this->permisos->precargar($ids);
                foreach ($ids as $id) {
                    $a['hechas']++;
                    if ($yaEstan->has($id)) {
                        $a['registradas']++;

                        continue;
                    }
                    try {
                        $e = $personas[$id] ?? throw new DomainException('La persona ya no existe.');
                        $res = $this->permisos->registrar($u, $e, $g['tipo'], $g['desde'], $g['hasta'], $g['hora_inicio'], $g['hora_fin'],
                            $g['folio'], $g['motivo'], $origen);
                        $a['registradas']++;
                        $a['dias'] += $res['puestos'];
                        $a['sin_tocar'] += count($res['omitidos']);
                    } catch (DomainException $ex) {
                        $a['omitidas']++;
                        if (count($a['ejemplos']) < 200) {
                            $a['ejemplos'][] = [$personas[$id]->matricula ?? '—', $ex->getMessage()];
                        }
                    }
                }
                $this->guardado->guardarDatos($u, $grupo, 'avance', $a);
            }

            return ['listo' => $a['hechas'] >= count($g['ids']), 'capturas' => $a['hechas'], 'total' => count($g['ids'])];
        });
    }

    /**
     * Autoriza, rechaza (anula) o cancela lo que falta del grupo. Los permisos para cada acción los revisa también el controlador.
     *
     * @return ?array{listo:bool, capturas:int, total:int}  null = otra petición lo está haciendo
     */
    public function accion(User $u, string $grupo, string $accion, ?string $motivo = null): ?array
    {
        return $this->guardado->conCandado($u, $grupo, function () use ($u, $grupo, $accion, $motivo) {
            $todas = fn () => $this->permisos->visibles($u)->delGrupo($grupo);
            $faltan = fn () => match ($accion) {
                'autorizar' => $todas()->whereNull('autorizado_por')->whereNull('rechazado_por'),
                'cancelar' => $todas()->whereNull('autorizado_por')->whereNull('rechazado_por')
                    ->when(! $u->tienePermiso('asistencia.todas_las_areas'), fn ($q) => $q->where('registrado_por', $u->id)),
                'rechazar' => $todas()->vigentes(),
            };
            $festivos = $todas()->withTrashed()->first()?->datos_origen['festivos'] ?? [];
            $hasta = microtime(true) + self::SEGUNDOS;
            do {
                $lote = $faltan()->with('tipo')->orderBy('incidencias.id')->limit(50)->get();
                foreach ($lote as $p) {
                    match ($accion) {
                        'autorizar' => $this->permisos->autorizar($u, $p),
                        'cancelar' => $this->permisos->cancelar($u, $p),
                        'rechazar' => $this->permisos->rechazar($u, $p, (string) $motivo),
                    };
                }
            } while ($lote->isNotEmpty() && microtime(true) < $hasta);
            $quedan = $faltan()->count();
            if ($quedan === 0 && $accion !== 'autorizar' && $festivos) {
                DiaFestivo::whereIn('id', $festivos)->delete();
            }
            $total = $todas()->withTrashed()->count();

            return ['listo' => $quedan === 0, 'capturas' => $total - $quedan, 'total' => $total];
        });
    }

    /** «SYN-0001, SYN-0002» o una por renglón (como se copian de Excel) → lista sin repetidas. */
    public static function separar(string $texto): array
    {
        return array_values(array_unique(preg_split('/[\s,;]+/u', $texto, -1, PREG_SPLIT_NO_EMPTY)));
    }

    /** Anota el día inhábil en dias_festivos (de todas o del área). @return list<int> los que puso (los que ya estaban, no) */
    private function ponerEnCalendario(array $g): array
    {
        $ids = [];
        for ($d = CarbonImmutable::parse($g['desde']); $d->toDateString() <= $g['hasta']; $d = $d->addDay()) {
            $f = DiaFestivo::firstOrCreate(['fecha' => $d->toDateString(), 'departamento_id' => $g['area']],
                ['nombre' => mb_substr($g['motivo'], 0, 120), 'fundamento' => $g['folio']]);
            if ($f->wasRecentlyCreated) {
                $ids[] = $f->id;
            }
        }

        return $ids;
    }
}
