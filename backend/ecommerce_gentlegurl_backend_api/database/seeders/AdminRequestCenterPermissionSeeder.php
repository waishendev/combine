<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Request Center / Pending Tasks needs wallet top-up + ecommerce list permissions.
 * Admin historically only got POS checkout perms, so opening the panel hit Forbidden
 * on GET /admin/customer-wallet/topups/pending.
 *
 * Production:
 *   php artisan db:seed --class=AdminRequestCenterPermissionSeeder
 *
 * Uses syncWithoutDetaching so other Admin grants (e.g. pos.appointments.manage) stay.
 */
class AdminRequestCenterPermissionSeeder extends Seeder
{
    public const PERMISSION_SLUGS = [
        'customer_wallet.view_transactions',
        'customer_wallet.verify_topup',
        'ecommerce.orders.view',
        'ecommerce.returns.view',
    ];

    public function run(): void
    {
        $ids = Permission::whereIn('slug', self::PERMISSION_SLUGS)->pluck('id')->all();
        if ($ids === []) {
            $this->command?->warn('AdminRequestCenterPermissionSeeder: no matching permissions found yet. Run CustomerWalletPermissionSeeder / ecommerce permission seeders first.');

            return;
        }

        $roles = Role::where('name', 'Admin')->get();
        if ($roles->isEmpty()) {
            $this->command?->warn('AdminRequestCenterPermissionSeeder: Admin role not found.');

            return;
        }

        foreach ($roles as $role) {
            $role->permissions()->syncWithoutDetaching($ids);
            $this->command?->info("Admin #{$role->id}: Request Center permissions granted (".implode(', ', self::PERMISSION_SLUGS).').');
        }

        if (class_exists(\Spatie\Permission\PermissionRegistrar::class)) {
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
}
