<?php

namespace App\Domains\Personal\Services;

use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Asistencia\Models\LoteAsistencia;
use App\Domains\Asistencia\Services\ImportadorAsistencia;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * La hoja «Capturas» del Excel de RH a la asistencia (2026-12-21, A8; D8: las capturas viejas entran POR VALIDAR).
 *
 * Pasa por el importador de siempre (ImportadorAsistencia: revisar → aplicar, todo o nada; RegistroAsistencia con historial; RH gana),
 * en un lote POR MES y por quién capturó (2026-12-21: un solo lote de 25,000 filas agotó la memoria de PHP): lo que capturó RH (CAPTURADO_POR «Recursos Humanos» y AREA_CAPTURA vacía; fuente «rh») y lo que capturó un área
 * (AREA_CAPTURA con el nombre del área; fuente «area», y esa área queda como la que capturó). Las de RH se ponen en el área de la
 * persona ese día (su adscripción).
 * Antes de mandarlas se apartan, con su porqué, las que el importador rechazaría y tumbarían todo el lote: matrícula que no existe
 * (p. ej. las personas que no vienen en la plantilla: RH dirá), fecha u hora inválidas, CODIGO y CLAVE que no coinciden, área de
 * captura que no existe. Quedan en el Excel; al corregirlas se vuelve a cargar y solo entran esas.
 * Se puede repetir: el mismo archivo no entra dos veces (huella por lote) y una misma captura tampoco (clave_origen): las que ya
 * se cargaron ni siquiera pasan por el importador (2026-12-21), así un Excel actualizado solo carga lo nuevo. Si RH cambió el código
 * de un día ya cargado, sí entra (y corrige ese día, con historial).
 */
class CargaCapturasRh
{
    public function __construct(private ImportadorAsistencia $importador) {}

    /**
     * @return array{total:int, ya_cargadas:int, apartadas:array<string,int>, ejemplos:list<string>, lotes:list<array{fuente:string, mes:string,
     *               estatus:string, id:?int, aplicadas:int, duplicadas:int, conflictos:int, errores:list<string>, filas:int}>}
     */
    public function cargar(array $capturas, User $u, string $nombreArchivo, string $hashArchivo, bool $soloRevisar = false, ?callable $avance = null): array
    {
        $empleados = Empleado::whereIn('matricula', array_unique(array_map(fn ($r) => trim((string) ($r['MATRICULA'] ?? '')), $capturas)))
            ->pluck('id', 'matricula');
        $areas = Departamento::areas()->pluck('id', 'nombre_busqueda');
        $codigos = CodigoAsistencia::where('activo', true)->get(['numero', 'clave']);
        $porNumero = $codigos->pluck('clave', 'numero');
        $claves = $codigos->pluck('clave')->flip();
        $adscripcion = DB::table('adscripciones')->whereIn('empleado_id', $empleados->values())
            ->orderBy('fecha_inicio')->get(['empleado_id', 'departamento_id', 'fecha_inicio', 'fecha_fin'])->groupBy('empleado_id');

        if (! $soloRevisar) {
            $this->limpiarRestos($nombreArchivo, $u);
        }
        $lotes = [];   // «rh|2026-10» => filas
        $preparadas = [];   // clave_origen => [lote, fila]
        $apartadas = [];
        $ejemplos = [];
        $apartar = function (string $porQue, array $r) use (&$apartadas, &$ejemplos) {
            $apartadas[$porQue] = ($apartadas[$porQue] ?? 0) + 1;
            if (count($ejemplos) < 25) {
                $ejemplos[] = "Capturas, fila {$r['_fila']} (".($r['MATRICULA'] ?? '').", {$r['FECHA']}): {$porQue}";
            }
        };
        foreach ($capturas as $r) {
            $m = trim((string) ($r['MATRICULA'] ?? ''));
            $fecha = CargaPlantillaRh::fecha((string) ($r['FECHA'] ?? ''));
            $numero = trim((string) ($r['CODIGO'] ?? ''));
            $letra = mb_strtoupper(trim((string) ($r['CLAVE'] ?? '')));
            $clave = $numero !== '' ? ($porNumero[(int) $numero] ?? null) : ($letra !== '' && isset($claves[$letra]) ? $letra : null);
            $hora = trim((string) ($r['HORA_LLEGADA'] ?? ''));
            $areaCaptura = trim((string) ($r['AREA_CAPTURA'] ?? ''));

            if (! isset($empleados[$m])) {
                $apartar('la matrícula no existe (no viene en la plantilla)', $r);

                continue;
            }
            if ($fecha === null) {
                $apartar('fecha inválida', $r);

                continue;
            }
            if ($clave === null || ($letra !== '' && $numero !== '' && $letra !== $clave)) {
                $apartar($clave === null ? 'código desconocido' : 'CODIGO y CLAVE no coinciden', $r);

                continue;
            }
            if ($hora !== '' && CargaPlantillaRh::hora($hora) === null) {
                $apartar('hora de llegada inválida', $r);

                continue;
            }
            $deArea = $areaCaptura !== '';
            $departamento = $deArea ? ($areas[CargaPlantillaRh::norma($areaCaptura)] ?? null)
                : $this->areaEn($adscripcion[$empleados[$m]] ?? collect(), $fecha);
            if ($deArea && $departamento === null) {
                $apartar('el área de captura no existe', $r);

                continue;
            }
            $fuente = $deArea ? 'area' : 'rh';
            // La misma clave que calcula ImportadorAsistencia (fuente|persona|fecha|código): con ella se sabe si ya se cargó.
            $origen = hash('sha256', implode('|', [$fuente, $empleados[$m], $fecha, $clave]));
            $preparadas[$origen] = [$fuente.'|'.substr($fecha, 0, 7), array_filter([
                '_fila' => $r['_fila'], 'matricula' => $m, 'fecha' => $fecha, 'codigo' => $clave,
                'hora_llegada' => $hora !== '' ? CargaPlantillaRh::hora($hora) : null,
                'observaciones' => filled($r['OBSERVACIONES'] ?? null) ? $r['OBSERVACIONES'] : null,
                'departamento_id' => $departamento,
                'origen' => 'Excel de RH · Capturas', 'capturado_por' => $r['CAPTURADO_POR'] ?? null, 'guardado' => $r['GUARDADO'] ?? null,
            ], fn ($v) => $v !== null && $v !== '')];
        }

        // 2026-12-21 (pantalla, Excel actualizado): lo que ya se cargó antes no vuelve a pasar por el importador. Así, un Excel de RH
        // con las mismas 25,000 capturas y unas cuantas nuevas solo carga las nuevas (en segundos, no en minutos).
        $yaCargadas = 0;
        foreach (array_chunk(array_keys($preparadas), 2000) as $parte) {
            foreach (DB::table('asistencia_diaria')->whereIn('clave_origen', $parte)->pluck('clave_origen') as $c) {
                unset($preparadas[$c]);
                $yaCargadas++;
            }
        }
        foreach ($preparadas as [$llave, $fila]) {
            $lotes[$llave][] = $fila;
        }
        unset($preparadas);

        uksort($lotes, fn ($a, $b) => [substr($a, -7), $a] <=> [substr($b, -7), $b]);   // por mes; en cada mes, primero las de áreas
        $resultado = [];
        foreach (array_keys($lotes) as $llave) {
            [$fuente, $mes] = explode('|', $llave);
            $resultado[] = ['fuente' => $fuente, 'mes' => $mes]
                + $this->lote($lotes[$llave], $fuente, $mes, $u, $nombreArchivo, hash('sha256', "{$hashArchivo}|capturas|{$fuente}|{$mes}"), $soloRevisar);
            unset($lotes[$llave]);
            gc_collect_cycles();
            if ($avance) {
                $avance(end($resultado));   // el comando dice cómo va (cada lote tarda)
            }
        }

        return ['total' => count($capturas), 'ya_cargadas' => $yaCargadas, 'apartadas' => $apartadas, 'ejemplos' => $ejemplos,
            'lotes' => $resultado];
    }

    private function lote(array $filas, string $fuente, string $mes, User $u, string $nombreArchivo, string $hash, bool $soloRevisar): array
    {
        $previo = LoteAsistencia::where('hash_archivo', $hash)->first();
        if ($previo?->estatus === 'aplicado') {
            return ['estatus' => 'ya estaba cargado (lote #'.$previo->id.')', 'id' => $previo->id, 'aplicadas' => 0, 'duplicadas' => 0,
                'conflictos' => 0, 'errores' => [], 'filas' => count($filas)];
        }
        if ($soloRevisar) {
            return ['estatus' => 'por cargar', 'id' => null, 'aplicadas' => 0, 'duplicadas' => 0, 'conflictos' => 0, 'errores' => [], 'filas' => count($filas)];
        }
        $nombre = mb_substr($nombreArchivo, 0, 150).' · Capturas '.($fuente === 'rh' ? 'RH' : 'áreas')." {$mes}";
        $lote = $this->importador->revisar($filas, $fuente, $u, $nombre, $hash);
        if ($lote->estatus === 'validado') {
            $lote = $this->importador->aplicar($lote, $u, 'Carga inicial del Excel de RH');
        }
        $errores = $lote->estatus === 'aplicado' ? [] : $lote->filas()->where('estatus', 'error')->orderBy('numero_fila')->limit(20)->get()
            ->map(fn ($f) => "Capturas, fila {$f->numero_fila}: ".implode(' ', (array) $f->errores))->all();

        return ['estatus' => $lote->estatus, 'id' => $lote->id, 'aplicadas' => (int) $lote->filas_aplicadas, 'duplicadas' => (int) $lote->filas_duplicadas,
            'conflictos' => (int) $lote->conflictos, 'errores' => $errores, 'filas' => count($filas)];
    }

    /** Lotes de una corrida anterior de este archivo que se quedaron a medias («validado» sin aplicar): se descartan. */
    private function limpiarRestos(string $nombreArchivo, User $u): void
    {
        $prefijo = addcslashes(mb_substr($nombreArchivo, 0, 150), '%_\\').' · Capturas%';
        foreach (LoteAsistencia::where('estatus', 'validado')->where('nombre_archivo', 'like', $prefijo)->get() as $l) {
            $this->importador->descartar($l, $u);
        }
    }

    private function areaEn($historia, string $fecha): ?int
    {
        foreach ($historia->reverse() as $a) {
            if ($a->fecha_inicio <= $fecha && ($a->fecha_fin === null || $a->fecha_fin >= $fecha)) {
                return (int) $a->departamento_id;
            }
        }

        return null;
    }
}
