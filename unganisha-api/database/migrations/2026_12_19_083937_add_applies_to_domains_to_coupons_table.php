<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            // Orthogonal to `applies_to` (which only ever scoped ProductService
            // rows): domain registration/transfer isn't a ProductService, so a
            // coupon needs this separate opt-in to also discount domain orders.
            $table->boolean('applies_to_domains')->default(false)->after('applies_to');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn('applies_to_domains');
        });
    }
};
