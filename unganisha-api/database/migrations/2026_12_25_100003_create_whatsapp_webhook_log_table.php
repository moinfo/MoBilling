<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // No tenant_id: a raw inbound webhook isn't known to belong to a tenant until its
        // phone_number_id is matched to a whatsapp_accounts row during processing.
        Schema::create('whatsapp_webhook_log', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('field', 40)->nullable();
            $table->json('payload');
            $table->boolean('processed')->default(false);
            $table->text('error')->nullable();
            $table->timestamp('received_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_webhook_log');
    }
};
