<?php

namespace App\Http\Controllers\Api;

use App\Domains\Nomina\Models\Nomina;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Nomina\Services\NominaService;
use App\Domains\Seguridad\Services\Bitacora;
use DomainException;
use Illuminate\Http\Request;

/**
 * Nómina, tesorería, CFDI y contabilidad por API (2026-12-08; antes PayrollController y FinancialController).
 *   POST /api/nominas                        {periodo_nomina_id}   nomina.crear
 *   POST /api/nominas/{nomina}/calcular      {motivo?}             nomina.calcular   (si ya estaba calculada: versión nueva)
 *   POST /api/nominas/{nomina}/enviar                              nomina.enviar
 *   POST /api/nominas/{nomina}/autorizar                           nomina.autorizar  (quien crea o calcula no autoriza)
 *   POST /api/nominas/{nomina}/cerrar                              nomina.cerrar
 *   POST /api/tesoreria/nominas/{nomina}/dispersion                tesoreria.dispersar   } adaptadores vacíos a propósito:
 *   POST /api/cfdi/nominas/{nomina}/solicitar                      cfdi.timbrar          } dejan la solicitud en la bitácora y
 *   POST /api/contabilidad/nominas/{nomina}/poliza                 contabilidad.polizar  } NO simulan pago, timbrado ni póliza
 */
class NominaController
{
    public function __construct(private NominaService $servicio) {}

    public function crear(Request $r)
    {
        $d = $r->validate(['periodo_nomina_id' => 'required|exists:periodos_nomina,id']);

        return $this->ejecutar(fn () => $this->servicio->crear(PeriodoNomina::findOrFail($d['periodo_nomina_id']), $r->user()), 201);
    }

    public function calcular(Request $r, Nomina $nomina)
    {
        $d = $r->validate(['motivo' => 'nullable|string|max:500']);

        return $this->ejecutar(fn () => $this->servicio->calcular($nomina, $r->user(), $d['motivo'] ?? null)->load('recibos.lineas'));
    }

    public function enviar(Request $r, Nomina $nomina)
    {
        return $this->ejecutar(fn () => $this->servicio->enviar($nomina, $r->user()));
    }

    public function autorizar(Request $r, Nomina $nomina)
    {
        return $this->ejecutar(fn () => $this->servicio->autorizar($nomina, $r->user()));
    }

    public function cerrar(Request $r, Nomina $nomina)
    {
        return $this->ejecutar(fn () => $this->servicio->cerrar($nomina, $r->user()));
    }

    public function dispersion(Nomina $nomina, Bitacora $bitacora)
    {
        abort_unless($nomina->estatus === 'cerrada', 409, 'La nómina debe estar cerrada.');
        $datos = ['nomina_id' => $nomina->id, 'version' => $nomina->version, 'empleados' => $nomina->total_empleados,
            'total_neto' => (string) $nomina->total_neto, 'estatus' => 'preparado_no_enviado'];
        $bitacora->registrar('tesoreria.dispersion_solicitada', 'nomina', $nomina->id, $datos);

        return response()->json($datos, 202);
    }

    public function cfdi(Nomina $nomina, Bitacora $bitacora)
    {
        abort_unless($nomina->estatus === 'cerrada', 409, 'La nómina debe estar cerrada.');
        $datos = ['nomina_id' => $nomina->id, 'estatus' => 'pendiente_pac', 'mensaje' => 'Pendiente de integración con un PAC autorizado; no es un CFDI timbrado.'];
        $bitacora->registrar('cfdi.solicitado', 'nomina', $nomina->id, $datos);

        return response()->json($datos, 202);
    }

    public function poliza(Nomina $nomina, Bitacora $bitacora)
    {
        abort_unless($nomina->estatus === 'cerrada', 409, 'La nómina debe estar cerrada.');
        $datos = ['nomina_id' => $nomina->id, 'estatus' => 'pendiente_mapeo_contable', 'mensaje' => 'Pendiente del catálogo de cuentas y validación CONAC.'];
        $bitacora->registrar('contabilidad.poliza_solicitada', 'nomina', $nomina->id, $datos);

        return response()->json($datos, 202);
    }

    private function ejecutar(\Closure $accion, int $estado = 200)
    {
        try {
            return response()->json($accion(), $estado);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
    }
}
