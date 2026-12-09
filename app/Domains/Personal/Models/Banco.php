<?php

namespace App\Domains\Personal\Models;

use Illuminate\Database\Eloquent\Model;

class Banco extends Model
{
    protected $table = 'bancos';
    protected $guarded = ['id'];
    protected $casts = ['activo' => 'boolean'];
}
