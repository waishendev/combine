<?php

namespace Database\Seeders;

use App\Models\Booking\BookingServiceCategory;
use Illuminate\Database\Seeder;

/**
 * Re-number booking_service_categories.sort_order as 1..N.
 * Keeps current relative order (sort_order, then id), then packs to 1, 2, 3…
 *
 * Production:
 *   php artisan db:seed --class=BookingCategorySortOrderSeeder
 *
 * Safe to re-run.
 */
class BookingCategorySortOrderSeeder extends Seeder
{
    public function run(): void
    {
        $categories = BookingServiceCategory::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'sort_order']);

        $order = 1;
        $updated = 0;

        foreach ($categories as $category) {
            if ((int) $category->sort_order !== $order) {
                $category->update(['sort_order' => $order]);
                $updated++;
            }
            $order++;
        }

        $total = $categories->count();
        $this->command?->info(
            "Booking categories sort_order renumbered for {$total} row(s) (1..N); {$updated} updated."
        );
    }
}
