<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Backfill booking_service_category_service.sort_order per category.
 * Within each category: follow service.sort_order, then service id → 1..N.
 *
 * Production:
 *   php artisan migrate
 *   php artisan db:seed --class=BookingCategoryServiceSortOrderSeeder
 */
class BookingCategoryServiceSortOrderSeeder extends Seeder
{
    public function run(): void
    {
        $categoryIds = DB::table('booking_service_category_service')
            ->distinct()
            ->orderBy('booking_service_category_id')
            ->pluck('booking_service_category_id');

        $updated = 0;

        foreach ($categoryIds as $categoryId) {
            $rows = DB::table('booking_service_category_service as pivot')
                ->join('booking_services as services', 'services.id', '=', 'pivot.booking_service_id')
                ->where('pivot.booking_service_category_id', $categoryId)
                ->orderBy('services.sort_order')
                ->orderBy('services.id')
                ->get([
                    'pivot.booking_service_category_id',
                    'pivot.booking_service_id',
                    'pivot.sort_order',
                ]);

            $order = 1;
            foreach ($rows as $row) {
                if ((int) $row->sort_order !== $order) {
                    DB::table('booking_service_category_service')
                        ->where('booking_service_category_id', $row->booking_service_category_id)
                        ->where('booking_service_id', $row->booking_service_id)
                        ->update(['sort_order' => $order]);
                    $updated++;
                }
                $order++;
            }
        }

        $this->command?->info(
            "Category–service sort_order backfilled for {$categoryIds->count()} categor(ies); {$updated} pivot row(s) updated."
        );
    }
}
