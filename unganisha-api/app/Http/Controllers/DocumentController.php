<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreDocumentRequest;
use App\Http\Resources\DocumentResource;
use App\Models\ClientSubscription;
use App\Models\CommunicationLog;
use App\Models\Document;
use App\Models\DocumentItem;
use App\Models\Domain;
use App\Models\RecurringInvoiceLog;
use App\Models\Tenant;
use App\Notifications\RecurringInvoiceReminderNotification;
use App\Services\DocumentConversionService;
use App\Services\DocumentNumberService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DocumentController extends Controller
{
    /**
     * Money totals for the 4 statuses the Invoices page's own status
     * filter already distinguishes (draft/unpaid/overdue/paid) — same
     * type + date_from/date_to scope as index(), so the cards always
     * match whatever range is currently showing. "Unpaid" and "overdue"
     * deliberately overlap (overdue is a subset) — the same convention
     * the page's own "Unpaid" filter and Remind-All button already use.
     */
    public function stats(Request $request)
    {
        $base = fn () => Document::query()
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->type))
            ->when($request->filled('date_from'), fn ($q) => $q->where('date', '>=', $request->date_from))
            ->when($request->filled('date_to'), fn ($q) => $q->where('date', '<=', $request->date_to));

        return response()->json(['data' => [
            'draft'   => (float) $base()->where('status', 'draft')->sum('total'),
            'unpaid'  => (float) $base()->whereIn('status', ['sent', 'overdue', 'partial'])->sum('total'),
            'overdue' => (float) $base()->where('status', 'overdue')->sum('total'),
            'paid'    => (float) $base()->where('status', 'paid')->sum('total'),
        ]]);
    }

    public function index(Request $request)
    {
        $query = Document::with([
            'client', 'items:id,document_id,description', 'collectionReviewedBy:id,name',
            // Small per invoice in practice — the resource exposes the whole
            // list; the frontend picks the latest for its "Last Payment"
            // column (a limit() here would wrongly cap the WHOLE query's
            // rows, not per-document, since this isn't a latestOfMany()).
            'payments:id,document_id,amount,payment_date,payment_method,created_at',
        ]);

        if ($request->has('type')) {
            $query->where('type', $request->type);
        }

        if ($request->has('status')) {
            $status = $request->status;
            if ($status === 'sent') {
                // "Unpaid" = sent, overdue, or partially paid
                $query->whereIn('status', ['sent', 'overdue', 'partial']);
            } else {
                $query->where('status', $status);
            }
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('document_number', 'LIKE', "%{$search}%")
                  ->orWhere('notes', 'LIKE', "%{$search}%")
                  ->orWhereHas('client', fn ($cq) => $cq->where('name', 'LIKE', "%{$search}%"))
                  ->orWhereHas('items', fn ($iq) => $iq->where('description', 'LIKE', "%{$search}%"));
            });
        }

        if ($request->has('client_id')) {
            $query->where('client_id', $request->client_id);
        }

        if ($request->filled('date_from')) {
            $query->where('date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('date', '<=', $request->date_to);
        }

        // "Overdue follow-ups" quick filter (Invoices page) — reuses Followup::scopeOverdue() and the
        // existing followups(document_id, status) index; no new migration needed.
        if ($request->get('followup') === 'overdue') {
            $query->whereHas('followups', fn ($q) => $q->overdue());
        }

        // Add reminder count for invoices (count from communication_logs by document_id in metadata)
        if ($request->type === 'invoice') {
            $query->addSelect([
                'reminder_count' => CommunicationLog::selectRaw('COUNT(*)')
                    ->withoutGlobalScopes()
                    ->whereColumn('communication_logs.client_id', 'documents.client_id')
                    ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(communication_logs.metadata, '$.document_id')) = documents.id"),
                // How many unpaid invoices this client has IN TOTAL (not just
                // within the current date range/page) — so staff calling about
                // one invoice immediately see if there are others to collect.
                'client_unpaid_count' => DB::table('documents as unpaid_count')
                    ->selectRaw('COUNT(*)')
                    ->where('unpaid_count.tenant_id', $request->user()->tenant_id)
                    ->where('unpaid_count.type', 'invoice')
                    ->whereIn('unpaid_count.status', ['sent', 'overdue', 'partial'])
                    ->whereColumn('unpaid_count.client_id', 'documents.client_id'),
            ]);
        }

        // "Group by client" (Invoices page): same client's invoices listed
        // together — e.g. before a collections call, so staff see every
        // outstanding invoice for that client at a glance instead of them
        // being scattered across the usual newest-first order.
        if ($request->get('sort') === 'client') {
            $query->orderBy(
                DB::table('clients')->select('name')->whereColumn('clients.id', 'documents.client_id'),
            )->orderByDesc('created_at');
        } else {
            $query->orderByDesc('created_at');
        }

        $page = $query->paginate($request->per_page ?? 20);

        // Domain/hosting expiry snapshot per client, so staff can see straight from the
        // invoice list whether a domain/hosting renewal is coming up or already overdue,
        // without opening the Domains page separately for every unpaid invoice.
        if ($request->type === 'invoice') {
            $clientIds = $page->getCollection()->pluck('client_id')->filter()->unique()->values();

            $domainsByClient = $clientIds->isEmpty() ? collect() : Domain::query()
                ->whereIn('client_id', $clientIds)
                ->whereNotIn('status', ['cancelled', 'transferred_out'])
                ->get(['id', 'client_id', 'name', 'expires_at'])
                ->groupBy('client_id');

            $hostingByClient = $clientIds->isEmpty() ? collect() : \App\Models\ClientSubscription::query()
                ->whereIn('client_id', $clientIds)
                ->whereIn('status', ['active', 'suspended'])
                ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']))
                ->with('productService:id,name,category')
                ->get(['id', 'client_id', 'label', 'expire_date', 'status', 'product_service_id'])
                ->groupBy('client_id');

            $page->getCollection()->each(function ($document) use ($domainsByClient, $hostingByClient) {
                $clientDomains = $domainsByClient->get($document->client_id) ?? collect();
                $clientHosting = $hostingByClient->get($document->client_id) ?? collect();

                // Line items are generated as "Product Name — domain.tld" for anything domain/hosting
                // related, so pull out the domain names actually billed on THIS invoice. Clients that
                // manage many domains (agencies) would otherwise flood the cell with every domain they
                // own, not just the one(s) this invoice is for.
                $billedDomainNames = $document->items
                    ->map(function ($item) {
                        $desc = (string) $item->description;
                        // "Product Name — domain.tld" (end of string) or "Renew/Register domain domain.tld"
                        if (preg_match('/—\s*([a-z0-9.-]+\.[a-z]{2,})\s*$/i', $desc, $m)
                            || preg_match('/\b(?:renew|register)\s+domain\s+([a-z0-9.-]+\.[a-z]{2,})/i', $desc, $m)) {
                            return strtolower($m[1]);
                        }

                        return null;
                    })
                    ->filter()
                    ->unique()
                    ->values();

                // If none of the items name a domain (a custom/dev invoice, or a plain "Domain
                // Registration TZ" line with no suffix) but the client only has ONE domain on file,
                // it's unambiguous which one this invoice is about.
                if ($billedDomainNames->isEmpty() && $clientDomains->count() === 1) {
                    $billedDomainNames = collect([strtolower($clientDomains->first()->name)]);
                }

                $document->domains = $billedDomainNames->isEmpty() ? collect() : $clientDomains
                    ->filter(fn ($d) => $billedDomainNames->contains(strtolower($d->name)))
                    ->map(fn ($d) => ['name' => $d->name, 'expires_at' => $d->expires_at?->format('Y-m-d')])
                    ->values();

                $document->hosting = $billedDomainNames->isEmpty() ? collect() : $clientHosting
                    ->filter(fn ($s) => $billedDomainNames->contains(strtolower((string) $s->label)))
                    ->map(fn ($s) => [
                        'label' => $s->label,
                        'product_name' => $s->productService?->name,
                        'category' => $s->productService?->category,
                        'expire_date' => $s->expire_date?->format('Y-m-d'),
                        'status' => $s->status,
                    ])
                    ->values();
            });
        }

        return DocumentResource::collection($page);
    }

    public function store(StoreDocumentRequest $request)
    {
        return DB::transaction(function () use ($request) {
            $items = $request->items;
            $subtotal = 0;
            $discountTotal = 0;
            $taxAmount = 0;

            foreach ($items as &$item) {
                $lineBase = $item['quantity'] * $item['price'];
                $discountType = $item['discount_type'] ?? 'percent';
                $discountValue = $item['discount_value'] ?? 0;
                $lineDiscount = $discountType === 'flat'
                    ? min($discountValue, $lineBase)
                    : $lineBase * ($discountValue / 100);
                $lineAfterDiscount = $lineBase - $lineDiscount;
                $lineTax = $lineAfterDiscount * (($item['tax_percent'] ?? 0) / 100);
                $item['discount_type'] = $discountType;
                $item['discount_value'] = $discountValue;
                $item['tax_amount'] = round($lineTax, 2);
                $item['total'] = round($lineAfterDiscount + $lineTax, 2);
                $subtotal += $lineBase;
                $discountTotal += $lineDiscount;
                $taxAmount += $lineTax;
            }
            unset($item);

            $document = Document::create([
                'client_id' => $request->client_id,
                'type' => $request->type,
                'document_number' => app(DocumentNumberService::class)
                    ->generate($request->type, auth()->user()->tenant_id),
                'date' => $request->date,
                'due_date' => $request->due_date,
                'subtotal' => round($subtotal, 2),
                'discount_amount' => round($discountTotal, 2),
                'tax_amount' => round($taxAmount, 2),
                'total' => round($subtotal - $discountTotal + $taxAmount, 2),
                'notes' => $request->notes,
                'status' => 'draft',
                'created_by' => auth()->id(),
            ]);

            foreach ($items as $item) {
                $document->items()->create($item);
            }

            return new DocumentResource($document->load('items', 'client'));
        });
    }

    public function show(Document $document)
    {
        $document->load('items', 'client', 'payments', 'refunds', 'children', 'collectionReviewedBy', 'tenant');

        if ($document->type === 'invoice') {
            $document->hosting_provisioning = $this->hostingProvisioningFor($document);
        }

        return new DocumentResource($document);
    }

    /**
     * "Did the hosting this invoice paid for actually get provisioned, and
     * did the client actually receive their login details?" — staff kept
     * having to go dig this up by hand (see 2026-12-21 boazmart.org, which
     * silently never provisioned at all). RecurringInvoiceLog is the exact
     * link from THIS invoice to the subscription(s) it billed for.
     */
    private function hostingProvisioningFor(Document $document): array
    {
        $subscriptionIds = RecurringInvoiceLog::withoutGlobalScopes()
            ->where('document_id', $document->id)
            ->pluck('client_subscription_id')
            ->filter()
            ->unique();

        if ($subscriptionIds->isEmpty()) {
            return [];
        }

        return ClientSubscription::withoutGlobalScopes()
            ->whereIn('id', $subscriptionIds)
            ->with(['productService' => fn ($q) => $q->withTrashed(), 'hostingAccount.logs'])
            ->get()
            ->filter(fn ($sub) => $sub->productService?->provisioning_type === 'whm_cpanel')
            ->map(function ($sub) {
                $meta = $sub->metadata ?? [];
                $account = $sub->hostingAccount;

                return [
                    'domain'                 => $meta['domain'] ?? $sub->label,
                    'status'                 => $account?->status ?? 'not_provisioned',
                    'failure_reason'         => $meta['provision_failed']['error']
                                                 ?? $account?->logs?->firstWhere('status', 'failed')?->error,
                    'skipped_reason'         => $meta['provision_skipped']['reason'] ?? null,
                    'adopted_from_whmcs'     => (bool) ($account?->meta['adopted_from_whmcs'] ?? false),
                    'credentials_sent_at'    => $account?->credentials_sent_at?->toISOString(),
                    'credentials_send_error' => $account?->credentials_send_error,
                ];
            })
            ->values()
            ->all();
    }

    public function update(StoreDocumentRequest $request, Document $document)
    {
        // Editing is gated by the documents.update permission (route middleware).
        // Cancelled documents are a deliberate void state — they must be restored
        // before editing, otherwise "edit a voided document" has no defensible
        // accounting meaning.
        if ($document->status === 'cancelled') {
            return response()->json(['message' => 'A cancelled document cannot be edited. Restore it first.'], 422);
        }

        return DB::transaction(function () use ($request, $document) {
            $items = $request->items;
            $subtotal = 0;
            $discountTotal = 0;
            $taxAmount = 0;

            foreach ($items as &$item) {
                $lineBase = $item['quantity'] * $item['price'];
                $discountType = $item['discount_type'] ?? 'percent';
                $discountValue = $item['discount_value'] ?? 0;
                $lineDiscount = $discountType === 'flat'
                    ? min($discountValue, $lineBase)
                    : $lineBase * ($discountValue / 100);
                $lineAfterDiscount = $lineBase - $lineDiscount;
                $lineTax = $lineAfterDiscount * (($item['tax_percent'] ?? 0) / 100);
                $item['discount_type'] = $discountType;
                $item['discount_value'] = $discountValue;
                $item['tax_amount'] = round($lineTax, 2);
                $item['total'] = round($lineAfterDiscount + $lineTax, 2);
                $subtotal += $lineBase;
                $discountTotal += $lineDiscount;
                $taxAmount += $lineTax;
            }
            unset($item);

            $newTotal = round($subtotal - $discountTotal + $taxAmount, 2);

            // Recompute status from payments so paid/partial/sent stays consistent
            // after a totals-changing edit. Workflow states (draft, pending_approval,
            // accepted, rejected) are preserved — only the financial group is rederived.
            $paidAmount = (float) $document->payments()->sum('amount');
            $newStatus = $document->status;
            if (in_array($document->status, ['sent', 'overdue', 'partial', 'paid'], true)) {
                if ($paidAmount > 0 && $paidAmount >= $newTotal) {
                    $newStatus = 'paid';
                } elseif ($paidAmount > 0) {
                    $newStatus = 'partial';
                } else {
                    // No payments left on a financial-state doc: drop back to sent
                    // (the overdue cron will re-flip it on next run if due_date warrants).
                    $newStatus = 'sent';
                }
            }

            $document->update([
                'client_id' => $request->client_id,
                'date' => $request->date,
                'due_date' => $request->due_date,
                'subtotal' => round($subtotal, 2),
                'discount_amount' => round($discountTotal, 2),
                'tax_amount' => round($taxAmount, 2),
                'total' => $newTotal,
                'notes' => $request->notes,
                'status' => $newStatus,
            ]);

            $document->items()->delete();
            foreach ($items as $item) {
                $document->items()->create($item);
            }

            return new DocumentResource($document->load('items', 'client'));
        });
    }

    public function destroy(Document $document)
    {
        // Never delete a document that has money recorded against it — that would
        // orphan the payments and silently drop the invoice from totals.
        if ($document->payments()->exists()) {
            return response()->json([
                'message' => 'Cannot delete a document that has payments recorded. Remove the payments first.',
            ], 422);
        }

        // Only documents that never became (or are no longer) a live financial record
        // may be deleted. A sent/accepted/paid/overdue invoice must be cancelled first.
        if (!in_array($document->status, ['draft', 'rejected', 'cancelled'], true)) {
            return response()->json([
                'message' => 'Only draft, rejected, or cancelled documents can be deleted. Cancel it first.',
            ], 422);
        }

        $document->delete();
        return response()->json(['message' => 'Document deleted']);
    }

    public function convert(Request $request, Document $document)
    {
        $request->validate(['target_type' => 'required|in:proforma,invoice']);

        $newDocument = app(DocumentConversionService::class)
            ->convert($document, $request->target_type);

        return new DocumentResource($newDocument);
    }

    public function downloadPdf(Document $document)
    {
        $document->load('items', 'client', 'tenant');

        $pdf = app(\App\Services\PdfService::class)->generate($document);

        return $pdf->download("{$document->document_number}.pdf");
    }

    /**
     * Public, no-login links for this invoice (view_url = /pay/{id}, pdf_url
     * = a 30-day signed PDF link) -- for staff to copy/share, e.g. over
     * WhatsApp, without the recipient needing a MoBilling login. Same links
     * McpInternalController::getInvoiceLinks() hands the MCP server.
     */
    public function publicLinks(Document $document)
    {
        return response()->json(['data' => \App\Services\InvoicePublicLinks::for($document)]);
    }

    public function send(Request $request, Document $document)
    {
        $document->load('client');

        if ($document->status === 'cancelled') {
            return response()->json(['message' => 'Cannot send a cancelled document.'], 422);
        }

        // Advance to "sent" so the PDF shows the right status — but never downgrade a
        // document that already carries a financial status (a resend must not wipe
        // "paid"/"partial"/"overdue").
        $priorStatus = $document->status;
        $statusAdvanced = false;
        if (!in_array($document->status, ['paid', 'partial', 'overdue'], true)) {
            $document->update(['status' => 'sent']);
            $document->refresh();
            $statusAdvanced = true;
        }

        if ($request->boolean('send_email', true)) {
            if (!$document->client->email && !$document->client->phone) {
                return response()->json(['message' => 'Client has no email address or phone number. Document status updated.'], 422);
            }

            // Send synchronously so a delivery failure surfaces to the user instead of
            // silently landing in failed_jobs after we've already reported success.
            try {
                $document->client->notifyNow(new \App\Notifications\InvoiceSentNotification($document));
            } catch (\Throwable $e) {
                // Roll back the status bump we applied so the document doesn't claim to
                // have been sent when delivery failed.
                if ($statusAdvanced) {
                    $document->update(['status' => $priorStatus]);
                }
                Log::error('Document send failed', ['document_id' => $document->id, 'exception' => $e]);

                return response()->json(['message' => 'Could not send the document: '.$e->getMessage()], 502);
            }

            // Confirm to the sending user via in-app notification
            $request->user()->notify(new \App\Notifications\DocumentSentConfirmation($document));

            return response()->json(['message' => 'Document sent successfully']);
        }

        return response()->json(['message' => 'Document status updated (email not sent)']);
    }

    /**
     * Explicit "send via WhatsApp": delivers ONLY the WhatsApp invoice template
     * (with a Pay Now button when payable), independent of the tenant's
     * reminder-channel toggles. Requires WhatsApp to be configured and the
     * client to have a phone number.
     *
     * Direct-Meta tenants with an unpaid, Pesapal-enabled invoice get the PDF itself
     * attached (uploaded + sent via WhatsAppService::sendDocument()) with a short
     * pay-online caption instead of the plain-text InvoiceSentNotification — a real
     * "pay this" document beats a text summary when there's an actual balance to pay
     * online. MoSMS-routed tenants (their token API has no document-send endpoint —
     * see docs/mosms-whatsapp-fixes-handoff.md), already-settled invoices, tenants
     * without Pesapal, and any failure of the upload/send step all fall back to
     * exactly today's behaviour: the text-only InvoiceSentNotification. The client
     * is never left with nothing.
     */
    public function sendWhatsApp(Request $request, Document $document)
    {
        $document->load('client');
        $tenant = \App\Models\Tenant::withoutGlobalScopes()->find($document->tenant_id);

        if ($document->status === 'cancelled') {
            return response()->json(['message' => 'Cannot send a cancelled document.'], 422);
        }
        if (!$tenant?->whatsapp_enabled) {
            return response()->json(['message' => 'WhatsApp is not enabled — link it in Settings → WhatsApp first.'], 422);
        }
        if (!$document->client?->phone) {
            return response()->json(['message' => 'Client has no phone number.'], 422);
        }

        // Same status handling as send(): advance to "sent" but never downgrade
        // a financial status, and roll back if delivery fails.
        $priorStatus = $document->status;
        $statusAdvanced = false;
        if (!in_array($document->status, ['paid', 'partial', 'overdue'], true)) {
            $document->update(['status' => 'sent']);
            $document->refresh();
            $statusAdvanced = true;
        }

        $whatsAppService = app(\App\Services\WhatsAppService::class);

        $eligibleForPdf = $document->type === 'invoice'
            && $tenant->pesapal_enabled
            && (float) $document->balance_due > 0
            && $whatsAppService->isDirectMeta($tenant);

        $pdfAttached = false;
        if ($eligibleForPdf) {
            try {
                $pdfBinary = app(\App\Services\PdfService::class)->generate($document)->output();
                $shortCaption = "{$document->document_number} — {$tenant->currency} "
                    . number_format((float) $document->total, 2);

                // Document first (the thing to download/keep), then a full itemized companion
                // message right after — the caption stays short because Meta's document caption
                // has a ~1024-char limit that a long item list could exceed, and a real free-form
                // text message (not a caption, not a template) is where real newlines survive, so
                // it can read as multi-line the way a human-typed message would.
                $whatsAppService->sendDocument(
                    $tenant,
                    $document->client->phone,
                    $pdfBinary,
                    "{$document->document_number}.pdf",
                    $shortCaption
                );
                $whatsAppService->sendText(
                    $tenant,
                    $document->client->phone,
                    $this->buildInvoiceDetailMessage($document, $tenant)
                );
                $pdfAttached = true;
            } catch (\Throwable $e) {
                // Fall back to the text notification below — never leave the client with nothing.
                Log::warning('WhatsApp PDF attachment failed, falling back to text', [
                    'document_id' => $document->id,
                    'exception' => $e->getMessage(),
                ]);
            }
        }

        if (!$pdfAttached) {
            try {
                $document->client->notifyNow(
                    new \App\Notifications\InvoiceSentNotification($document),
                    [\App\Channels\WhatsAppChannel::class]
                );
            } catch (\Throwable $e) {
                if ($statusAdvanced) {
                    $document->update(['status' => $priorStatus]);
                }
                Log::error('Document WhatsApp send failed', ['document_id' => $document->id, 'exception' => $e]);

                return response()->json(['message' => 'Could not send via WhatsApp: '.$e->getMessage()], 502);
            }
        }

        $request->user()->notify(new \App\Notifications\DocumentSentConfirmation($document));

        $how = $pdfAttached ? 'with the PDF attached' : 'as text';
        return response()->json(['message' => "Sent via WhatsApp to {$document->client->phone} ({$how})"]);
    }

    /**
     * Full itemized WhatsApp detail message sent as a companion to the PDF attachment
     * (direct-Meta path only, see sendWhatsApp()). Matches the level of detail the
     * frontend's ad-hoc "copy" Pay Link text already builds client-side
     * (mobilling-ui/src/components/Billing/DocumentView.tsx, the copyLines array): invoice
     * number, from/to, one line per item, Total, Paid (if any), Balance Due, Due Date, the
     * pay link, and — reusing InvoiceSentNotification::offlinePaymentMethodsText() rather
     * than re-deriving payment-method formatting a third time — the tenant's configured
     * bank/mobile-money details. Sent as a real free-form text message (not a document
     * caption, so it's never subject to Meta's ~1024-char caption limit; not a template
     * parameter, so real newlines survive instead of the semicolon-joined single-line
     * summary InvoiceSentNotification::toWhatsApp() uses there for template-safety).
     */
    private function buildInvoiceDetailMessage(Document $document, Tenant $tenant): string
    {
        $document->loadMissing('items', 'client');
        $currency = $tenant->currency;

        $lines = [
            strtoupper($document->type) . ' ' . $document->document_number,
            "From: {$tenant->name}",
            "To: {$document->client->name}",
            '',
            'Items:',
        ];

        foreach ($document->items as $item) {
            $lines[] = '  - ' . $item->description . ': '
                . number_format((float) $item->quantity, 2) . ' x ' . $currency . ' ' . number_format((float) $item->price, 2)
                . ' = ' . $currency . ' ' . number_format((float) $item->total, 2);
        }

        $lines[] = '';
        $lines[] = "Total: {$currency} " . number_format((float) $document->total, 2);
        if ((float) $document->paid_amount > 0) {
            $lines[] = "Paid: {$currency} " . number_format((float) $document->paid_amount, 2);
        }
        $lines[] = "Balance Due: {$currency} " . number_format((float) $document->balance_due, 2);
        if ($document->due_date) {
            $lines[] = "Due Date: {$document->due_date->format('d M Y')}";
        }
        $lines[] = '';
        $lines[] = 'Pay Online: ' . $tenant->portalUrl("/pay/{$document->id}");
        $lines[] = '';
        $lines[] = (new \App\Notifications\InvoiceSentNotification($document))->offlinePaymentMethodsText($tenant);

        return implode("\n", $lines);
    }

    public function submitForApproval(Document $document)
    {
        if ($document->status !== 'draft') {
            return response()->json(['message' => 'Only draft documents can be submitted for approval.'], 422);
        }

        $document->update(['status' => 'pending_approval']);

        return response()->json([
            'data' => new DocumentResource($document->fresh()->load('items', 'client')),
            'message' => "{$document->document_number} submitted for approval.",
        ]);
    }

    public function approve(Request $request, Document $document)
    {
        if ($document->status !== 'pending_approval') {
            return response()->json(['message' => 'Only documents pending approval can be approved.'], 422);
        }

        $document->load('client');

        // Reset date to today and shift due_date by the same payment window
        $today = now()->startOfDay();
        $updates = ['status' => 'sent', 'date' => $today];

        if ($document->due_date && $document->date) {
            $daysDiff = $document->date->diffInDays($document->due_date);
            $updates['due_date'] = $today->copy()->addDays($daysDiff);
        } elseif (!$document->due_date) {
            $updates['due_date'] = $today->copy()->addDays(14);
        }

        $document->update($updates);
        $document->refresh();

        // Approve and optionally send to client
        if ($request->boolean('send_email', true) && ($document->client->email || $document->client->phone)) {
            // Approval is a legitimate state change independent of delivery, so a send
            // failure must not undo it — surface the failure but keep the document approved.
            try {
                $document->client->notifyNow(new \App\Notifications\InvoiceSentNotification($document));
            } catch (\Throwable $e) {
                Log::error('Document send failed', ['document_id' => $document->id, 'exception' => $e]);

                return response()->json([
                    'data' => new DocumentResource($document->fresh()->load('items', 'client')),
                    'message' => "{$document->document_number} approved, but the email could not be sent: {$e->getMessage()}",
                ]);
            }

            $request->user()->notify(new \App\Notifications\DocumentSentConfirmation($document));

            return response()->json([
                'data' => new DocumentResource($document->fresh()->load('items', 'client')),
                'message' => "{$document->document_number} approved and sent to {$document->client->name}.",
            ]);
        }

        $msg = $request->boolean('send_email', true)
            ? "{$document->document_number} approved. Client has no email — send manually."
            : "{$document->document_number} approved (email not sent).";

        return response()->json([
            'data' => new DocumentResource($document->fresh()->load('items', 'client')),
            'message' => $msg,
        ]);
    }

    /**
     * Admin sign-off that a specific unpaid invoice is legitimately owed and worth pursuing —
     * required before FollowupController::store() lets anyone assign it to staff for collections
     * follow-up (explicit requirement: verify the debt is real before assigning it out).
     */
    public function approveForCollection(Request $request, Document $document)
    {
        $data = $request->validate(['notes' => 'nullable|string|max:2000']);

        if (!in_array($document->status, ['sent', 'overdue', 'partial'], true)) {
            return response()->json(['message' => 'Only sent, overdue, or partially paid invoices can be approved for collection.'], 422);
        }

        $document->update([
            'collection_reviewed_by' => $request->user()->id,
            'collection_reviewed_at' => now(),
            'collection_review_notes' => $data['notes'] ?? null,
        ]);

        return response()->json([
            'data' => new DocumentResource($document->fresh()->load('items', 'client', 'collectionReviewedBy')),
            'message' => "{$document->document_number} approved for debt-collection follow-up.",
        ]);
    }

    public function bulkApproveForCollection(Request $request)
    {
        $data = $request->validate([
            'document_ids' => 'required|array|min:1|max:200',
            'document_ids.*' => 'uuid',
            'notes' => 'nullable|string|max:2000',
        ]);

        $docs = Document::whereIn('id', $data['document_ids'])->get()->keyBy('id');
        $approved = [];
        $skipped = [];

        foreach (array_unique($data['document_ids']) as $id) {
            $doc = $docs->get($id);
            if (!$doc) {
                $skipped[] = ['document_id' => $id, 'document_number' => null, 'reason' => 'Invoice not found.'];
            } elseif ($doc->type !== 'invoice' || !in_array($doc->status, ['sent', 'overdue', 'partial'], true)) {
                $skipped[] = ['document_id' => $id, 'document_number' => $doc->document_number, 'reason' => 'Only sent, overdue, or partially paid invoices can be approved.'];
            } elseif ($doc->collection_reviewed_at) {
                $skipped[] = ['document_id' => $id, 'document_number' => $doc->document_number, 'reason' => 'Already approved.'];
            } else {
                $doc->update([
                    'collection_reviewed_by' => $request->user()->id,
                    'collection_reviewed_at' => now(),
                    'collection_review_notes' => $data['notes'] ?? null,
                ]);
                $approved[] = $id;
            }
        }

        return response()->json([
            'approved' => $approved,
            'skipped' => $skipped,
            'message' => count($approved) . ' invoice(s) approved, ' . count($skipped) . ' skipped.',
        ]);
    }

    public function updateDueDate(Request $request, Document $document)
    {
        $request->validate([
            'due_date' => 'required|date',
        ]);

        if (!in_array($document->status, ['sent', 'overdue', 'partial'])) {
            return response()->json(['message' => 'Due date can only be changed for unpaid invoices.'], 422);
        }

        $document->update(['due_date' => $request->due_date]);

        return response()->json([
            'data' => new DocumentResource($document->fresh()->load('items', 'client')),
            'message' => "Due date updated to {$document->fresh()->due_date->format('d M Y')}.",
        ]);
    }

    public function reject(Request $request, Document $document)
    {
        if ($document->status !== 'pending_approval') {
            return response()->json(['message' => 'Only documents pending approval can be rejected.'], 422);
        }

        $request->validate([
            'reason' => 'nullable|string|max:500',
        ]);

        $document->update(['status' => 'draft']);

        return response()->json([
            'data' => new DocumentResource($document->fresh()->load('items', 'client')),
            'message' => "{$document->document_number} rejected and returned to draft.",
        ]);
    }

    public function returnToDraft(Document $document)
    {
        if (!in_array($document->status, ['sent', 'overdue', 'partial', 'pending_approval'])) {
            return response()->json(['message' => 'Only sent or pending invoices can be returned to draft.'], 422);
        }

        if ($document->payments()->exists()) {
            return response()->json(['message' => 'Cannot return to draft — this invoice has payments recorded.'], 422);
        }

        $document->update(['status' => 'draft']);

        return response()->json([
            'data' => new DocumentResource($document->fresh()->load('items', 'client')),
            'message' => "{$document->document_number} returned to draft.",
        ]);
    }

    public function cancel(Document $document)
    {
        if ($document->status === 'paid') {
            return response()->json(['message' => 'Cannot cancel a fully paid document.'], 422);
        }

        if ($document->status === 'cancelled') {
            return response()->json(['message' => 'Document is already cancelled.'], 422);
        }

        // Partially paid invoices may be cancelled. Existing payment records are
        // left untouched (money received stays on the books; use Refund to return it).
        $paid = (float) $document->paid_amount;
        $update = ['status' => 'cancelled'];
        if ($paid > 0) {
            $line = 'Cancelled with ' . number_format($paid, 2) . ' already paid on ' . now()->toDateTimeString()
                . ' by user #' . auth()->id() . '.';
            $update['notes'] = trim(($document->notes ? $document->notes . "\n" : '') . $line);
        }
        $document->update($update);
        Log::info('Invoice cancelled', [
            'document_id' => $document->id,
            'document_number' => $document->document_number,
            'paid_amount' => $paid,
            'user_id' => auth()->id(),
        ]);
        $this->cancelLinkedDomainOrder($document);

        // Notify client about cancellation via email/SMS. Skipped when payments
        // were already received: the notification says "No payment is required",
        // which would mislead a client who has paid part of it.
        // The cancellation itself already happened above — a delivery failure
        // (bounced email, SMTP outage) must not turn an otherwise-successful
        // cancel into a 500, same as send()/approve() already guard against.
        $document->load('client');
        if ($document->client && $paid <= 0) {
            try {
                $document->client->notify(new \App\Notifications\InvoiceCancelledNotification($document));
            } catch (\Throwable $e) {
                Log::error('Invoice cancellation notification failed', ['document_id' => $document->id, 'exception' => $e]);
            }
        }

        return response()->json([
            'data' => new DocumentResource($document->fresh()->load('items', 'client')),
            'message' => "{$document->document_number} has been cancelled.",
        ]);
    }

    /**
     * A cancelled invoice that was funding a domain register/transfer/renew
     * (DocumentObserver's counterpart — that fires the order on payment,
     * this undoes it on cancellation) must not leave an orphaned Domain row
     * behind: a 'pending' register/transfer domain with nothing left to pay
     * for it would otherwise sit there forever and permanently block any
     * future order for that same name (the uniqueness check has no idea the
     * invoice is dead). A cancelled renewal is different — the domain is
     * already owned and stays active/expired either way, so only its stale
     * pending_action is cleared, status is left untouched.
     */
    private function cancelLinkedDomainOrder(Document $document): void
    {
        $domains = Domain::withoutGlobalScopes()
            ->where(fn ($q) => $q
                ->where('meta->order_document_id', $document->id)
                ->orWhere('meta->renewal_document_id', $document->id))
            ->whereNotNull('meta->pending_action')
            ->get();

        foreach ($domains as $domain) {
            $meta = $domain->meta ?? [];
            $wasRegisterOrTransfer = in_array($meta['pending_action'] ?? null, ['register', 'transfer'], true);
            unset($meta['pending_action'], $meta['pending_years']);

            $domain->update([
                'status' => ($wasRegisterOrTransfer && $domain->status === 'pending') ? 'cancelled' : $domain->status,
                'meta' => $meta,
            ]);
        }
    }

    public function uncancel(Document $document)
    {
        if ($document->status !== 'cancelled') {
            return response()->json(['message' => 'Only cancelled documents can be restored.'], 422);
        }

        // Restore to 'sent' — if overdue, the cron will update it automatically
        $newStatus = $document->due_date && $document->due_date->lt(now()) ? 'overdue' : 'sent';
        $document->update(['status' => $newStatus]);

        return response()->json([
            'data' => new DocumentResource($document->fresh()->load('items', 'client')),
            'message' => "{$document->document_number} has been restored.",
        ]);
    }

    public function removeItem(Document $document, DocumentItem $item)
    {
        if ($document->status === 'paid') {
            return response()->json(['message' => 'Cannot modify a paid document.'], 422);
        }

        if ($document->status === 'cancelled') {
            return response()->json(['message' => 'Cannot modify a cancelled document.'], 422);
        }

        if ($item->document_id !== $document->id) {
            return response()->json(['message' => 'Item does not belong to this document.'], 422);
        }

        $remainingItems = $document->items()->where('id', '!=', $item->id)->count();
        if ($remainingItems === 0) {
            return response()->json(['message' => 'Cannot remove the last item. Cancel the invoice instead.'], 422);
        }

        return DB::transaction(function () use ($document, $item) {
            $item->delete();

            // Recalculate totals from remaining items
            $subtotal = 0;
            $discountTotal = 0;
            $taxAmount = 0;

            foreach ($document->items()->get() as $remaining) {
                $lineBase = $remaining->quantity * $remaining->price;
                $lineDiscount = $remaining->discount_type === 'flat'
                    ? min($remaining->discount_value, $lineBase)
                    : $lineBase * ($remaining->discount_value / 100);
                $subtotal += $lineBase;
                $discountTotal += $lineDiscount;
                $taxAmount += $remaining->tax_amount;
            }

            $document->update([
                'subtotal' => round($subtotal, 2),
                'discount_amount' => round($discountTotal, 2),
                'tax_amount' => round($taxAmount, 2),
                'total' => round($subtotal - $discountTotal + $taxAmount, 2),
            ]);

            return response()->json([
                'data' => new DocumentResource($document->fresh()->load('items', 'client', 'payments')),
                'message' => "Item removed. Invoice total updated.",
            ]);
        });
    }

    public function merge(Request $request)
    {
        $request->validate([
            'document_ids' => 'required|array|min:2',
            'document_ids.*' => 'uuid',
        ]);

        $documents = Document::whereIn('id', $request->document_ids)
            ->where('type', 'invoice')
            ->whereNotIn('status', ['paid', 'cancelled'])
            ->with('items', 'client')
            ->get();

        if ($documents->count() < 2) {
            return response()->json(['message' => 'At least 2 unpaid invoices are required to merge.'], 422);
        }

        // All invoices must belong to the same client
        $clientIds = $documents->pluck('client_id')->unique();
        if ($clientIds->count() > 1) {
            return response()->json(['message' => 'All invoices must belong to the same client.'], 422);
        }

        // Block merge if any invoice has partial payments
        $hasPayments = $documents->filter(fn ($d) => (float) $d->paid_amount > 0);
        if ($hasPayments->count() > 0) {
            $nums = $hasPayments->pluck('document_number')->join(', ');
            return response()->json([
                'message' => "Cannot merge invoices with existing payments ({$nums}). Remove payments first.",
            ], 422);
        }

        $client = $documents->first()->client;

        $mergedDoc = DB::transaction(function () use ($documents, $client) {
            $tenant = auth()->user()->tenant;

            // Gather all line items and calculate totals
            $subtotal = 0;
            $discountTotal = 0;
            $taxAmount = 0;
            $allItems = [];
            $mergedNumbers = [];

            foreach ($documents as $doc) {
                $mergedNumbers[] = $doc->document_number;
                foreach ($doc->items as $item) {
                    $lineBase = $item->quantity * $item->price;
                    $lineDiscount = $item->discount_type === 'flat'
                        ? min($item->discount_value, $lineBase)
                        : $lineBase * ($item->discount_value / 100);

                    $subtotal += $lineBase;
                    $discountTotal += $lineDiscount;
                    $taxAmount += $item->tax_amount;

                    $allItems[] = [
                        'product_service_id' => $item->product_service_id,
                        'item_type' => $item->item_type,
                        'description' => $item->description,
                        'quantity' => $item->quantity,
                        'price' => $item->price,
                        'discount_type' => $item->discount_type,
                        'discount_value' => $item->discount_value,
                        'tax_percent' => $item->tax_percent,
                        'tax_amount' => $item->tax_amount,
                        'total' => $item->total,
                        'unit' => $item->unit,
                    ];
                }
            }

            // Use the latest due date from all merged invoices
            $latestDueDate = $documents->max('due_date');

            $mergedDoc = Document::create([
                'client_id' => $client->id,
                'type' => 'invoice',
                'document_number' => app(DocumentNumberService::class)
                    ->generate('invoice', $tenant->id),
                'date' => now()->format('Y-m-d'),
                'due_date' => $latestDueDate,
                'subtotal' => round($subtotal, 2),
                'discount_amount' => round($discountTotal, 2),
                'tax_amount' => round($taxAmount, 2),
                'total' => round($subtotal - $discountTotal + $taxAmount, 2),
                'notes' => 'Merged from: ' . implode(', ', $mergedNumbers),
                'status' => 'sent',
                'created_by' => auth()->id(),
            ]);

            foreach ($allItems as $item) {
                $mergedDoc->items()->create($item);
            }

            // Cancel original invoices
            foreach ($documents as $doc) {
                $doc->update(['status' => 'cancelled']);
            }

            $mergedDoc->load('items', 'client');
            $mergedDoc->mergedCount = count($mergedNumbers);

            return $mergedDoc;
        });

        // Send merged invoice to client AFTER the transaction commits, so a queued job
        // can't race an uncommitted row and a delivery failure can't roll back the merge.
        $message = "Merged {$mergedDoc->mergedCount} invoices into {$mergedDoc->document_number}.";
        try {
            $client->notifyNow(new \App\Notifications\InvoiceSentNotification($mergedDoc));
        } catch (\Throwable $e) {
            Log::error('Document send failed', ['document_id' => $mergedDoc->id, 'exception' => $e]);
            $message = "Merged {$mergedDoc->mergedCount} invoices into {$mergedDoc->document_number}, but the email could not be sent: {$e->getMessage()}";
        }

        return response()->json([
            'data' => new DocumentResource($mergedDoc),
            'message' => $message,
        ]);
    }

    public function remindUnpaid(Request $request)
    {
        $request->validate([
            'document_ids' => 'required|array|min:1',
            'document_ids.*' => 'uuid',
            'channel' => 'required|in:email,sms,whatsapp,both',
        ]);

        $tenant = Tenant::find(auth()->user()->tenant_id);
        $documents = Document::whereIn('id', $request->document_ids)
            ->where('type', 'invoice')
            ->whereIn('status', ['sent', 'overdue', 'partial'])
            ->with('client')
            ->get();

        // Group invoices by client — one notification per client
        $grouped = $documents->groupBy('client_id');

        $sent = 0;
        $failed = 0;
        $skipped = 0;
        $errors = [];
        $invoiceCount = 0;

        foreach ($grouped as $clientId => $clientDocs) {
            $client = $clientDocs->first()->client;
            if (!$client) {
                $skipped += $clientDocs->count();
                continue;
            }

            if ($request->channel === 'email' && !$client->email) {
                $skipped += $clientDocs->count();
                continue;
            }
            if ($request->channel === 'sms' && !$client->phone) {
                $skipped += $clientDocs->count();
                continue;
            }

            try {
                if ($clientDocs->count() === 1) {
                    // Single invoice — use the original per-invoice notification
                    $document = $clientDocs->first();
                    $daysRemaining = $document->due_date
                        ? (int) Carbon::today()->diffInDays($document->due_date, false)
                        : 0;

                    $notification = new RecurringInvoiceReminderNotification(
                        $document,
                        $tenant,
                        max($daysRemaining, 0),
                    );
                    $notification->forceChannels = $request->channel;
                    $client->notifyNow($notification);
                } else {
                    // Multiple invoices — send one bundled reminder
                    $notification = new \App\Notifications\BundledReminderNotification(
                        $clientDocs,
                        $tenant,
                    );
                    $notification->forceChannels = $request->channel;
                    $client->notifyNow($notification);
                }

                $sent++;
                $invoiceCount += $clientDocs->count();
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = $client->name . ': ' . $e->getMessage();
            }
        }

        $message = "Reminder sent to {$sent} client(s) covering {$invoiceCount} invoice(s)";
        if ($failed) {
            $message .= ", {$failed} failed";
        }
        if ($skipped) {
            $message .= ", {$skipped} skipped (missing contact)";
        }

        return response()->json([
            'message' => $message,
            'sent' => $sent,
            'failed' => $failed,
            'skipped' => $skipped,
            'errors' => $errors,
        ], $sent > 0 ? 200 : ($failed > 0 ? 422 : 200));
    }
}
