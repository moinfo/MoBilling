<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Manual content/compliance review tasks — ANY registered domain (not just
     * ones we host) needs a human to periodically check it isn't being used for
     * something illegal (porn, scams, etc.), since as registrar we can carry
     * liability for that regardless of where it's hosted. domains:generate-reviews
     * creates a new pending row for a domain roughly every 10 days (so ~3/month);
     * a staff member with site_health.manage picks it up and marks it ok/flagged.
     */
    public function up(): void
    {
        Schema::create('domain_reviews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('domain_id')->constrained()->cascadeOnDelete();
            $table->date('due_date');
            $table->enum('status', ['pending', 'ok', 'flagged'])->default('pending');
            $table->foreignUuid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('ticket_id')->nullable()->constrained('tickets')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_reviews');
    }
};
