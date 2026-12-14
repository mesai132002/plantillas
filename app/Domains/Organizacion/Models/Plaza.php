<?php

namespace App\Domains\Organizacion\Models;

use App\Domains\Personal\Models\Nombramiento;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Plaza presupuestal (ocupada | vacante | congelada). */
class Plaza extends Model
{
    use SoftDeletes;

    protected $table = 'plazas';
    protected $guarded = ['id'];

    public function puesto(): BelongsTo
    {
        return $this->belongsTo(Puesto::class);
    }

    public function departamento(): BelongsTo
    {
        return $this->belongsTo(Departamento::class);
    }

    public function nivelSalarial(): BelongsTo
    {
        return $this->belongsTo(NivelSalarial::class);
    }

    public function nombramientos(): HasMany
    {
        return $this->hasMany(Nombramiento::class);
    }
}
