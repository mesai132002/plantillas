<?php

namespace App\Domains\Seguridad\Services;

use App\Domains\Seguridad\Models\EventoBitacora;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bitácora encadenada (2026-12-08; antes AuditLogger sobre «audit_events»). Cada evento guarda el hash del anterior y su propio
 * HMAC (con APP_KEY): si alguien altera o quita un evento, la cadena deja de cuadrar. La tabla es de solo-agregar (disparador
 * rechazar_cambios_solo_agregar); la única forma de borrar es «artisan bitacora:depurar», que antes respalda a un archivo.
 *
 *     app(Bitacora::class)->registrar('asistencia.lote_aplicado', 'lote_asistencia', $lote->id, ['filas' => 12]);
 *
 * Nunca guardar en «datos» contraseñas, CURP, RFC, NSS ni CLABE.
 *
 * FIRMA (2026-12-11, hallazgo H12). La columna «datos» es jsonb, y PostgreSQL guarda sus llaves en OTRO orden (por largo y
 * alfabeto), así que lo que se lee de la base ya no era lo que se firmó. Desde esta fecha se firma una forma canónica: llaves
 * ordenadas en todos los niveles (canonico()), la cuenta que lo hizo (usuario_id) y la marca «firma: 2». Con eso la cadena se
 * comprueba leyendo solo la base: verificarCadena() y «artisan bitacora:verificar».
 * Los eventos de antes se firmaron con firmarAnterior(): los de «datos» con una sola llave (o ninguna) se comprueban igual; los
 * de varias llaves ya no se pueden comprobar (salen como «sin comprobar», nunca como alterados). No se vuelven a firmar: la
 * tabla es de solo-agregar y volver a firmar quitaría el sentido de la cadena.
 */
class Bitacora
{
    public const SIN_ANTERIOR = '0000000000000000000000000000000000000000000000000000000000000000';

    public function registrar(string $accion, string $entidadTipo, string|int|null $entidadId, array $datos = [], ?string $motivo = null): EventoBitacora
    {
        return DB::transaction(function () use ($accion, $entidadTipo, $entidadId, $datos, $motivo) {
            // Un escritor a la vez sobre la cadena (dentro de la transacción de PostgreSQL).
            DB::select("SELECT pg_advisory_xact_lock(hashtext('plantillas_bitacora'))");
            $anterior = EventoBitacora::query()->orderByDesc('id')->value('hash_evento') ?? self::SIN_ANTERIOR;
            $creado = now()->utc()->format('Y-m-d\\TH:i:s.u\\Z');
            $usuario = auth()->id();
            $hash = self::firmar($accion, $entidadTipo, (string) $entidadId, $motivo, $datos, $anterior, $creado, $usuario);

            return EventoBitacora::create([
                'usuario_id' => $usuario, 'accion' => $accion, 'entidad_tipo' => $entidadTipo, 'entidad_id' => (string) $entidadId,
                'motivo' => $motivo, 'datos' => $datos, 'hash_anterior' => $anterior, 'hash_evento' => $hash, 'created_at' => $creado,
            ]);
        });
    }

    /** Firma vigente (2026-12-11): forma canónica, con la cuenta y la marca «firma: 2». */
    public static function firmar(string $accion, string $entidadTipo, string $entidadId, ?string $motivo, array $datos, string $anterior, string $creado, ?int $usuarioId = null): string
    {
        $canonico = self::json(self::canonico(['firma' => 2, 'accion' => $accion, 'entidad_tipo' => $entidadTipo, 'entidad_id' => $entidadId,
            'usuario_id' => $usuarioId, 'motivo' => $motivo, 'datos' => $datos, 'hash_anterior' => $anterior, 'created_at' => $creado]));

        return hash_hmac('sha256', $canonico, (string) config('app.key'));
    }

    /** Firma de los eventos escritos antes del 2026-12-11 (sin ordenar llaves ni cuenta). Solo para comprobarlos. */
    public static function firmarAnterior(string $accion, string $entidadTipo, string $entidadId, ?string $motivo, array $datos, string $anterior, string $creado): string
    {
        $texto = self::json(['accion' => $accion, 'entidad_tipo' => $entidadTipo, 'entidad_id' => $entidadId, 'motivo' => $motivo,
            'datos' => $datos, 'hash_anterior' => $anterior, 'created_at' => $creado]);

        return hash_hmac('sha256', $texto, (string) config('app.key'));
    }

    /**
     * Llaves ordenadas (como texto) en todos los niveles; las listas conservan su orden. Así da lo mismo el orden en que llegaron
     * los datos o el que les dio jsonb.
     */
    public static function canonico(mixed $valor): mixed
    {
        if (! is_array($valor)) {
            return $valor;
        }
        if (! array_is_list($valor)) {
            ksort($valor, SORT_STRING);
        }

        return array_map(self::canonico(...), $valor);
    }

    /**
     * Comprueba la firma de un evento tal como está en la base.
     * 'vigente' = firma de hoy · 'anterior' = firma de antes del 2026-12-11 · 'no_coincide' = ninguna de las dos.
     */
    public static function comprobar(EventoBitacora $e): string
    {
        $creado = Carbon::parse($e->getRawOriginal('created_at'))->utc()->format('Y-m-d\\TH:i:s.u\\Z');
        $base = [$e->accion, $e->entidad_tipo, (string) $e->entidad_id, $e->motivo, $e->datos ?? [], $e->hash_anterior, $creado];

        return match (true) {
            hash_equals($e->hash_evento, self::firmar(...[...$base, $e->usuario_id])) => 'vigente',
            hash_equals($e->hash_evento, self::firmarAnterior(...$base)) => 'anterior',
            default => 'no_coincide',
        };
    }

    /**
     * Recorre toda la bitácora en orden y revisa (solo lectura):
     *  - eslabones: cada evento apunta al hash del anterior; el primero, a ceros o al último borrado por una depuración
     *    («bitacora.depurada» guarda ultimo_hash).
     *  - firmas: 'vigente' o 'anterior' están bien. Si no coincide: ANTES del primer evento con firma vigente es «sin comprobar»
     *    (firma de antes con varias llaves, ver arriba); DESPUÉS es «no_coincide» (alguien cambió el evento o el APP_KEY es otro).
     *
     * @return array{total:int, vigente:int, anterior:int, sin_comprobar:list<int>, no_coincide:list<int>, eslabones_rotos:list<int>}
     */
    public static function verificarCadena(): array
    {
        $r = ['total' => 0, 'vigente' => 0, 'anterior' => 0, 'sin_comprobar' => [], 'no_coincide' => [], 'eslabones_rotos' => []];
        $cortes = EventoBitacora::where('accion', 'bitacora.depurada')->get()
            ->map(fn ($e) => $e->datos['ultimo_hash'] ?? null)->filter()->values()->all();
        $previo = null;
        $hayVigente = false;

        EventoBitacora::query()->chunkById(500, function ($eventos) use (&$r, &$previo, &$hayVigente, $cortes) {
            foreach ($eventos as $e) {
                $r['total']++;
                $enlaza = ($previo !== null && hash_equals($previo, $e->hash_anterior))
                    || ($previo === null && $e->hash_anterior === self::SIN_ANTERIOR)
                    || in_array($e->hash_anterior, $cortes, true);
                if (! $enlaza) {
                    $r['eslabones_rotos'][] = $e->id;
                }

                $estado = self::comprobar($e);
                if ($estado === 'vigente') {
                    $r['vigente']++;
                    $hayVigente = true;
                } elseif ($estado === 'anterior') {
                    $r['anterior']++;
                } else {
                    $r[$hayVigente ? 'no_coincide' : 'sin_comprobar'][] = $e->id;
                }
                $previo = $e->hash_evento;
            }
        });

        return $r;
    }

    private static function json(array $valor): string
    {
        return json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
