<?php

namespace App\Domains\Organizacion\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Dependencia extends Model
{
    use SoftDeletes;

    protected $table = 'dependencias';
    protected $guarded = ['id'];
    protected $casts = ['activo' => 'boolean'];

    public function departamentos(): HasMany
    {
        return $this->hasMany(Departamento::class);
    }
}
