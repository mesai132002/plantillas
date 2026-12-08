<?php
namespace Database\Seeders;

use App\Models\{AttendanceCode, Permission, Role};
use Illuminate\Database\Seeder;

/**
 * SOLO catálogos (2026-12-07): permisos, el rol de administrador técnico y los 11 códigos de asistencia.
 * Es el que se corre en la base OFICIAL (192.168.5.197, «plantillas»):
 *     herd php artisan db:seed --class=CatalogosSeeder --database=pgsql_oficial
 * NUNCA correr DatabaseSeeder en la oficial: crea la cuenta de demostración (su contraseña está en el README) y datos de
 * muestra, porque la laptop siempre es APP_ENV=local aunque apunte a la oficial.
 * Se puede correr dos veces (firstOrCreate): no duplica ni cambia lo que ya existe.
 */
class CatalogosSeeder extends Seeder
{
    public function run(): void
    {
        $perms = ['hr.read', 'hr.write', 'attendance.read', 'attendance.import', 'payroll.create', 'payroll.calculate',
            'payroll.submit', 'payroll.approve', 'payroll.lock', 'treasury.dispersion', 'cfdi.issue', 'accounting.post'];
        foreach ($perms as $p) {
            Permission::firstOrCreate(['code' => $p], ['description' => $p]);
        }

        // (Pendiente, ArquitecturaSING.md §6.1) el administrador técnico NO debería aprobar ni dispersar; hoy recibe todos los
        // permisos como en DatabaseSeeder. Al definir los roles reales (RH, Nómina, Tesorería…) se reparte aquí.
        $role = Role::firstOrCreate(['code' => 'system_admin'], ['name' => 'Administrador técnico', 'description' => 'Administración de plataforma; no implica aprobación financiera.']);
        $role->permissions()->syncWithoutDetaching(Permission::whereIn('code', $perms)->pluck('id'));

        $codigos = [[1, 'A', 'Asistió'], [2, 'F', 'Falta'], [3, 'I', 'Incapacidad'], [4, 'C', 'Comisión'], [5, 'P', 'Pendiente'],
            [6, 'DF', 'Día festivo'], [7, 'B', 'Ya no está en departamento'], [8, 'D', 'Descanso 6° y 7° Día'], [9, 'V', 'Vacaciones'],
            [10, 'R', 'Retardo'], [11, 'DE', 'Día económico']];
        foreach ($codigos as [$code, $key, $label]) {
            AttendanceCode::firstOrCreate(['code' => $code], ['short_key' => $key, 'label' => $label, 'payroll_effect' => 'review_only', 'active' => true]);
        }
    }
}
