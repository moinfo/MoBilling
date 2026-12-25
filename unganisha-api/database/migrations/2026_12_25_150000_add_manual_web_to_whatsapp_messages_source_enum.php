<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE whatsapp_messages MODIFY source ENUM('customer', 'biz_app', 'api', 'history', 'manual_web') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE whatsapp_messages MODIFY source ENUM('customer', 'biz_app', 'api', 'history') NOT NULL");
    }
};
