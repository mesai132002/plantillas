<?php

namespace App\Domains\Seguridad\Services;

use App\Domains\Seguridad\Models\EventoBitacora;
use Illuminate\Support\Facades\DB;

/**
 * Bitácora encadenada (2026-12-08; antes AuditLogger sobre «audit_events»). Cada evento guarda el hash del anterior y su propio
 * HMAC (con APP_KEY): si alguien altera o quita un evento, la cadena deja de cuadrar. La tabla es de solo-agregar (disparador
 * rechazar_cambios_solo_agregar); la única forma de borrar es «artisan bitacora:depurar», que antes respalda a un archivo.
 *
 *     app(Bitacora::class)->registrar('asistencia.lote_aplicado', 'lote_asistencia', $lote->id, ['filas' => 12]);
 *
 * Nunca guardar en «datos» contraseñas, CURP, RFC, NSS ni CLABE.
 */
class Bitacora
{
    public function registrar(string $accion, string $entidadTipo, string|int|null $entidadId, array $datos = [], ?string $motivo = null): EventoBitacora
    {
        return DB::transaction(function () use ($accion, $entidadTipo, $entidadId, $datos, $motivo) {
            // Un escritor a la vez sobre la cadena (dentro de la transacción de PostgreSQL).
            DB::select("SELECT pg_advisory_xact_lock(hashtext('plantillas_bitacora'))");
            $anterior = EventoBitacora::query()->orderByDesc('id')->value('hash_evento') ?? str_repeat('0', 64);
            $creado = now()->utc()->format('Y-m-d\\TH:i:s.u\\Z');
            $hash = self::firmar($accion, $entidadTipo, (string) $entidadId, $motivo, $datos, $anterior, $creado);

            return EventoBitacora::create([
                'usuario_id' => auth()->id(), 'accion' => $accion, 'entidad_tipo' => $entidadTipo, 'entidad_id' => (string) $entidadId,
                'motivo' => $motivo, 'datos' => $datos, 'hash_anterior' => $anterior, 'hash_evento' => $hash, 'created_at' => $creado,
            ]);
        });
    }

    public static function firmar(string $accion, string $entidadTipo, string $entidadId, ?string $motivo, array $datos, string $anterior, string $creado): string
    {
        $canonico = json_encode(['accion' => $accion, 'entidad_tipo' => $entidadTipo, 'entidad_id' => $entidadId, 'motivo' => $motivo,
            'datos' => $datos, 'hash_anterior' => $anterior, 'created_at' => $creado], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $canonico, (string) config('app.key'));
    }
}
