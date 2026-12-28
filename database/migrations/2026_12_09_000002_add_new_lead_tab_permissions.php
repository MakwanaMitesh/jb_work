<?php

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permissions for the new Lead tabs (File Submit, Bank Visit, Visit Query, Sanction, Sanction PDC,
 * Disbursement, Post Inspection, Subsidy Claim) on databases seeded before they existed. Admin keeps
 * holding every permission.
 */
return new class extends Migration
{
    private const MODULES = [
        'file_submit', 'bank_visit', 'visit_query', 'sanction', 'sanction_pdc', 'disbursement', 'post_inspection', 'subsidy_claim',
    ];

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
