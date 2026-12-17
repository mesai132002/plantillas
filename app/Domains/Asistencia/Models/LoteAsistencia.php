<?php

namespace App\Domains\Asistencia\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Un archivo o envío de asistencia (área, RH, reloj o API) y su resultado. */
class LoteAsistencia extends Model
{
    protected $table = 'lotes_asistencia';
    protected $guarded = ['id'];
    protected $casts = ['aplicado_en' => 'datetime', 'filas_total' => 'integer', 'filas_aplicadas' => 'integer',
        'filas_duplicadas' => 'integer', 'filas_con_error' => 'integer', 'conflictos' => 'integer',
        'subido_por' => 'integer', 'aplicado_por' => 'integer'];

    /**
     * Lo que se lee en la pastilla del lote (2026-12-16, A3d). «Descartado» = rechazado sin filas con error (ImportadorAsistencia::descartar).
     *
     * @return array{texto:string, tipo:string}  tipo para x-ui.estatus
     */
    public function estadoVisible(): array
    {
        return match (true) {
            $this->estatus === 'aplicado' => ['texto' => 'Aplicado', 'tipo' => 'ok'],
            $this->estatus === 'validado' => ['texto' => 'Listo para aplicar', 'tipo' => 'pendiente'],
            $this->estatus === 'rechazado' && $this->filas_con_error === 0 => ['texto' => 'Descartado', 'tipo' => 'revision'],
            $this->estatus === 'rechazado' => ['texto' => 'Con errores', 'tipo' => 'revision'],
            default => ['texto' => 'Recibido', 'tipo' => 'pendiente'],
        };
    }

    public function filas(): HasMany
    {
        return $this->hasMany(LoteAsistenciaFila::class, 'lote_id');
    }
}
