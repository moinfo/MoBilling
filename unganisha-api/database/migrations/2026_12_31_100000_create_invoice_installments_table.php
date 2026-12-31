<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An installment plan on an invoice is a payment schedule over the SAME
 * total/balance, not a second invoice. `allow_installments` +
 * `installment_start_after` live on documents since every invoice has at
 * most one active plan; `invoice_installments` holds the plan's rows
 * (percent is kept alongside the computed amount so the plan is still
 * readable/auditable if the invoice total ever changes before it's paid).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->boolean('allow_installments')->default(false)->after('status');
            $table->enum('installment_start_after', ['first_installment', 'full_payment'])
                ->default('full_payment')->after('allow_installments');
        });

        Schema::create('invoice_installments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('document_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sequence');
            $table->string('label');
            $table->decimal('percent', 5, 2)->nullable();
            $table->decimal('amount', 12, 2);
            $table->enum('status', ['pending', 'paid'])->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['document_id', 'sequence']);
        });

        // A PaymentIn row is the receipt record (no separate receipts table);
        // it just needed a real, sequential, per-tenant receipt number
        // instead of the ad hoc RCT-<date>-<id6> each caller derived on its
        // own, and a pointer to which installment (if any) it settles.
        Schema::table('payments_in', function (Blueprint $table) {
            $table->string('receipt_number')->nullable()->unique()->after('id');
            $table->foreignUuid('invoice_installment_id')->nullable()->after('document_id')
                ->constrained('invoice_installments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments_in', function (Blueprint $table) {
            $table->dropForeign(['invoice_installment_id']);
            $table->dropColumn(['invoice_installment_id', 'receipt_number']);
        });

        Schema::dropIfExists('invoice_installments');

        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['allow_installments', 'installment_start_after']);
        });
    }
};
