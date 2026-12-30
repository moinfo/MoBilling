<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Tenant;
use Illuminate\Support\Facades\URL;

/**
 * Public, client-facing links for an invoice: view_url is the existing
 * public /pay/{id} page (already unauthenticated, view/pay-only — no
 * signature needed, nothing new). pdf_url is a 30-day Laravel-signed link
 * to the public PDF route (see InvoicePaymentController::publicDownloadPdf
 * and the 'invoices.public-pdf' route) — signed because, unlike /pay/{id},
 * there was previously no public PDF route at all; the signature makes it
 * tamper-proof and time-limited from day one. Minted fresh on every call,
 * so callers always get a non-expired link. Shared by McpInternalController
 * (external MCP tools) and DocumentController (staff Sanctum UI) so the two
 * never drift.
 */
class InvoicePublicLinks
{
    public static function for(Document $document): array
    {
        $tenant = $document->tenant ?? Tenant::withoutGlobalScopes()->find($document->tenant_id);

        return [
            'view_url' => $tenant->portalUrl("/pay/{$document->id}"),
            'pdf_url' => URL::temporarySignedRoute(
                'invoices.public-pdf', now()->addDays(30), ['document' => $document->id]
            ),
        ];
    }
}
