<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_followup_touches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('whatsapp_contact_id')->constrained('whatsapp_contacts')->cascadeOnDelete();

            $table->enum('channel', ['sms', 'call']);
            $table->unsignedSmallInteger('day_mark'); // days after the cadence anchor (1,3,7,14,30,60,90,120,...)
            $table->date('scheduled_for');
            $table->enum('status', ['pending', 'sent', 'done', 'skipped', 'cancelled'])->default('pending');
            $table->timestamp('completed_at')->nullable();
            $table->foreignUuid('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('body')->nullable(); // sms: the message actually sent
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'scheduled_for']);
            $table->index('whatsapp_contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_followup_touches');
    }
};
