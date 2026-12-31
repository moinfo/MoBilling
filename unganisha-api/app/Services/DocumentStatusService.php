<?php

namespace App\Services;

use App\Models\Document;

/**
 * The financial status an invoice should have right after a payment is
 * recorded, undone, or arrives via Pesapal - previously computed three
 * slightly different ways (OfflinePaymentService::recalc/undo,
 * TenantPesapalWebhookController::processCompleted), which disagreed on
 * 'overdue'. This is the one place now; callers still update the model
 * themselves (this returns a status string, it doesn't save anything).
 */
class DocumentStatusService
{
    public function deriveAfterPayment(Document $document, float $netPaid): string
    {
        $total = (float) $document->total;

        if ($netPaid + InstallmentService::EPSILON >= $total) {
            return 'paid';
        }
        if ($netPaid > 0) {
            return 'partial';
        }

        return $document->due_date && $document->due_date->lt(now()->startOfDay()) ? 'overdue' : 'sent';
    }
}
