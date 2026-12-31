<?php

namespace App\Services;

use App\Models\PaymentIn;
use Illuminate\Support\Facades\URL;

/**
 * A public, signed, time-limited link to one payment's receipt PDF - same
 * shape/reasoning as InvoicePublicLinks for invoices. There's no public HTML
 * "view" page for a receipt (unlike /pay/{id} for invoices), so only pdf_url
 * exists here.
 */
class ReceiptPublicLinks
{
    public static function for(PaymentIn $payment): array
    {
        return [
            'pdf_url' => URL::temporarySignedRoute(
                'payments.public-receipt-pdf', now()->addDays(30), ['payment' => $payment->id]
            ),
        ];
    }
}
