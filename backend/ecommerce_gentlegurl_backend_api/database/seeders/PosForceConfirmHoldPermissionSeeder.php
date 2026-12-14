<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\PermissionGroup;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Allow Admin / superAdmin to confirm HOLD bookings even when no pending deposit order exists.
 *
 * Production:
 *   php artisan db:seed --class=PosForceConfirmHoldPermissionSeeder
 */
class PosForceConfirmHoldPermissionSeeder extends Seeder
{
    public const PERMISSION_SLUG = 'pos.appointments.force_confirm_hold';

    public function run(): void
    {
        $group = PermissionGroup::firstOrCreate(
            ['name' => 'POS'],
            ['sort_order' => 50]
        );

        $permission = Permission::updateOrCreate(
            ['slug' => self::PERMISSION_SLUG],
            [
                'name' => 'POS Force Confirm Hold',
                'description' => 'Confirm HOLD appointments even when no pending deposit order / payment proof is found.',
                'group_id' => $group->id,
            ]
        );

        foreach (['Admin', 'superAdmin', 'infra_core_x1'] as $roleName) {
            $roles = Role::where('name', $roleName)->get();
            if ($roles->isEmpty()) {
                continue;
            }

            foreach ($roles as $role) {
                $role->permissions()->syncWithoutDetaching([$permission->id]);
                $this->command?->info("{$roleName} #{$role->id}: ".self::PERMISSION_SLUG.' granted.');
            }
        }

        if (class_exists(\Spatie\Permission\PermissionRegistrar::class)) {
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
}
