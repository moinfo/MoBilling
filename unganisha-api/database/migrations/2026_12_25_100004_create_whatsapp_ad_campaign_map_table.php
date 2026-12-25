<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Maps a click-to-WhatsApp ad id (referral.source_id on the first inbound message) to
        // the campaign it should attribute new contacts to -- set once per ad, by staff.
        Schema::create('whatsapp_ad_campaign_map', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('ad_id');
            $table->foreignUuid('campaign_id')->constrained('whatsapp_campaigns')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'ad_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_ad_campaign_map');
    }
};
