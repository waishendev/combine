<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\PermissionGroup;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * View raw Before/After leave log payloads in CRM Leave Logs.
 * Normal users see a friendly leave summary only.
 *
 * Production:
 *   php artisan db:seed --class=LeaveLogsRawPermissionSeeder
 *
 * Assigned to: infra_core_x1 only.
 */
class LeaveLogsRawPermissionSeeder extends Seeder
{
    public const PERMISSION_SLUG = 'booking.leave.logs.raw';

    public function run(): void
    {
        $group = PermissionGroup::firstOrCreate(
            ['name' => 'Booking'],
            ['sort_order' => 100]
        );

        $permission = Permission::updateOrCreate(
            ['slug' => self::PERMISSION_SLUG],
            [
                'name' => 'Leave Logs Raw',
                'description' => 'View raw before/after values on Leave Logs (infrastructure / debugging).',
                'group_id' => $group->id,
            ]
        );

        $infraRoles = Role::where('name', 'infra_core_x1')->get();
        if ($infraRoles->isEmpty()) {
            $this->command?->warn("Role infra_core_x1 not found; permission created but not assigned.");
        } else {
            foreach ($infraRoles as $role) {
                $role->permissions()->syncWithoutDetaching([$permission->id]);
                $this->command?->info("infra_core_x1 #{$role->id}: ".self::PERMISSION_SLUG.' granted.');
            }
        }

        // Ensure this stays infra-only even if an older seed attached it elsewhere.
        $superAdminRoles = Role::where('name', 'superAdmin')->get();
        foreach ($superAdminRoles as $role) {
            $role->permissions()->detach($permission->id);
            $this->command?->info("superAdmin #{$role->id}: ".self::PERMISSION_SLUG.' detached.');
        }
    }
}
