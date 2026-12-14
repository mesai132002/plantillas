<?php

namespace App\Providers;

use App\Console\ProteccionBaseOficial;
use App\Domains\Seguridad\Models\TokenAcceso;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        // 2026-12-08: los tokens de la API viven en «tokens_acceso» (todas las tablas en español).
        Sanctum::usePersonalAccessTokenModel(TokenAcceso::class);

        // 2026-12-11 (H13): artisan no borra ni deshace migraciones en la base oficial. Reglas: App\Console\ProteccionBaseOficial.
        if ($this->app->runningInConsole() && ! $this->app->runningUnitTests()
            && ProteccionBaseOficial::debeProhibir($_SERVER['argv'] ?? [], (string) config('database.default'), (array) config('database.connections'))) {
            DB::prohibitDestructiveCommands();
        }
    }
}
