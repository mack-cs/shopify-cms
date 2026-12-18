<?php

use App\Enums\RolesEnum;
use App\Services\Procurement\ProcurementEtaPermission;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        ProcurementEtaPermission::grantInitial();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::query()
            ->where('name', ProcurementEtaPermission::name())
            ->where('guard_name', 'web')
            ->first();
        $role = Role::query()
            ->where('name', RolesEnum::SuperAdmin->value)
            ->where('guard_name', 'web')
            ->first();
        if ($permission && $role) {
            $role->revokePermissionTo($permission);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
