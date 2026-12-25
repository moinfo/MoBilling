<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('whatsapp_accounts')->cascadeOnDelete();

            $table->string('wa_message_id')->unique();
            // E.164 digits, no '+' (e.g. 255712345678) -- matches how numbers arrive in webhooks.
            $table->string('contact_phone');
            $table->foreignUuid('whatsapp_contact_id')->nullable()->constrained('whatsapp_contacts')->nullOnDelete();
            $table->enum('direction', ['in', 'out']);
            $table->enum('source', ['customer', 'biz_app', 'api', 'history']);
            $table->string('msg_type', 32)->nullable();
            $table->text('body')->nullable();
            $table->string('media_id')->nullable();
            $table->string('media_mime', 64)->nullable();
            $table->text('caption')->nullable();
            // Click-to-WhatsApp ad referral: source_id (ad id), source_url, source_type, headline, ctwa_clid, ...
            $table->json('referral_json')->nullable();
            $table->foreignUuid('campaign_id')->nullable()->constrained('whatsapp_campaigns')->nullOnDelete();
            $table->string('status', 16)->nullable();
            $table->boolean('is_history')->default(false);
            $table->timestamp('wa_timestamp');
            $table->timestamps();

            $table->index(['contact_phone', 'wa_timestamp']);
            $table->index('whatsapp_contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
    }
};
