<?php

namespace App\Providers;

use App\Domains\Seguridad\Models\TokenAcceso;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // 2026-12-08: los tokens de la API viven en «tokens_acceso» (todas las tablas en español).
        Sanctum::usePersonalAccessTokenModel(TokenAcceso::class);
    }
}
