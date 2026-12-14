<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * «migrate --seed» de tu base PERSONAL (2026-12-08): catálogos + datos sintéticos de muestra.
 * NUNCA en la oficial: ahí solo  db:seed --class=CatalogosSeeder --database=pgsql_oficial  (DatosSinteticosSeeder además se niega).
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([CatalogosSeeder::class, DatosSinteticosSeeder::class]);
    }
}
