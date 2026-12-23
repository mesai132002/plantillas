<?php

namespace App\Http\Controllers\Web;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Asistencia\Services\CalendarioPersona;
use App\Domains\Asistencia\Services\CierreDiario;
use App\Domains\Asistencia\Services\CuadriculaAsistencia;
use App\Domains\Asistencia\Services\JornadaAsistencia;
use App\Domains\Asistencia\Services\PendientesAsistencia;
use App\Domains\Asistencia\Services\RegistroAsistencia;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\TipoNomina;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pantalla de asistencia (2026-12-14 A3a consulta; 2026-12-15 A3b captura y validación).
 *
 *   GET    /asistencia                              asistencia               asistencia.ver       cuadrícula del periodo
 *          ?periodo= ?area= ?tipo= (tipo de nómina, 2026-12-18) ?buscar= ?dia= (día en foco) ?pagina=
 *   POST   /asistencia/validar-dia                  asistencia.validar-dia   asistencia.validar   «Validar los N del día»
 *   GET    /asistencia/persona/{empleado}           asistencia.persona       asistencia.ver       mes de una persona + día elegido
 *          ?mes=AAAA-MM ?dia=AAAA-MM-DD
 *   PUT    /asistencia/persona/{empleado}/dia       asistencia.dia.guardar   asistencia.capturar  poner o corregir el código del día
 *          (2026-12-16, A3f: + hora de salida; las horas van con los códigos que cuentan como asistencia —A, C, R—; en «R» sin
 *          minutos, se calculan con su horario)
 *   POST   /asistencia/persona/{empleado}/validar   asistencia.dia.validar   asistencia.validar   validar ese día
 *   DELETE /asistencia/persona/{empleado}/dia       asistencia.dia.quitar    asistencia.capturar  quitar el registro (con motivo)
 *   POST   /asistencia/cerrar-dia                   asistencia.cerrar-dia    asistencia.cerrar    cerrar el día de un área (A3c)
 *   POST   /asistencia/reabrir-dia                  asistencia.reabrir-dia   asistencia.reabrir   reabrirlo, con motivo (A3c)
 *   Importar desde un archivo (A3d, 2026-12-16): /asistencia/importar… → Web\ImportacionAsistenciaController.
 *   Horarios (A3f, 2026-12-16): /asistencia/horarios… → Web\HorariosController. Permisos y periodos (A6, 2026-12-17; antes
 *   permisos por horas): /asistencia/permisos… → Web\PermisosController. «Lo que falta» arriba: PendientesAsistencia.
 *
 * Todo lo que escribe pasa por RegistroAsistencia (historial con lo de antes, motivo, RH gana, día cerrado).
 * Comentario de Ivan (2026-12-15): lo que NO se puede (otra área, día de RH, día cerrado) regresa a la pantalla con un aviso del
 * mismo diseño, no con una página 403 entera. Los 403 que quedan (sin el permiso de la ruta) usan resources/views/errors/403.
 */
class AsistenciaController
{
    // 2026-12-17: los servicios con memoria (CuadriculaAsistencia, CalendarioPersona y CierreDiario guardan horarios y permisos
    // ya leídos, vía JornadaAsistencia) se piden en cada método y no en el constructor. Laravel conserva la instancia del
    // controlador entre peticiones del mismo proceso (las pruebas, o un servidor que no reinicie por petición); en el constructor
    // esa memoria se quedaba de una petición a la otra y un permiso recién registrado no aparecía en el día.

    public function index(Request $r, CuadriculaAsistencia $cuadricula, CierreDiario $cierres, PendientesAsistencia $pendientes): View|RedirectResponse
    {
        $d = $r->validate([
            'periodo' => 'nullable|integer|min:1',
            'area' => 'nullable|integer|min:1',
            'tipo' => 'nullable|integer|exists:tipos_nomina,id',
            'buscar' => 'nullable|string|max:100',
            'dia' => 'nullable|date_format:Y-m-d',
        ]);
        $u = $r->user();
        $areaId = isset($d['area']) ? (int) $d['area'] : null;
        if ($areaId !== null && ! $u->puedeAtenderDepartamento($areaId)) {
            return redirect()->route('asistencia', array_filter(['periodo' => $d['periodo'] ?? null]))
                ->with('aviso', 'Esa área no está entre tus áreas autorizadas; te mostramos las tuyas.');
        }
        $buscar = trim((string) ($d['buscar'] ?? ''));
        $periodo = $cuadricula->periodo(isset($d['periodo']) ? (int) $d['periodo'] : null);
        $tipo = isset($d['tipo']) ? (int) $d['tipo'] : null;
        $datos = $cuadricula->consultar($u, $periodo, $areaId, $buscar !== '' ? $buscar : null, $d['dia'] ?? null, $tipo);
        $filtro = ['periodo' => $periodo['id'], 'area' => $areaId, 'tipo' => $tipo, 'buscar' => $buscar, 'dia' => $datos['foco']['fecha']];
        // 2026-12-18 (A7b): el selector de área agrupado por Dirección (optgroup) y el de tipo de nómina.
        $areas = $cuadricula->areasParaFiltro($u);

        // Para «← Volver a la cuadrícula» desde la página de una persona (una dirección nuestra, nunca una que llegue de fuera).
        $r->session()->put('asistencia.volver', $r->fullUrl());

        return view('asistencia.index', $datos + [
            'periodos' => $cuadricula->periodos(),
            'areas' => $areas,
            'areasAgrupadas' => $cuadricula->areasAgrupadas($u),
            'tiposNomina' => TipoNomina::where('activo', true)->orderBy('nombre')->pluck('nombre', 'id'),
            'todasLasAreas' => $u->tienePermiso('asistencia.todas_las_areas'),
            'puedeValidar' => $u->tienePermiso('asistencia.validar'),
            'letrero' => $this->letrero($u->tienePermiso('asistencia.todas_las_areas'), $areaId ? $areas->firstWhere('id', $areaId)?->nombre : null,
                $tipo ? TipoNomina::whereKey($tipo)->value('nombre') : null, $buscar),
            'cierres' => $datos['sin_areas'] ? [] : $cierres->estado($u, $datos['foco']['fecha'], $areaId),
            'pendientes' => $datos['sin_areas'] ? [] : $pendientes->para($u, $periodo, $areaId),   // «Lo que falta» (A6, 2026-12-17)
            'filtro' => $filtro,
        ]);
    }

    /** A quién enseña la tabla (2026-12-23): «Todas las personas», «ADMINISTRACIÓN · Confianza», «TESORERÍA · “garcía”»… */
    private function letrero(bool $todas, ?string $area, ?string $tipo, string $buscar): string
    {
        $partes = array_filter([$area, $tipo, $buscar !== '' ? "“{$buscar}”" : null]);

        return $partes ? implode(' · ', $partes) : ($todas ? 'Todas las personas' : 'Todo tu personal');
    }

    /** «Validar los N del día»: todo lo «por validar» de ese día que esta cuenta puede validar, dentro del filtro. Todo o nada. */
    public function validarDia(Request $r, RegistroAsistencia $servicio, CuadriculaAsistencia $cuadricula): RedirectResponse
    {
        $d = $r->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'periodo' => 'nullable|integer|min:1',
            'area' => 'nullable|integer|min:1',
            'tipo' => 'nullable|integer|exists:tipos_nomina,id',
            'buscar' => 'nullable|string|max:100',
        ]);
        $u = $r->user();
        $areaId = isset($d['area']) ? (int) $d['area'] : null;
        $volver = redirect()->route('asistencia', array_filter(['periodo' => $d['periodo'] ?? null, 'area' => $areaId, 'tipo' => $d['tipo'] ?? null,
            'buscar' => $d['buscar'] ?? null, 'dia' => $d['fecha']]));
        if ($areaId !== null && ! $u->puedeAtenderDepartamento($areaId, true)) {
            return $volver->with('aviso', 'No puedes validar en esa área.');
        }

        $registros = $cuadricula->porValidarDelDia($u, $d['fecha'], $areaId, filled($d['buscar'] ?? null) ? trim($d['buscar']) : null,
            isset($d['tipo']) ? (int) $d['tipo'] : null);
        if ($registros->isEmpty()) {
            return $volver->with('aviso', 'Ese día no tiene registros por validar que tú puedas validar.');
        }
        try {
            DB::transaction(fn () => $registros->each(fn (AsistenciaDiaria $a) => $servicio->validar($a, $u)));
        } catch (DomainException $e) {
            return $volver->withErrors(['asistencia' => $e->getMessage().' No se validó ninguno.']);
        }

        return $volver->with('estado', sprintf('Listo: %d %s del %s %s. Desde ahora cuentan para la nómina.', $registros->count(),
            $registros->count() === 1 ? 'registro validado' : 'registros validados', ...$this->diaCorto($d['fecha'])));
    }

    /** Cerrar el día de un área (A3c). Las reglas y los avisos vienen de CierreDiario. */
    public function cerrarDia(Request $r, CierreDiario $cierres): RedirectResponse
    {
        $d = $this->validarCierre($r);
        $volver = $this->volverAlFoco($d);
        try {
            $cierre = $cierres->cerrar($r->user(), (int) $d['departamento_id'], $d['fecha']);
        } catch (DomainException $e) {
            return $volver->with('aviso', $e->getMessage());
        }

        return $volver->with('estado', sprintf('Listo: día del %s %s cerrado para el área (%d registros). Ya no se puede cambiar sin reabrirlo.',
            ...[...$this->diaCorto($d['fecha']), $cierre->registros]));
    }

    /** Reabrir el día de un área, con motivo (A3c). */
    public function reabrirDia(Request $r, CierreDiario $cierres): RedirectResponse
    {
        $d = $this->validarCierre($r, ['motivo_reabrir' => 'required|string|min:5|max:500'],
            ['motivo_reabrir.required' => 'Para reabrir un día escribe el motivo.', 'motivo_reabrir.min' => 'El motivo debe tener al menos 5 caracteres.']);
        $volver = $this->volverAlFoco($d);
        try {
            $cierres->reabrir($r->user(), (int) $d['departamento_id'], $d['fecha'], $d['motivo_reabrir']);
        } catch (DomainException $e) {
            return $volver->with('aviso', $e->getMessage());
        }

        return $volver->with('estado', 'Listo: día reabierto. Sus registros siguen validados; si alguien cambia uno, queda por validar otra vez.');
    }

    private function validarCierre(Request $r, array $mas = [], array $mensajes = []): array
    {
        return $r->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'departamento_id' => 'required|integer|exists:departamentos,id',
            'periodo' => 'nullable|integer|min:1',
            'area' => 'nullable|integer|min:1',
            'tipo' => 'nullable|integer|min:1',
            'buscar' => 'nullable|string|max:100',
        ] + $mas, $mensajes, ['motivo_reabrir' => 'motivo']);
    }

    private function volverAlFoco(array $d): RedirectResponse
    {
        return redirect()->route('asistencia', array_filter(['periodo' => $d['periodo'] ?? null, 'area' => $d['area'] ?? null,
            'tipo' => $d['tipo'] ?? null, 'buscar' => $d['buscar'] ?? null, 'dia' => $d['fecha']]));
    }

    public function persona(Request $r, Empleado $empleado, CalendarioPersona $calendario): View|RedirectResponse
    {
        $d = $r->validate(['mes' => 'nullable|date_format:Y-m', 'dia' => 'nullable|date_format:Y-m-d']);
        $u = $r->user();
        if (! $calendario->puedeVer($u, $empleado)) {
            return redirect()->route('asistencia')->with('aviso', 'Esa persona no está en tus áreas.');
        }
        $mes = $d['mes'] ?? (isset($d['dia']) ? substr($d['dia'], 0, 7) : now()->format('Y-m'));

        return view('asistencia.persona', $calendario->mes($u, $empleado, $mes, $d['dia'] ?? null) + [
            'empleado' => $empleado,
            'volver' => $r->session()->get('asistencia.volver', route('asistencia')),
        ]);
    }

    public function guardar(Request $r, Empleado $empleado, RegistroAsistencia $servicio, JornadaAsistencia $jornada): RedirectResponse
    {
        $d = $r->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'codigo' => 'required|string|exists:codigos_asistencia,clave',
            'hora_llegada' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'hora_salida' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'minutos_retardo' => 'nullable|integer|min:0|max:1440',
            'observaciones' => 'nullable|string|max:500',
            'motivo' => 'nullable|string|max:500',
        ], [], ['codigo' => 'código', 'hora_llegada' => 'hora de llegada', 'hora_salida' => 'hora de salida', 'minutos_retardo' => 'minutos de retardo']);
        [$volver, $dia] = $this->volverAlDia($r, $empleado, $d['fecha']);
        if ($dia['motivo_no']) {
            return $volver->with('aviso', $dia['motivo_no']);
        }
        $u = $r->user();
        $actual = AsistenciaDiaria::where('empleado_id', $empleado->id)->where('fecha', $d['fecha'])->with('codigo')->first();
        // Las horas solo van con los códigos que cuentan como asistencia (A, C, R) y con el Permiso por horas «PEH» (2026-12-17, A6; 2026-12-18 PEH: permiso
        // por horas); los minutos, solo con «R».
        $conHoras = (bool) CodigoAsistencia::where('clave', $d['codigo'])->first()?->admiteHoras();
        $esRetardo = $d['codigo'] === 'R';
        $llegada = $conHoras ? ($d['hora_llegada'] ?? null) : null;
        $minutos = $esRetardo && filled($d['minutos_retardo'] ?? null) ? (int) $d['minutos_retardo'] : 0;
        if ($esRetardo && ! filled($d['minutos_retardo'] ?? null) && $llegada) {
            $minutos = $jornada->minutosRetardo($empleado->id, $d['fecha'], $llegada) ?? 0;   // con su horario
        }
        $nuevo = ['codigo' => $d['codigo'], 'hora_llegada' => $llegada, 'hora_salida' => $conHoras ? ($d['hora_salida'] ?? null) : null,
            'minutos_retardo' => $minutos, 'observaciones' => filled($d['observaciones'] ?? null) ? trim($d['observaciones']) : null];
        $hora = fn ($h) => filled($h) ? substr((string) $h, 0, 5) : null;
        if ($actual && $actual->codigo?->clave === $nuevo['codigo'] && (int) $actual->minutos_retardo === $nuevo['minutos_retardo']
            && $hora($actual->hora_llegada) === $hora($nuevo['hora_llegada']) && $hora($actual->hora_salida) === $hora($nuevo['hora_salida'])
            && $actual->observaciones === $nuevo['observaciones']) {
            return $volver->with('aviso', 'No hubo cambios: el día ya tenía esos datos.');
        }

        try {
            $res = $servicio->guardar($empleado, $d['fecha'], $nuevo + [
                'fuente' => $u->tienePermiso('asistencia.todas_las_areas') ? 'rh' : 'area',
                'departamento_id' => $actual?->departamento_id ?? $empleado->departamentoEn($d['fecha']),
            ], $u, filled($d['motivo'] ?? null) ? trim($d['motivo']) : null);
        } catch (DomainException $e) {
            return $volver->withInput()->withErrors(['motivo' => $e->getMessage()]);
        }

        return match ($res['resultado']) {
            'rechazado_rh' => $volver->with('aviso', 'RH ya registró ese día: tu cambio no se aplicó y quedó en el historial como choque.'),
            'creado' => $volver->with('estado', "Listo: se registró «{$d['codigo']}». Queda por validar."),
            default => $volver->with('estado', "Listo: el día quedó en «{$d['codigo']}». Queda por validar otra vez."),
        };
    }

    public function validar(Request $r, Empleado $empleado, RegistroAsistencia $servicio): RedirectResponse
    {
        $d = $r->validate(['fecha' => 'required|date_format:Y-m-d']);
        [$volver, $dia] = $this->volverAlDia($r, $empleado, $d['fecha']);
        if (! $dia['puede_validar']) {
            return $volver->with('aviso', $dia['motivo_no'] ?? 'No hay nada por validar ese día.');
        }
        try {
            $servicio->validar(AsistenciaDiaria::where('empleado_id', $empleado->id)->where('fecha', $d['fecha'])->firstOrFail(), $r->user());
        } catch (DomainException $e) {
            return $volver->withErrors(['asistencia' => $e->getMessage()]);
        }

        return $volver->with('estado', 'Listo: día validado. Desde ahora cuenta para la nómina.');
    }

    public function quitar(Request $r, Empleado $empleado, RegistroAsistencia $servicio): RedirectResponse
    {
        $d = $r->validate(['fecha' => 'required|date_format:Y-m-d', 'motivo_quitar' => 'required|string|min:5|max:500'],
            ['motivo_quitar.required' => 'Para quitar un registro escribe el motivo.'], ['motivo_quitar' => 'motivo']);
        [$volver, $dia] = $this->volverAlDia($r, $empleado, $d['fecha']);
        if ($dia['motivo_no']) {
            return $volver->with('aviso', $dia['motivo_no']);
        }
        $registro = AsistenciaDiaria::where('empleado_id', $empleado->id)->where('fecha', $d['fecha'])->first();
        if (! $registro) {
            return $volver->with('aviso', 'Ese día no tiene registro.');
        }
        try {
            $servicio->quitar($registro, $r->user(), trim($d['motivo_quitar']));
        } catch (DomainException $e) {
            return $volver->withErrors(['motivo_quitar' => $e->getMessage()]);
        }

        return $volver->with('estado', 'Listo: se quitó el registro. Lo que tenía quedó completo en el historial.');
    }

    /** Regreso a la página de la persona en ese día, y lo que esta cuenta puede hacer ahí (mismas reglas que la pantalla). */
    private function volverAlDia(Request $r, Empleado $empleado, string $fecha): array
    {
        $calendario = app(CalendarioPersona::class);   // nuevo en cada petición (ver arriba de la clase)
        $datos = $calendario->mes($r->user(), $empleado, substr($fecha, 0, 7), $fecha);
        $volver = redirect()->to(route('asistencia.persona', ['empleado' => $empleado->id, 'mes' => substr($fecha, 0, 7), 'dia' => $fecha]).'#dia');
        if (! $calendario->puedeVer($r->user(), $empleado)) {
            $datos['dia']['motivo_no'] ??= 'Esa persona no está en tus áreas.';
            $datos['dia']['puede_validar'] = false;
        }

        return [$volver, $datos['dia']];
    }

    private function diaCorto(string $fecha): array
    {
        $f = \Carbon\CarbonImmutable::parse($fecha);

        return [$f->day, CuadriculaAsistencia::MESES[$f->month - 1]];
    }
}
