<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE whatsapp_followup_touches MODIFY channel ENUM('whatsapp', 'call') NOT NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE whatsapp_followup_touches MODIFY channel ENUM('sms', 'call') NOT NULL");
    }
};
