<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hourly snapshot of the +255 689 011 111 WABA's health, taken by
 * `whatsapp:waba-health-check` -- quality rating, template approval status, and recent
 * send-failure count are the only signals Meta exposes short of actually sending (billing
 * problems in particular only ever surface as a send error, there is no "is billing OK"
 * endpoint).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_waba_health_snapshots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('quality_rating', 20)->nullable();
            $table->string('messaging_limit_tier', 30)->nullable();
            $table->boolean('is_on_biz_app')->nullable();
            $table->string('template_status', 20)->nullable();
            $table->unsignedInteger('recent_send_failures')->default(0);
            $table->boolean('healthy')->default(true);
            $table->text('issues')->nullable();
            $table->boolean('alerted')->default(false);
            $table->timestamp('checked_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_waba_health_snapshots');
    }
};
