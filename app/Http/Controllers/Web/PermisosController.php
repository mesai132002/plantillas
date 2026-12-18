<?php

namespace App\Http\Controllers\Web;

use App\Domains\Asistencia\Services\CuadriculaAsistencia;
use App\Domains\Asistencia\Services\PendientesAsistencia;
use App\Domains\Asistencia\Services\PermisosAsistencia;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Permisos y periodos (2026-12-17, A6; antes «Permisos por horas», A3f). Las reglas están en Asistencia\Services\PermisosAsistencia.
 *
 *   GET    /asistencia/permisos                        asistencia.permisos            lista por estado + registrar + «Lo que falta»
 *          ?ver=por_autorizar|autorizados|rechazados  ?empleado= ?fecha= (llegan del panel del día para llenar el formulario)
 *   POST   /asistencia/permisos                        asistencia.permisos.guardar    asistencia.capturar, en sus áreas (RH: todas)
 *   POST   /asistencia/permisos/{permiso}/autorizar    asistencia.permisos.autorizar  asistencia.permisos_autorizar
 *   POST   /asistencia/permisos/{permiso}/rechazar     asistencia.permisos.rechazar   asistencia.permisos_autorizar, con motivo;
 *                                                       también anula uno autorizado; «como_falta» deja sus días en F
 *   POST   /asistencia/permisos/{permiso}/cambiar      asistencia.permisos.cambiar    asistencia.permisos_autorizar, otro tipo + motivo
 *   DELETE /asistencia/permisos/{permiso}              asistencia.permisos.cancelar   quien lo registró (o RH), si sigue por autorizar
 *
 * El formulario manda «tipo» (PermisosAsistencia::TIPOS), «numero_empleado», «fecha_inicio» y «fecha_fin» (o «fecha», como el
 * de A3f), horas para el permiso por horas, folio y motivo. Sin «tipo» y con horas, es un permiso por horas (A3f).
 * Lo que no se puede (otra área, se encima, ya decidido) regresa con aviso ámbar; todo queda en la bitácora.
 */
class PermisosController
{
    private const HORA = 'regex:/^([01]\d|2[0-3]):[0-5]\d$/';

    // Como en AsistenciaController (2026-12-17): PermisosAsistencia guarda horarios ya leídos (ResolutorHorario), así que se pide
    // nuevo en cada petición y no en el constructor (Laravel conserva el controlador entre peticiones del mismo proceso).
    private function servicio(): PermisosAsistencia
    {
        return app(PermisosAsistencia::class);
    }

    public function index(Request $r, CuadriculaAsistencia $cuadricula, PendientesAsistencia $pendientes): View
    {
        $u = $r->user();
        abort_unless($u->tienePermiso('asistencia.capturar') || $u->tienePermiso('asistencia.permisos_autorizar'), 403, 'Permiso insuficiente.');
        $d = $r->validate(['ver' => 'nullable|in:por_autorizar,autorizados,rechazados', 'empleado' => 'nullable|integer', 'fecha' => 'nullable|date_format:Y-m-d']);
        $ver = $d['ver'] ?? 'por_autorizar';

        $base = $this->servicio()->visibles($u);
        $conteo = [
            'por_autorizar' => (clone $base)->whereNull('autorizado_por')->whereNull('rechazado_por')->count(),
            'autorizados' => (clone $base)->whereNotNull('autorizado_por')->count(),
            'rechazados' => (clone $base)->whereNotNull('rechazado_por')->count(),
        ];
        $lista = (clone $base)->with(['empleado', 'tipo'])
            ->when($ver === 'por_autorizar', fn ($q) => $q->whereNull('autorizado_por')->whereNull('rechazado_por')->orderBy('fecha_inicio')->orderBy('hora_inicio'))
            ->when($ver === 'autorizados', fn ($q) => $q->whereNotNull('autorizado_por')->orderByDesc('fecha_inicio'))
            ->when($ver === 'rechazados', fn ($q) => $q->whereNotNull('rechazado_por')->orderByDesc('fecha_inicio'))
            ->paginate(30, ['*'], 'pagina')->withQueryString();
        $usuarios = DB::table('usuarios')->whereIn('id', collect($lista->items())->flatMap(fn ($p) => [$p->registrado_por, $p->autorizado_por, $p->rechazado_por])->filter()->unique())
            ->pluck('nombre', 'id');
        $persona = isset($d['empleado']) ? Empleado::find($d['empleado']) : null;

        return view('asistencia.permisos', [
            'permisos' => $lista, 'conteo' => $conteo, 'ver' => $ver, 'usuarios' => $usuarios,
            'tipos' => PermisosAsistencia::TIPOS,
            'puedeRegistrar' => $u->tienePermiso('asistencia.capturar'),
            'puedeAutorizar' => $u->tienePermiso('asistencia.permisos_autorizar'),
            'esRh' => $u->tienePermiso('asistencia.todas_las_areas'),
            'previo' => ['numero_empleado' => $persona?->numero_empleado, 'fecha' => $d['fecha'] ?? now()->toDateString(), 'empleado' => $persona],
            'pendientes' => $pendientes->para($u, $cuadricula->periodo(null)),
        ]);
    }

    public function store(Request $r): RedirectResponse
    {
        $u = $r->user();
        $r->merge(['tipo' => $r->input('tipo') ?: ($r->filled('hora_inicio') ? 'PERMISO_HORAS' : null),
            'fecha_inicio' => $r->input('fecha_inicio') ?: $r->input('fecha')]);
        $porHoras = $r->input('tipo') === 'PERMISO_HORAS';
        $d = $r->validate([
            'tipo' => 'required|in:'.implode(',', array_keys(PermisosAsistencia::TIPOS)),
            'numero_empleado' => 'required|string|max:30',
            'fecha_inicio' => 'required|date_format:Y-m-d',
            'fecha_fin' => $porHoras ? ['exclude'] : ['required', 'date_format:Y-m-d', 'after_or_equal:fecha_inicio'],   // por horas: un solo día
            'hora_inicio' => [$porHoras ? 'required' : 'nullable', self::HORA],
            'hora_fin' => [$porHoras ? 'required' : 'nullable', self::HORA, ...($porHoras ? ['after:hora_inicio'] : [])],
            'folio' => 'nullable|string|max:40',
            'motivo' => 'required|string|min:5|max:500',
            'volver' => 'nullable|in:dia',
        ], [
            'hora_fin.after' => 'La hora de fin debe ser después de la de inicio.', 'motivo.required' => 'Escribe el motivo.',
            'fecha_fin.after_or_equal' => '«Hasta» no puede ser antes de «desde».', 'tipo.required' => 'Elige qué se registra.',
        ], ['numero_empleado' => 'número de empleado', 'fecha_inicio' => 'desde', 'fecha_fin' => 'hasta', 'hora_inicio' => 'desde la hora', 'hora_fin' => 'hasta la hora']);
        $atras = redirect()->route('asistencia.permisos')->withInput();

        $empleado = Empleado::where('numero_empleado', trim($d['numero_empleado']))->first();
        if (! $empleado) {
            return $atras->withErrors(['numero_empleado' => 'No existe el número de empleado '.trim($d['numero_empleado']).'.']);
        }
        try {
            $res = $this->servicio()->registrar($u, $empleado, $d['tipo'], $d['fecha_inicio'], $d['fecha_fin'] ?? $d['fecha_inicio'],
                $d['hora_inicio'] ?? null, $d['hora_fin'] ?? null, $d['folio'] ?? null, $d['motivo']);
        } catch (DomainException $e) {
            return $atras->with('aviso', $e->getMessage());
        }

        $p = $res['permiso'];
        $tipo = mb_strtolower(PermisosAsistencia::TIPOS[$d['tipo']]);
        $mensaje = "Listo: {$tipo} registrado ({$p->cuando()}). "
            .($p->estado() === 'autorizado' ? 'Quedó autorizado. ' : 'Queda por autorizar por RH. ')
            .$this->dias($res['puestos'], $res['omitidos'], 'quedó con su letra, por validar', 'quedaron con su letra, por validar');

        return ($d['volver'] ?? null) === 'dia'
            ? redirect()->to(route('asistencia.persona', ['empleado' => $empleado->id, 'mes' => substr($d['fecha_inicio'], 0, 7), 'dia' => $d['fecha_inicio']]).'#dia')->with('estado', $mensaje)
            : redirect()->route('asistencia.permisos')->with('estado', $mensaje);
    }

    public function autorizar(Request $r, Incidencia $permiso): RedirectResponse
    {
        if ($aviso = $this->ajeno($r, $permiso)) {
            return $aviso;
        }
        try {
            $this->servicio()->autorizar($r->user(), $permiso);
        } catch (DomainException $e) {
            return redirect()->route('asistencia.permisos')->with('aviso', $e->getMessage());
        }

        return redirect()->route('asistencia.permisos')->with('estado', "Listo: {$this->nombre($permiso)} del {$permiso->cuando()} autorizado."
            .($permiso->esPorHoras() ? ' Ya cubre la jornada de ese día.' : ''));
    }

    public function rechazar(Request $r, Incidencia $permiso): RedirectResponse
    {
        $d = $r->validate(['motivo_rechazo' => 'required|string|min:5|max:500', 'como_falta' => 'nullable|boolean'],
            ['motivo_rechazo.required' => 'Para rechazar o anular escribe el motivo.'], ['motivo_rechazo' => 'motivo']);
        if ($aviso = $this->ajeno($r, $permiso)) {
            return $aviso;
        }
        try {
            $res = $this->servicio()->rechazar($r->user(), $permiso, $d['motivo_rechazo'], (bool) ($d['como_falta'] ?? false));
        } catch (DomainException $e) {
            return redirect()->route('asistencia.permisos')->with('aviso', $e->getMessage());
        }

        return redirect()->route('asistencia.permisos')->with('estado', 'Listo: '.($res['anulado'] ? 'anulado' : 'rechazado').'. Quien lo registró ve el motivo. '
            .$this->dias($res['hechos'], $res['omitidos'], (($d['como_falta'] ?? false) ? 'quedó como Falta' : 'regresó a lo que tenía'),
                (($d['como_falta'] ?? false) ? 'quedaron como Falta' : 'regresaron a lo que tenían')));
    }

    public function cambiar(Request $r, Incidencia $permiso): RedirectResponse
    {
        $d = $r->validate(['tipo_nuevo' => 'required|in:'.implode(',', array_keys(PermisosAsistencia::TIPOS)), 'motivo_cambio' => 'required|string|min:5|max:500'],
            ['motivo_cambio.required' => 'Para cambiarlo escribe el motivo.'], ['tipo_nuevo' => 'tipo', 'motivo_cambio' => 'motivo']);
        if ($aviso = $this->ajeno($r, $permiso)) {
            return $aviso;
        }
        try {
            $res = $this->servicio()->cambiarTipo($r->user(), $permiso, $d['tipo_nuevo'], $d['motivo_cambio']);
        } catch (DomainException $e) {
            return redirect()->route('asistencia.permisos')->with('aviso', $e->getMessage());
        }

        return redirect()->route('asistencia.permisos', ['ver' => 'autorizados'])->with('estado', 'Listo: ahora es '.mb_strtolower(PermisosAsistencia::TIPOS[$d['tipo_nuevo']])
            .' y quedó autorizado. '.$this->dias($res['hechos'], $res['omitidos'], 'cambió de letra', 'cambiaron de letra'));
    }

    public function cancelar(Request $r, Incidencia $permiso): RedirectResponse
    {
        try {
            $res = $this->servicio()->cancelar($r->user(), $permiso);
        } catch (DomainException $e) {
            return redirect()->route('asistencia.permisos')->with('aviso', $e->getMessage());
        }

        return redirect()->route('asistencia.permisos')->with('estado', 'Listo: cancelado. '
            .$this->dias($res['hechos'], $res['omitidos'], 'regresó a lo que tenía', 'regresaron a lo que tenían'));
    }

    /** Aviso si el permiso no es de las áreas de esta cuenta. */
    private function ajeno(Request $r, Incidencia $p): ?RedirectResponse
    {
        return $this->servicio()->visibles($r->user())->whereKey($p->id)->exists()
            ? null : redirect()->route('asistencia.permisos')->with('aviso', 'Ese permiso no es de tus áreas.');
    }

    private function nombre(Incidencia $p): string
    {
        return mb_strtolower(PermisosAsistencia::TIPOS[$p->tipo?->clave] ?? 'permiso');
    }

    /** «3 días quedaron con su letra. 1 no se tocó: 17/12 (ya estaba validado…).» */
    private function dias(int $n, array $omitidos, string $uno, string $varios): string
    {
        $texto = $n === 0 ? '' : ($n === 1 ? "1 día {$uno}." : "{$n} días {$varios}.");
        if ($omitidos !== []) {
            $lista = collect($omitidos)->take(5)->map(fn ($porque, $fecha) => substr($fecha, 8, 2).'/'.substr($fecha, 5, 2)." ({$porque})")->implode('; ');
            $texto .= ' '.(count($omitidos) === 1 ? 'No se tocó 1 día' : 'No se tocaron '.count($omitidos).' días').': '.$lista
                .(count($omitidos) > 5 ? '…' : '').'.';
        }

        return trim($texto);
    }
}
