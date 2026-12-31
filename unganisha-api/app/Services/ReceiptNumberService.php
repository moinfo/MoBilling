<?php

namespace App\Services;

use App\Models\PaymentIn;

/**
 * A real, sequential per-tenant receipt number (RCT-{year}-{seq}), replacing
 * the RCT-<date>-<id6> each caller (PaymentInController, PaymentReceiptNotification,
 * WhatsappRenewalWebhookController, Portal\PortalPaymentController) used to derive
 * on its own — none of those were sequential, which installment receipts need to be.
 * Same MAX-based approach as DocumentNumberService, for the same reason: no extra
 * counter table, consistent with how invoice numbers already work in this app.
 */
class ReceiptNumberService
{
    public function generate(string $tenantId): string
    {
        $year = now()->format('Y');
        $pattern = "RCT-{$year}-";

        $lastNumber = PaymentIn::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('receipt_number', 'LIKE', "{$pattern}%")
            ->orderByDesc('receipt_number')
            ->value('receipt_number');

        $sequence = 1;
        if ($lastNumber) {
            $lastSeq = (int) substr($lastNumber, strlen($pattern));
            $sequence = $lastSeq + 1;
        }

        return $pattern . str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }
}
