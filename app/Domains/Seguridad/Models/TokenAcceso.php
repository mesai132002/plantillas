<?php

namespace App\Domains\Seguridad\Models;

use Laravel\Sanctum\PersonalAccessToken;

/** Tokens de la API (Sanctum) en la tabla «tokens_acceso». Se registra en AppServiceProvider. */
class TokenAcceso extends PersonalAccessToken
{
    protected $table = 'tokens_acceso';
}
