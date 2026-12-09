<?php

namespace App\Domains\Asistencia\Models;

use Illuminate\Database\Eloquent\Model;

/** Los 11 códigos del sistema de asistencia (A, F, I, C, P, DF, B, D, V, R, DE). */
class CodigoAsistencia extends Model
{
    protected $table = 'codigos_asistencia';
    protected $guarded = ['id'];
    protected $casts = ['cuenta_como_asistencia' => 'boolean', 'descuenta_en_nomina' => 'boolean', 'cuenta_como_retardo' => 'boolean', 'requiere_documento' => 'boolean', 'activo' => 'boolean'];

    /** id del código por su clave (A, F, B…). */
    public static function idDe(string $clave): int
    {
        return (int) static::where('clave', $clave)->valueOrFail('id');
    }
}
