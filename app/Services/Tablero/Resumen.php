<?php

namespace App\Services\Tablero;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\PayrollPeriod;
use Illuminate\Support\Facades\Log;

/**
 * Datos de la portada (Tablero). 2026-12-07.
 *
 * Parte de la MUESTRA de config/sing.php → demo. Solo si SING_TABLERO_DATOS_REALES=true cuenta en la base las 4 cifras de
 * arriba (conteos, ningún dato personal). Si la base no responde o faltan tablas, se queda con la muestra y lo anota en
 * storage/logs: la portada nunca da error 500 por la base.
 *
 * Para conectar más bloques (movimientos, actividad…): reemplazar aquí su entrada de $datos con la consulta real y dejar la
 * muestra como respaldo, igual que con las métricas.
 */
class Resumen
{
    public function datos(): array
    {
        $datos = config('sing.demo');
        $datos['es_muestra'] = true;

        if (! config('sing.tablero.datos_reales')) {
            return $datos;
        }

        try {
            $m = &$datos['metricas'];

            $m['plantilla']['valor'] = number_format(Employee::where('active', true)->count());
            $m['plantilla']['nota']  = 'Personas activas registradas';

            $m['capturas']['valor'] = number_format(AttendanceRecord::count());
            $m['capturas']['nota']  = 'Registros de asistencia guardados';

            // Por validar: sin aprobar y con código distinto de «Asistió» (1). Informativo: no genera descuento (README §5).
            $m['incidencias']['valor'] = number_format(
                AttendanceRecord::whereNull('approved_at')
                    ->whereHas('attendanceCode', fn ($q) => $q->where('code', '!=', 1))
                    ->count()
            );

            $periodo = PayrollPeriod::where('status', 'open')->orderByDesc('starts_on')->first();
            $m['periodo']['valor'] = $periodo?->code ?? 'Sin abrir';
            $m['periodo']['nota']  = $periodo ? 'Estado: abierto' : 'No hay periodo abierto';

            unset($m);
            $datos['es_muestra'] = false;
        } catch (\Throwable $e) {
            Log::warning('Tablero: se usan datos de muestra porque la base no respondió.', ['error' => $e->getMessage()]);
            $datos = config('sing.demo') + ['es_muestra' => true];
        }

        return $datos;
    }
}
