<?php

namespace Database\Seeders;

use App\Models\Booking\BookingService;
use Illuminate\Database\Seeder;

/**
 * Backfill booking_services.sort_order as 1..N by current id order.
 *
 * Production:
 *   php artisan migrate
 *   php artisan db:seed --class=BookingServiceSortOrderSeeder
 *
 * Safe to re-run: rewrites sort_order for all services in id order.
 */
class BookingServiceSortOrderSeeder extends Seeder
{
    public function run(): void
    {
        $order = 1;
        $count = 0;

        BookingService::query()
            ->orderBy('id')
            ->select(['id', 'sort_order'])
            ->chunkById(200, function ($services) use (&$order, &$count) {
                foreach ($services as $service) {
                    if ((int) $service->sort_order !== $order) {
                        $service->update(['sort_order' => $order]);
                    }
                    $order++;
                    $count++;
                }
            });

        $this->command?->info("Booking services sort_order backfilled for {$count} row(s) (1..N by id).");
    }
}
