<?php

namespace App\Domains\Asistencia\Services;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\AsistenciaHistorial;
use App\Domains\Asistencia\Models\CierreAsistencia;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Seguridad\Services\Bitacora;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * La ÚNICA puerta para escribir asistencia_diaria (2026-12-08). La usan la API, el importador y (pronto) la pantalla /asistencia.
 *
 * Reglas (arquitectura §5.3 y decisiones de Ivan del 2026-12-08):
 * - Un registro por persona y día. RH gana: lo de RH reemplaza lo del área (y lo del área queda COMPLETO en el historial); lo del
 *   área, el reloj o el sistema NO reemplaza lo de RH (el intento queda en el historial como «rechazado_rh»: la colisión se guarda).
 * - RH y los jefes de área pueden poner, cambiar o quitar registros; cada cambio deja quién, qué había, qué quedó y por qué.
 *   «capturado_por» es quien lo puso primero; «modificado_por», el último que lo movió.
 * - Cambiar un registro lo regresa a «capturado» (hay que validarlo otra vez). Solo lo VALIDADO cuenta para la nómina.
 * - Un día cerrado (cierres_asistencia, o el registro en «cerrado») no se toca hasta reabrirlo.
 * Los permisos (quién puede llamar a cada cosa) los revisa quien llama: controladores con «permiso:…» y User::puedeAtenderDepartamento.
 */
class RegistroAsistencia
{
    public function __construct(private Bitacora $bitacora) {}

    /**
     * Pone o corrige el código de una persona en un día.
     *
     * @param  array{codigo:string|int, fuente:string, departamento_id?:?int, hora_llegada?:?string, hora_salida?:?string, minutos_retardo?:int,
     *               es_automatico?:bool, observaciones?:?string, clave_origen?:?string, lote_id?:?int, datos_origen?:?array}  $datos
     *               codigo: clave (A, F, B…) o número (1-13; el 12 «PED» y el 13 «PEH» son los permisos, A6). fuente: area | rh | reloj | sistema.
     * @return array{resultado:string, registro:?AsistenciaDiaria}  resultado: creado | corregido | reemplazado_rh | rechazado_rh | duplicado
     */
    public function guardar(Empleado $empleado, string $fecha, array $datos, ?User $usuario, ?string $motivo = null): array
    {
        $codigo = $this->codigo($datos['codigo']);
        $fuente = $datos['fuente'];
        if (! in_array($fuente, ['area', 'rh', 'reloj', 'sistema'], true)) {
            throw new DomainException("Fuente inválida: {$fuente}.");
        }

        return DB::transaction(function () use ($empleado, $fecha, $datos, $usuario, $motivo, $codigo, $fuente) {
            $clave = $datos['clave_origen'] ?? null;
            if ($clave !== null && AsistenciaDiaria::where('clave_origen', $clave)->exists()) {
                return ['resultado' => 'duplicado', 'registro' => null];
            }

            $nuevo = [
                'codigo_asistencia_id' => $codigo->id,
                'fuente' => $fuente,
                'departamento_id' => $datos['departamento_id'] ?? null,
                'hora_llegada' => $datos['hora_llegada'] ?? null,
                'hora_salida' => $datos['hora_salida'] ?? null,
                'minutos_retardo' => (int) ($datos['minutos_retardo'] ?? 0),
                'es_automatico' => (bool) ($datos['es_automatico'] ?? false),
                'observaciones' => $datos['observaciones'] ?? null,
                'clave_origen' => $clave,
                'lote_id' => $datos['lote_id'] ?? null,
                'datos_origen' => $datos['datos_origen'] ?? null,
                'estatus_validacion' => 'capturado',
                'validado_por' => null,
                'validado_en' => null,
                'modificado_por' => $usuario?->id,
            ];

            $actual = AsistenciaDiaria::where('empleado_id', $empleado->id)->where('fecha', $fecha)->lockForUpdate()->first();
            $this->revisarQueNoEsteCerrado($actual, $nuevo['departamento_id'] ?? $actual?->departamento_id, $fecha);

            if ($actual === null) {
                $registro = AsistenciaDiaria::create($nuevo + ['empleado_id' => $empleado->id, 'fecha' => $fecha, 'capturado_por' => $usuario?->id]);
                $this->historial($registro->id, $empleado->id, $fecha, 'creado', null, $this->foto($registro), $motivo, $usuario);

                return ['resultado' => 'creado', 'registro' => $registro];
            }

            if ($actual->fuente === 'rh' && $fuente !== 'rh') {
                // RH gana: no se reemplaza, pero el intento queda guardado (colisión).
                $this->historial($actual->id, $empleado->id, $fecha, 'rechazado_rh', $this->foto($actual),
                    ['codigo' => $codigo->clave] + array_intersect_key($nuevo, array_flip(['fuente', 'departamento_id', 'hora_llegada', 'hora_salida', 'clave_origen', 'lote_id'])),
                    $motivo ?? 'Ya hay un registro de RH para ese día', $usuario);

                return ['resultado' => 'rechazado_rh', 'registro' => $actual];
            }

            $antes = $this->foto($actual);
            $accion = ($fuente === 'rh' && $actual->fuente !== 'rh') ? 'reemplazado_rh' : 'corregido';
            if ($accion === 'corregido' && $actual->estatus_validacion === 'validado' && ! filled($motivo)) {
                throw new DomainException('Para cambiar un registro ya validado hay que escribir el motivo.');
            }
            if ($clave === null) {
                unset($nuevo['clave_origen']);   // una corrección a mano conserva la clave de la fila original
            }
            $actual->update($nuevo);
            $this->historial($actual->id, $empleado->id, $fecha, $accion, $antes, $this->foto($actual), $motivo, $usuario);

            return ['resultado' => $accion, 'registro' => $actual];
        });
    }

    /** Quita el registro de un día (RH o jefe de área). Pide motivo; los datos quedan completos en el historial. */
    public function quitar(AsistenciaDiaria $registro, ?User $usuario, string $motivo): void
    {
        if (! filled($motivo)) {
            throw new DomainException('Para quitar un registro hay que escribir el motivo.');
        }
        DB::transaction(function () use ($registro, $usuario, $motivo) {
            $this->revisarQueNoEsteCerrado($registro, $registro->departamento_id, $registro->fecha->format('Y-m-d'));
            $this->historial($registro->id, $registro->empleado_id, $registro->fecha->format('Y-m-d'), 'quitado', $this->foto($registro), null, $motivo, $usuario);
            $this->bitacora->registrar('asistencia.registro_quitado', 'asistencia_diaria', $registro->id,
                ['empleado_id' => $registro->empleado_id, 'fecha' => $registro->fecha->format('Y-m-d')], $motivo);
            $registro->delete();
        });
    }

    /** Valida un registro: desde aquí cuenta para la nómina (faltas, retardos). */
    public function validar(AsistenciaDiaria $registro, User $usuario): AsistenciaDiaria
    {
        return DB::transaction(function () use ($registro, $usuario) {
            if ($registro->estatus_validacion === 'cerrado') {
                throw new DomainException('El día está cerrado.');
            }
            if ($registro->estatus_validacion === 'validado') {
                return $registro;
            }
            $antes = $this->foto($registro);
            $registro->update(['estatus_validacion' => 'validado', 'validado_por' => $usuario->id, 'validado_en' => now()]);
            $this->historial($registro->id, $registro->empleado_id, $registro->fecha->format('Y-m-d'), 'validado', $antes, $this->foto($registro), null, $usuario);

            return $registro;
        });
    }

    public function codigo(string|int $codigo): CodigoAsistencia
    {
        $q = CodigoAsistencia::where('activo', true);
        $c = is_int($codigo) || ctype_digit((string) $codigo)
            ? $q->where('numero', (int) $codigo)->first()
            : $q->where('clave', strtoupper(trim((string) $codigo)))->first();
        if (! $c) {
            throw new DomainException("Código de asistencia desconocido: {$codigo}.");
        }

        return $c;
    }

    private function revisarQueNoEsteCerrado(?AsistenciaDiaria $registro, ?int $departamentoId, string $fecha): void
    {
        $cerrado = ($registro?->estatus_validacion === 'cerrado')
            || ($departamentoId && CierreAsistencia::where('departamento_id', $departamentoId)->where('fecha', $fecha)->where('estatus', 'cerrado')->exists());
        if ($cerrado) {
            throw new DomainException("El día {$fecha} está cerrado para esa área: hay que reabrirlo (con motivo) antes de cambiarlo.");
        }
    }

    /** Lo que se guarda del registro en el historial (sin datos personales: solo ids y códigos). */
    private function foto(AsistenciaDiaria $r): array
    {
        $r->load('codigo');   // load (no loadMissing): después de un cambio el código cargado ya sería el anterior

        return [
            'codigo' => $r->codigo?->clave, 'fuente' => $r->fuente, 'departamento_id' => $r->departamento_id,
            'hora_llegada' => $r->hora_llegada, 'hora_salida' => $r->hora_salida, 'minutos_retardo' => $r->minutos_retardo, 'es_automatico' => (bool) $r->es_automatico,
            'estatus_validacion' => $r->estatus_validacion, 'observaciones' => $r->observaciones, 'clave_origen' => $r->clave_origen,
            'lote_id' => $r->lote_id, 'capturado_por' => $r->capturado_por, 'modificado_por' => $r->modificado_por,
            'validado_por' => $r->validado_por,
        ];
    }

    private function historial(?int $registroId, int $empleadoId, string $fecha, string $accion, ?array $antes, ?array $despues, ?string $motivo, ?User $usuario): void
    {
        AsistenciaHistorial::create([
            'asistencia_diaria_id' => $registroId, 'empleado_id' => $empleadoId, 'fecha' => $fecha, 'accion' => $accion,
            'datos_anteriores' => $antes, 'datos_nuevos' => $despues, 'motivo' => $motivo, 'usuario_id' => $usuario?->id,
            'created_at' => now(),
        ]);
    }
}
