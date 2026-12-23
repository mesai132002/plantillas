<?php

namespace App\Http\Controllers\Web;

use App\Domains\Asistencia\Models\Horario;
use App\Domains\Asistencia\Services\CuadriculaAsistencia;
use App\Domains\Asistencia\Services\PermisosEnGrupo;
use App\Domains\Asistencia\Services\ResolutorHorario;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Puesto;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Personal\Services\Adscripciones;
use App\Domains\Seguridad\Services\Bitacora;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Horarios por capas, para RH (2026-12-16, A3f; Ivan: «RH debe tener su panel con distintos criterios para validar horarios de
 * entrada y de salida para distintos tipos de usuarios»). Permiso asistencia.horarios (RH y superadmin).
 *
 *   GET  /asistencia/horarios                       asistencia.horarios             lista + «¿Qué horario le toca a…?»
 *        ?ver=vigentes|todos  ?buscar=matrícula o nombre  ?fecha=AAAA-MM-DD
 *   GET  /asistencia/horarios/nuevo                 asistencia.horarios.nuevo
 *   POST /asistencia/horarios                       asistencia.horarios.guardar
 *   GET  /asistencia/horarios/{horario}/editar      asistencia.horarios.editar
 *   PUT  /asistencia/horarios/{horario}             asistencia.horarios.actualizar
 *   POST /asistencia/horarios/{horario}/terminar    asistencia.horarios.terminar    pone «vigente hasta» (no se borra nada)
 *
 * A quién aplica (capa) y cuál gana: App\Domains\Asistencia\Services\ResolutorHorario. Dos horarios de la MISMA selección no se
 * pueden encimar en fechas (se avisa cuál estorba). Cada alta, cambio o término queda en la bitácora con lo de antes y lo de después.
 * 2026-12-23 (Alejandro): el mismo horario a VARIAS áreas (departamentos[]) o a VARIAS personas (matriculas: una lista) de una vez: uno por
 * cada una, todos o ninguno; «reemplazar» termina el día anterior el que ya tenían. La lista se filtra (?capa= ?area= ?tipo= ?de=) y va
 * por páginas; el área o el tipo también encuentran los horarios propios de su gente de hoy.
 * 2026-12-18 (A7): la capa «tipo» es el tipo de nómina (tipo_nomina_id) y la persona se escribe por su matrícula.
 */
class HorariosController
{
    public function __construct(private Bitacora $bitacora) {}

    /** Personas (o áreas) que se aceptan de una vez. */
    private const MAX_VARIAS = 1000;

    public function index(Request $r, ResolutorHorario $resolutor, CuadriculaAsistencia $cuadricula): View
    {
        $d = $r->validate(['capa' => 'nullable|in:'.implode(',', ResolutorHorario::ORDEN), 'area' => 'nullable|integer|min:1', 'tipo' => 'nullable|integer|min:1',
            'de' => 'nullable|string|max:100', 'ver' => 'nullable|in:vigentes,todos', 'buscar' => 'nullable|string|max:100', 'fecha' => 'nullable|date_format:Y-m-d']);
        $ver = $d['ver'] ?? 'vigentes';
        $hoy = now()->toDateString();
        $area = isset($d['area']) ? (int) $d['area'] : null;
        $tipo = isset($d['tipo']) ? (int) $d['tipo'] : null;
        $de = trim((string) ($d['de'] ?? ''));
        $horarios = Horario::with(['departamento', 'tipoNomina', 'puesto', 'empleado'])
            ->when($ver === 'vigentes', fn ($q) => $q->where(fn ($w) => $w->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $hoy)))
            ->when($d['capa'] ?? null, fn ($q, $capa) => $q->deCapa($capa))
            ->when($area || $tipo, fn ($q) => $q->where(fn ($w) => $w
                ->where(fn ($x) => $x->when($area, fn ($y) => $y->where('horarios.departamento_id', $area))->when($tipo, fn ($y) => $y->where('horarios.tipo_nomina_id', $tipo)))
                ->orWhereExists(Adscripciones::existeEn('horarios.empleado_id', $area ? [$area] : null, $hoy, $hoy, $tipo))))
            ->when($de !== '', fn ($q) => $q->where(fn ($w) => $w->where('horarios.nombre', 'ilike', "%{$de}%")
                ->orWhereHas('empleado', fn ($e) => $e->buscar($de))->orWhereHas('departamento', fn ($x) => $x->where('nombre', 'ilike', "%{$de}%"))
                ->orWhereHas('puesto', fn ($x) => $x->where('nombre', 'ilike', "%{$de}%"))))
            ->orderByRaw(Horario::ORDEN_SQL)
            ->orderBy(Departamento::withTrashed()->select('nombre')->whereColumn('departamentos.id', 'horarios.departamento_id'))
            ->orderBy(Empleado::withTrashed()->select('matricula')->whereColumn('empleados.id', 'horarios.empleado_id'))
            ->orderByDesc('vigente_desde')->orderBy('horarios.id')
            ->paginate(50, ['*'], 'pagina')->withQueryString();

        // «¿Qué horario le toca a…?»
        $fecha = $d['fecha'] ?? $hoy;
        $buscar = trim((string) ($d['buscar'] ?? ''));
        $persona = null;
        $cadena = [];
        if ($buscar !== '') {
            $persona = Empleado::where('matricula', $buscar)->first() ?? Empleado::buscar($buscar)->orderBy('matricula')->first();
            $cadena = $persona ? $resolutor->cadena($persona->id, $fecha) : [];
        }

        return view('asistencia.horarios', [
            'horarios' => $horarios, 'ver' => $ver, 'hoy' => $hoy,
            'filtro' => ['capa' => $d['capa'] ?? null, 'area' => $area, 'tipo' => $tipo, 'de' => $de],
            'areas' => $cuadricula->areasAgrupadas($r->user()), 'tipos' => TipoNomina::where('activo', true)->orderBy('nombre')->pluck('nombre', 'id'),
            'consulta' => ['buscar' => $buscar, 'fecha' => $fecha, 'persona' => $persona, 'cadena' => $cadena],
        ]);
    }

    /** ?area= y ?tipo= (del filtro de la lista) llegan ya elegidos. */
    public function create(Request $r): View
    {
        $d = $r->validate(['area' => 'nullable|integer|exists:departamentos,id,nivel,area', 'tipo' => 'nullable|integer|exists:tipos_nomina,id']);

        return view('asistencia.horario-formulario', $this->catalogos() + ['horario' => new Horario([
            'departamento_id' => $d['area'] ?? null, 'tipo_nomina_id' => $d['tipo'] ?? null,
            'entrada' => '09:00', 'salida' => '16:00', 'descanso' => 'S,D', 'tolerancia_min' => 10, 'limite_falta_min' => 30,
            'tolerancia_salida_min' => 0, 'vigente_desde' => now()->toDateString(),
        ])]);
    }

    public function store(Request $r): RedirectResponse
    {
        [$columnas, $selecciones] = $this->validar($r);
        $reemplazados = 0;
        DB::transaction(function () use ($r, $columnas, $selecciones, &$reemplazados, &$h) {
            $chocan = [];
            foreach ($selecciones as $quien => $seleccion) {
                $datos = $seleccion + $columnas;
                $viejos = $this->chocan($datos)->get();
                if ($viejos->isNotEmpty() && $r->boolean('reemplazar') && $viejos->count() === 1 && $this->sePuedeTerminar($viejos[0], $datos)) {
                    $this->ponerFin($viejos[0], CarbonImmutable::parse($datos['vigente_desde'])->subDay()->toDateString());
                    $reemplazados++;
                } elseif ($viejos->isNotEmpty()) {
                    $chocan[$quien] = $viejos[0];

                    continue;
                }
                $h = Horario::create($datos);
                $this->bitacora->registrar('asistencia.horario_creado', 'horario', $h->id, ['capa' => $h->capa()] + $this->foto($h));
            }
            if ($chocan !== []) {   // todos o ninguno
                throw ValidationException::withMessages(['vigente_desde' => $this->porQueChocan($chocan, count($selecciones))]);
            }
        });
        $n = count($selecciones);
        $para = $n === 1 ? $h->load(['departamento', 'tipoNomina', 'puesto', 'empleado'])->aQuien()
            : $n.' '.($h->empleado_id ? 'personas' : 'áreas');

        return redirect()->route('asistencia.horarios')->with('estado', "Listo: horario «{$h->nombre}» guardado para {$para}."
            .($reemplazados ? ' Se '.($reemplazados === 1 ? 'terminó 1 horario anterior.' : "terminaron {$reemplazados} horarios anteriores.") : ''));
    }

    public function edit(Horario $horario): View
    {
        return view('asistencia.horario-formulario', $this->catalogos() + ['horario' => $horario->load('empleado')]);
    }

    public function update(Request $r, Horario $horario): RedirectResponse
    {
        $antes = $this->foto($horario);
        [$columnas, $selecciones] = $this->validar($r, $horario);
        $datos = reset($selecciones) + $columnas;
        if ($choca = $this->chocan($datos, $horario)->first()) {
            throw ValidationException::withMessages(['vigente_desde' => $this->porQueChocan([$choca], 1)]);
        }
        $horario->update($datos);
        $despues = $this->foto($horario->fresh());
        $cambios = array_keys(array_diff_assoc(array_map('strval', $despues), array_map('strval', $antes)));
        if ($cambios === []) {
            return redirect()->route('asistencia.horarios')->with('aviso', 'No hubo cambios.');
        }
        $this->bitacora->registrar('asistencia.horario_cambiado', 'horario', $horario->id,
            ['antes' => array_intersect_key($antes, array_flip($cambios)), 'despues' => array_intersect_key($despues, array_flip($cambios))]);

        return redirect()->route('asistencia.horarios')->with('estado', "Listo: horario «{$horario->nombre}» actualizado.");
    }

    public function terminar(Request $r, Horario $horario): RedirectResponse
    {
        $d = $r->validate(['hasta' => 'required|date_format:Y-m-d|after_or_equal:'.$horario->vigente_desde->toDateString()],
            ['hasta.after_or_equal' => 'El último día no puede ser antes de que empezara el horario.'], ['hasta' => 'último día']);
        $this->ponerFin($horario, $d['hasta']);

        return redirect()->route('asistencia.horarios')->with('estado', "Listo: «{$horario->nombre}» aplica hasta el ".date('d/m/Y', strtotime($d['hasta'])).'.');
    }

    private function ponerFin(Horario $h, string $hasta): void
    {
        $antes = $h->vigente_hasta?->toDateString();
        $h->update(['vigente_hasta' => $hasta]);
        $this->bitacora->registrar('asistencia.horario_terminado', 'horario', $h->id, ['vigente_hasta_antes' => $antes, 'vigente_hasta' => $hasta]);
    }

    /** «Reemplazar»: solo si el viejo empezó antes y no sigue después de que termine el nuevo (quedaría un hueco). */
    private function sePuedeTerminar(Horario $viejo, array $nuevo): bool
    {
        return $viejo->vigente_desde->toDateString() < $nuevo['vigente_desde']
            && ($nuevo['vigente_hasta'] === null || ($viejo->vigente_hasta && $viejo->vigente_hasta->toDateString() <= $nuevo['vigente_hasta']));
    }

    /**
     * Valida el formulario.
     *
     * @return array{0:array, 1:array<string, array>}  las columnas comunes, y a quién: «quién es» => sus columnas (vacío lo que no es
     *                                                  de la capa elegida). Al editar o en general, tipo y puesto, siempre uno.
     */
    private function validar(Request $r, ?Horario $actual = null): array
    {
        $d = $r->validate([
            'capa' => 'required|in:'.implode(',', ResolutorHorario::ORDEN),
            'departamento_id' => 'nullable|integer|exists:departamentos,id,nivel,area',
            'departamentos' => 'nullable|array|max:'.self::MAX_VARIAS,
            'departamentos.*' => 'integer|exists:departamentos,id,nivel,area',
            'tipo_nomina_id' => 'nullable|required_if:capa,tipo,area_tipo|integer|exists:tipos_nomina,id',
            'puesto_id' => 'nullable|required_if:capa,puesto|integer|exists:puestos,id',
            'matricula' => 'nullable|string|max:30',
            'matriculas' => 'nullable|string|max:20000',
            'nombre' => 'required|string|max:80',
            'entrada' => 'required|date_format:H:i',
            'salida' => 'required|date_format:H:i|different:entrada',
            'descanso' => 'nullable|array',
            'descanso.*' => 'in:L,M,X,J,V,S,D',
            'tolerancia_min' => 'required|integer|min:0|max:120',
            'limite_falta_min' => 'required|integer|min:0|max:720|gte:tolerancia_min',
            'tolerancia_salida_min' => 'required|integer|min:0|max:120',
            'vigente_desde' => 'required|date_format:Y-m-d',
            'vigente_hasta' => 'nullable|date_format:Y-m-d|after_or_equal:vigente_desde',
            'fundamento' => 'nullable|string|max:200',
        ], [
            'required_if' => 'Elige :attribute.',
            'salida.different' => 'La salida no puede ser a la misma hora que la entrada.',
            'limite_falta_min.gte' => 'El límite para falta debe ser mayor o igual que la tolerancia de entrada.',
            'vigente_hasta.after_or_equal' => 'El último día no puede ser antes del primero.',
        ], [
            'departamento_id' => 'el área', 'tipo_nomina_id' => 'el tipo de nómina', 'puesto_id' => 'el puesto',
            'matricula' => 'la matrícula', 'tolerancia_min' => 'tolerancia de entrada', 'limite_falta_min' => 'límite para falta',
            'tolerancia_salida_min' => 'tolerancia de salida', 'vigente_desde' => 'primer día', 'vigente_hasta' => 'último día',
        ]);

        $capa = $d['capa'];
        $nadie = ['empleado_id' => null, 'puesto_id' => null, 'departamento_id' => null, 'tipo_nomina_id' => null];
        $selecciones = match ($capa) {
            'persona' => array_map(fn ($id) => ['empleado_id' => $id] + $nadie, $this->personas($d, $actual !== null)),
            'puesto' => ['' => ['puesto_id' => (int) $d['puesto_id']] + $nadie],
            'area', 'area_tipo' => array_map(fn ($id) => ['departamento_id' => $id,
                'tipo_nomina_id' => $capa === 'area_tipo' ? (int) $d['tipo_nomina_id'] : null] + $nadie, $this->areas($d, $actual !== null)),
            'tipo' => ['' => ['tipo_nomina_id' => (int) $d['tipo_nomina_id']] + $nadie],
            default => ['' => $nadie],
        };

        return [[
            'nombre' => trim($d['nombre']),
            'entrada' => $d['entrada'],
            'salida' => $d['salida'],
            'descanso' => implode(',', array_values(array_intersect(array_keys(Horario::DIAS), $d['descanso'] ?? []))),
            'tolerancia_min' => (int) $d['tolerancia_min'],
            'limite_falta_min' => (int) $d['limite_falta_min'],
            'tolerancia_salida_min' => (int) $d['tolerancia_salida_min'],
            'vigente_desde' => $d['vigente_desde'],
            'vigente_hasta' => $d['vigente_hasta'] ?? null,
            'fundamento' => filled($d['fundamento'] ?? null) ? trim($d['fundamento']) : null,
        ], $selecciones];
    }

    /** @return array<string, int>  matrícula => id. De la lista (alta) o la única (al editar). */
    private function personas(array $d, bool $una): array
    {
        $campo = $una || filled($d['matricula'] ?? null) ? 'matricula' : 'matriculas';
        $matriculas = $campo === 'matricula' ? array_filter([trim((string) ($d['matricula'] ?? ''))], filled(...)) : PermisosEnGrupo::separar((string) ($d['matriculas'] ?? ''));
        $ids = Empleado::whereIn('matricula', $matriculas)->pluck('id', 'matricula')->all();
        $noEstan = array_diff($matriculas, array_map('strval', array_keys($ids)));   // PHP vuelve número una llave como «12345»
        $error = match (true) {
            $matriculas === [] => $una ? 'Elige la matrícula.' : 'Escribe o pega al menos una matrícula.',
            count($matriculas) > self::MAX_VARIAS => 'Son más de '.number_format(self::MAX_VARIAS).' matrículas: hazlo en partes, o pon el horario al área o al tipo de nómina.',
            count($noEstan) === 1 => 'No existe la matrícula '.reset($noEstan).'.',
            $noEstan !== [] => 'No existen estas matrículas: '.implode(', ', array_slice($noEstan, 0, 20)).(count($noEstan) > 20 ? '…' : '').'.',
            default => null,
        };

        return $error === null ? $ids : throw ValidationException::withMessages([$campo => $error]);
    }

    /** @return array<string, int>  nombre => id. Las marcadas (alta) o la única (al editar). */
    private function areas(array $d, bool $una): array
    {
        $ids = ! $una && ! empty($d['departamentos']) ? $d['departamentos'] : array_filter([$d['departamento_id'] ?? null]);
        if ($ids === []) {
            throw ValidationException::withMessages(['departamento_id' => 'Elige el área.']);
        }

        // Hay áreas con el mismo nombre en direcciones distintas: la repetida lleva su clave, para que ninguna se pierda.
        $areas = [];
        foreach (Departamento::whereIn('id', $ids)->orderBy('nombre')->orderBy('id')->get(['id', 'nombre', 'clave']) as $x) {
            $areas[isset($areas[$x->nombre]) ? "{$x->nombre} ({$x->clave}, {$x->id})" : $x->nombre] = $x->id;
        }

        return $areas;
    }

    /** @param  array<string, Horario>  $chocan  a quién => el horario que estorba */
    private function porQueChocan(array $chocan, int $total): string
    {
        if ($total > 1) {
            return (count($chocan) === 1 ? 'Ya tiene' : 'Ya tienen').' un horario en esas fechas: '.implode(', ', array_slice(array_keys($chocan), 0, 20))
                .(count($chocan) > 20 ? '… ('.count($chocan).')' : '').'. No se guardó ninguno. Quítalas de la selección o marca «Reemplazar el que ya tengan» (sirve si el anterior empezó antes que este).';
        }
        $choca = reset($chocan);

        return "Ya hay un horario para esa misma selección en esas fechas: «{$choca->nombre}», desde el "
            .$choca->vigente_desde->format('d/m/Y').($choca->vigente_hasta ? ' hasta el '.$choca->vigente_hasta->format('d/m/Y') : ', sin fecha de fin')
            .'. Termínalo antes (botón «Terminar» o, si el nuevo empieza después, «Reemplazar») o elige otras fechas.';
    }

    /** Los de la misma selección con fechas encimadas. */
    private function chocan(array $columnas, ?Horario $actual = null): Builder
    {
        return Horario::query()
            ->when($actual, fn ($q) => $q->whereKeyNot($actual->id))
            ->where(fn ($q) => $this->igual($q, 'empleado_id', $columnas['empleado_id']))
            ->where(fn ($q) => $this->igual($q, 'puesto_id', $columnas['puesto_id']))
            ->where(fn ($q) => $this->igual($q, 'departamento_id', $columnas['departamento_id']))
            ->where(fn ($q) => $this->igual($q, 'tipo_nomina_id', $columnas['tipo_nomina_id']))
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $columnas['vigente_desde']))
            ->when($columnas['vigente_hasta'], fn ($q, $hasta) => $q->where('vigente_desde', '<=', $hasta))
            ->orderBy('vigente_desde');
    }

    private function igual($q, string $columna, ?int $valor)
    {
        return $valor === null ? $q->whereNull($columna) : $q->where($columna, $valor);
    }

    /** Lo que se guarda en la bitácora (solo ids y horas, sin datos personales). */
    private function foto(Horario $h): array
    {
        return [
            'nombre' => $h->nombre, 'empleado_id' => $h->empleado_id, 'puesto_id' => $h->puesto_id, 'departamento_id' => $h->departamento_id,
            'tipo_nomina_id' => $h->tipo_nomina_id, 'entrada' => substr((string) $h->entrada, 0, 5), 'salida' => substr((string) $h->salida, 0, 5),
            'descanso' => $h->descanso, 'tolerancia_min' => $h->tolerancia_min, 'limite_falta_min' => $h->limite_falta_min,
            'tolerancia_salida_min' => $h->tolerancia_salida_min, 'vigente_desde' => $h->vigente_desde?->toDateString(),
            'vigente_hasta' => $h->vigente_hasta?->toDateString(), 'fundamento' => $h->fundamento,
        ];
    }

    private function catalogos(): array
    {
        return [
            'areas' => Departamento::areas()->orderBy('nombre')->pluck('nombre', 'id'),
            'tipos' => TipoNomina::where('activo', true)->orderBy('nombre')->pluck('nombre', 'id'),
            'puestos' => Puesto::where('activo', true)->orderBy('nombre')->pluck('nombre', 'id'),
        ];
    }
}
