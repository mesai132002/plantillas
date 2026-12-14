<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Dependiente extends Model
{
    use SoftDeletes;

    protected $table = 'empleado_dependientes';
    protected $guarded = ['id'];
    protected $casts = ['fecha_nacimiento' => 'date'];

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(Empleado::class);
    }
}
