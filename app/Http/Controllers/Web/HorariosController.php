<?php

namespace App\Http\Controllers\Web;

use App\Domains\Asistencia\Models\Horario;
use App\Domains\Asistencia\Services\ResolutorHorario;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Organizacion\Models\Puesto;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\TipoNomina;
use App\Domains\Seguridad\Services\Bitacora;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
 * 2026-12-18 (A7): la capa «tipo» es el tipo de nómina (tipo_nomina_id) y la persona se escribe por su matrícula.
 */
class HorariosController
{
    public function __construct(private Bitacora $bitacora) {}

    public function index(Request $r, ResolutorHorario $resolutor): View
    {
        $d = $r->validate(['ver' => 'nullable|in:vigentes,todos', 'buscar' => 'nullable|string|max:100', 'fecha' => 'nullable|date_format:Y-m-d']);
        $ver = $d['ver'] ?? 'vigentes';
        $hoy = now()->toDateString();
        $horarios = Horario::with(['departamento', 'tipoNomina', 'puesto', 'empleado'])
            ->when($ver === 'vigentes', fn ($q) => $q->where(fn ($w) => $w->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $hoy)))
            ->orderByDesc('vigente_desde')->get()
            ->sortBy(fn (Horario $h) => array_search($h->capa(), ResolutorHorario::ORDEN, true).'|'.$h->aQuien())->values();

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
            'consulta' => ['buscar' => $buscar, 'fecha' => $fecha, 'persona' => $persona, 'cadena' => $cadena],
        ]);
    }

    public function create(): View
    {
        return view('asistencia.horario-formulario', $this->catalogos() + ['horario' => new Horario([
            'entrada' => '09:00', 'salida' => '16:00', 'descanso' => 'S,D', 'tolerancia_min' => 10, 'limite_falta_min' => 30,
            'tolerancia_salida_min' => 0, 'vigente_desde' => now()->toDateString(),
        ])]);
    }

    public function store(Request $r): RedirectResponse
    {
        $datos = $this->validar($r);
        $h = Horario::create($datos);
        $this->bitacora->registrar('asistencia.horario_creado', 'horario', $h->id, ['capa' => $h->capa()] + $this->foto($h));

        return redirect()->route('asistencia.horarios')->with('estado', "Listo: horario «{$h->nombre}» guardado para {$h->load(['departamento', 'tipoNomina', 'puesto', 'empleado'])->aQuien()}.");
    }

    public function edit(Horario $horario): View
    {
        return view('asistencia.horario-formulario', $this->catalogos() + ['horario' => $horario->load('empleado')]);
    }

    public function update(Request $r, Horario $horario): RedirectResponse
    {
        $antes = $this->foto($horario);
        $horario->update($this->validar($r, $horario));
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
        $antes = $horario->vigente_hasta?->toDateString();
        $horario->update(['vigente_hasta' => $d['hasta']]);
        $this->bitacora->registrar('asistencia.horario_terminado', 'horario', $horario->id, ['vigente_hasta_antes' => $antes, 'vigente_hasta' => $d['hasta']]);

        return redirect()->route('asistencia.horarios')->with('estado', "Listo: «{$horario->nombre}» aplica hasta el ".date('d/m/Y', strtotime($d['hasta'])).'.');
    }

    /** Valida el formulario y regresa las columnas, con vacío lo que no es de la capa elegida. */
    private function validar(Request $r, ?Horario $actual = null): array
    {
        $d = $r->validate([
            'capa' => 'required|in:'.implode(',', ResolutorHorario::ORDEN),
            'departamento_id' => 'nullable|required_if:capa,area,area_tipo|integer|exists:departamentos,id,nivel,area',
            'tipo_nomina_id' => 'nullable|required_if:capa,tipo,area_tipo|integer|exists:tipos_nomina,id',
            'puesto_id' => 'nullable|required_if:capa,puesto|integer|exists:puestos,id',
            'matricula' => 'nullable|required_if:capa,persona|string|max:30',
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
        $empleadoId = null;
        if ($capa === 'persona') {
            $empleadoId = Empleado::where('matricula', trim($d['matricula']))->value('id');
            if (! $empleadoId) {
                throw ValidationException::withMessages(['matricula' => 'No existe la matrícula '.trim($d['matricula']).'.']);
            }
        }
        $columnas = [
            'empleado_id' => $empleadoId,
            'puesto_id' => $capa === 'puesto' ? (int) $d['puesto_id'] : null,
            'departamento_id' => in_array($capa, ['area', 'area_tipo'], true) ? (int) $d['departamento_id'] : null,
            'tipo_nomina_id' => in_array($capa, ['tipo', 'area_tipo'], true) ? (int) $d['tipo_nomina_id'] : null,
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
        ];

        // Misma selección y fechas encimadas: se avisa cuál estorba.
        $choca = Horario::query()
            ->when($actual, fn ($q) => $q->whereKeyNot($actual->id))
            ->where(fn ($q) => $this->igual($q, 'empleado_id', $columnas['empleado_id']))
            ->where(fn ($q) => $this->igual($q, 'puesto_id', $columnas['puesto_id']))
            ->where(fn ($q) => $this->igual($q, 'departamento_id', $columnas['departamento_id']))
            ->where(fn ($q) => $this->igual($q, 'tipo_nomina_id', $columnas['tipo_nomina_id']))
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $columnas['vigente_desde']))
            ->when($columnas['vigente_hasta'], fn ($q, $hasta) => $q->where('vigente_desde', '<=', $hasta))
            ->orderBy('vigente_desde')->first();
        if ($choca) {
            throw ValidationException::withMessages(['vigente_desde' => "Ya hay un horario para esa misma selección en esas fechas: «{$choca->nombre}», desde el "
                .$choca->vigente_desde->format('d/m/Y').($choca->vigente_hasta ? ' hasta el '.$choca->vigente_hasta->format('d/m/Y') : ', sin fecha de fin')
                .'. Termínalo antes (botón «Terminar») o elige otras fechas.']);
        }

        return $columnas;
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
