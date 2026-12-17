<?php

namespace App\Http\Controllers\Web;

use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Models\TipoIncidencia;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Permisos por horas (2026-12-16, A3f; Ivan: «lo registra el área, lo autoriza RH»). Un permiso cubre llegar tarde o salir antes
 * en UN día (hora de inicio y fin). Solo cuenta para la jornada cuando está AUTORIZADO; no cambia el código del día.
 *
 *   GET    /asistencia/permisos                         asistencia.permisos            lista por estado + registrar
 *          ?ver=por_autorizar|autorizados|rechazados   ?empleado= ?fecha= (llegan del panel del día para llenar el formulario)
 *   POST   /asistencia/permisos                         asistencia.permisos.guardar    asistencia.capturar, en sus áreas (RH: todas)
 *   POST   /asistencia/permisos/{permiso}/autorizar     asistencia.permisos.autorizar  asistencia.permisos_autorizar
 *   POST   /asistencia/permisos/{permiso}/rechazar      asistencia.permisos.rechazar   asistencia.permisos_autorizar, con motivo
 *   DELETE /asistencia/permisos/{permiso}               asistencia.permisos.cancelar   quien lo registró (o RH), si sigue por autorizar
 *
 * Quién ve qué: RH (asistencia.todas_las_areas) todos; el jefe, los de las personas adscritas a sus áreas ese día y los que él
 * registró. Todo queda en la bitácora. Se guarda en «incidencias» (tipo PERMISO_HORAS, con hora_inicio y hora_fin).
 */
class PermisosHorasController
{
    public function __construct(private Bitacora $bitacora) {}

    public function index(Request $r): View
    {
        $u = $r->user();
        abort_unless($u->tienePermiso('asistencia.capturar') || $u->tienePermiso('asistencia.permisos_autorizar'), 403, 'Permiso insuficiente.');
        $d = $r->validate(['ver' => 'nullable|in:por_autorizar,autorizados,rechazados', 'empleado' => 'nullable|integer', 'fecha' => 'nullable|date_format:Y-m-d']);
        $ver = $d['ver'] ?? 'por_autorizar';

        $base = $this->visibles($u);
        $conteo = [
            'por_autorizar' => (clone $base)->whereNull('autorizado_por')->whereNull('rechazado_por')->count(),
            'autorizados' => (clone $base)->whereNotNull('autorizado_por')->count(),
            'rechazados' => (clone $base)->whereNotNull('rechazado_por')->count(),
        ];
        $permisos = (clone $base)->with('empleado')
            ->when($ver === 'por_autorizar', fn ($q) => $q->whereNull('autorizado_por')->whereNull('rechazado_por')->orderBy('fecha_inicio')->orderBy('hora_inicio'))
            ->when($ver === 'autorizados', fn ($q) => $q->whereNotNull('autorizado_por')->orderByDesc('fecha_inicio'))
            ->when($ver === 'rechazados', fn ($q) => $q->whereNotNull('rechazado_por')->orderByDesc('fecha_inicio'))
            ->paginate(30, ['*'], 'pagina')->withQueryString();
        $usuarios = DB::table('usuarios')->whereIn('id', collect($permisos->items())->flatMap(fn ($p) => [$p->registrado_por, $p->autorizado_por, $p->rechazado_por])->filter()->unique())
            ->pluck('nombre', 'id');
        $persona = isset($d['empleado']) ? Empleado::find($d['empleado']) : null;

        return view('asistencia.permisos', [
            'permisos' => $permisos, 'conteo' => $conteo, 'ver' => $ver, 'usuarios' => $usuarios,
            'puedeRegistrar' => $u->tienePermiso('asistencia.capturar'),
            'puedeAutorizar' => $u->tienePermiso('asistencia.permisos_autorizar'),
            'esRh' => $u->tienePermiso('asistencia.todas_las_areas'),
            'previo' => ['numero_empleado' => $persona?->numero_empleado, 'fecha' => $d['fecha'] ?? now()->toDateString(), 'empleado' => $persona],
        ]);
    }

    public function store(Request $r): RedirectResponse
    {
        $u = $r->user();
        $d = $r->validate([
            'numero_empleado' => 'required|string|max:30',
            'fecha' => 'required|date_format:Y-m-d',
            'hora_inicio' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'hora_fin' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/', 'after:hora_inicio'],
            'folio' => 'nullable|string|max:40',
            'motivo' => 'required|string|min:5|max:500',
            'volver' => 'nullable|in:dia',
        ], ['hora_fin.after' => 'La hora de fin debe ser después de la de inicio.', 'motivo.required' => 'Escribe el motivo del permiso.'],
            ['numero_empleado' => 'número de empleado', 'hora_inicio' => 'desde', 'hora_fin' => 'hasta']);
        $atras = redirect()->route('asistencia.permisos')->withInput();

        $empleado = Empleado::where('numero_empleado', trim($d['numero_empleado']))->first();
        if (! $empleado) {
            return $atras->withErrors(['numero_empleado' => 'No existe el número de empleado '.trim($d['numero_empleado']).'.']);
        }
        if (! $u->puedeAtenderDepartamento($empleado->departamentoEn($d['fecha']), true)) {
            return $atras->with('aviso', 'Esa persona no está, ese día, en un área donde puedas capturar.');
        }
        $tipo = TipoIncidencia::where('clave', 'PERMISO_HORAS')->value('id');
        if (! $tipo) {
            return $atras->with('aviso', 'Falta el tipo «Permiso por horas» en el catálogo: hay que correr CatalogosSeeder (ver el reporte).');
        }
        $encima = Incidencia::porHoras()->where('empleado_id', $empleado->id)->where('fecha_inicio', $d['fecha'])->whereNull('rechazado_por')
            ->where('hora_inicio', '<', $d['hora_fin'])->where('hora_fin', '>', $d['hora_inicio'])->first();
        if ($encima) {
            return $atras->with('aviso', "Ya hay un permiso de {$encima->horas()} ese día para esa persona; se enciman.");
        }

        $p = Incidencia::create([
            'empleado_id' => $empleado->id, 'tipo_incidencia_id' => $tipo, 'fecha_inicio' => $d['fecha'], 'fecha_fin' => $d['fecha'],
            'hora_inicio' => $d['hora_inicio'], 'hora_fin' => $d['hora_fin'], 'dias' => 0,
            'folio' => filled($d['folio'] ?? null) ? trim($d['folio']) : null, 'observaciones' => trim($d['motivo']), 'registrado_por' => $u->id,
        ]);
        $this->bitacora->registrar('asistencia.permiso_registrado', 'incidencia', $p->id,
            ['empleado_id' => $empleado->id, 'fecha' => $d['fecha'], 'horas' => $p->horas(), 'folio' => $p->folio]);

        $mensaje = "Listo: permiso de {$p->horas()} registrado. Queda por autorizar por RH; mientras, no cubre la jornada.";

        return ($d['volver'] ?? null) === 'dia'
            ? redirect()->to(route('asistencia.persona', ['empleado' => $empleado->id, 'mes' => substr($d['fecha'], 0, 7), 'dia' => $d['fecha']]).'#dia')->with('estado', $mensaje)
            : redirect()->route('asistencia.permisos')->with('estado', $mensaje);
    }

    public function autorizar(Request $r, Incidencia $permiso): RedirectResponse
    {
        if ($aviso = $this->noSePuedeDecidir($r->user(), $permiso)) {
            return redirect()->route('asistencia.permisos')->with('aviso', $aviso);
        }
        $permiso->update(['autorizado_por' => $r->user()->id, 'autorizado_en' => now()]);
        $this->bitacora->registrar('asistencia.permiso_autorizado', 'incidencia', $permiso->id,
            ['empleado_id' => $permiso->empleado_id, 'fecha' => $permiso->fecha_inicio->toDateString(), 'horas' => $permiso->horas()]);

        return redirect()->route('asistencia.permisos')->with('estado', "Listo: permiso de {$permiso->horas()} del {$permiso->fecha_inicio->format('d/m/Y')} autorizado. Ya cubre la jornada de ese día.");
    }

    public function rechazar(Request $r, Incidencia $permiso): RedirectResponse
    {
        $d = $r->validate(['motivo_rechazo' => 'required|string|min:5|max:500'],
            ['motivo_rechazo.required' => 'Para rechazar un permiso escribe el motivo.'], ['motivo_rechazo' => 'motivo']);
        if ($aviso = $this->noSePuedeDecidir($r->user(), $permiso)) {
            return redirect()->route('asistencia.permisos')->with('aviso', $aviso);
        }
        $permiso->update(['rechazado_por' => $r->user()->id, 'rechazado_en' => now(), 'motivo_rechazo' => trim($d['motivo_rechazo'])]);
        $this->bitacora->registrar('asistencia.permiso_rechazado', 'incidencia', $permiso->id,
            ['empleado_id' => $permiso->empleado_id, 'fecha' => $permiso->fecha_inicio->toDateString(), 'horas' => $permiso->horas()], trim($d['motivo_rechazo']));

        return redirect()->route('asistencia.permisos')->with('estado', 'Listo: permiso rechazado. Quien lo registró ve el motivo.');
    }

    public function cancelar(Request $r, Incidencia $permiso): RedirectResponse
    {
        $u = $r->user();
        if ($permiso->hora_inicio === null || $permiso->estado() !== 'por_autorizar') {
            return redirect()->route('asistencia.permisos')->with('aviso', 'Solo se puede cancelar un permiso que sigue por autorizar.');
        }
        if ($permiso->registrado_por !== $u->id && ! $u->tienePermiso('asistencia.todas_las_areas')) {
            return redirect()->route('asistencia.permisos')->with('aviso', 'Solo quien lo registró (o RH) lo puede cancelar.');
        }
        $this->bitacora->registrar('asistencia.permiso_cancelado', 'incidencia', $permiso->id,
            ['empleado_id' => $permiso->empleado_id, 'fecha' => $permiso->fecha_inicio->toDateString(), 'horas' => $permiso->horas()]);
        $permiso->delete();

        return redirect()->route('asistencia.permisos')->with('estado', 'Listo: permiso cancelado.');
    }

    private function noSePuedeDecidir(User $u, Incidencia $p): ?string
    {
        return match (true) {
            $p->hora_inicio === null => 'Eso no es un permiso por horas.',
            $p->estado() !== 'por_autorizar' => 'Ese permiso ya fue '.($p->estado() === 'autorizado' ? 'autorizado' : 'rechazado').'.',
            ! $this->visibles($u)->whereKey($p->id)->exists() => 'Ese permiso no es de tus áreas.',
            default => null,
        };
    }

    /** Permisos por horas que esta cuenta puede ver. */
    private function visibles(User $u)
    {
        $q = Incidencia::porHoras();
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
}
