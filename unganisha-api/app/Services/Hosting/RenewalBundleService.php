<?php

namespace App\Services\Hosting;

use App\Models\ClientSubscription;
use App\Models\Document;
use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\RecurringInvoiceLog;
use App\Services\RecurringInvoiceService;

/**
 * Resolves and bills whatever a hosting account's domain owes — the hosting
 * plan, its domain registration, or both — as one bundled invoice. Shared by
 * the staff-facing "Generate Invoice" action (HostingAccountController) and
 * the WhatsApp self-service renewal webhook, so there is exactly one place
 * that creates this kind of invoice and exactly one place that wires the
 * result up to actually renew the domain at the registry.
 */
class RenewalBundleService
{
    /**
     * The hosting account's real hosting-PLAN subscription — not just
     * $hostingAccount->subscription, which has repeatedly been found
     * pointing at the wrong subscription for this domain (a Backup add-on,
     * a Domain Registration, or a stale cancelled one — see
     * PlanChangeService's own fallback for the first instance of this).
     * Prefers the active "Web Hosting" subscription matched by domain
     * name; falls back to the direct relation if none matches.
     */
    public function hostingPlanSubscription(HostingAccount $hostingAccount): ?ClientSubscription
    {
        // NOT status='active' only — a hosting-plan subscription suspended
        // for non-payment is exactly the one a renewal needs to find (found
        // live on hdlworld.co.tz: the real "Universal Web Hosting Package"
        // subscription, TZS 80,500, was suspended, so this query found
        // nothing and silently fell back to $hostingAccount->subscription —
        // which here pointed at the Domain Registration instead, so the
        // actual hosting renewal was never even considered).
        $byDomain = ClientSubscription::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('tenant_id', $hostingAccount->tenant_id)
            ->where('label', $hostingAccount->domain)
            ->where('status', '!=', 'cancelled')
            ->whereHas('productService', fn ($q) => $q->where('category', 'Web Hosting'))
            ->with('productService')
            ->latest('start_date')
            ->first();

        return $byDomain ?? $hostingAccount->subscription;
    }

    /**
     * This domain's own email-only subscription, if any, separate from the
     * web hosting plan above — a client can legitimately have both at once
     * (confirmed live: sephilsapphire.co.tz pays for "System Web Hosting
     * Package" AND, separately, "Business Email Starter", TZS 60,000 — the
     * latter was missing entirely from bundling since every candidate here
     * used to only ever look at category='Web Hosting').
     */
    public function emailPlanSubscription(HostingAccount $hostingAccount): ?ClientSubscription
    {
        return ClientSubscription::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('tenant_id', $hostingAccount->tenant_id)
            ->where('label', $hostingAccount->domain)
            ->where('status', '!=', 'cancelled')
            ->whereHas('productService', fn ($q) => $q->where('category', 'Business E-mail'))
            ->with('productService')
            ->latest('start_date')
            ->first();
    }

    /**
     * This domain's own registration subscription, if any — "hosting" for a
     * client is the hosting plan AND the domain together, so the manual
     * invoice action bundles both rather than leaving the domain renewal
     * out (matches how the automated job groups everything due for a
     * client into one invoice). Not required — many domains are registered
     * elsewhere — so this returns null rather than erroring when absent.
     * Deliberately not status-filtered to 'active': a lapsed domain
     * subscription is exactly the case staff need to manually re-invoice.
     */
    public function domainSubscription(HostingAccount $hostingAccount): ?ClientSubscription
    {
        return ClientSubscription::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('tenant_id', $hostingAccount->tenant_id)
            ->where('label', $hostingAccount->domain)
            ->where('status', '!=', 'cancelled')
            ->whereHas('productService', fn ($q) => $q->where('category', 'Domain'))
            ->with('productService')
            ->latest('start_date')
            ->first();
    }

    /**
     * @param  bool  $selfService  Extra caution for unattended flows (WhatsApp bot, client
     *                             portal): excludes anything in a status other than
     *                             'active'/'expired'/'suspended' — this does NOT exclude
     *                             'suspended' itself, since ClientSubscription.status only
     *                             ever becomes 'suspended' via SuspendUnpaidSubscriptions
     *                             (unpaid, past grace period), which is exactly what
     *                             self-service renewal is for. A cancelled or otherwise
     *                             abnormal subscription still needs a human. Staff using
     *                             the manual "Generate Invoice" button retain full
     *                             judgement regardless, so this defaults off.
     * @param  bool  $includeDomain  False for the client portal's Hosting page, which bills
     *                               hosting only — domain renewal there has its own dedicated
     *                               "Renew" action on the portal's Domains page (and its own,
     *                               TLD-accurate pricing via DomainBillingService, which this
     *                               generic product-price path does not match). True (default)
     *                               for staff's "Generate Invoice" and the WhatsApp self-service
     *                               flow, which intentionally bundle both into one invoice.
     * @return array{candidates: ClientSubscription[], billable: ClientSubscription[]}
     */
    public function billableSubscriptions(HostingAccount $hostingAccount, bool $selfService = false, bool $includeDomain = true): array
    {
        // Deduped by id: when there's no separate active "Web Hosting"
        // subscription for this domain, hostingPlanSubscription() falls back
        // to the account's direct relation — which can be the SAME row
        // domainSubscription() also finds (e.g. a domain-only hosting account
        // whose stored subscription is the Domain Registration itself). Without
        // this, that one subscription would be billed twice in the same invoice
        // (found live on hdlworld.co.tz: a single TZS 20,000 subscription
        // produced a TZS 40,000 preview).
        $candidates = collect([
            $this->hostingPlanSubscription($hostingAccount),
            $this->emailPlanSubscription($hostingAccount),
            $includeDomain ? $this->domainSubscription($hostingAccount) : null,
        ])->filter()->unique('id')->values()->all();

        // Never re-bundle a subscription that already has a real invoice —
        // hosting and domain are invoiced independently, so one having a
        // current invoice must not block (or duplicate-charge) the other.
        // AND never bill one that isn't actually due soon — billableSubscriptions()
        // has no other signal for "due" (RecurringInvoiceService's own automatic
        // cron independently pre-filters to a 30-day window before it ever reaches
        // this kind of billing math — this path had no equivalent guard at all,
        // which meant a domain paid a year in advance could be billed again
        // immediately just for lacking a currently-open invoice. Found live: several
        // real clients' domains 9-12 months from expiry were showing as "billable").
        // ClientSubscription.status only ever becomes 'suspended' via
        // SuspendUnpaidSubscriptions (unpaid past the grace period) — unlike
        // HostingAccount::suspensionReason(), which also covers bandwidth/ToS
        // suspensions at the cPanel level, a *subscription* suspension is
        // always billing-caused. That's exactly what self-service renewal
        // exists to let the client fix themselves; excluding it here would
        // turn "Renew" into a dead end for the single most common reason a
        // client reaches for it.
        $billable = array_values(array_filter(
            $candidates,
            fn ($sub) => $this->isBillable($sub, $selfService)
        ));

        return compact('candidates', 'billable');
    }

    /** Shared eligibility check used by billableSubscriptions() and the HostingAccount-less fallback in bundleHostingIntoDomainInvoice(). */
    private function isBillable(ClientSubscription $sub, bool $selfService): bool
    {
        return !$this->hasCurrentInvoice($sub)
            && $this->isDueSoon($sub)
            && (!$selfService || in_array($sub->status, ['active', 'expired', 'suspended'], true));
    }

    /** Due within the next 45 days, or already past due — never further out. */
    private function isDueSoon(ClientSubscription $sub): bool
    {
        return $sub->expire_date && $sub->expire_date->lte(now()->addDays(45));
    }

    /** Whether $sub already has an invoice that represents a real charge (not draft/cancelled). */
    public function hasCurrentInvoice(ClientSubscription $sub): bool
    {
        return RecurringInvoiceLog::withoutGlobalScopes()
            ->where('client_subscription_id', $sub->id)
            ->whereHas('document', fn ($q) => $q->whereIn('status', ['sent', 'overdue', 'partial', 'paid']))
            ->exists();
    }

    /**
     * The still-unpaid invoice that's blocking a fresh renewal (the
     * "everything already has a current invoice" case) — so the caller
     * can hand the client a way to pay THAT invoice instead of a dead end.
     * Null when there's genuinely nothing to point at (e.g. the blocking
     * invoice is already paid and activation just hasn't caught up).
     */
    public function existingUnpaidInvoice(HostingAccount $hostingAccount, bool $includeDomain = true): ?Document
    {
        $candidates = collect([
            $this->hostingPlanSubscription($hostingAccount),
            $this->emailPlanSubscription($hostingAccount),
            $includeDomain ? $this->domainSubscription($hostingAccount) : null,
        ])->filter()->unique('id')->values()->all();
        if (empty($candidates)) {
            return null;
        }

        $log = RecurringInvoiceLog::withoutGlobalScopes()
            ->whereIn('client_subscription_id', array_map(fn ($s) => $s->id, $candidates))
            ->whereHas('document', fn ($q) => $q->whereIn('status', ['sent', 'overdue', 'partial']))
            ->with('document')
            ->latest('invoice_created_at')
            ->first();

        return $log?->document;
    }

    /** Price preview for a manual "generate invoice" action — computes, doesn't create anything. */
    public function preview(HostingAccount $hostingAccount, bool $selfService = false, bool $includeDomain = true): array
    {
        ['candidates' => $candidates, 'billable' => $billable] = $this->billableSubscriptions($hostingAccount, $selfService, $includeDomain);
        if (empty($candidates)) {
            throw new \RuntimeException('No hosting-plan or domain subscription found for this domain.');
        }
        if (empty($billable)) {
            throw new \RuntimeException('Everything for this domain already has a current invoice — nothing left to bill.');
        }

        $preview = app(RecurringInvoiceService::class)->previewForSubscriptions($billable);

        return $preview + [
            'product_name' => implode(' + ', array_map(fn ($s) => $s->productService->name, $billable)),
            'client_name'  => $billable[0]->client()->withoutGlobalScopes()->value('name'),
        ];
    }

    /** Generates the renewal invoice this domain is missing — bundles the domain renewal in too, if it has one and $includeDomain is true. */
    public function generate(HostingAccount $hostingAccount, bool $selfService = false, bool $includeDomain = true): Document
    {
        ['candidates' => $candidates, 'billable' => $billable] = $this->billableSubscriptions($hostingAccount, $selfService, $includeDomain);
        if (empty($candidates)) {
            throw new \RuntimeException('No hosting-plan or domain subscription found for this domain.');
        }
        if (empty($billable)) {
            throw new \RuntimeException('Everything for this domain already has a current invoice — nothing left to bill.');
        }

        $document = app(RecurringInvoiceService::class)->generateForSubscriptions($billable);

        $this->markDomainRenewalPending($document, $billable);

        return $document;
    }

    /**
     * A domain-registration subscription in the bundle doesn't, by itself,
     * make the paid invoice actually renew the domain at the registry —
     * that only happens via DocumentObserver, which looks for a Domain row
     * carrying meta->renewal_document_id + pending_action, exactly as
     * DomainBillingService::createRenewalInvoice stamps it. This bundle
     * path bills a ClientSubscription, not a Domain, so without this the
     * client pays and the domain silently stays expired at the registry
     * (found live on manya.co.tz: invoice paid, subscription "renewed",
     * registry never touched).
     */
    private function markDomainRenewalPending(Document $document, array $billable): void
    {
        foreach ($billable as $sub) {
            if ($sub->productService?->category !== 'Domain') {
                continue;
            }

            $domain = Domain::withoutGlobalScopes()
                ->where('tenant_id', $sub->tenant_id)
                ->where('client_id', $sub->client_id)
                ->where('name', $sub->label)
                ->first();

            if (!$domain) {
                continue;
            }

            $domain->update(['meta' => array_merge($domain->meta ?? [], [
                'pending_action'      => 'renew',
                'pending_years'       => max(1, (int) $sub->quantity),
                'renewal_document_id' => $document->id,
            ])]);
        }
    }

    /**
     * Fold this domain's linked hosting-account plan into an ALREADY-CREATED
     * domain renewal invoice — shared by the automated cron
     * (ProcessDomainRenewals) and the staff "Renew" action
     * (DomainController::renew()), so both ever bundle the exact same way.
     * Intentionally never called for an auto-renew domain by either caller:
     * the wallet payment that follows is scoped to the domain alone, and
     * bundling would silently auto-pay the hosting portion too without the
     * client having opted into that.
     *
     * @return bool Whether a line item was actually appended.
     */
    public function bundleHostingIntoDomainInvoice(Domain $domain, Document $document, RecurringInvoiceService $recurring): bool
    {
        $hostingAccount = HostingAccount::withoutGlobalScopes()
            ->where('tenant_id', $domain->tenant_id)
            ->where('domain', $domain->name)
            ->first();

        if ($hostingAccount) {
            ['billable' => $billable] = $this->billableSubscriptions($hostingAccount, selfService: true, includeDomain: false);
        } else {
            // No real cPanel account for this domain at all — the hosting
            // plan is tracked purely as a billing subscription (confirmed
            // live for miracletechgroup.com's "Premier Web Hosting
            // Package": a genuine, overdue-since-March subscription with no
            // HostingAccount row whatsoever). Same eligibility check, found
            // directly by domain name instead of via a HostingAccount. Both
            // categories, not just Web Hosting: a client can have an
            // email-only plan with no separate web hosting at all.
            $subs = ClientSubscription::withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('tenant_id', $domain->tenant_id)
                ->where('label', $domain->name)
                ->where('status', '!=', 'cancelled')
                ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']))
                ->with('productService')
                ->get();
            $billable = $subs->filter(fn ($sub) => $this->isBillable($sub, true))->values()->all();
        }

        if (empty($billable)) {
            return false;
        }

        // A domain can owe BOTH a web hosting plan and a separate email
        // plan at once (confirmed live: sephilsapphire.co.tz pays for
        // "System Web Hosting Package" AND "Business Email Starter") — add
        // every eligible one, not just the first.
        foreach ($billable as $sub) {
            $recurring->appendSubscriptionToInvoice($document, $sub);
        }

        return true;
    }
}
