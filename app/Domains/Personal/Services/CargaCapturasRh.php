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
 * en lotes por mes y por quién capturó: lo que capturó RH (CAPTURADO_POR «Recursos Humanos» y AREA_CAPTURA vacía; fuente «rh») y lo
 * que capturó un área (AREA_CAPTURA con el nombre del área; fuente «area», y esa área queda como la que capturó). Las de RH se ponen
 * en el área de la persona ese día (su adscripción).
 *
 * 2026-12-22 (Ivan: «cargar archivos grandes, o ver las diferencias con lo que ya hay, para no cargar todo»). Tres pasos:
 *   1. limpiar()     aparta, con su porqué, lo que el importador rechazaría y tumbaría el lote: matrícula que no existe, fecha u hora
 *                    inválidas, CODIGO y CLAVE que no coinciden, área de captura que no existe, o la misma persona y día dos veces
 *                    con otro código (vale la primera; RH dice cuál). Quedan en el Excel; al corregirlas, se vuelve a subir.
 *   2. contrastar()  compara cada captura con lo que HOY hay en la base (comparar()) y deja solo las DIFERENCIAS:
 *                      nueva           ese día no tiene registro
 *                      cambia          el Excel dice otra cosa que lo que hay (otro código, u otra hora que la que traía antes)
 *                      choque          el área capturó un día que RH ya registró: gana RH, y el choque queda en el historial (una vez)
 *                      igual           ya está así: no se carga
 *                      corregida_aqui  esa misma captura ya se había cargado y alguien la corrigió en el sistema: se respeta
 *                    Las diferencias de un día ya cerrado se apartan (hay que reabrirlo).
 *   3. cargar        el comando: cargar(), un lote por mes. La pantalla: partes de POR_PARTE capturas, una petición corta por parte
 *                    (cargarParte()); así no importa el tamaño del Excel ni el límite de tiempo del servidor, y si se corta, sigue
 *                    donde iba. Cada parte se vuelve a contrastar al cargarla: entre la revisión y la carga alguien pudo capturar.
 */
class CargaCapturasRh
{
    /** Capturas por petición en la pantalla (cada una pasa por el importador con su historial: unas cuantas consultas por fila). */
    public const POR_PARTE = 400;

    private const MOTIVO = 'Carga del Excel de RH';

    public function __construct(private ImportadorAsistencia $importador) {}

    /**
     * Qué traería el archivo, sin tocar nada.
     *
     * @return array{total:int, ya_cargadas:int, corregidas_aqui:int, repetidas:int, apartadas:array<string,int>, ejemplos:list<string>,
     *               cambios:list<array>, grupos:array<string, array{fuente:string, mes:string, nuevas:int, cambian:int, choques:int, filas:list<array>}>}
     */
    public function preparar(array $capturas): array
    {
        [$filas, $apartadas, $ejemplos, $repetidas] = $this->limpiar($capturas);
        $c = $this->contrastar($filas);
        foreach ($c['cerradas'] as $f) {
            $porQue = 'el día ya está cerrado para su área (hay que reabrirlo para cambiarlo)';
            $apartadas[$porQue] = ($apartadas[$porQue] ?? 0) + 1;
            if (count($ejemplos) < 25) {
                $ejemplos[] = "Capturas, fila {$f['_fila']} ({$f['matricula']}, {$f['fecha']}): {$porQue}";
            }
        }
        $grupos = [];
        foreach ($c['cargar'] as $f) {
            $mes = substr($f['fecha'], 0, 7);
            $llave = "{$f['_fuente']}|{$mes}";
            $grupos[$llave] ??= ['fuente' => $f['_fuente'], 'mes' => $mes, 'nuevas' => 0, 'cambian' => 0, 'choques' => 0, 'filas' => []];
            $grupos[$llave][['nueva' => 'nuevas', 'cambia' => 'cambian', 'choque' => 'choques'][$f['_efecto']]]++;
            unset($f['_efecto']);
            $grupos[$llave]['filas'][] = $f;
        }
        uksort($grupos, fn ($a, $b) => [substr($a, -7), $a] <=> [substr($b, -7), $b]);   // por mes; en cada mes, primero las de áreas

        return ['total' => count($capturas), 'ya_cargadas' => $c['igual'], 'corregidas_aqui' => $c['corregida_aqui'], 'repetidas' => $repetidas,
            'apartadas' => $apartadas, 'ejemplos' => $ejemplos, 'cambios' => $c['cambios'], 'grupos' => $grupos];
    }

    /**
     * Todo seguido, un lote por mes (el comando plantillas:cargar-excel-rh).
     *
     * @return array{total:int, ya_cargadas:int, corregidas_aqui:int, apartadas:array<string,int>, ejemplos:list<string>, lotes:list<array{fuente:string,
     *               mes:string, estatus:string, id:?int, aplicadas:int, duplicadas:int, conflictos:int, errores:list<string>, filas:int}>}
     */
    public function cargar(array $capturas, User $u, string $nombreArchivo, string $hashArchivo, bool $soloRevisar = false, ?callable $avance = null): array
    {
        $r = $this->preparar($capturas);
        unset($capturas);
        if (! $soloRevisar) {
            $this->limpiarRestos($nombreArchivo, $u);
        }
        // Lo que ya está no llega aquí (contrastar): la huella solo distingue esta corrida, para que un lote no choque con otro.
        $corrida = $hashArchivo.'|'.bin2hex(random_bytes(8));
        $lotes = [];
        foreach (array_keys($r['grupos']) as $llave) {
            $g = $r['grupos'][$llave];
            $lotes[] = ['fuente' => $g['fuente'], 'mes' => $g['mes']] + ($soloRevisar
                ? ['estatus' => 'por cargar', 'id' => null, 'aplicadas' => 0, 'duplicadas' => 0, 'conflictos' => 0, 'errores' => [], 'filas' => count($g['filas'])]
                : $this->lote($g['filas'], $g['fuente'], $this->nombreLote($nombreArchivo, $g['fuente'], $g['mes']), $u,
                    hash('sha256', "{$corrida}|{$llave}")));
            unset($r['grupos'][$llave], $g);
            gc_collect_cycles();
            if ($avance) {
                $avance(end($lotes));   // el comando dice cómo va (cada lote tarda)
            }
        }
        unset($r['grupos']);

        return $r + ['lotes' => $lotes];
    }

    /**
     * Una parte (pantalla): las filas de preparar() de un mismo grupo. $corrida (el id de la subida) y $parte hacen su huella: si la
     * petición se cortó después de cargar, al repetirla se encuentra el lote ya aplicado y no se carga dos veces.
     */
    public function cargarParte(array $filas, string $fuente, string $mes, User $u, string $nombreArchivo, string $corrida, int $parte, int $partes): array
    {
        $hash = hash('sha256', "{$corrida}|parte|{$parte}");
        $total = count($filas);
        $previo = LoteAsistencia::where('hash_archivo', $hash)->first();
        if ($previo?->estatus === 'aplicado') {
            return $this->resultado($previo, $total);
        }
        if ($previo?->estatus === 'validado') {   // se cortó entre revisar y aplicar
            return $this->resultado($this->importador->aplicar($previo, $u, self::MOTIVO), $total);
        }
        $c = $this->contrastar($filas);
        $errores = array_map(fn ($f) => "Capturas, fila {$f['_fila']}: el día se cerró después de la revisión; hay que reabrirlo.", array_slice($c['cerradas'], 0, 20));
        if ($c['cargar'] === []) {
            return ['estatus' => 'aplicado', 'id' => null, 'aplicadas' => 0, 'duplicadas' => $total - count($c['cerradas']), 'conflictos' => 0,
                'errores' => $errores, 'filas' => $total];
        }
        $r = $this->lote($c['cargar'], $fuente, $this->nombreLote($nombreArchivo, $fuente, $mes)." (parte {$parte} de {$partes})", $u, $hash);

        return ['filas' => $total, 'duplicadas' => $r['duplicadas'] + $total - count($c['cargar']) - count($c['cerradas']),
            'errores' => [...$errores, ...$r['errores']]] + $r;
    }

    // ─────────────── 1. limpiar ───────────────

    /** @return array{0:list<array>, 1:array<string,int>, 2:list<string>, 3:int} [filas listas, apartadas por motivo, ejemplos, repetidas iguales] */
    private function limpiar(array $capturas): array
    {
        $empleados = Empleado::whereIn('matricula', array_values(array_unique(array_map(fn ($r) => trim((string) ($r['MATRICULA'] ?? '')), $capturas))))
            ->pluck('id', 'matricula');
        $areas = Departamento::areas()->pluck('id', 'nombre_busqueda');
        $codigos = CodigoAsistencia::where('activo', true)->get(['numero', 'clave']);
        $porNumero = $codigos->pluck('clave', 'numero');
        $claves = $codigos->pluck('clave')->flip();
        $adscripcion = DB::table('adscripciones')->whereIn('empleado_id', $empleados->values())
            ->orderBy('fecha_inicio')->get(['empleado_id', 'departamento_id', 'fecha_inicio', 'fecha_fin'])->groupBy('empleado_id');

        $filas = [];   // «fuente|persona|fecha» => fila
        $apartadas = [];
        $ejemplos = [];
        $repetidas = 0;
        $apartar = function (string $porQue, array $r) use (&$apartadas, &$ejemplos) {
            $apartadas[$porQue] = ($apartadas[$porQue] ?? 0) + 1;
            if (count($ejemplos) < 25) {
                $ejemplos[] = "Capturas, fila {$r['_fila']} (".($r['MATRICULA'] ?? '').', '.($r['FECHA'] ?? '')."): {$porQue}";
            }
        };
        foreach ($capturas as $r) {
            $m = trim((string) ($r['MATRICULA'] ?? ''));
            $fecha = CargaPlantillaRh::fecha((string) ($r['FECHA'] ?? ''));
            $numero = trim((string) ($r['CODIGO'] ?? ''));
            $letra = mb_strtoupper(trim((string) ($r['CLAVE'] ?? '')));
            $clave = $numero !== '' ? ($porNumero[(int) $numero] ?? null) : ($letra !== '' && isset($claves[$letra]) ? $letra : null);
            $hora = trim((string) ($r['HORA_LLEGADA'] ?? ''));
            $salida = trim((string) ($r['HORA_SALIDA'] ?? ''));
            $areaCaptura = trim((string) ($r['AREA_CAPTURA'] ?? ''));
            $deArea = $areaCaptura !== '';
            $departamento = match (true) {
                ! isset($empleados[$m]) || $fecha === null => null,
                $deArea => $areas[CargaPlantillaRh::norma($areaCaptura)] ?? null,
                default => $this->areaEn($adscripcion[$empleados[$m]] ?? collect(), $fecha),
            };
            $porQue = match (true) {
                ! isset($empleados[$m]) => 'la matrícula no existe (no viene en la plantilla)',
                $fecha === null => 'fecha inválida',
                $clave === null => 'código desconocido',
                $letra !== '' && $numero !== '' && $letra !== $clave => 'CODIGO y CLAVE no coinciden',
                $hora !== '' && CargaPlantillaRh::hora($hora) === null => 'hora de llegada inválida',
                $salida !== '' && CargaPlantillaRh::hora($salida) === null => 'hora de salida inválida',
                $deArea && $departamento === null => 'el área de captura no existe',
                default => null,
            };
            if ($porQue !== null) {
                $apartar($porQue, $r);

                continue;
            }
            $fuente = $deArea ? 'area' : 'rh';
            $llave = "{$fuente}|{$empleados[$m]}|{$fecha}";
            if (isset($filas[$llave])) {
                if ($filas[$llave]['codigo'] === $clave) {
                    $repetidas++;
                } else {
                    $apartar("la misma persona ya viene ese día con otro código, en la fila {$filas[$llave]['_fila']}", $r);
                }

                continue;
            }
            $filas[$llave] = ['_empleado' => (int) $empleados[$m], '_fuente' => $fuente] + array_filter([
                '_fila' => $r['_fila'], 'matricula' => $m, 'fecha' => $fecha, 'codigo' => $clave,
                'hora_llegada' => $hora !== '' ? CargaPlantillaRh::hora($hora) : null,
                'hora_salida' => $salida !== '' ? CargaPlantillaRh::hora($salida) : null,
                'observaciones' => filled($r['OBSERVACIONES'] ?? null) ? $r['OBSERVACIONES'] : null,
                'departamento_id' => $departamento,
                'origen' => 'Excel de RH · Capturas', 'capturado_por' => $r['CAPTURADO_POR'] ?? null, 'guardado' => $r['GUARDADO'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
        }

        return [array_values($filas), self::juntarRepetidas($apartadas), $ejemplos, $repetidas];
    }

    /** «…con otro código, en la fila 12» trae la fila para el ejemplo; en el conteo van todas juntas. */
    private static function juntarRepetidas(array $apartadas): array
    {
        $juntas = [];
        foreach ($apartadas as $porQue => $n) {
            $porQue = preg_replace('/, en la fila \d+$/u', '', $porQue);
            $juntas[$porQue] = ($juntas[$porQue] ?? 0) + $n;
        }

        return $juntas;
    }

    // ─────────────── 2. contrastar ───────────────

    /**
     * Las filas de limpiar() contra lo que hay hoy en asistencia_diaria: solo las diferencias salen en «cargar».
     *
     * @return array{cargar:list<array>, cerradas:list<array>, igual:int, corregida_aqui:int, cambios:list<array>}
     */
    private function contrastar(array $filas): array
    {
        $out = ['cargar' => [], 'cerradas' => [], 'igual' => 0, 'corregida_aqui' => 0, 'cambios' => []];
        if ($filas === []) {
            return $out;
        }
        $fechas = array_column($filas, 'fecha');
        [$desde, $hasta] = [min($fechas), max($fechas)];
        $ids = array_values(array_unique(array_column($filas, '_empleado')));
        $cerrados = DB::table('cierres_asistencia')->where('estatus', 'cerrado')->whereBetween('fecha', [$desde, $hasta])
            ->get(['departamento_id', 'fecha'])->mapWithKeys(fn ($c) => ["{$c->departamento_id}|".substr((string) $c->fecha, 0, 10) => true])->all();
        $actuales = [];
        $vistos = [];   // clave_origen de capturas de un área que ya chocaron con RH (quedaron en el historial)
        foreach (array_chunk($ids, 1000) as $parte) {
            $q = DB::table('asistencia_diaria as a')->join('codigos_asistencia as c', 'c.id', '=', 'a.codigo_asistencia_id')
                ->whereIn('a.empleado_id', $parte)->whereBetween('a.fecha', [$desde, $hasta])
                ->select(['a.empleado_id', 'a.fecha', 'c.clave as codigo', 'a.fuente', 'a.departamento_id', 'a.estatus_validacion', 'a.clave_origen',
                    'a.hora_llegada', 'a.hora_salida', 'a.observaciones'])
                ->selectRaw("(a.datos_origen is not null) as con_origen, a.datos_origen->>'hora_llegada' as origen_llegada,
                    a.datos_origen->>'hora_salida' as origen_salida, a.datos_origen->>'observaciones' as origen_observaciones");
            foreach ($q->get() as $a) {
                $actuales["{$a->empleado_id}|".substr((string) $a->fecha, 0, 10)] = $a;
            }
            DB::table('asistencia_historial')->whereIn('empleado_id', $parte)->whereBetween('fecha', [$desde, $hasta])
                ->whereIn('accion', ['rechazado_rh', 'reemplazado_rh'])
                ->selectRaw("case when accion = 'rechazado_rh' then datos_nuevos->>'clave_origen' else datos_anteriores->>'clave_origen' end as clave")
                ->get()->each(function ($h) use (&$vistos) {
                    $vistos[(string) $h->clave] = true;
                });
        }

        foreach ($filas as $f) {
            $a = $actuales["{$f['_empleado']}|{$f['fecha']}"] ?? null;
            $base = self::huella($f, false);
            $efecto = self::comparar($f, $a, isset($vistos[$base]) || isset($vistos[self::huella($f, true)]));
            if ($efecto === 'igual' || $efecto === 'corregida_aqui') {
                $out[$efecto]++;

                continue;
            }
            $area = $f['departamento_id'] ?? $a?->departamento_id;
            if ($a?->estatus_validacion === 'cerrado' || ($area && isset($cerrados["{$area}|{$f['fecha']}"]))) {
                $out['cerradas'][] = $f;

                continue;
            }
            if ($efecto === 'cambia') {
                if ($a->clave_origen === $base) {
                    $f['clave_origen'] = self::huella($f, true);   // mismo código, otra hora: con la huella de siempre parecería repetida
                }
                if (count($out['cambios']) < 100) {
                    $out['cambios'][] = ['fila' => $f['_fila'], 'matricula' => $f['matricula'], 'fecha' => $f['fecha'],
                        'antes' => self::resumen($a->codigo, $a->hora_llegada, $a->hora_salida), 'fuente' => $a->fuente,
                        'ahora' => self::resumen($f['codigo'], $f['hora_llegada'] ?? null, $f['hora_salida'] ?? null),
                        'validado' => $a->estatus_validacion === 'validado'];
                }
            }
            $out['cargar'][] = $f + ['_efecto' => $efecto];
        }

        return $out;
    }

    /**
     * Una captura del Excel contra el registro que hay ese día (null = ninguno). Sin base de datos: solo compara.
     * clave_origen dice de qué fila del Excel salió el registro; una corrección a mano la conserva y borra datos_origen, así que se
     * distingue «el Excel cambió» (se carga) de «alguien lo corrigió aquí» (se respeta).
     *
     * @param  ?object  $a  codigo, fuente, clave_origen, hora_llegada, hora_salida, observaciones, con_origen, origen_llegada, origen_salida, origen_observaciones
     * @return string  nueva | cambia | choque | igual | corregida_aqui
     */
    public static function comparar(array $f, ?object $a, bool $yaChoco = false): string
    {
        if ($a === null) {
            return 'nueva';
        }
        $hora = fn ($h) => filled($h) ? substr((string) $h, 0, 5) : null;
        // Sin hora de salida u observaciones en el Excel no hay nada que comparar (el de RH no trae la salida).
        $mismos = fn ($llegada, $salida, $notas) => $hora($llegada) === $hora($f['hora_llegada'] ?? null)
            && (! filled($f['hora_salida'] ?? null) || $hora($salida) === $hora($f['hora_salida']))
            && (! filled($f['observaciones'] ?? null) || mb_substr((string) $f['observaciones'], 0, 500) === mb_substr((string) $notas, 0, 500));
        $igual = $a->codigo === $f['codigo'] && $mismos($a->hora_llegada, $a->hora_salida, $a->observaciones);

        $origen = (string) $a->clave_origen;
        if ($origen !== '' && $origen === self::huella($f, true)) {
            return $igual ? 'igual' : 'corregida_aqui';
        }
        if ($origen !== '' && $origen === self::huella($f, false)) {
            if ($a->con_origen && ! $mismos($a->origen_llegada, $a->origen_salida, $a->origen_observaciones)) {
                return 'cambia';
            }

            return $igual ? 'igual' : 'corregida_aqui';
        }
        if ($a->fuente === 'rh' && $f['_fuente'] !== 'rh') {
            return $yaChoco ? 'igual' : 'choque';
        }

        return $igual && ! ($f['_fuente'] === 'rh' && $a->fuente !== 'rh') ? 'igual' : 'cambia';   // RH toma el día aunque diga lo mismo
    }

    /** La de siempre (la que calcula ImportadorAsistencia: fuente|persona|fecha|código) o la completa, con horas y observaciones. */
    private static function huella(array $f, bool $completa): string
    {
        return hash('sha256', implode('|', [$f['_fuente'], $f['_empleado'], $f['fecha'], $f['codigo'],
            ...($completa ? [$f['hora_llegada'] ?? '', $f['hora_salida'] ?? '', $f['observaciones'] ?? ''] : [])]));
    }

    /** «R 09:20–15:30» para enseñar un cambio. */
    private static function resumen(string $codigo, ?string $llegada, ?string $salida): string
    {
        $horas = implode('–', array_filter([substr((string) $llegada, 0, 5), substr((string) $salida, 0, 5)]));

        return trim("{$codigo} {$horas}");
    }

    // ─────────────── 3. cargar ───────────────

    private function nombreLote(string $archivo, string $fuente, string $mes): string
    {
        return mb_substr($archivo, 0, 140).' · Capturas '.($fuente === 'rh' ? 'RH' : 'áreas')." {$mes}";
    }

    private function lote(array $filas, string $fuente, string $nombre, User $u, string $hash): array
    {
        $total = count($filas);
        // Lo que solo sirve para comparar no se guarda en el lote.
        $filas = array_map(fn ($f) => array_diff_key($f, ['_empleado' => 1, '_fuente' => 1, '_efecto' => 1]), $filas);
        $lote = $this->importador->revisar($filas, $fuente, $u, $nombre, $hash);
        if ($lote->estatus === 'validado') {
            $lote = $this->importador->aplicar($lote, $u, self::MOTIVO);
        }

        return $this->resultado($lote, $total);
    }

    private function resultado(LoteAsistencia $lote, int $filas): array
    {
        $errores = $lote->estatus === 'aplicado' ? [] : $lote->filas()->where('estatus', 'error')->orderBy('numero_fila')->limit(20)->get()
            ->map(fn ($f) => "Capturas, fila {$f->numero_fila}: ".implode(' ', (array) $f->errores))->all();

        return ['estatus' => $lote->estatus, 'id' => $lote->id, 'aplicadas' => (int) $lote->filas_aplicadas, 'duplicadas' => (int) $lote->filas_duplicadas,
            'conflictos' => (int) $lote->conflictos, 'errores' => $errores, 'filas' => $filas];
    }

    /** Lotes de una corrida anterior de este archivo que se quedaron a medias («validado» sin aplicar): se descartan. */
    private function limpiarRestos(string $nombreArchivo, User $u): void
    {
        $prefijo = addcslashes(mb_substr($nombreArchivo, 0, 140), '%_\\').' · Capturas%';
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
