<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Null = follow the tenant's StaffReportSettings.working_days default.
            // A staff member whose own schedule differs (e.g. works Sunday
            // instead of Saturday) gets their own [1-7] ISO weekday list here,
            // so daily-report targets/penalties use their real schedule
            // instead of the company-wide one.
            $table->json('working_days')->nullable()->after('supervisor_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('working_days');
        });
    }
};
