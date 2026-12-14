<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Request Center / order review needs wallet + ecommerce order permissions.
 * Admin historically lacked these, so Confirm Payment / order list returned Forbidden.
 *
 * Production:
 *   php artisan db:seed --class=AdminRequestCenterPermissionSeeder
 *
 * Uses syncWithoutDetaching so other Admin grants stay intact.
 */
class AdminRequestCenterPermissionSeeder extends Seeder
{
    public const PERMISSION_SLUGS = [
        'customer_wallet.view_transactions',
        'customer_wallet.verify_topup',
        'ecommerce.orders.view',
        'ecommerce.orders.update',
        'ecommerce.orders.confirm-payment',
        'ecommerce.returns.view',
        'ecommerce.returns.update',
    ];

    public function run(): void
    {
        $ids = Permission::whereIn('slug', self::PERMISSION_SLUGS)->pluck('id')->all();
        if ($ids === []) {
            $this->command?->warn('AdminRequestCenterPermissionSeeder: no matching permissions found yet. Run CustomerWalletPermissionSeeder / ecommerce permission seeders first.');

            return;
        }

        $roles = Role::whereIn('name', ['Admin', 'superAdmin'])->get();
        if ($roles->isEmpty()) {
            $this->command?->warn('AdminRequestCenterPermissionSeeder: Admin / superAdmin role not found.');

            return;
        }

        foreach ($roles as $role) {
            $role->permissions()->syncWithoutDetaching($ids);
            $this->command?->info("{$role->name} #{$role->id}: order/request permissions granted (".implode(', ', self::PERMISSION_SLUGS).').');
        }

        if (class_exists(\Spatie\Permission\PermissionRegistrar::class)) {
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }
}
