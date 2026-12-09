<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Cuentas de prueba (2026-12-08: tabla «usuarios»). Nombres visiblemente sintéticos. */
class UserFactory extends Factory
{
    protected $model = \App\Models\User::class;

    public function definition(): array
    {
        return ['nombre' => 'USUARIO SINTETICO', 'email' => 'syn.'.Str::lower(Str::random(10)).'@example.test',
            'password' => Hash::make('sintetica-larga-123'), 'activo' => true, 'remember_token' => Str::random(10)];
    }
}
