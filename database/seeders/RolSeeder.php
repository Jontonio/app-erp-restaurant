<?php

namespace Database\Seeders;

use App\Enums\Permiso;
use App\Enums\Rol;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles y permisos comunes a la plataforma (empresa_id nulo). La asignación a cada
 * usuario sí queda dentro de su empresa. Se puede ejecutar en cada despliegue.
 */
class RolSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Permiso::cases() as $permiso) {
            Permission::query()->firstOrCreate(['name' => $permiso->value, 'guard_name' => 'web']);
        }

        foreach (Rol::cases() as $rol) {
            Role::query()
                ->firstOrCreate(['empresa_id' => null, 'name' => $rol->value, 'guard_name' => 'web'])
                ->syncPermissions(array_column($rol->permisos(), 'value'));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
