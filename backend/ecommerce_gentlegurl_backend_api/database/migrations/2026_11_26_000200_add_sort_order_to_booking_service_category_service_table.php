<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('booking_service_category_service')) {
            return;
        }

        Schema::table('booking_service_category_service', function (Blueprint $table) {
            if (! Schema::hasColumn('booking_service_category_service', 'sort_order')) {
                $table->unsignedInteger('sort_order')->default(0);
            }
        });

        Schema::table('booking_service_category_service', function (Blueprint $table) {
            $table->index(
                ['booking_service_category_id', 'sort_order'],
                'booking_svc_cat_svc_category_sort_idx'
            );
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('booking_service_category_service')) {
            return;
        }

        Schema::table('booking_service_category_service', function (Blueprint $table) {
            $table->dropIndex('booking_svc_cat_svc_category_sort_idx');
            if (Schema::hasColumn('booking_service_category_service', 'sort_order')) {
                $table->dropColumn('sort_order');
            }
        });
    }
};
