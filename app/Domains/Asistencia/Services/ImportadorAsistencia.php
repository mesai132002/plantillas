<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\CierreAsistencia;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Asistencia\Models\LoteAsistencia;
use App\Domains\Asistencia\Models\LoteAsistenciaFila;
use App\Domains\Organizacion\Models\Departamento;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Importación de asistencia en dos pasos (2026-12-08; arquitectura §5.2-5.4; 2026-12-16 A3d: los dos pasos se separan para la web):
 *   1) revisar(): el lote y cada fila se guardan con sus errores (lotes_asistencia / lote_asistencia_filas). Sin errores queda
 *      «validado» (listo para aplicar); con uno solo, «rechazado» y no se aplica nada.
 *      vistaPrevia() dice qué hará cada fila antes de aplicarla (nuevo, cambia, cambia algo ya validado, ya está así, RH ya lo registró).
 *   2) aplicar(): vuelve a revisar cada fila (alguien pudo cerrar un día mientras tanto) y, si todas siguen bien, las aplica con
 *      RegistroAsistencia en UNA transacción; si una falla, no se aplica ninguna («todo o nada») y el lote queda «rechazado».
 *   importar() hace los dos pasos seguidos (la API).  descartar() abandona un lote «validado» sin aplicarlo.
 * La misma fila no entra dos veces (clave_origen) y el mismo archivo tampoco (hash_archivo), salvo que su lote anterior se haya
 * rechazado o descartado (entonces se puede volver a subir, ya corregido).
 *
 * Fila (JSON o un renglón ya leído por LectorArchivoAsistencia), SIN nombres: matricula (antes numero_empleado: se sigue
 * aceptando), fecha (AAAA-MM-DD), codigo (1-13 o
 * A, F, B…), departamento_id (opcional: si falta, el área de su adscripción), hora_llegada y hora_salida (HH:MM o HH:MM:SS), minutos_retardo,
 * observaciones, clave_origen (opcional; si falta se calcula). «_fila» (opcional) = su renglón en el archivo, para mostrarlo.
 * 2026-12-21 (A8, hoja Capturas de RH): letra (CLAVE; si viene con codigo, deben coincidir) y area_captura (NOMBRE del área que
 * capturó; se usa si no viene departamento_id).
 * Quien importa como «area» solo puede traer filas de sus áreas (usuario_departamento, con permiso de capturar).
 */
class ImportadorAsistencia
{
    /** Memoria de consultas dentro de una importación (un archivo puede traer miles de filas de las mismas personas). */
    private array $memoria = [];

    public function __construct(private RegistroAsistencia $registro, private Bitacora $bitacora) {}

    /** Los dos pasos seguidos (API): revisa y, si no hay errores, aplica. */
    public function importar(array $filas, string $fuente, User $usuario, ?string $nombreArchivo = null, ?string $hashArchivo = null): LoteAsistencia
    {
        $lote = $this->revisar($filas, $fuente, $usuario, $nombreArchivo, $hashArchivo);

        return $lote->estatus === 'validado' ? $this->aplicar($lote, $usuario) : $lote;
    }

    /** Paso 1. @param  list<array<string,mixed>>  $filas */
    public function revisar(array $filas, string $fuente, User $usuario, ?string $nombreArchivo = null, ?string $hashArchivo = null): LoteAsistencia
    {
        if (! in_array($fuente, ['area', 'rh', 'reloj', 'api'], true)) {
            throw new DomainException("Fuente inválida: {$fuente}.");
        }
        if ($hashArchivo && ($previo = $this->loteDelArchivo($hashArchivo))) {
            throw new DomainException($previo->estatus === 'aplicado'
                ? "Ese archivo ya se aplicó (lote #{$previo->id}, ".$previo->aplicado_en?->format('d/m/Y H:i').').'
                : "Ese archivo ya está en revisión (lote #{$previo->id}): ábrelo para aplicarlo o descartarlo.");
        }
        $this->memoria = [];
        $filas = array_values($filas);
        $numeros = array_map(fn ($f) => is_array($f) && is_int($f['_fila'] ?? null) ? $f['_fila'] : null, $filas);
        if (in_array(null, $numeros, true) || count(array_unique($numeros)) !== count($numeros)) {
            $numeros = range(1, max(1, count($filas)));
        }

        $lote = DB::transaction(function () use ($filas, $numeros, $fuente, $usuario, $nombreArchivo, $hashArchivo) {
            $lote = LoteAsistencia::create(['fuente' => $fuente, 'nombre_archivo' => $nombreArchivo, 'hash_archivo' => $hashArchivo,
                'estatus' => 'recibido', 'filas_total' => count($filas), 'subido_por' => $usuario->id]);
            $errores = 0;
            $vistos = [];
            foreach ($filas as $i => $fila) {
                $fila = (array) $fila;
                unset($fila['_fila']);
                [$lista, $problemas] = $this->revisarFila($fila, $fuente, $usuario);
                if ($lista) {
                    $llave = $lista['empleado']->id.'|'.$lista['fecha'];
                    if (isset($vistos[$llave])) {
                        $problemas[] = "Esa persona ya viene con la misma fecha en la fila {$vistos[$llave]}.";
                    } else {
                        $vistos[$llave] = $numeros[$i];
                    }
                }
                LoteAsistenciaFila::create(['lote_id' => $lote->id, 'numero_fila' => $numeros[$i], 'datos' => $fila,
                    'errores' => $problemas ?: null, 'estatus' => $problemas ? 'error' : 'valida']);
                $errores += $problemas ? 1 : 0;
            }
            $lote->update(['filas_con_error' => $errores, 'estatus' => $errores ? 'rechazado' : 'validado']);

            return $lote;
        });

        if ($lote->estatus === 'rechazado') {
            $this->bitacora->registrar('asistencia.lote_rechazado', 'lote_asistencia', $lote->id,
                ['fuente' => $fuente, 'filas' => $lote->filas_total, 'con_error' => $lote->filas_con_error]);
        }

        return $lote->fresh();
    }

    /**
     * Qué hará cada fila de un lote «validado» al aplicarlo.
     *
     * @return array{conteo: array<string,int>, por_fila: array<int, array{efecto:string, antes:?string, ahora:?string}>, pide_motivo: bool}
     *         efecto: nuevo | cambia | cambia_validado | igual | ya_importada | rh_gana
     */
    public function vistaPrevia(LoteAsistencia $lote): array
    {
        $conteo = array_fill_keys(['nuevo', 'cambia', 'cambia_validado', 'igual', 'ya_importada', 'rh_gana'], 0);
        $filas = $lote->filas()->where('estatus', 'valida')->get();
        if ($filas->isEmpty()) {
            return ['conteo' => $conteo, 'por_fila' => [], 'pide_motivo' => false];
        }
        $fuente = $this->fuenteRegistro($lote->fuente, null);
        $empleados = Empleado::whereIn('matricula', $filas->map(fn ($f) => self::matriculaDe($f->datos))->unique())
            ->pluck('id', 'matricula');
        $codigos = CodigoAsistencia::where('activo', true)->get();
        $fechas = $filas->map(fn ($f) => $f->datos['fecha'] ?? null)->filter();
        $actuales = AsistenciaDiaria::with('codigo')->whereIn('empleado_id', $empleados->values())
            ->whereBetween('fecha', [$fechas->min(), $fechas->max()])->get()
            ->keyBy(fn ($r) => $r->empleado_id.'|'.$r->fecha->format('Y-m-d'));

        $preparadas = [];
        foreach ($filas as $fila) {
            $d = $fila->datos;
            $empleadoId = $empleados[self::matriculaDe($d)] ?? null;
            $codigo = $this->buscarCodigo($codigos, $d['codigo'] ?? null);
            if (! $empleadoId || ! $codigo) {
                continue;   // no pasa: una fila «valida» siempre los tiene
            }
            $clave = $this->claveOrigen($d, $lote->fuente, $empleadoId, $d['fecha'], $codigo->clave);
            $preparadas[$fila->id] = [$empleadoId, $d, $codigo, $clave];
        }
        $yaImportadas = AsistenciaDiaria::whereIn('clave_origen', array_column($preparadas, 3))->pluck('clave_origen')->flip();

        $porFila = [];
        foreach ($preparadas as $filaId => [$empleadoId, $d, $codigo, $clave]) {
            $actual = $actuales[$empleadoId.'|'.$d['fecha']] ?? null;
            $efecto = match (true) {
                isset($yaImportadas[$clave]) => 'ya_importada',
                $actual === null => 'nuevo',
                $this->esIgual($actual, $codigo->id, $d, $fuente) => 'igual',
                $actual->fuente === 'rh' && $fuente !== 'rh' => 'rh_gana',
                $actual->estatus_validacion === 'validado' && ! ($fuente === 'rh' && $actual->fuente !== 'rh') => 'cambia_validado',
                default => 'cambia',
            };
            $conteo[$efecto]++;
            $porFila[$filaId] = ['efecto' => $efecto, 'antes' => $actual?->codigo?->clave, 'ahora' => $codigo->clave];
        }

        return ['conteo' => $conteo, 'por_fila' => $porFila, 'pide_motivo' => $conteo['cambia_validado'] > 0];
    }

    /**
     * Paso 2: todo o nada. $motivo queda en el historial de cada día que cambia (obligatorio si alguno ya estaba validado).
     */
    public function aplicar(LoteAsistencia $lote, User $usuario, ?string $motivo = null): LoteAsistencia
    {
        $this->memoria = [];
        $motivo = filled($motivo) ? mb_substr(trim($motivo), 0, 500) : null;
        $falla = null;
        try {
            $resultado = DB::transaction(function () use ($lote, $usuario, $motivo, &$falla) {
                $l = LoteAsistencia::whereKey($lote->id)->lockForUpdate()->firstOrFail();
                if ($l->estatus !== 'validado') {
                    throw new DomainException('Este lote ya no se puede aplicar: está «'.$l->estatus.'».');
                }

                // Se revisa otra vez: desde la revisión alguien pudo cerrar un día, quitar un área o dar de baja a alguien.
                $preparadas = [];
                $malas = 0;
                foreach ($l->filas()->where('estatus', 'valida')->orderBy('numero_fila')->get() as $fila) {
                    [$lista, $problemas] = $this->revisarFila($fila->datos, $l->fuente, $usuario);
                    if ($problemas) {
                        $fila->update(['estatus' => 'error', 'errores' => $problemas]);
                        $malas++;
                    } else {
                        $preparadas[] = [$fila, $lista];
                    }
                }
                if ($malas) {
                    $l->update(['estatus' => 'rechazado', 'filas_con_error' => $malas]);

                    return ['rechazado', ['fuente' => $l->fuente, 'con_error' => $malas, 'al_aplicar' => true]];
                }

                $fuente = $this->fuenteRegistro($l->fuente, $usuario);
                $c = ['aplicadas' => 0, 'duplicadas' => 0, 'conflictos' => 0];
                foreach ($preparadas as [$fila, $p]) {
                    $falla = $fila;
                    $actual = AsistenciaDiaria::where('empleado_id', $p['empleado']->id)->where('fecha', $p['fecha'])->first();
                    if ($actual && $this->esIgual($actual, $p['codigo_id'], $p['datos'], $fuente)) {
                        $fila->update(['estatus' => 'duplicada']);
                        $c['duplicadas']++;

                        continue;
                    }
                    $r = $this->registro->guardar($p['empleado'], $p['fecha'], $p['datos'] + ['fuente' => $fuente, 'lote_id' => $l->id],
                        $usuario, $actual ? $motivo : null);
                    $estatus = match ($r['resultado']) {
                        'duplicado' => 'duplicada',
                        'rechazado_rh' => 'conflicto',
                        default => 'aplicada',
                    };
                    if ($estatus === 'duplicada') {
                        $c['duplicadas']++;
                    } elseif ($estatus === 'aplicada') {
                        $c['aplicadas']++;
                    }
                    if (in_array($r['resultado'], ['rechazado_rh', 'reemplazado_rh'], true)) {
                        $c['conflictos']++;
                    }
                    $fila->update(['estatus' => $estatus]);
                }
                $l->update(['estatus' => 'aplicado', 'filas_aplicadas' => $c['aplicadas'], 'filas_duplicadas' => $c['duplicadas'],
                    'conflictos' => $c['conflictos'], 'aplicado_por' => $usuario->id, 'aplicado_en' => now()]);

                return ['aplicado', ['fuente' => $l->fuente] + $c];
            });
        } catch (DomainException $e) {
            if ($falla === null) {
                throw $e;   // el lote no estaba para aplicarse: no se toca
            }
            LoteAsistenciaFila::whereKey($falla->id)->update(['estatus' => 'error', 'errores' => json_encode([$e->getMessage()])]);
            LoteAsistencia::whereKey($lote->id)->update(['estatus' => 'rechazado', 'filas_con_error' => 1]);
            $this->bitacora->registrar('asistencia.lote_rechazado', 'lote_asistencia', $lote->id,
                ['fuente' => $lote->fuente, 'fila' => $falla->numero_fila], $e->getMessage());

            return $lote->fresh();
        }

        [$estatus, $datos] = $resultado;
        $this->bitacora->registrar($estatus === 'aplicado' ? 'asistencia.lote_aplicado' : 'asistencia.lote_rechazado',
            'lote_asistencia', $lote->id, $datos, $estatus === 'aplicado' ? $motivo : null);

        return $lote->fresh();
    }

    /** Abandona un lote «validado» sin aplicarlo. Su archivo se puede volver a subir. */
    public function descartar(LoteAsistencia $lote, User $usuario): LoteAsistencia
    {
        DB::transaction(function () use ($lote) {
            $l = LoteAsistencia::whereKey($lote->id)->lockForUpdate()->firstOrFail();
            if ($l->estatus !== 'validado') {
                throw new DomainException('Solo se descarta un lote que está listo para aplicar.');
            }
            $l->update(['estatus' => 'rechazado', 'hash_archivo' => null]);
        });
        $this->bitacora->registrar('asistencia.lote_descartado', 'lote_asistencia', $lote->id, ['fuente' => $lote->fuente]);

        return $lote->fresh();
    }

    /** Lote que ya tiene ese archivo y lo bloquea (aplicado o en revisión). Si estaba rechazado, libera la huella para volver a subirlo. */
    public function loteDelArchivo(string $hash): ?LoteAsistencia
    {
        $previo = LoteAsistencia::where('hash_archivo', $hash)->first();
        if ($previo && $previo->estatus === 'rechazado') {
            $previo->update(['hash_archivo' => null]);

            return null;
        }

        return $previo;
    }

    /** La matrícula de una fila (las de lotes viejos la traen como «numero_empleado»; 2026-12-18, A7). */
    private static function matriculaDe(array $fila): string
    {
        return trim((string) ($fila['matricula'] ?? $fila['numero_empleado'] ?? ''));
    }

    /** @return array{0:?array, 1:list<string>} [datos listos para guardar, errores] */
    private function revisarFila(array $f, string $fuente, User $usuario): array
    {
        $errores = [];
        $numero = self::matriculaDe($f);
        $empleado = $numero !== '' ? $this->recordar("e|{$numero}", fn () => Empleado::where('matricula', $numero)->first()) : null;
        if ($numero === '') {
            $errores[] = 'Falta la matrícula.';
        } elseif (! $empleado) {
            $errores[] = "No existe la matrícula {$numero}.";
        }

        $fecha = trim((string) ($f['fecha'] ?? ''));
        $d = \DateTime::createFromFormat('!Y-m-d', $fecha);
        if ($fecha === '') {
            $errores[] = 'Falta la fecha.';
            $fecha = null;
        } elseif (! $d || $d->format('Y-m-d') !== $fecha) {
            $errores[] = "Fecha inválida: «{$fecha}» (AAAA-MM-DD o DD/MM/AAAA).";
            $fecha = null;
        }

        $codigo = $f['codigo'] ?? null;
        $c = null;
        if ($codigo === null || $codigo === '') {
            $errores[] = 'Falta el código.';
        } else {
            $c = $this->buscarCodigo($this->recordar('codigos', fn () => CodigoAsistencia::where('activo', true)->get()), $codigo);
            $letra = strtoupper(trim((string) ($f['letra'] ?? '')));
            if (! $c) {
                $errores[] = "Código desconocido: «{$codigo}».";
            } elseif ($letra !== '' && $letra !== $c->clave) {   // 2026-12-21 (A8): CODIGO y CLAVE de RH deben decir lo mismo
                $errores[] = "El código {$codigo} es «{$c->clave}», pero la clave dice «{$letra}».";
            }
        }

        $hora = trim((string) ($f['hora_llegada'] ?? ''));
        if ($hora !== '' && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $hora)) {
            $errores[] = "Hora de llegada inválida: «{$hora}» (HH:MM).";
        }
        $salida = trim((string) ($f['hora_salida'] ?? ''));
        if ($salida !== '' && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $salida)) {
            $errores[] = "Hora de salida inválida: «{$salida}» (HH:MM).";
        }
        $minutos = trim((string) ($f['minutos_retardo'] ?? ''));
        if ($minutos !== '' && (! ctype_digit($minutos) || (int) $minutos > 1440)) {
            $errores[] = "Minutos de retardo inválidos: «{$minutos}».";
        }

        $dep = $f['departamento_id'] ?? null;
        $departamentoId = $dep !== null && $dep !== '' ? (ctype_digit((string) $dep) ? (int) $dep : -1) : null;
        if ($departamentoId !== null && ! $this->recordar("d|{$departamentoId}", fn () => Departamento::areas()->whereKey($departamentoId)->exists())) {
            $errores[] = "No existe el área {$dep}.";
        }
        $areaCaptura = trim((string) ($f['area_captura'] ?? ''));
        if ($departamentoId === null && $areaCaptura !== '') {   // 2026-12-21 (A8): AREA_CAPTURA de RH, por nombre
            $departamentoId = $this->recordar('n|'.Departamento::normalizarNombre($areaCaptura), fn () => Departamento::areaPorNombre($areaCaptura)?->id);
            if ($departamentoId === null) {
                $errores[] = "No existe el área de captura «{$areaCaptura}».";
            }
        }
        if ($departamentoId === null && $empleado && $fecha) {
            $departamentoId = $empleado->departamentoEn($fecha);
        }
        if (! $usuario->tienePermiso('asistencia.todas_las_areas')) {
            if ($fuente === 'rh') {
                $errores[] = 'Solo RH puede importar como RH.';
            } elseif (! $usuario->puedeAtenderDepartamento($departamentoId, true)) {
                $errores[] = 'Esa persona o área no está entre tus áreas autorizadas.';
            }
        }

        if (! $errores && $this->diaCerrado($empleado->id, $departamentoId, $fecha)) {
            $errores[] = "El día {$d->format('d/m/Y')} está cerrado para esa área: hay que reabrirlo antes de importarlo.";
        }

        if ($errores) {
            return [null, $errores];
        }

        return [[
            'empleado' => $empleado,
            'fecha' => $fecha,
            'codigo_id' => $c->id,
            'datos' => [
                'codigo' => $c->clave,
                'departamento_id' => $departamentoId,
                'hora_llegada' => $hora !== '' ? $hora : null,
                'hora_salida' => $salida !== '' ? $salida : null,
                'minutos_retardo' => (int) $minutos,
                'observaciones' => filled($f['observaciones'] ?? null) ? mb_substr((string) $f['observaciones'], 0, 500) : null,
                'clave_origen' => $this->claveOrigen($f, $fuente, $empleado->id, $fecha, $c->clave),
                'datos_origen' => $f,
            ],
        ], []];
    }

    private function claveOrigen(array $f, string $fuente, int $empleadoId, string $fecha, string $clave): string
    {
        return filled($f['clave_origen'] ?? null)
            ? mb_substr((string) $f['clave_origen'], 0, 128)
            : hash('sha256', implode('|', [$fuente, $empleadoId, $fecha, $clave]));
    }

    private function buscarCodigo($codigos, mixed $codigo): ?CodigoAsistencia
    {
        $codigo = trim((string) $codigo);
        if ($codigo === '') {
            return null;
        }

        return ctype_digit($codigo)
            ? $codigos->firstWhere('numero', (int) $codigo)
            : $codigos->firstWhere('clave', strtoupper($codigo));
    }

    /** El registro ya dice lo mismo (código, horas, minutos y notas): no hay nada que cambiar. Si RH toma un día del área, sí cambia. */
    private function esIgual(AsistenciaDiaria $actual, int $codigoId, array $d, string $fuente): bool
    {
        if ($fuente === 'rh' && $actual->fuente !== 'rh') {
            return false;
        }
        $hora = fn ($h) => filled($h) ? substr((string) $h, 0, 5) : null;

        return $actual->codigo_asistencia_id === $codigoId
            && $hora($actual->hora_llegada) === $hora($d['hora_llegada'] ?? null)
            && $hora($actual->hora_salida) === $hora($d['hora_salida'] ?? null)
            && (int) $actual->minutos_retardo === (int) ($d['minutos_retardo'] ?? 0)
            && (! filled($d['observaciones'] ?? null) || $d['observaciones'] === $actual->observaciones);
    }

    private function diaCerrado(int $empleadoId, ?int $departamentoId, string $fecha): bool
    {
        if (AsistenciaDiaria::where('empleado_id', $empleadoId)->where('fecha', $fecha)->where('estatus_validacion', 'cerrado')->exists()) {
            return true;
        }

        return $departamentoId !== null && $this->recordar("c|{$departamentoId}|{$fecha}",
            fn () => CierreAsistencia::where('departamento_id', $departamentoId)->where('fecha', $fecha)->where('estatus', 'cerrado')->exists());
    }

    private function fuenteRegistro(string $fuenteLote, ?User $usuario): string
    {
        if ($fuenteLote !== 'api') {
            return $fuenteLote;
        }

        return $usuario?->tienePermiso('asistencia.todas_las_areas') ? 'rh' : 'area';
    }

    private function recordar(string $llave, callable $consulta): mixed
    {
        if (! array_key_exists($llave, $this->memoria)) {
            $this->memoria[$llave] = $consulta();
        }

        return $this->memoria[$llave];
    }
}
