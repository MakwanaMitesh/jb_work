<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Rough Leads become "own only" by default: an employee sees just the rough
 * leads they added. `rough_leads.view_all` (Admin always) lifts that.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rough_leads', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->after('assigned_employee_id')
                ->constrained('users')->nullOnDelete();
        });

        // Make the permission exist on databases seeded before it was added,
        // and keep Admin holding every permission.
        $permission = Permission::firstOrCreate(
            ['name' => 'rough_leads.view_all', 'guard_name' => 'web'],
            ['module' => 'rough_leads', 'description' => 'View all rough leads (not only own added)'],
        );
        Role::where('name', 'Admin')->where('guard_name', 'web')->first()?->givePermissionTo($permission);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('rough_leads', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });

        Permission::where('name', 'rough_leads.view_all')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
