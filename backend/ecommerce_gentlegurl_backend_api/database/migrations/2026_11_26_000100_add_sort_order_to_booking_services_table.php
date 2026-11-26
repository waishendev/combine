<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('booking_services')) {
            return;
        }

        Schema::table('booking_services', function (Blueprint $table) {
            if (! Schema::hasColumn('booking_services', 'sort_order')) {
                $table->unsignedInteger('sort_order')->default(0);
            }
        });

        Schema::table('booking_services', function (Blueprint $table) {
            $table->index(['is_active', 'sort_order'], 'booking_services_is_active_sort_order_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('booking_services')) {
            return;
        }

        Schema::table('booking_services', function (Blueprint $table) {
            $table->dropIndex('booking_services_is_active_sort_order_idx');
            if (Schema::hasColumn('booking_services', 'sort_order')) {
                $table->dropColumn('sort_order');
            }
        });
    }
};
