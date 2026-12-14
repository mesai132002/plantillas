<?php

namespace App\Domains\Asistencia\Models;

use App\Domains\Organizacion\Models\Departamento;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Horario por área (o general) con tolerancia y límite de retardo; antes estaban escritos en config/nomina.php. */
class Horario extends Model
{
    protected $table = 'horarios';
    protected $guarded = ['id'];
    protected $casts = ['vigente_desde' => 'date', 'vigente_hasta' => 'date'];

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(Departamento::class);
    }

    /** El horario vigente de un área en una fecha; si el área no tiene, el general (departamento_id null). */
    public static function vigente(?int $departamentoId, string $fecha): ?self
    {
        $q = fn ($dep) => static::query()
            ->where(fn ($w) => $dep === null ? $w->whereNull('departamento_id') : $w->where('departamento_id', $dep))
            ->where('vigente_desde', '<=', $fecha)
            ->where(fn ($w) => $w->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>=', $fecha))
            ->orderByDesc('vigente_desde')->first();

        return ($departamentoId ? $q($departamentoId) : null) ?? $q(null);
    }

    /** ¿La fecha es día de descanso? (descanso = «S,D», con L M X J V S D) */
    public function esDescanso(string $fecha): bool
    {
        $letra = ['D', 'L', 'M', 'X', 'J', 'V', 'S'][(int) date('w', strtotime($fecha))];

        return in_array($letra, array_map('trim', explode(',', (string) $this->descanso)), true);
    }
}
