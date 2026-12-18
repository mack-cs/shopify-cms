<?php

namespace App\Services\Procurement;

use App\Enums\PermissionEnum;
use App\Enums\RolesEnum;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final class ProcurementEtaPermission
{
    public static function name(): string
    {
        return PermissionEnum::ProcurementEtaManage->value;
    }

    public static function allows(?User $user): bool
    {
        return $user instanceof User
            && ($user->hasRole(RolesEnum::SuperAdmin->value) || $user->can(self::name()));
    }

    public static function grantInitial(): bool
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $permission = Permission::findOrCreate(self::name(), 'web');
        Role::findOrCreate(RolesEnum::SuperAdmin->value, 'web')->givePermissionTo($permission);
        $user = self::activeLeanne();

        if (! $user instanceof User) {
            Log::warning('Procurement ETA Management was not assigned because the active CMS user named Leanne could not be found.');
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            return false;
        }

        $user->givePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return true;
    }

    public static function activeLeanne(): ?User
    {
        $matches = User::query()
            ->where('is_active', true)
            ->whereRaw('LOWER(name) = ?', ['leanne'])
            ->orderBy('id')
            ->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }
}
