<?php

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * Banks and Assessment Years had no permissions, so every signed-in employee could add, edit and
 * delete them. Creates their permissions on existing databases; only Admin holds them (give them to
 * another role from Role Management if needed).
 */
return new class extends Migration
{
    private const MODULES = ['banks', 'assessment_years'];

    public function up(): void
    {
        $created = collect();
        foreach (self::MODULES as $module) {
            foreach (PermissionSeeder::MODULES[$module] ?? [] as $action => $description) {
                $created->push(Permission::firstOrCreate(
                    ['name' => "{$module}.{$action}", 'guard_name' => 'web'],
                    ['module' => $module, 'description' => $description],
                ));
            }
        }

        Role::where('name', 'Admin')->where('guard_name', 'web')->first()?->givePermissionTo($created);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::whereIn('module', self::MODULES)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
