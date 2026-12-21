<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_account_health', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('hosting_account_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('domain')->nullable();
            // healthy: reachable (or email-only + account active); client_issue: DNS not
            // pointing to us, or suspended for billing/bandwidth (the client's own doing);
            // investigate: everything on our side looks fine but the site isn't responding —
            // staff need to look, because we can't tell yet whether it's really us or them.
            $table->enum('status', ['healthy', 'client_issue', 'investigate'])->default('healthy');
            $table->string('fault')->nullable();
            $table->unsignedSmallInteger('http_status_code')->nullable();
            $table->unsignedInteger('response_time_ms')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('last_ok_at')->nullable();
            $table->timestamp('last_alerted_at')->nullable();
            $table->foreignUuid('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->timestamp('client_notified_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosting_account_health');
    }
};
