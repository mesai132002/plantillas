<?php

namespace App\Services\Tablero;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Seguridad\Models\ParametroSistema;
use Illuminate\Support\Facades\Log;

/**
 * Datos de la portada (Tablero). 2026-12-07; 2026-12-08: cuenta en las tablas en español.
 *
 * Parte de la MUESTRA de config/plantillas.php → demo. Solo con el interruptor del panel encendido (datosReales()) cuenta en la base las 4 cifras de
 * arriba (conteos, ningún dato personal). Si la base no responde o faltan tablas, se queda con la muestra y lo anota en
 * storage/logs: la portada nunca da error 500 por la base.
 *
 * Para conectar más bloques (movimientos, actividad…): reemplazar aquí su entrada de $datos con la consulta real y dejar la
 * muestra como respaldo, igual que con las métricas.
 */
class Resumen
{
    public const PARAMETRO = 'tablero.datos_reales';

    /**
     * ¿La portada cuenta en la base? (2026-12-09, A2). Manda el interruptor del panel (/administracion → parametros_sistema
     * «tablero.datos_reales»). El .env (PLANTILLAS_TABLERO_DATOS_REALES) solo cuenta si ese parámetro no existe o la base no responde.
     */
    public static function datosReales(): bool
    {
        return (bool) ParametroSistema::valor(self::PARAMETRO, (bool) config('plantillas.tablero.datos_reales'));
    }

    public function datos(): array
    {
        $datos = config('plantillas.demo');
        $datos['es_muestra'] = true;

        if (! self::datosReales()) {
            return $datos;
        }

        try {
            $m = &$datos['metricas'];

            $m['plantilla']['valor'] = number_format(Empleado::where('estatus', 'activo')->count());
            $m['plantilla']['nota']  = 'Personas activas registradas';

            $m['capturas']['valor'] = number_format(AsistenciaDiaria::count());
            $m['capturas']['nota']  = 'Registros de asistencia guardados';

            // Por validar (2026-12-08): capturados (sin validar) con código distinto de «A». Solo lo validado cuenta para la nómina.
            $m['incidencias']['valor'] = number_format(
                AsistenciaDiaria::where('estatus_validacion', 'capturado')
                    ->whereHas('codigo', fn ($q) => $q->where('clave', '!=', 'A'))
                    ->count()
            );

            $periodo = PeriodoNomina::where('estatus', 'abierto')->orderByDesc('fecha_inicio')->first();
            $m['periodo']['valor'] = $periodo ? sprintf('Qna. %d · %d', $periodo->numero, $periodo->anio) : 'Sin abrir';
            $m['periodo']['nota']  = $periodo ? 'Estado: abierto' : 'No hay periodo abierto';

            unset($m);
            $datos['es_muestra'] = false;
        } catch (\Throwable $e) {
            Log::warning('Tablero: se usan datos de muestra porque la base no respondió.', ['error' => $e->getMessage()]);
            $datos = config('plantillas.demo') + ['es_muestra' => true];
        }

        return $datos;
    }
}
