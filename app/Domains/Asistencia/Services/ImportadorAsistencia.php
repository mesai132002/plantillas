<?php

namespace App\Domains\Asistencia\Services;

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
 * Importación de asistencia en dos pasos (2026-12-08; arquitectura §5.2-5.4):
 *   1) REVISIÓN: el lote y cada fila se guardan con sus errores (lotes_asistencia / lote_asistencia_filas).
 *   2) APLICACIÓN: si NINGUNA fila tiene error, se aplican todas con RegistroAsistencia en una sola transacción; si una falla, no
 *      se aplica ninguna («todo o nada») y el lote queda «rechazado» con el motivo en su fila.
 * La misma fila no entra dos veces (clave_origen) y el mismo archivo tampoco (hash_archivo).
 *
 * Fila (JSON o una fila de CSV ya leída), SIN nombres: numero_empleado, fecha (AAAA-MM-DD), codigo (1-11 o A, F, B…),
 * departamento_id (opcional: si falta, el área de su nombramiento), hora_llegada (HH:MM o HH:MM:SS), minutos_retardo,
 * observaciones, clave_origen (opcional; si falta se calcula).
 * Quien importa como «area» solo puede traer filas de sus áreas (usuario_departamento).
 */
class ImportadorAsistencia
{
    public function __construct(private RegistroAsistencia $registro, private Bitacora $bitacora) {}

    /** @param  list<array<string,mixed>>  $filas */
    public function importar(array $filas, string $fuente, User $usuario, ?string $nombreArchivo = null, ?string $hashArchivo = null): LoteAsistencia
    {
        if (! in_array($fuente, ['area', 'rh', 'reloj', 'api'], true)) {
            throw new DomainException("Fuente inválida: {$fuente}.");
        }
        if ($hashArchivo && ($previo = LoteAsistencia::where('hash_archivo', $hashArchivo)->first())) {
            throw new DomainException("Ese archivo ya se recibió (lote #{$previo->id}, {$previo->estatus}).");
        }

        // 1) Revisión
        [$lote, $preparadas] = DB::transaction(function () use ($filas, $fuente, $usuario, $nombreArchivo, $hashArchivo) {
            $lote = LoteAsistencia::create(['fuente' => $fuente, 'nombre_archivo' => $nombreArchivo, 'hash_archivo' => $hashArchivo,
                'estatus' => 'recibido', 'filas_total' => count($filas), 'subido_por' => $usuario->id]);
            $preparadas = [];
            $errores = 0;
            foreach (array_values($filas) as $i => $fila) {
                [$lista, $problemas] = $this->revisarFila((array) $fila, $fuente, $usuario);
                $registro = LoteAsistenciaFila::create(['lote_id' => $lote->id, 'numero_fila' => $i + 1, 'datos' => (array) $fila,
                    'errores' => $problemas ?: null, 'estatus' => $problemas ? 'error' : 'valida']);
                if ($problemas) {
                    $errores++;
                } else {
                    $preparadas[] = [$registro, $lista];
                }
            }
            $lote->update(['filas_con_error' => $errores, 'estatus' => $errores ? 'rechazado' : 'validado']);

            return [$lote, $preparadas];
        });

        if ($lote->estatus === 'rechazado') {
            $this->bitacora->registrar('asistencia.lote_rechazado', 'lote_asistencia', $lote->id,
                ['fuente' => $fuente, 'filas' => $lote->filas_total, 'con_error' => $lote->filas_con_error]);

            return $lote->fresh();
        }

        // 2) Aplicación: todo o nada
        $fuenteRegistro = $fuente === 'api' ? ($usuario->tienePermiso('asistencia.todas_las_areas') ? 'rh' : 'area') : $fuente;
        $falla = null;
        try {
            $conteo = DB::transaction(function () use ($preparadas, $fuenteRegistro, $usuario, $lote, &$falla) {
                $c = ['aplicadas' => 0, 'duplicadas' => 0, 'conflictos' => 0];
                foreach ($preparadas as [$fila, $p]) {
                    $falla = $fila;
                    $r = $this->registro->guardar($p['empleado'], $p['fecha'], $p['datos'] + ['fuente' => $fuenteRegistro, 'lote_id' => $lote->id], $usuario);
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
                $lote->update(['estatus' => 'aplicado', 'filas_aplicadas' => $c['aplicadas'], 'filas_duplicadas' => $c['duplicadas'],
                    'conflictos' => $c['conflictos'], 'aplicado_por' => $usuario->id, 'aplicado_en' => now()]);

                return $c;
            });
        } catch (DomainException $e) {
            $falla?->update(['estatus' => 'error', 'errores' => [$e->getMessage()]]);
            $lote->update(['estatus' => 'rechazado', 'filas_con_error' => 1]);
            $this->bitacora->registrar('asistencia.lote_rechazado', 'lote_asistencia', $lote->id,
                ['fuente' => $fuente, 'fila' => $falla?->numero_fila], $e->getMessage());

            return $lote->fresh();
        }

        $this->bitacora->registrar('asistencia.lote_aplicado', 'lote_asistencia', $lote->id, ['fuente' => $fuente] + $conteo);

        return $lote->fresh();
    }

    /** @return array{0:?array, 1:list<string>} [datos listos para guardar, errores] */
    private function revisarFila(array $f, string $fuente, User $usuario): array
    {
        $errores = [];
        $numero = trim((string) ($f['numero_empleado'] ?? ''));
        $empleado = $numero !== '' ? Empleado::where('numero_empleado', $numero)->first() : null;
        if ($numero === '') {
            $errores[] = 'Falta numero_empleado.';
        } elseif (! $empleado) {
            $errores[] = "No existe el número de empleado {$numero}.";
        }

        $fecha = (string) ($f['fecha'] ?? '');
        $d = \DateTime::createFromFormat('!Y-m-d', $fecha);
        if (! $d || $d->format('Y-m-d') !== $fecha) {
            $errores[] = 'Fecha inválida (AAAA-MM-DD).';
            $fecha = null;
        }

        $codigo = $f['codigo'] ?? null;
        $c = null;
        if ($codigo === null || $codigo === '') {
            $errores[] = 'Falta el código.';
        } else {
            $q = CodigoAsistencia::where('activo', true);
            $c = ctype_digit((string) $codigo) ? $q->where('numero', (int) $codigo)->first() : $q->where('clave', strtoupper(trim((string) $codigo)))->first();
            if (! $c) {
                $errores[] = "Código desconocido: {$codigo}.";
            }
        }

        $hora = $f['hora_llegada'] ?? null;
        if ($hora !== null && $hora !== '' && ! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', (string) $hora)) {
            $errores[] = 'Hora de llegada inválida (HH:MM).';
        }

        $departamentoId = isset($f['departamento_id']) && $f['departamento_id'] !== '' ? (int) $f['departamento_id'] : null;
        if ($departamentoId !== null && ! Departamento::whereKey($departamentoId)->exists()) {
            $errores[] = "No existe el área {$departamentoId}.";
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

        if ($errores) {
            return [null, $errores];
        }

        return [[
            'empleado' => $empleado,
            'fecha' => $fecha,
            'datos' => [
                'codigo' => $c->clave,
                'departamento_id' => $departamentoId,
                'hora_llegada' => $hora ?: null,
                'minutos_retardo' => (int) ($f['minutos_retardo'] ?? 0),
                'observaciones' => isset($f['observaciones']) ? mb_substr((string) $f['observaciones'], 0, 500) : null,
                'clave_origen' => isset($f['clave_origen']) && $f['clave_origen'] !== ''
                    ? mb_substr((string) $f['clave_origen'], 0, 128)
                    : hash('sha256', implode('|', [$fuente, $empleado->id, $fecha, $c->clave])),
                'datos_origen' => $f,
            ],
        ], []];
    }
}
