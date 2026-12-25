<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();

            $table->string('business_id')->nullable();
            $table->string('waba_id');
            $table->string('phone_number_id')->unique();
            $table->string('display_phone')->nullable();
            // Laravel's 'encrypted' cast (AES via APP_KEY) -- no separate token-encryption key to manage.
            $table->text('access_token');
            $table->enum('status', ['connected', 'disconnected'])->default('connected');
            $table->string('contacts_sync_request_id')->nullable();
            $table->string('history_sync_request_id')->nullable();
            $table->timestamp('onboarded_at')->nullable();
            $table->json('es_session_json')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_accounts');
    }
};
