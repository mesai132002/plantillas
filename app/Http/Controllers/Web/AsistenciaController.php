<?php

namespace App\Http\Controllers\Web;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Services\CalendarioPersona;
use App\Domains\Asistencia\Services\CierreDiario;
use App\Domains\Asistencia\Services\CuadriculaAsistencia;
use App\Domains\Asistencia\Services\RegistroAsistencia;
use App\Domains\Personal\Models\Empleado;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Pantalla de asistencia (2026-12-14 A3a consulta; 2026-12-15 A3b captura y validación).
 *
 *   GET    /asistencia                              asistencia               asistencia.ver       cuadrícula del periodo
 *          ?periodo= ?area= ?buscar= ?dia= (día en foco) ?pagina=
 *   POST   /asistencia/validar-dia                  asistencia.validar-dia   asistencia.validar   «Validar los N del día»
 *   GET    /asistencia/persona/{empleado}           asistencia.persona       asistencia.ver       mes de una persona + día elegido
 *          ?mes=AAAA-MM ?dia=AAAA-MM-DD
 *   PUT    /asistencia/persona/{empleado}/dia       asistencia.dia.guardar   asistencia.capturar  poner o corregir el código del día
 *   POST   /asistencia/persona/{empleado}/validar   asistencia.dia.validar   asistencia.validar   validar ese día
 *   DELETE /asistencia/persona/{empleado}/dia       asistencia.dia.quitar    asistencia.capturar  quitar el registro (con motivo)
 *   POST   /asistencia/cerrar-dia                   asistencia.cerrar-dia    asistencia.cerrar    cerrar el día de un área (A3c)
 *   POST   /asistencia/reabrir-dia                  asistencia.reabrir-dia   asistencia.reabrir   reabrirlo, con motivo (A3c)
 *
 * Todo lo que escribe pasa por RegistroAsistencia (historial con lo de antes, motivo, RH gana, día cerrado).
 * Comentario de Ivan (2026-12-15): lo que NO se puede (otra área, día de RH, día cerrado) regresa a la pantalla con un aviso del
 * mismo diseño, no con una página 403 entera. Los 403 que quedan (sin el permiso de la ruta) usan resources/views/errors/403.
 */
class AsistenciaController
{
    public function __construct(private CuadriculaAsistencia $cuadricula, private CalendarioPersona $calendario, private CierreDiario $cierres) {}

    public function index(Request $r): View|RedirectResponse
    {
        $d = $r->validate([
            'periodo' => 'nullable|integer|min:1',
            'area' => 'nullable|integer|min:1',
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
        $periodo = $this->cuadricula->periodo(isset($d['periodo']) ? (int) $d['periodo'] : null);
        $datos = $this->cuadricula->consultar($u, $periodo, $areaId, $buscar !== '' ? $buscar : null, $d['dia'] ?? null);
        $filtro = ['periodo' => $periodo['id'], 'area' => $areaId, 'buscar' => $buscar, 'dia' => $datos['foco']['fecha']];

        // Para «← Volver a la cuadrícula» desde la página de una persona (una dirección nuestra, nunca una que llegue de fuera).
        $r->session()->put('asistencia.volver', $r->fullUrl());

        return view('asistencia.index', $datos + [
            'periodos' => $this->cuadricula->periodos(),
            'areas' => $this->cuadricula->areasParaFiltro($u),
            'todasLasAreas' => $u->tienePermiso('asistencia.todas_las_areas'),
            'puedeValidar' => $u->tienePermiso('asistencia.validar'),
            'cierres' => $datos['sin_areas'] ? [] : $this->cierres->estado($u, $datos['foco']['fecha'], $areaId),
            'filtro' => $filtro,
        ]);
    }

    /** «Validar los N del día»: todo lo «por validar» de ese día que esta cuenta puede validar, dentro del filtro. Todo o nada. */
    public function validarDia(Request $r, RegistroAsistencia $servicio): RedirectResponse
    {
        $d = $r->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'periodo' => 'nullable|integer|min:1',
            'area' => 'nullable|integer|min:1',
            'buscar' => 'nullable|string|max:100',
        ]);
        $u = $r->user();
        $areaId = isset($d['area']) ? (int) $d['area'] : null;
        $volver = redirect()->route('asistencia', array_filter(['periodo' => $d['periodo'] ?? null, 'area' => $areaId,
            'buscar' => $d['buscar'] ?? null, 'dia' => $d['fecha']]));
        if ($areaId !== null && ! $u->puedeAtenderDepartamento($areaId, true)) {
            return $volver->with('aviso', 'No puedes validar en esa área.');
        }

        $registros = $this->cuadricula->porValidarDelDia($u, $d['fecha'], $areaId, filled($d['buscar'] ?? null) ? trim($d['buscar']) : null);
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
    public function cerrarDia(Request $r): RedirectResponse
    {
        $d = $this->validarCierre($r);
        $volver = $this->volverAlFoco($d);
        try {
            $cierre = $this->cierres->cerrar($r->user(), (int) $d['departamento_id'], $d['fecha']);
        } catch (DomainException $e) {
            return $volver->with('aviso', $e->getMessage());
        }

        return $volver->with('estado', sprintf('Listo: día del %s %s cerrado para el área (%d registros). Ya no se puede cambiar sin reabrirlo.',
            ...[...$this->diaCorto($d['fecha']), $cierre->registros]));
    }

    /** Reabrir el día de un área, con motivo (A3c). */
    public function reabrirDia(Request $r): RedirectResponse
    {
        $d = $this->validarCierre($r, ['motivo_reabrir' => 'required|string|min:5|max:500'],
            ['motivo_reabrir.required' => 'Para reabrir un día escribe el motivo.', 'motivo_reabrir.min' => 'El motivo debe tener al menos 5 caracteres.']);
        $volver = $this->volverAlFoco($d);
        try {
            $this->cierres->reabrir($r->user(), (int) $d['departamento_id'], $d['fecha'], $d['motivo_reabrir']);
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
            'buscar' => 'nullable|string|max:100',
        ] + $mas, $mensajes, ['motivo_reabrir' => 'motivo']);
    }

    private function volverAlFoco(array $d): RedirectResponse
    {
        return redirect()->route('asistencia', array_filter(['periodo' => $d['periodo'] ?? null, 'area' => $d['area'] ?? null,
            'buscar' => $d['buscar'] ?? null, 'dia' => $d['fecha']]));
    }

    public function persona(Request $r, Empleado $empleado): View|RedirectResponse
    {
        $d = $r->validate(['mes' => 'nullable|date_format:Y-m', 'dia' => 'nullable|date_format:Y-m-d']);
        $u = $r->user();
        if (! $this->calendario->puedeVer($u, $empleado)) {
            return redirect()->route('asistencia')->with('aviso', 'Esa persona no está en tus áreas.');
        }
        $mes = $d['mes'] ?? (isset($d['dia']) ? substr($d['dia'], 0, 7) : now()->format('Y-m'));

        return view('asistencia.persona', $this->calendario->mes($u, $empleado, $mes, $d['dia'] ?? null) + [
            'empleado' => $empleado,
            'volver' => $r->session()->get('asistencia.volver', route('asistencia')),
        ]);
    }

    public function guardar(Request $r, Empleado $empleado, RegistroAsistencia $servicio): RedirectResponse
    {
        $d = $r->validate([
            'fecha' => 'required|date_format:Y-m-d',
            'codigo' => 'required|string|exists:codigos_asistencia,clave',
            'hora_llegada' => ['nullable', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'minutos_retardo' => 'nullable|integer|min:0|max:1440',
            'observaciones' => 'nullable|string|max:500',
            'motivo' => 'nullable|string|max:500',
        ], [], ['codigo' => 'código', 'hora_llegada' => 'hora de llegada', 'minutos_retardo' => 'minutos de retardo']);
        [$volver, $dia] = $this->volverAlDia($r, $empleado, $d['fecha']);
        if ($dia['motivo_no']) {
            return $volver->with('aviso', $dia['motivo_no']);
        }
        $u = $r->user();
        $actual = AsistenciaDiaria::where('empleado_id', $empleado->id)->where('fecha', $d['fecha'])->with('codigo')->first();
        $esRetardo = $d['codigo'] === 'R';
        $nuevo = ['codigo' => $d['codigo'], 'hora_llegada' => $esRetardo ? ($d['hora_llegada'] ?? null) : null,
            'minutos_retardo' => $esRetardo ? (int) ($d['minutos_retardo'] ?? 0) : 0, 'observaciones' => filled($d['observaciones'] ?? null) ? trim($d['observaciones']) : null];
        if ($actual && $actual->codigo?->clave === $nuevo['codigo'] && (int) $actual->minutos_retardo === $nuevo['minutos_retardo']
            && substr((string) $actual->hora_llegada, 0, 5) === (string) $nuevo['hora_llegada'] && $actual->observaciones === $nuevo['observaciones']) {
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
        $datos = $this->calendario->mes($r->user(), $empleado, substr($fecha, 0, 7), $fecha);
        $volver = redirect()->to(route('asistencia.persona', ['empleado' => $empleado->id, 'mes' => substr($fecha, 0, 7), 'dia' => $fecha]).'#dia');
        if (! $this->calendario->puedeVer($r->user(), $empleado)) {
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
