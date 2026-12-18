<?php

namespace App\Http\Controllers;

use App\Exceptions\RegistrarApiException;
use App\Exceptions\WhmApiException;
use App\Models\Client;
use App\Models\Document;
use App\Models\Domain;
use App\Models\DomainLog;
use App\Models\DomainTld;
use App\Models\Server;
use App\Services\DocumentNumberService;
use App\Services\Registrar\DomainRegistrarManager;
use App\Services\TenantWalletGateService;
use App\Services\TznicWhoisService;
use App\Services\WhmService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DomainController extends Controller
{
    public function __construct(private DomainRegistrarManager $registrar) {}

    /** Live availability check (read-only EPP). */
    public function check(Request $request)
    {
        $data = $request->validate(['name' => 'required|string|max:255|regex:/^[a-z0-9][a-z0-9.-]+\.[a-z.]{2,}$/i']);
        $name = strtolower($data['name']);

        $pricing = DomainTld::priceFor(auth()->user()->tenant_id, $this->tldOf($name));

        if (!$pricing && DomainTld::disabledNameCom(auth()->user()->tenant_id, $this->tldOf($name))) {
            return response()->json(['name' => $name, 'available' => null, 'reason' => sprintf(DomainTld::DISABLED_HINT, $this->tldOf($name)), 'offered' => false, 'pricing' => null]);
        }

        // No registrar driver can answer for this TLD (gTLDs — only .tz is
        // FRED-backed) — nothing to ask, so don't pretend to ask it.
        if ($pricing && $pricing->is_unmanaged && $pricing->registrar !== 'namecom') {
            $result = ['available' => true, 'reason' => 'Manually fulfilled — verify availability yourself before ordering; this was not checked against a live registry.'];
        } else {
            try {
                $result = $this->registrar->checkFor(auth()->user()->tenant_id, $name, $pricing);
            } catch (RegistrarApiException $e) {
                return response()->json(['message' => 'Registry check failed: ' . $e->getMessage()], 422);
            }
        }

        return response()->json([
            'name'      => $name,
            'available' => $result['available'],
            'reason'    => $result['reason'],
            'pricing'   => $pricing ? [
                'tld'            => $pricing->tld,
                'register_price' => (float) $pricing->register_price,
                'renew_price'    => (float) $pricing->renew_price,
                'transfer_price' => (float) $pricing->transfer_price,
                'years_min'      => $pricing->years_min,
                'years_max'      => $pricing->years_max,
            ] : null,
        ]);
    }

    /** Multi-TLD search: typed TLD first, then the popular on-sale TLDs (see DomainSuggestService). */
    public function suggest(Request $request, \App\Services\Registrar\DomainSuggestService $svc)
    {
        $data = $request->validate(\App\Services\Registrar\DomainSuggestService::rules());
        [$body, $status] = $svc->respond(auth()->user()->tenant_id, $data, 'staff');

        return response()->json($body, $status);
    }

    /**
     * WHOIS lookup for a .tz domain, straight from the TZNIC registry (port 43)
     * — the same data as whois.tznic.or.tz, in-house. Flags whether the domain
     * is sponsored by this tenant's own registrar.
     */
    public function whois(Request $request, TznicWhoisService $whois)
    {
        $data = $request->validate(['name' => 'required|string|max:255']);
        $domain = $whois->normalise($data['name']);

        if (!str_ends_with($domain, '.tz') || substr_count($domain, '.') < 1) {
            return response()->json(['message' => 'Enter a .tz domain, e.g. example.co.tz.'], 422);
        }

        $res = $whois->lookup($domain);

        $ours = $this->ourRegistrarHandle();
        $res['our_registrar'] = $ours;
        $res['is_ours'] = (bool) ($ours && $res['registrar'] && strcasecmp($res['registrar'], $ours) === 0);

        return response()->json(['data' => $res]);
    }

    public function index(Request $request)
    {
        $query = Domain::with(['client:id,name', 'registrarAccount:id,name']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        } else {
            // Domains the client has given up on (no more renewal) stay out
            // of the main list by default — they live on their own Archived
            // Domains page, which asks for status=cancelled explicitly.
            $query->where('status', '!=', 'cancelled');
        }
        if ($request->boolean('hide_verified')) {
            // Lets staff working through a review pass focus on what's
            // actually left to check — already-confirmed domains stay out
            // until explicitly shown again.
            $query->whereNull('verified_at');
        }
        if ($request->filled('client_id')) $query->where('client_id', $request->client_id);
        if ($request->filled('search')) {
            $query->where('name', 'like', "%{$request->search}%");
        }
        if ($request->boolean('expiring')) {
            $query->where('status', 'active')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now()->addDays(45));
        }
        if ($request->filled('ours')) {
            $handle = $this->ourRegistrarHandle();
            $request->boolean('ours')
                ? $query->where('meta->sponsoring_registrar', $handle)
                : $query->whereIn('status', ['active', 'expired'])->where(fn ($q) => $q
                    ->whereNull('meta->sponsoring_registrar')
                    ->orWhere('meta->sponsoring_registrar', '!=', $handle));
        }

        if ($request->filled('invoice_status')) {
            match ($request->invoice_status) {
                'none'   => $query->whereNull('meta->renewal_document_id'),
                'paid'   => $query->whereIn('meta->renewal_document_id', fn ($q) => $q
                    ->select('id')->from('documents')->where('status', 'paid')),
                'unpaid' => $query->whereNotNull('meta->renewal_document_id')->whereIn('meta->renewal_document_id', fn ($q) => $q
                    ->select('id')->from('documents')->whereNotIn('status', ['paid', 'cancelled'])),
                // Past its own expiry date with no renewal invoice ever raised — the
                // "fell through the cracks" case. Checked against expires_at directly
                // rather than status='expired' alone: a domain just added by hand (or
                // not yet caught by the nightly sync) can be past-due while still
                // carrying status='active'.
                'overdue' => $query->whereIn('status', ['active', 'expired'])
                    ->whereNotNull('expires_at')->where('expires_at', '<=', now())
                    ->whereNull('meta->renewal_document_id'),
                default  => null,
            };
        }

        if ($request->filled('registrar')) {
            $linked = fn ($q) => $q->whereNotNull('meta->namecom')->orWhere('meta->registrar', 'namecom');
            match ($request->registrar) {
                'tznic'            => $query->where('name', 'like', '%.tz')->whereNull('meta->namecom'),
                'namecom'          => $query->where($linked),
                'unlinked'         => \App\Services\Registrar\DomainRegistrarLookup::scopeUnlinked($query),
                'namecom_unlinked' => \App\Services\Registrar\DomainRegistrarLookup::scopeUnlinked($query)->where('meta->registrar_lookup->kind', 'namecom'),
                'other'            => \App\Services\Registrar\DomainRegistrarLookup::scopeUnlinked($query)->where('meta->registrar_lookup->kind', 'other'),
                default            => null,
            };
        }

        if ($request->filled('hosting')) {
            // Same match a renewal bundle uses (client + label = domain name).
            $hostingSub = fn ($q) => $q->from('client_subscriptions')
                ->join('product_services', 'product_services.id', '=', 'client_subscriptions.product_service_id')
                ->whereColumn('client_subscriptions.client_id', 'domains.client_id')
                ->whereRaw('LOWER(client_subscriptions.label) = LOWER(domains.name)')
                ->whereNull('client_subscriptions.deleted_at')
                ->whereIn('client_subscriptions.status', ['active', 'suspended'])
                ->whereIn('product_services.category', ['Web Hosting', 'Business E-mail']);
            $request->hosting === 'with' ? $query->whereExists($hostingSub) : $query->whereNotExists($hostingSub);
        }

        if ($request->date_match === 'mismatch') {
            // Same match + scope as the 'hosting' filter above, plus both
            // sides actually having a date to compare.
            $query->whereNotNull('expires_at')->whereExists(fn ($q) => $q->from('client_subscriptions')
                ->join('product_services', 'product_services.id', '=', 'client_subscriptions.product_service_id')
                ->whereColumn('client_subscriptions.client_id', 'domains.client_id')
                ->whereRaw('LOWER(client_subscriptions.label) = LOWER(domains.name)')
                ->whereNull('client_subscriptions.deleted_at')
                ->whereIn('client_subscriptions.status', ['active', 'suspended'])
                ->whereIn('product_services.category', ['Web Hosting', 'Business E-mail'])
                ->whereNotNull('client_subscriptions.expire_date')
                ->whereRaw('DATE(client_subscriptions.expire_date) != DATE(domains.expires_at)'));
        }

        if ($request->boolean('linode_cpanel_conflict')) {
            // Same pair of checks as the linode_cpanel_conflict flag computed
            // below, just applied to the query instead of the page — lets
            // staff pull up only the domains actually needing a WHM check.
            $query->whereExists(fn ($q) => $q->from('linode_resources')
                ->whereColumn('linode_resources.domain_id', 'domains.id')
                ->where('linode_resources.status', '!=', 'terminated'))
                ->whereExists(fn ($q) => $q->from('hosting_accounts')
                    ->whereColumn('hosting_accounts.tenant_id', 'domains.tenant_id')
                    ->whereRaw('LOWER(hosting_accounts.domain) = LOWER(domains.name)')
                    ->where('hosting_accounts.status', '!=', 'terminated'));
        }

        // Soonest-expiring (or already past due) first — already-expired ones
        // first, then soon-expiring, then everything with plenty of time left
        // last — since that's the operationally useful order when the point
        // of looking is to catch renewals needing attention. This is now the
        // default for every view except Pending/Failed/Cancelled, where
        // expires_at is largely meaningless (newest-first there instead).
        if (in_array($request->status, ['pending', 'failed', 'cancelled'], true)) {
            $query->orderByDesc('created_at');
        } else {
            // On an unfiltered/mixed-status view, a year-old cancelled domain's
            // stale expires_at would otherwise float straight to the top —
            // push cancelled/failed below every live (active/expired/pending)
            // domain first, THEN soonest-expiring within that.
            $query->orderByRaw("status IN ('cancelled','failed'), expires_at IS NULL, expires_at ASC");
        }

        $page = $query->paginate(min((int) $request->get('per_page', 20), 100));

        // Staff-only registrar view (never part of the portal responses).
        $accounts = \App\Models\NameComAccount::all();
        $labels = $accounts->mapWithKeys(fn ($a) => [$a->id => $a->displayLabel()])->all();
        $defaultId = ($accounts->firstWhere('is_default', true) ?? $accounts->first())?->id;
        $page->getCollection()->each(fn ($d) => $d->setAttribute('registrar_view', \App\Services\Registrar\DomainRegistrarLookup::view($d, $labels, $defaultId)));

        // The latest invoice raised for this domain (registration or
        // renewal) — DomainBillingService stamps its id onto meta every
        // time it creates one, so staff can see at a glance whether one
        // exists at all and whether it's actually been paid.
        $documentIds = $page->getCollection()->pluck('meta.renewal_document_id')->filter()->unique()->values();
        $documents = $documentIds->isEmpty()
            ? collect()
            : \App\Models\Document::withoutGlobalScopes()->whereIn('id', $documentIds)->get(['id', 'document_number', 'status', 'total', 'due_date'])->keyBy('id');
        $page->getCollection()->each(function ($d) use ($documents) {
            $doc = $documents->get(data_get($d->meta, 'renewal_document_id'));
            $d->setAttribute('latest_invoice', $doc ? [
                'id'       => $doc->id,
                'number'   => $doc->document_number,
                'status'   => $doc->status,
                'total'    => (float) $doc->total,
                'due_date' => $doc->due_date,
            ] : null);
        });

        // Whatever hosting/email plan is tracked for this domain, if any —
        // matched the same way RenewalBundleService does (client + label =
        // domain name), so this agrees with what a renewal would bundle in.
        $clientIds = $page->getCollection()->pluck('client_id')->filter()->unique()->values();
        $names = $page->getCollection()->pluck('name')->unique()->values();
        $hostingSubs = $clientIds->isEmpty() ? collect() : \App\Models\ClientSubscription::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('client_id', $clientIds)
            ->whereIn('label', $names)
            ->whereIn('status', ['active', 'suspended'])
            ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']))
            ->with('productService:id,name,category')
            ->get()
            ->groupBy(fn ($s) => $s->client_id . '|' . strtolower((string) $s->label));
        $chosenHostingSubId = [];
        $page->getCollection()->each(function ($d) use ($hostingSubs, &$chosenHostingSubId) {
            $allSubs = ($hostingSubs->get($d->client_id . '|' . strtolower($d->name)) ?? collect())
                ->sortByDesc('expire_date')->values();
            $sub = $allSubs->first();
            $d->setAttribute('hosting_plan', $sub ? [
                'name'        => $sub->productService->name,
                'category'    => $sub->productService->category,
                'status'      => $sub->status,
                'expire_date' => $sub->expire_date?->format('Y-m-d'),
            ] : null);
            // Every tracked plan, not just the furthest-dated one — a
            // domain can owe both a web hosting plan AND a separate email
            // plan at once (confirmed live: sephilsapphire.co.tz has both
            // "System Web Hosting Package" and "Business Email Starter").
            $d->setAttribute('hosting_plans', $allSubs->map(fn ($s) => [
                'name'        => $s->productService->name,
                'category'    => $s->productService->category,
                'status'      => $s->status,
                'expire_date' => $s->expire_date?->format('Y-m-d'),
            ])->values()->all());
            if ($sub) {
                $chosenHostingSubId[$d->id] = $sub->id;
            }
        });

        // Every real invoice touching this domain — its own renewal AND,
        // separately, whatever its tracked hosting plan is billed on
        // (confirmed live: cahctz.com has two unpaid invoices, INV-2026-0356
        // for the domain and INV-2026-0363 for hosting — latest_invoice
        // alone only ever showed the domain's own one).
        $hostingInvoiceLogs = empty($chosenHostingSubId) ? collect() : \App\Models\RecurringInvoiceLog::withoutGlobalScopes()
            ->whereIn('client_subscription_id', array_values($chosenHostingSubId))
            ->whereHas('document', fn ($q) => $q->whereIn('status', ['sent', 'overdue', 'partial', 'paid']))
            ->with('document:id,document_number,status,total,due_date')
            ->get()
            ->groupBy('client_subscription_id');
        $page->getCollection()->each(function ($d) use ($chosenHostingSubId, $hostingInvoiceLogs) {
            $invoices = collect([$d->latest_invoice])->filter();
            foreach (($hostingInvoiceLogs->get($chosenHostingSubId[$d->id] ?? null) ?? collect()) as $log) {
                if (!$log->document) {
                    continue;
                }
                $invoices->push([
                    'id'       => $log->document->id,
                    'number'   => $log->document->document_number,
                    'status'   => $log->document->status,
                    'total'    => (float) $log->document->total,
                    'due_date' => $log->document->due_date,
                ]);
            }
            $d->setAttribute('invoices', $invoices->unique('id')->values()->all());
        });

        // Whether a real cPanel account actually exists for this domain —
        // separate from the billing-side hosting_plan/hosting_plans above,
        // which only reflect what's tracked for invoicing, not whether the
        // server-side account itself was ever provisioned.
        $cpanelAccounts = \App\Models\HostingAccount::withoutGlobalScopes()
            ->whereIn('domain', $names)
            ->where('status', '!=', 'terminated')
            ->get(['id', 'domain', 'status'])
            ->keyBy(fn ($a) => strtolower($a->domain));
        $page->getCollection()->each(function ($d) use ($cpanelAccounts) {
            $account = $cpanelAccounts->get(strtolower($d->name));
            $d->setAttribute('cpanel_status', $account?->status);
            $d->setAttribute('cpanel_account_id', $account?->id);
        });

        // Flags a real conflict: the domain is tracked as living on a Linode
        // instance (linode_resources.domain_id) yet still has a cPanel
        // account too — almost always a stale WHM account that should have
        // been terminated when the client moved to Linode (confirmed live:
        // leruma.co.tz and 5 sibling domains under the same client).
        $domainIds = $page->getCollection()->pluck('id');
        $linodeDomainIds = \App\Models\LinodeResource::whereIn('domain_id', $domainIds)
            ->where('status', '!=', 'terminated')
            ->pluck('domain_id')->unique();
        $page->getCollection()->each(function ($d) use ($linodeDomainIds) {
            $d->setAttribute('linode_cpanel_conflict', $d->cpanel_status !== null && $linodeDomainIds->contains($d->id));
        });

        // Everything the client is actually billed for this domain overall —
        // the domain's own registration plus whatever hosting/email plan(s)
        // are tracked alongside it — same price-resolution rule and grouping
        // convention as InfrastructureOverviewController's total_charge, so
        // the two pages always agree on what a domain costs.
        $allBillingSubs = $clientIds->isEmpty() ? collect() : \App\Models\ClientSubscription::withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('client_id', $clientIds)
            ->whereIn('label', $names)
            ->whereNotIn('status', ['cancelled'])
            ->with('productService:id,category,price')
            ->get(['id', 'label', 'client_id', 'product_service_id', 'status', 'quantity', 'recurring_amount', 'metadata']);
        $chargeByKey = $allBillingSubs
            ->groupBy(fn ($s) => strtolower((string) $s->label) . '|' . $s->client_id)
            ->map(function ($group) {
                $lines = $group->map(function ($s) {
                    $hasOverride = is_array($s->metadata ?? null) && !empty($s->metadata['price_override']) && $s->recurring_amount !== null;
                    $unitPrice = $hasOverride ? (float) $s->recurring_amount : (float) ($s->productService->price ?? 0);
                    return ['category' => $s->productService->category ?? 'Other', 'amount' => $s->quantity * $unitPrice];
                });
                return [
                    'total'     => $lines->sum('amount'),
                    'breakdown' => $lines->map(fn ($l) => $l['category'] . ': ' . number_format($l['amount'])),
                ];
            });
        $page->getCollection()->each(function ($d) use ($chargeByKey) {
            $charge = $chargeByKey->get(strtolower($d->name) . '|' . $d->client_id);
            $d->setAttribute('total_charge', $charge['total'] ?? null);
            $d->setAttribute('charge_breakdown', $charge ? $charge['breakdown']->implode(', ') : null);
        });

        return response()->json(['data' => $page]);
    }

    /**
     * Every domain with an SSL check on file (SyncDomains' nightly SslProbe,
     * cached in meta), soonest-expiring first — no live probing here, this
     * just reads what the nightly sync already found.
     */
    public function sslExpiry(Request $request)
    {
        $query = Domain::with('client:id,name')
            ->where('meta->ssl_expires_at', '!=', null)
            ->whereIn('status', ['active', 'pending']);

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(fn ($q) => $q->where('name', 'like', "%{$s}%")
                ->orWhereHas('client', fn ($q2) => $q2->where('name', 'like', "%{$s}%")));
        }
        if ($request->boolean('invalid_only')) {
            $query->where('meta->ssl_valid', false);
        }

        $domains = $query->get();

        $rows = $domains->map(fn ($d) => [
            'id'             => $d->id,
            'name'           => $d->name,
            'client'         => $d->client ? ['id' => $d->client->id, 'name' => $d->client->name] : null,
            'ssl_valid'      => (bool) ($d->meta['ssl_valid'] ?? false),
            'ssl_expires_at' => $d->meta['ssl_expires_at'] ?? null,
            'ssl_issuer'     => $d->meta['ssl_issuer'] ?? null,
            'days_left'      => isset($d->meta['ssl_expires_at'])
                ? now()->startOfDay()->diffInDays(\Carbon\Carbon::parse($d->meta['ssl_expires_at'])->startOfDay(), false)
                : null,
        ])->sortBy('days_left')->values();

        return response()->json(['data' => $rows]);
    }

    /** Staff toggle: same policy as the portal — wallet-funded when ON. */
    public function setAutoRenew(Request $request, Domain $domain)
    {
        $data = $request->validate(['enabled' => 'required|boolean']);

        if ($data['enabled']) {
            if ($domain->meta['unmanaged'] ?? false) {
                return response()->json(['message' => 'Unmanaged gTLD — auto-renew is not available (renew manually at its registrar).'], 422);
            }
            if (!in_array($domain->status, ['active', 'expired'])) {
                return response()->json(['message' => 'Auto-renew is only available for active domains.'], 422);
            }
        }

        $domain->update(['auto_renew' => $data['enabled']]);

        return response()->json([
            'data'    => ['auto_renew' => $domain->auto_renew],
            'message' => $data['enabled']
                ? "Auto-renew ON for {$domain->name} — renewals are paid from the client's wallet balance."
                : "Auto-renew OFF for {$domain->name}.",
        ]);
    }

    /** Live nameserver list for a domain (registry truth). */
    public function nameservers(Domain $domain)
    {
        if (\App\Services\Registrar\NameComDomainService::isLinked($domain)) {
            try {
                $ns = app(\App\Services\Registrar\NameComDomainService::class)->nameservers($domain);
            } catch (\App\Exceptions\NameComApiException | RegistrarApiException $e) {
                return response()->json(['message' => 'Could not read nameservers from Name.com: ' . preg_replace('/^Registrar \S+ failed: /', '', $e->getMessage())], 422);
            }
            return response()->json(['data' => ['provider' => 'namecom', 'nsset' => null, 'nameservers' => $ns, 'shared_with' => 0, 'original_nameservers' => \App\Services\Registrar\NameComDomainService::original($domain)]]);
        }
        if (($domain->meta['unmanaged'] ?? false) || !str_ends_with($domain->name, '.tz')) {
            return response()->json(['message' => 'Nameservers for this domain are managed at its external registrar.'], 422);
        }
        if (!$domain->nsset_handle) {
            return response()->json(['data' => ['nsset' => null, 'nameservers' => [], 'shared_with' => 0]]);
        }

        try {
            return response()->json(['data' => app(\App\Services\Registrar\NameserverService::class)->list($domain)]);
        } catch (\App\Exceptions\RegistrarApiException) {
            return response()->json(['message' => 'Could not reach the registry — try again shortly.'], 422);
        }
    }

    /**
     * Change the domain's nameservers. NSsets are shared objects at the FRED
     * registry — if any other domain uses this one, we create a NEW nsset and
     * repoint only this domain; an exclusive nsset is updated in place.
     * All operations are free EPP calls (no registry credit).
     */
    public function updateNameservers(Request $request, Domain $domain)
    {
        if (\App\Services\Registrar\NameComDomainService::isLinked($domain)) {
            abort_unless(in_array($domain->status, ['active', 'expired']), 422, 'Domain is not active.');
            $data = $request->validate(['nameservers' => 'required|array|max:20', 'nameservers.*' => 'required|string|max:253']);
            try {
                $r = app(\App\Services\Registrar\NameComDomainService::class)->updateNameservers($domain, $data['nameservers'], ['by_user' => auth()->id()]);
            } catch (\InvalidArgumentException | \DomainException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            } catch (\App\Exceptions\NameComApiException | RegistrarApiException $e) {
                return response()->json(['message' => preg_replace('/^Registrar \S+ failed: /', '', $e->getMessage())], 422);
            }
            return response()->json([
                'data'    => ['provider' => 'namecom', 'nsset' => null, 'nameservers' => $r['nameservers']],
                'message' => $r['changed'] ? 'Nameservers updated at Name.com. DNS changes can take up to a few hours to propagate.' : 'No changes - those are already the nameservers.',
            ]);
        }
        abort_if(($domain->meta['unmanaged'] ?? false) || !str_ends_with($domain->name, '.tz'), 422,
            'Nameservers for this domain are managed at its external registrar.');
        abort_unless(in_array($domain->status, ['active', 'expired']), 422, 'Domain is not active at the registry.');
        abort_unless($domain->nsset_handle, 422, 'This domain has no nameserver set at the registry yet — contact TZNIC support.');

        $data = $request->validate([
            'nameservers'   => 'required|array|min:2|max:9',
            'nameservers.*' => ['required', 'string', 'max:253', 'distinct',
                'regex:/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i'],
        ]);
        try {
            $result = app(\App\Services\Registrar\NameserverService::class)
                ->update($domain, $data['nameservers'], ['by_user' => auth()->id()]);
        } catch (\App\Exceptions\RegistrarApiException $e) {
            return response()->json(['message' => 'Registry error: ' . $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if (!$result['changed']) {
            return response()->json(['message' => 'No changes — those are already the nameservers.']);
        }

        return response()->json([
            'data'    => ['nsset' => $result['nsset'], 'nameservers' => $data['nameservers']],
            'message' => 'Nameservers updated at the registry. DNS changes can take up to a few hours to propagate.',
        ]);
    }

    /** Security alert to the registrant — the EPP code can move the domain away. */
    private function notifyAuthInfoRevealed(Domain $domain): void
    {
        try {
            $client = $domain->client()->withoutGlobalScopes()->first();
            $tenant = \App\Models\Tenant::withoutGlobalScopes()->find($domain->tenant_id);
            if ($client && $tenant && ($client->email || $client->phone)) {
                $client->notify(new \App\Notifications\DomainAuthInfoRevealedNotification($domain, $tenant));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('AuthInfo notice failed', ['error' => $e->getMessage()]);
        }
    }

    /** The platform registrar handle at the registry (e.g. REG-MOINFOTECH). */
    private function ourRegistrarHandle(): ?string
    {
        return \App\Models\RegistrarAccount::whereNull('tenant_id')
            ->where('is_active', true)->value('registrar_id');
    }

    /** Summary numbers for the Domains page dashboard strip. */
    /**
     * Prepaid registrar (TZNIC) credit balance per zone — real money the
     * registry draws for register/renew. Cached briefly (live external call).
     */
    public function registrarCredit(Request $request)
    {
        abort_if(
            (bool) \App\Models\Tenant::withoutGlobalScopes()->find(auth()->user()->tenant_id)?->is_wallet_gated,
            403,
            'Registrar credit is not available for this account.'
        );

        $threshold = (float) $request->get('threshold', 50000);

        $data = \Illuminate\Support\Facades\Cache::remember('registrar_credit', now()->addMinutes(5), function () {
            $account = \App\Models\RegistrarAccount::whereNull('tenant_id')->where('is_active', true)->first();
            if (!$account) {
                return ['ok' => false, 'zones' => []];
            }
            try {
                $zones = collect((new \App\Services\Registrar\FredHttpDriver($account))->credit())
                    ->map(fn ($c) => ['zone' => $c['zone'], 'credit' => (float) $c['credit']])
                    ->sortByDesc('credit')->values()->all();

                return ['ok' => true, 'zones' => $zones, 'checked_at' => now()->toISOString()];
            } catch (\Throwable $e) {
                return ['ok' => false, 'zones' => [], 'error' => $e->getMessage()];
            }
        });

        $funded = collect($data['zones'])->filter(fn ($z) => $z['credit'] > 0)->values();

        $pending = \App\Models\RegistrarCreditTransfer::where('status', 'pending')
            ->orderByDesc('created_at')->get()
            ->map(fn ($tf) => [
                'id' => $tf->id, 'from_zone' => $tf->from_zone, 'to_zone' => $tf->to_zone,
                'amount' => (float) $tf->amount, 'requested_by' => $tf->requested_by_name,
                'created_at' => $tf->created_at->toISOString(),
            ]);

        return response()->json(['data' => [
            'ok'          => $data['ok'] ?? false,
            'zones'       => $data['zones'] ?? [],
            'total'       => (float) $funded->sum('credit'),
            'funded_count'=> $funded->count(),
            // funded zones running low (below threshold) need a top-up
            'low'         => $funded->filter(fn ($z) => $z['credit'] < $threshold)->pluck('zone')->all(),
            'pending_transfers' => $pending,
            'checked_at'  => $data['checked_at'] ?? null,
            'error'       => $data['error'] ?? null,
        ]]);
    }

    /** Staff banner/filter counts: where non-.tz domains live, and when Name.com was last refreshed. */
    private function registrarSummary(): array
    {
        $unlinked = fn () => \App\Services\Registrar\DomainRegistrarLookup::scopeUnlinked(Domain::query());
        $linked = Domain::whereNotIn('status', ['cancelled', 'transferred_out'])
            ->where(fn ($q) => $q->whereNotNull('meta->namecom')->orWhere('meta->registrar', 'namecom'))->get(['id', 'meta']);
        $last = $linked->map(fn ($d) => $d->meta['namecom']['synced_at'] ?? null)->filter()->max();
        $unchecked = $unlinked()->get(['id', 'meta'])->filter(fn ($d) => !\App\Services\Registrar\DomainRegistrarLookup::isFresh($d))->count();
        return [
            'linked_namecom'    => $linked->count(),
            'unlinked_non_tz'   => $unlinked()->count(),
            'at_namecom_unlinked' => $unlinked()->where('meta->registrar_lookup->kind', 'namecom')->count(),
            'at_other'          => $unlinked()->where('meta->registrar_lookup->kind', 'other')->count(),
            'lookup_due'        => $unchecked,
            'last_synced_at'    => $last,
        ];
    }

    public function stats()
    {
        $byStatus = Domain::selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');

        $active = Domain::where('status', 'active');
        $handle = $this->ourRegistrarHandle();
        $live   = Domain::whereIn('status', ['active', 'expired']);

        return response()->json(['data' => [
            // Matches index()'s default view (cancelled excluded unless
            // explicitly filtered for) so the tile and the list it opens
            // agree on a count.
            'total'          => (int) ($byStatus->sum() - ($byStatus['cancelled'] ?? 0)),
            'active'         => (int) ($byStatus['active'] ?? 0),
            'pending'        => (int) ($byStatus['pending'] ?? 0),
            'expired'        => (int) ($byStatus['expired'] ?? 0),
            'cancelled'      => (int) ($byStatus['cancelled'] ?? 0),
            'failed'         => (int) ($byStatus['failed'] ?? 0),
            'expiring_soon'  => (clone $active)->whereNotNull('expires_at')
                ->where('expires_at', '<=', now()->addDays(45))->count(),
            // Past expiry with no renewal invoice ever raised at all (checked against
            // expires_at itself, not status, for the same reason as index()'s 'overdue' filter).
            'overdue_no_invoice' => Domain::whereIn('status', ['active', 'expired'])
                ->whereNotNull('expires_at')->where('expires_at', '<=', now())
                ->whereNull('meta->renewal_document_id')->count(),
            'auto_renew'     => (clone $active)->where('auto_renew', true)->count(),
            // registry-confirmed sponsorship (set by domains:sync from EPP cl_id)
            'our_registrar'  => $handle,
            'registrar_summary' => $this->registrarSummary(),
            'ours'           => $handle ? (clone $live)->where('meta->sponsoring_registrar', $handle)->count() : 0,
            'external'       => $handle ? (clone $live)->where(fn ($q) => $q
                ->whereNull('meta->sponsoring_registrar')
                ->orWhere('meta->sponsoring_registrar', '!=', $handle))->count() : 0,
        ]]);
    }

    public function show(Domain $domain)
    {
        return response()->json([
            'data' => $domain->load(['client:id,name', 'registrarAccount:id,name', 'subscription:id,label,expire_date']),
        ]);
    }

    /**
     * Live, read-only facts for a Name.com domain (staff page). Never throws: a Name.com failure
     * comes back as `error` so the page still renders. Nothing here is stored or leaks credentials.
     */
    public function registrarInfo(Domain $domain)
    {
        if (!\App\Services\Registrar\NameComDomainService::isNameComDomain($domain)) {
            return response()->json(['data' => ['provider' => 'fred', 'label' => null, 'facts' => null, 'error' => null]]);
        }
        $svc = app(\App\Services\Registrar\NameComDomainService::class);
        $facts = null; $error = null;
        if (!\App\Services\Registrar\NameComDomainService::isLinked($domain)) {
            $error = 'This domain is not linked to a Name.com account yet.';
        } else {
            try {
                $facts = $svc->facts($domain);
            } catch (\App\Exceptions\NameComApiException | RegistrarApiException $e) {
                $error = 'Could not read from Name.com right now: ' . preg_replace('/^Registrar \S+ failed: /', '', $e->getMessage());
            }
        }
        return response()->json(['data' => [
            'provider' => 'namecom',
            'label'    => \App\Services\Registrar\NameComDomainService::accountLabel($domain),
            'linked'   => \App\Services\Registrar\NameComDomainService::isLinked($domain),
            'facts'    => $facts,
            'error'    => $error,
        ]]);
    }

    public function logs(Domain $domain)
    {
        return response()->json(['data' => $domain->logs()->limit(50)->get()]);
    }

    /**
     * Cross-domain register/renew history — a dated "statement" so staff can
     * cross-check registry topup spend against when domains actually went
     * out. DomainLog has no BelongsToTenant scope, so tenant_id is filtered
     * explicitly here. Price is whatever was actually invoiced for that
     * event (via meta.order_document_id / renewal_document_id, stashed on
     * the domain when the order/renewal was created) — not a guessed
     * wholesale cost, since no such figure is tracked for FRED/.tz domains.
     */
    public function activityLog(Request $request)
    {
        $tenantId = auth()->user()->tenant_id;
        $actions = ['registered', 'renewed', 'namecom_registered', 'manual_register_confirmed', 'renewal_paid_manual_action_needed'];
        $registerActions = ['registered', 'namecom_registered', 'manual_register_confirmed'];

        $base = DomainLog::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('action', $actions);

        if ($request->filled('date_from')) {
            $base->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $base->whereDate('created_at', '<=', $request->date_to);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $base->whereHas('domain', fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhereHas('client', fn ($q2) => $q2->where('name', 'like', "%{$search}%")));
        }
        if ($request->get('type') === 'register') {
            $base->whereIn('action', $registerActions);
        } elseif ($request->get('type') === 'renew') {
            $base->whereNotIn('action', $registerActions);
        }

        // Full filtered set (lightweight columns) drives the period summary —
        // it must reflect every matching row, not just the current page.
        $all = (clone $base)->get(['id', 'action', 'request']);
        $docIds = $all->map(fn ($log) => $log->request['document_id'] ?? null)->filter()->unique()->values();
        $totals = Document::withoutGlobalScopes()->whereIn('id', $docIds)->pluck('total', 'id');

        $summary = [
            'count_register' => $all->whereIn('action', $registerActions)->count(),
            'count_renew'    => $all->whereNotIn('action', $registerActions)->count(),
            'total_price'    => round($all->sum(fn ($log) => ($log->request['document_id'] ?? null) ? (float) ($totals[$log->request['document_id']] ?? 0) : 0), 2),
            'total_paid_usd' => round($all->where('action', 'namecom_registered')->sum(fn ($log) => (float) ($log->request['total_paid_usd'] ?? 0)), 2),
        ];

        $page = (clone $base)
            ->with(['domain:id,name,client_id', 'domain.client:id,name'])
            ->orderByDesc('created_at')
            ->paginate(min((int) $request->get('per_page', 20), 100));

        $page->getCollection()->transform(function (DomainLog $log) use ($totals, $registerActions) {
            $docId = $log->request['document_id'] ?? null;

            return [
                'id'         => $log->id,
                'domain'     => $log->domain?->name,
                'client'     => $log->domain?->client?->name,
                'type'       => in_array($log->action, $registerActions, true) ? 'register' : 'renew',
                'years'      => $log->request['years'] ?? null,
                'price'      => $docId && isset($totals[$docId]) ? (float) $totals[$docId] : null,
                'paid_usd'   => $log->action === 'namecom_registered' ? ($log->request['total_paid_usd'] ?? null) : null,
                'created_at' => $log->created_at,
            ];
        });

        return response()->json(['data' => $page, 'summary' => $summary]);
    }

    /**
     * On-demand version of the domains:sync command's per-domain logic, for
     * just one domain — e.g. one added via addExisting() that's missing
     * expiry/nameserver data until the nightly sync catches up (see
     * SyncDomains::handle(), which this mirrors).
     */
    public function sync(Domain $domain)
    {
        if (\App\Services\Registrar\NameComDomainService::isLinked($domain)) {
            return app(NameComController::class)->refresh($domain);
        }
        abort_if($domain->meta['unmanaged'] ?? false, 422, 'This domain is managed at its external registrar — nothing to sync here.');
        abort_unless(str_ends_with($domain->name, '.tz'), 422, 'Only .tz domains can be synced from the registry.');

        try {
            $info = $this->registrar->driverFor($domain->tenant_id, $domain->id)->info($domain->name);

            $expires = substr((string) ($info['ex_date'] ?? ''), 0, 10) ?: null;
            $status = $domain->status;
            if ($expires) {
                $status = \Carbon\Carbon::parse($expires)->isPast() ? 'expired' : 'active';
            }

            $domain->update([
                'status'            => $status,
                'registered_at'     => substr((string) ($info['cr_date'] ?? ''), 0, 10) ?: $domain->registered_at,
                'expires_at'        => $expires ?? $domain->expires_at,
                'registrant_handle' => $info['registrant'] ?? $domain->registrant_handle,
                'nsset_handle'      => $info['nsset'] ?? $domain->nsset_handle,
                'keyset_handle'     => $info['keyset'] ?? $domain->keyset_handle,
                'meta'              => array_merge($domain->meta ?? [], [
                    'last_synced_at'       => now()->toIso8601String(),
                    'sponsoring_registrar' => $info['cl_id'] ?? ($domain->meta['sponsoring_registrar'] ?? null),
                ], \App\Services\SslProbe::probe($domain->name)),
            ]);
        } catch (\Throwable $e) {
            // EPP 2303 = object does not exist: the registry purged it.
            if (str_contains($e->getMessage(), '2303')) {
                $domain->update([
                    'status' => 'cancelled',
                    'meta'   => array_merge($domain->meta ?? [], [
                        'registry_missing'  => true,
                        'closed_by_sync_at' => now()->toIso8601String(),
                    ]),
                ]);
                return response()->json(['message' => 'This domain no longer exists at the registry — marked cancelled.'], 422);
            }

            return response()->json(['message' => 'Sync failed: ' . $e->getMessage()], 422);
        }

        return response()->json([
            'data'    => $domain->fresh(),
            'message' => 'Synced from the registry.',
        ]);
    }

    /**
     * Record a domain that's already registered (elsewhere, or at TZNIC under
     * some other sponsor/import we never billed) — pure bookkeeping so it
     * shows up under a client for renewal tracking. No invoice, no EPP call;
     * "TZNIC" only marks it as one of ours for future nameserver/EPP actions,
     * it does NOT take over sponsorship at the registry.
     */
    /**
     * Every domain the FRED/TZNIC bridge's own database has for this
     * registrant that has NO matching row in our `domains` table — e.g.
     * registered directly at the registry, or imported incompletely.
     * Read-only: lists the gap for staff to then addExisting() one at a
     * time, picking a client for each.
     */
    public function registryGap(Request $request)
    {
        $tenantId = auth()->user()->tenant_id;
        $driver = $this->registrar->driverFor($tenantId);
        if (!$driver instanceof \App\Services\Registrar\FredHttpDriver) {
            return response()->json(['message' => 'This tenant is not on the FRED/TZNIC registrar.'], 422);
        }

        try {
            $registry = collect($driver->listAll())->keyBy(fn ($r) => strtolower($r['name']));
        } catch (\App\Exceptions\RegistrarApiException $e) {
            return response()->json(['message' => 'Could not list the registry: ' . $e->getMessage()], 422);
        }
        $known = Domain::withoutGlobalScopes()
            ->whereIn('name', $registry->keys())
            ->whereNotIn('status', ['cancelled', 'transferred_out'])
            ->pluck('name')->map(fn ($n) => strtolower($n))->flip();

        // listAll() only returns names (it reads the live registry via EPP,
        // which has no per-domain detail in that one call) — fetch full
        // info() per missing name. Cheap: normally a handful, never all 242.
        $missing = $registry->reject(fn ($r, $name) => $known->has($name))->values()->map(function ($r) use ($driver) {
            try {
                $info = $driver->info($r['name']);
            } catch (\Throwable $e) {
                return ['name' => $r['name'], 'status' => null, 'registered_at' => null, 'expires_at' => null, 'nsset_id' => null];
            }
            $expires = substr((string) ($info['ex_date'] ?? ''), 0, 10) ?: null;

            return [
                'name'          => $r['name'],
                'status'        => $expires && \Carbon\Carbon::parse($expires)->isPast() ? 'expired' : 'active',
                'registered_at' => substr((string) ($info['cr_date'] ?? ''), 0, 10) ?: null,
                'expires_at'    => $expires,
                'nsset_id'      => $info['nsset'] ?? null,
            ];
        });

        return response()->json(['data' => $missing, 'total_at_registry' => $registry->count()]);
    }

    public function addExisting(Request $request)
    {
        $tenantId = auth()->user()->tenant_id;

        $data = $request->validate([
            'name'               => ['required', 'string', 'max:255', 'regex:/^[a-z0-9][a-z0-9.-]+\.[a-z.]{2,}$/i', Rule::unique('domains', 'name')->where(fn ($q) => $q->whereNotIn('status', ['cancelled', 'transferred_out']))],
            'client_id'          => ['required', 'uuid', Rule::exists('clients', 'id')->where('tenant_id', $tenantId)],
            'registrar'          => ['required', 'in:tznic,external'],
            'expires_at'         => 'nullable|date',
            'notes'              => 'nullable|string|max:255',
            // Same "just record it, no invoice" ethos as the domain itself —
            // this hosting plan already exists for the client, we're only
            // catching our own bookkeeping up to reality.
            'hosting_product_id' => [
                'nullable', 'uuid',
                Rule::exists('product_services', 'id')->where('tenant_id', $tenantId)->whereIn('category', ['Web Hosting', 'Business E-mail']),
            ],
        ]);

        $name = strtolower($data['name']);
        $isTznic = $data['registrar'] === 'tznic';

        $domain = Domain::reviveOrCreate([
            'tenant_id'            => $tenantId,
            'client_id'            => $data['client_id'],
            'registrar_account_id' => $isTznic ? $this->registrar->accountFor($tenantId)->id : null,
            'name'                 => $name,
            'status'               => 'active',
            'auto_renew'           => false,
            'expires_at'           => $data['expires_at'] ?? null,
            'meta'                 => array_filter([
                'unmanaged'         => !$isTznic,
                'added_existing'    => true,
                'external_notes'    => $data['notes'] ?? null,
            ]),
        ]);

        DomainLog::create([
            'tenant_id' => $tenantId,
            'domain_id' => $domain->id,
            'action'    => 'added_existing',
            'request'   => ['by_user' => auth()->id(), 'registrar' => $data['registrar']],
            'status'    => 'success',
        ]);

        if (!empty($data['hosting_product_id'])) {
            $this->createHostingTrackingSubscription($tenantId, $data['client_id'], $name, $data['hosting_product_id'], $data['expires_at'] ?? null);
        }

        return response()->json([
            'data'    => $domain->load('client:id,name'),
            'message' => "{$name} added" . ($isTznic ? '.' : ' as an externally-registered domain.')
                . (!empty($data['hosting_product_id']) ? ' Hosting plan tracked too.' : ''),
        ], 201);
    }

    /**
     * Bookkeeping-only ClientSubscription for a hosting/email plan that
     * already exists for this domain's client — shared by addExisting()
     * (picked at the same time as the domain) and assignHosting() (picked
     * afterwards, for a domain already tracked here). Same ethos as a
     * domain added via addExisting(): no invoice, nothing provisioned.
     */
    private function createHostingTrackingSubscription(string $tenantId, string $clientId, string $domainName, string $productId, ?string $expiresAt): \App\Models\ClientSubscription
    {
        return \App\Models\ClientSubscription::create([
            'tenant_id'          => $tenantId,
            'client_id'          => $clientId,
            'product_service_id' => $productId,
            'label'              => $domainName,
            'quantity'           => 1,
            'start_date'         => now(),
            'expire_date'        => $expiresAt,
            'status'             => 'active',
            'metadata'           => ['added_existing' => true],
        ]);
    }

    /**
     * Track a hosting/email plan the client already has for a domain that's
     * already in our own records (the addExisting() counterpart for a
     * domain added — or imported — before this existed). No invoice,
     * nothing provisioned — pure bookkeeping, same as addExisting().
     */
    public function assignHosting(Request $request, Domain $domain)
    {
        $tenantId = auth()->user()->tenant_id;

        $data = $request->validate([
            'product_id'  => [
                'required', 'uuid',
                Rule::exists('product_services', 'id')->where('tenant_id', $tenantId)->whereIn('category', ['Web Hosting', 'Business E-mail']),
            ],
            'expires_at' => 'nullable|date',
        ]);

        if (!$domain->client_id) {
            return response()->json(['message' => 'This domain has no client assigned yet.'], 422);
        }

        $exists = \App\Models\ClientSubscription::query()
            ->where('client_id', $domain->client_id)
            ->where('label', $domain->name)
            ->where('status', '!=', 'cancelled')
            ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']))
            ->exists();
        if ($exists) {
            return response()->json(['message' => 'This domain already has a hosting/email plan tracked.'], 422);
        }

        $sub = $this->createHostingTrackingSubscription(
            $tenantId,
            $domain->client_id,
            $domain->name,
            $data['product_id'],
            $data['expires_at'] ?? $domain->expires_at?->toDateString(),
        );

        return response()->json([
            'data'    => $sub->load('productService:id,name,category'),
            'message' => 'Hosting plan tracked for ' . $domain->name . '.',
        ], 201);
    }

    /**
     * Fix a drifted tracked expiry — sets the hosting/email plan's expire_date
     * to match the domain's own expires_at (same match used everywhere else:
     * client + label = domain name, the latest one if more than one somehow
     * exists). Pure bookkeeping, same as assignHosting() — no invoice.
     */
    public function syncHostingDate(Domain $domain)
    {
        if (!$domain->expires_at) {
            return response()->json(['message' => 'This domain has no expiry date to match.'], 422);
        }

        // Every tracked plan, not just the furthest-dated one — a domain can
        // owe both a web hosting plan and a separate email plan at once, and
        // only syncing one left the other showing a stale mismatch (confirmed
        // live: argsparkles.co.tz's System plan matched the domain while its
        // University plan silently didn't).
        $subs = \App\Models\ClientSubscription::query()
            ->where('client_id', $domain->client_id)
            ->whereRaw('LOWER(label) = ?', [strtolower($domain->name)])
            ->whereIn('status', ['active', 'suspended'])
            ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']))
            ->with('productService:id,name,category')
            ->get();

        if ($subs->isEmpty()) {
            return response()->json(['message' => 'No hosting/email plan tracked for this domain.'], 422);
        }

        $subs->each(fn ($sub) => $sub->update(['expire_date' => $domain->expires_at]));

        return response()->json([
            'data'    => $subs,
            'message' => $subs->pluck('productService.name')->implode(', ') . " expiry updated to match {$domain->name}.",
        ]);
    }

    /**
     * Reactivates every tracked hosting/email subscription for this domain
     * that's currently suspended — a plain status update, same as changing
     * it anywhere else. ClientSubscriptionObserver already reacts to this
     * exact transition (status -> 'active') by dispatching
     * ReactivateHostingAccount for the real cPanel account behind it, so
     * this correctly un-suspends the account too, not just the billing
     * record — no WHM call needed here directly.
     */
    public function unsuspendHosting(Domain $domain)
    {
        $subs = \App\Models\ClientSubscription::query()
            ->where('client_id', $domain->client_id)
            ->whereRaw('LOWER(label) = ?', [strtolower($domain->name)])
            ->where('status', 'suspended')
            ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']))
            ->with('productService:id,name')
            ->get();

        if ($subs->isEmpty()) {
            return response()->json(['message' => "No suspended hosting/email plan found for {$domain->name}."], 422);
        }

        foreach ($subs as $sub) {
            $sub->update(['status' => 'active']);
        }

        return response()->json([
            'message' => 'Unsuspended: ' . $subs->pluck('productService.name')->implode(', ') . '.',
        ]);
    }

    /**
     * Marks a domain — expired or still live — as cancelled: the client
     * has confirmed they won't renew. Removes any tracked hosting/email
     * plan for it too. Bookkeeping only: never touches the real registry
     * or hosting server. Originally "remove an expired domain" only; staff
     * asked for the same action on a domain that's still active but the
     * client has already given up on, so the status==='expired' guard was
     * dropped — cancelled/transferred_out are the only statuses it refuses
     * (already done, or never really ours to begin with).
     */
    public function destroy(Domain $domain)
    {
        if (in_array($domain->status, ['cancelled', 'transferred_out'], true)) {
            return response()->json(['message' => "{$domain->name} is already {$domain->status}."], 422);
        }

        $hostingRemoved = 0;
        DB::transaction(function () use ($domain, &$hostingRemoved) {
            $hostingSubs = \App\Models\ClientSubscription::query()
                ->where('client_id', $domain->client_id)
                ->whereRaw('LOWER(label) = ?', [strtolower($domain->name)])
                ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']))
                ->get();
            foreach ($hostingSubs as $sub) {
                $sub->delete();
            }
            $hostingRemoved = $hostingSubs->count();

            $domain->update([
                'status' => 'cancelled',
                'meta'   => array_merge($domain->meta ?? [], [
                    'removed_by' => auth()->id(),
                    'removed_at' => now()->toIso8601String(),
                ]),
            ]);
        });

        return response()->json([
            'message' => "{$domain->name} cancelled" . ($hostingRemoved > 0 ? " — {$hostingRemoved} tracked hosting/email plan(s) removed too." : '.'),
        ]);
    }

    /**
     * Cancels ONLY this domain's tracked hosting/email plan(s) — the domain
     * itself, and its own registration subscription, are left completely
     * untouched. For a client who's given up on hosting with us (e.g. moved
     * to a VPS, or just doesn't need it anymore) but is keeping the domain.
     * Same bookkeeping-only guarantee as destroy(): never touches the real
     * server, just closes out the stale billing record.
     */
    public function cancelHosting(Domain $domain)
    {
        $hostingSubs = \App\Models\ClientSubscription::query()
            ->where('client_id', $domain->client_id)
            ->whereRaw('LOWER(label) = ?', [strtolower($domain->name)])
            ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']))
            ->get();

        if ($hostingSubs->isEmpty()) {
            return response()->json(['message' => "{$domain->name} has no tracked hosting/email plan to cancel."], 422);
        }

        foreach ($hostingSubs as $sub) {
            $sub->delete();
        }

        return response()->json([
            'message' => "{$hostingSubs->count()} tracked hosting/email plan(s) cancelled for {$domain->name} — the domain itself is unaffected.",
        ]);
    }

    /**
     * Marks a domain (and, by convention, its hosting/billing picture
     * alongside it) as manually reviewed and confirmed correct — purely a
     * staff bookkeeping flag, no registry/server call. Toggling again
     * clears it, so a later change can be caught by re-reviewing.
     */
    public function toggleVerified(Domain $domain)
    {
        $domain->update($domain->verified_at
            ? ['verified_at' => null, 'verified_by' => null]
            : ['verified_at' => now(), 'verified_by' => auth()->id()]);

        return response()->json([
            'data'    => $domain->fresh(),
            'message' => $domain->verified_at ? "{$domain->name} marked verified." : "{$domain->name} un-marked.",
        ]);
    }

    /**
     * Order a registration or transfer-in: creates the pending Domain row and
     * its invoice. Nothing touches the registry here — the paid EPP call fires
     * from the payment hook (Workstream B3).
     */
    public function order(Request $request)
    {
        $tenantId = auth()->user()->tenant_id;

        $data = $request->validate([
            'name'      => ['required', 'string', 'max:255', 'regex:/^[a-z0-9][a-z0-9.-]+\.[a-z.]{2,}$/i', Rule::unique('domains', 'name')->where(fn ($q) => $q->whereNotIn('status', ['cancelled', 'transferred_out']))],
            'client_id' => ['required', 'uuid', Rule::exists('clients', 'id')->where('tenant_id', $tenantId)],
            'years'     => 'required|integer|min:1|max:10',
            'action'    => 'required|in:register,transfer',
            'auth_info' => 'required_if:action,transfer|nullable|string|max:255',
        ]);

        $name    = strtolower($data['name']);
        $pricing = DomainTld::priceFor($tenantId, $this->tldOf($name));
        if (!$pricing && DomainTld::disabledNameCom($tenantId, $this->tldOf($name))) {
            return response()->json(['message' => sprintf(DomainTld::DISABLED_HINT, $this->tldOf($name))], 422);
        }
        if (!$pricing) {
            return response()->json(['message' => 'No pricing configured for .' . $this->tldOf($name) . ' — add it in Settings → Domains.'], 422);
        }
        if ($data['years'] < $pricing->years_min || $data['years'] > $pricing->years_max) {
            return response()->json(['message' => "Years must be between {$pricing->years_min} and {$pricing->years_max}."], 422);
        }

        // Registration orders must be for available names (read-only EPP
        // check) — skipped for unmanaged TLDs: no registrar driver exists to
        // ask, staff is responsible for confirming availability themselves
        // before ordering (see the advisory note check() already returns).
        $viaNameCom = $pricing->registrar === 'namecom';
        if ($viaNameCom && $data['action'] !== 'register') {
            return response()->json(['message' => "Transfers of .{$this->tldOf($name)} (Name.com) are not supported here - record it as an existing domain instead."], 422);
        }
        if ($data['action'] === 'register' && (!$pricing->is_unmanaged || $viaNameCom)) {
            try {
                $check = $this->registrar->checkFor($tenantId, $name, $pricing);
                if (!$check['available']) {
                    return response()->json(['message' => "{$name} is not available: " . ($check['reason'] ?? 'taken')], 422);
                }
            } catch (RegistrarApiException $e) {
                return response()->json(['message' => 'Registry check failed: ' . $e->getMessage()], 422);
            }
        }

        $unitPrice = $data['action'] === 'register' ? $pricing->register_price : $pricing->transfer_price;
        $total     = round($unitPrice * $data['years'], 2);

        $result = DB::transaction(function () use ($data, $name, $tenantId, $total, $unitPrice, $pricing, $viaNameCom) {
            $document = Document::create([
                'tenant_id'       => $tenantId,
                'client_id'       => $data['client_id'],
                'type'            => 'invoice',
                'document_number' => app(DocumentNumberService::class)->generate('invoice', $tenantId),
                'date'            => now()->toDateString(),
                'due_date'        => now()->addDays(7)->toDateString(),
                'subtotal'        => $total,
                'discount_amount' => 0,
                'tax_amount'      => 0,
                'total'           => $total,
                'status'          => 'sent',
                'notes'           => "Domain {$data['action']}: {$name} ({$data['years']} year(s))",
                'created_by'      => auth()->id(),
            ]);

            $document->items()->create([
                'item_type'   => 'service',
                'description' => ucfirst($data['action']) . " domain {$name} — {$data['years']} year(s)",
                'quantity'    => $data['years'],
                'price'       => $unitPrice,
                'tax_percent' => 0,
                'tax_amount'  => 0,
                'total'       => $total,
            ]);

            $domain = Domain::reviveOrCreate([
                'tenant_id'            => $tenantId,
                'client_id'            => $data['client_id'],
                'registrar_account_id' => $viaNameCom ? null : $this->registrar->accountFor($tenantId)->id,
                'name'                 => $name,
                'status'               => 'pending',
                // off by default — the client opts in via the portal
                'auto_renew'           => false,
                'epp_auth_info'        => $data['auth_info'] ?? null,
                'meta'                 => [
                    'pending_action'    => $data['action'],
                    'pending_years'     => $data['years'],
                    'order_document_id' => $document->id,
                    'unmanaged'         => $pricing->is_unmanaged,
                ] + ($viaNameCom ? ['registrar' => 'namecom', 'namecom_years' => (int) $data['years']] : []),
            ]);

            return [$domain, $document];
        });

        [$domain, $document] = $result;

        // Ping the client with the invoice (WhatsApp with Pay Now / email / SMS
        // per tenant settings). Best-effort — the order already exists.
        try {
            $document->loadMissing('client');
            if ($document->client && ($document->client->phone || $document->client->email)) {
                $document->client->notifyNow(new \App\Notifications\InvoiceSentNotification($document));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'data'     => $domain->load('client:id,name'),
            'document' => ['id' => $document->id, 'document_number' => $document->document_number, 'total' => $document->total],
            'message'  => $viaNameCom
                ? "Order created - invoice {$document->document_number}. Once it is paid the domain appears in the Name.com registration queue (Domains page) for you to register."
                : ($pricing->is_unmanaged
                ? "Order created — invoice {$document->document_number}. No registrar integration for .{$this->tldOf($name)}: once paid, {$data['action']} it yourself at your registrar, then mark it registered here."
                : "Order created — invoice {$document->document_number}. The domain will be {$data['action']}ed at the registry once the invoice is paid."),
        ], 201);
    }

    /** Manual renewal order: creates the renewal invoice (EPP renew fires on payment). */
    public function renew(
        Request $request,
        Domain $domain,
        \App\Services\Registrar\DomainBillingService $billing,
        \App\Services\Hosting\RenewalBundleService $bundler,
        \App\Services\RecurringInvoiceService $recurring,
    ) {
        $data = $request->validate(['years' => 'required|integer|min:1|max:10']);

        try {
            $document = $billing->createRenewalInvoice($domain, $data['years'], auth()->id());
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Same rule as the automated cron: never for an auto-renew domain —
        // the wallet payment a client/staff may trigger next is scoped to
        // the domain alone, not meant to silently also pay for hosting.
        $bundledHosting = !$domain->auto_renew && $bundler->bundleHostingIntoDomainInvoice($domain, $document, $recurring);

        // Ping the client with the renewal invoice (WhatsApp with Pay Now /
        // email / SMS per tenant settings). Best-effort.
        try {
            $document->refresh()->loadMissing('client');
            if ($document->client && ($document->client->phone || $document->client->email)) {
                $document->client->notifyNow(new \App\Notifications\InvoiceSentNotification($document));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'document' => ['id' => $document->id, 'document_number' => $document->document_number, 'total' => $document->total],
            'message'  => "Renewal invoice {$document->document_number} created" . ($bundledHosting ? ' (hosting plan bundled in)' : '')
                . ' — the registry renewal runs once it is paid.',
        ], 201);
    }

    /**
     * For a domain's EXISTING open renewal invoice that predates the
     * hosting-bundling feature (or was otherwise created without it) — adds
     * the domain's tracked hosting plan as a line item on that same
     * invoice, rather than needing a whole second one. Confirmed live for
     * kakariteenterprises.co.tz's INV-2026-0351, created 2026-11-18, a
     * month before bundleHostingIntoDomainInvoice() existed.
     */
    public function bundleHostingIntoInvoice(
        Domain $domain,
        \App\Services\Hosting\RenewalBundleService $bundler,
        \App\Services\RecurringInvoiceService $recurring,
    ) {
        $documentId = $domain->meta['renewal_document_id'] ?? null;
        $document = $documentId ? \App\Models\Document::withoutGlobalScopes()->find($documentId) : null;
        if (!$document || !in_array($document->status, ['sent', 'overdue', 'partial'], true)) {
            return response()->json(['message' => 'This domain has no open (unpaid) invoice to add hosting to.'], 422);
        }

        if (!$bundler->bundleHostingIntoDomainInvoice($domain, $document, $recurring)) {
            return response()->json(['message' => "Nothing to add — {$domain->name}'s hosting is either already on an invoice, not due yet, or not tracked here."], 422);
        }

        $document->refresh();

        return response()->json([
            'document' => ['id' => $document->id, 'document_number' => $document->document_number, 'total' => $document->total],
            'message'  => "Hosting added to {$document->document_number} — new total " . number_format((float) $document->total) . '.',
        ]);
    }

    /**
     * Merges every other OPEN invoice touching this domain (its hosting/
     * email plan's own separately-billed invoice, e.g. cahctz.com's
     * INV-2026-0356 for the domain + INV-2026-0363 for hosting) into the
     * domain's own renewal invoice — moves the line items over, adds the
     * totals, repoints the subscription's RecurringInvoiceLog, and cancels
     * the now-empty secondary invoice. Refuses if any invoice involved
     * already has a payment recorded — too risky to reconcile automatically.
     */
    public function mergeInvoices(Domain $domain)
    {
        $primaryId = $domain->meta['renewal_document_id'] ?? null;
        $primary = $primaryId ? Document::withoutGlobalScopes()->find($primaryId) : null;
        if (!$primary || !in_array($primary->status, ['sent', 'overdue', 'partial'], true)) {
            return response()->json(['message' => "{$domain->name} has no open invoice to merge into."], 422);
        }

        $subIds = \App\Models\ClientSubscription::query()
            ->where('client_id', $domain->client_id)
            ->whereRaw('LOWER(label) = ?', [strtolower($domain->name)])
            ->whereNotIn('status', ['cancelled'])
            ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']))
            ->pluck('id');

        $logs = $subIds->isEmpty() ? collect() : \App\Models\RecurringInvoiceLog::withoutGlobalScopes()
            ->whereIn('client_subscription_id', $subIds)
            ->whereHas('document', fn ($q) => $q->whereIn('status', ['sent', 'overdue', 'partial']))
            ->with('document')
            ->get();

        $merged = 0;
        foreach ($logs as $log) {
            $secondary = $log->document;
            if (!$secondary || $secondary->id === $primary->id) {
                continue;
            }
            if ((float) $secondary->paid_amount !== 0.0 || (float) $primary->paid_amount !== 0.0) {
                return response()->json([
                    'message' => "Cannot merge — {$secondary->document_number} or {$primary->document_number} already has a payment recorded.",
                ], 422);
            }

            DB::transaction(function () use ($primary, $secondary, $log) {
                $secondary->items()->update(['document_id' => $primary->id]);
                $primary->update([
                    'subtotal'        => round((float) $primary->subtotal + (float) $secondary->subtotal, 2),
                    'discount_amount' => round((float) $primary->discount_amount + (float) $secondary->discount_amount, 2),
                    'tax_amount'      => round((float) $primary->tax_amount + (float) $secondary->tax_amount, 2),
                    'total'           => round((float) $primary->total + (float) $secondary->total, 2),
                ]);
                $log->update(['document_id' => $primary->id]);
                $secondary->update([
                    'status' => 'cancelled',
                    'notes'  => trim(($secondary->notes ?? '') . "\nMerged into {$primary->document_number}."),
                ]);
            });
            $merged++;
        }

        if ($merged === 0) {
            return response()->json(['message' => "No other open invoice found for {$domain->name} to merge."], 422);
        }

        $primary->refresh();

        return response()->json([
            'document' => ['id' => $primary->id, 'document_number' => $primary->document_number, 'total' => $primary->total],
            'message'  => "Merged {$merged} invoice(s) into {$primary->document_number} — new total " . number_format((float) $primary->total) . '.',
        ]);
    }

    /**
     * Re-attempt a failed register/transfer/renew — no new invoice, since the
     * client already paid for the original order. BaseDomainJob::guard()
     * only flips status to 'failed' on exception, before clearPending() runs,
     * so meta.pending_action/pending_years survive a failure untouched; this
     * just resets status back to 'pending' (satisfying each job's own
     * idempotency guard) and re-dispatches the same job DocumentObserver
     * would have on payment.
     */
    public function retry(Request $request, Domain $domain)
    {
        // A wallet-gated reseller tenant's domain sits `pending` with
        // meta.wallet_hold while short of balance (TenantWalletGateService) —
        // never `failed`, since no registrar call was ever attempted. Treat
        // it as retryable too: this is the tenant topping up and asking to
        // complete it now, same as TenantWalletGateService::retryHeld() does
        // automatically right after a top-up, just on demand.
        $isHeld = $domain->status === 'pending' && !empty($domain->meta['wallet_hold'] ?? null);

        if ($domain->status !== 'failed' && !$isHeld) {
            return response()->json(['message' => 'Only a failed or wallet-held domain action can be retried.'], 422);
        }

        $pendingAction = $domain->meta['pending_action'] ?? null;
        if (!$pendingAction) {
            return response()->json(['message' => 'No pending action recorded for this domain — nothing to retry.'], 422);
        }

        // A failed transfer most often means the stored EPP/auth code was
        // wrong — without this, retry() just resubmits the same bad code and
        // fails the same way again. Optional: most retries (register/renew)
        // don't need it.
        $data = $request->validate(['auth_info' => 'nullable|string|max:255']);
        if ($pendingAction === 'transfer' && !empty($data['auth_info'])) {
            $domain->epp_auth_info = $data['auth_info'];
        }

        if ($isHeld && !app(TenantWalletGateService::class)->allowDomainFulfillment($domain)) {
            $needed = $domain->meta['wallet_hold']['amount_needed'] ?? null;
            return response()->json([
                'message' => $needed
                    ? 'Still short on wallet balance — top up by at least ' . number_format((float) $needed) . ' and try again.'
                    : 'Wallet balance is still insufficient for this domain.',
            ], 422);
        }

        $domain->status = 'pending';
        $domain->save();

        match ($pendingAction) {
            'register' => \App\Jobs\Domains\RegisterDomainJob::dispatch($domain),
            'transfer' => \App\Jobs\Domains\TransferDomainJob::dispatch($domain),
            'renew'    => \App\Jobs\Domains\RenewDomainJob::dispatch($domain),
            default    => null,
        };

        return response()->json([
            'data'    => $domain->fresh()->load('client:id,name'),
            'message' => "Retrying {$pendingAction} for {$domain->name}\u{2026}",
        ]);
    }

    /**
     * Staff confirms they've completed the registration themselves at the
     * gTLD's actual registrar (no driver here to do it automatically) —
     * records what really happened there and activates the domain.
     */
    public function confirmManual(Request $request, Domain $domain)
    {
        if (!($domain->meta['awaiting_manual_registration'] ?? false)) {
            return response()->json(['message' => 'This domain is not awaiting manual registration.'], 422);
        }

        $data = $request->validate([
            'registered_at' => 'required|date',
            'expires_at'    => 'required|date|after:registered_at',
        ]);

        $meta = $domain->meta ?? [];
        unset($meta['awaiting_manual_registration']);

        $domain->update([
            'status'        => 'active',
            'registered_at' => $data['registered_at'],
            'expires_at'    => $data['expires_at'],
            'meta'          => $meta,
        ]);

        DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => 'manual_register_confirmed',
            'request'   => ['by_user' => auth()->id(), 'registered_at' => $data['registered_at'], 'expires_at' => $data['expires_at']],
            'status'    => 'success',
        ]);

        return response()->json([
            'data'    => $domain->fresh()->load('client:id,name'),
            'message' => "{$domain->name} marked as registered.",
        ]);
    }

    /**
     * Staff confirms they've completed a RENEWAL themselves at the gTLD's
     * actual registrar (DocumentObserver flags this instead of dispatching
     * RenewDomainJob, since no driver exists for this TLD). Unlike
     * confirmManual() the domain is already registered — only expires_at
     * (and status, if it had lapsed to 'expired') needs updating.
     */
    public function confirmManualRenewal(Request $request, Domain $domain)
    {
        if (!($domain->meta['pending_manual_renewal'] ?? false)) {
            return response()->json(['message' => 'This domain has no manual renewal pending.'], 422);
        }

        $data = $request->validate([
            'expires_at' => 'required|date|after:today',
        ]);

        $meta = $domain->meta ?? [];
        unset($meta['pending_manual_renewal']);

        $domain->update([
            'status'     => 'active',
            'expires_at' => $data['expires_at'],
            'meta'       => $meta,
        ]);

        DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => 'manual_renew_confirmed',
            'request'   => ['by_user' => auth()->id(), 'expires_at' => $data['expires_at']],
            'status'    => 'success',
        ]);

        return response()->json([
            'data'    => $domain->fresh()->load('client:id,name'),
            'message' => "{$domain->name} marked as renewed.",
        ]);
    }

    /**
     * Reveal the transfer auth-info code — audited. If none is stored (the
     * common case for .tz domains — the registry doesn't hand it back on a
     * plain info query), staff can generate a fresh one: EPP UPDATE lets the
     * sponsoring registrar SET a new auth-info directly, unlike the portal's
     * client-facing flow which only asks the registry to email an existing
     * one to the registrant contact.
     */
    public function authInfo(Domain $domain)
    {
        if (!empty($domain->epp_auth_info)) {
            DomainLog::create([
                'tenant_id' => $domain->tenant_id,
                'domain_id' => $domain->id,
                'action'    => 'auth_info_revealed',
                'request'   => ['by_user' => auth()->id()],
                'status'    => 'success',
            ]);
            $this->notifyAuthInfoRevealed($domain);

            return response()->json(['auth_info' => $domain->epp_auth_info]);
        }

        if ($domain->meta['unmanaged'] ?? false) {
            return response()->json(['message' => 'This domain is managed externally — no code available here.'], 422);
        }

        $code = strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(4)) . '-' . strtoupper(Str::random(4));

        try {
            $this->registrar->driverFor($domain->tenant_id, $domain->id)
                ->updateDomain($domain->name, ['auth_info' => $code]);
        } catch (RegistrarApiException $e) {
            return response()->json(['message' => 'Could not set a transfer code at the registry: '.$e->getMessage()], 422);
        }

        $domain->update(['epp_auth_info' => $code]);

        DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => 'auth_info_generated',
            'request'   => ['by_user' => auth()->id()],
            'status'    => 'success',
        ]);
        $this->notifyAuthInfoRevealed($domain);

        return response()->json(['auth_info' => $code, 'generated' => true]);
    }

    private function tldOf(string $name): string
    {
        return strtolower(explode('.', $name, 2)[1] ?? '');
    }

    /**
     * Current WHOIS contact details, read live from the registry — null
     * means this domain's registrant isn't one we created for its client
     * (ClientRegistryContact::resolve(), 2026-11-26 .tz compliance fix), so
     * there's nothing safe to self-edit here; staff fall back to editing it
     * directly at the registry some other way if one is ever needed.
     */
    public function whoisContact(Domain $domain)
    {
        $contactId = \App\Services\Registrar\ClientRegistryContact::selfManagedHandle($domain);
        if (!$contactId) {
            return response()->json(['data' => null]);
        }

        try {
            $info = $this->registrar->driverFor($domain->tenant_id, $domain->id)->contactInfo($contactId);
        } catch (\Throwable) {
            return response()->json(['data' => null]);
        }

        return response()->json(['data' => [
            'name'         => $info['name'] ?? null,
            'org'          => $info['org'] ?? null,
            'email'        => $info['email'] ?? null,
            'phone'        => $info['voice'] ?? null,
            'city'         => $info['city'] ?? null,
            'street'       => $info['street'] ?? [],
            'postal_code'  => $info['postal_code'] ?? null,
            'country_code' => $info['country_code'] ?? null,
        ]]);
    }

    public function updateWhoisContact(Request $request, Domain $domain)
    {
        $contactId = \App\Services\Registrar\ClientRegistryContact::selfManagedHandle($domain);
        abort_unless($contactId, 422, "This domain's WHOIS contact isn't self-manageable here — it predates this client's own registry contact.");

        $data = $request->validate([
            'name'         => 'required|string|max:255',
            'email'        => 'required|email|max:255',
            'org'          => 'nullable|string|max:200',
            'phone'        => 'nullable|string|max:20',
            'city'         => 'nullable|string|max:100',
            'street'       => 'nullable|array|max:3',
            'street.*'     => 'string|max:255',
            'postal_code'  => 'nullable|string|max:20',
            'country_code' => 'nullable|string|size:2',
        ]);

        try {
            $this->registrar->driverFor($domain->tenant_id, $domain->id)->updateContact($contactId, [
                'name'         => $data['name'],
                'email'        => $data['email'],
                'org'          => $data['org'] ?? null,
                'phone'        => \App\Services\Registrar\ClientRegistryContact::fredVoice($data['phone'] ?? null),
                'city'         => $data['city'] ?? null,
                'street'       => $data['street'] ?? null,
                'postal_code'  => $data['postal_code'] ?? null,
                'country_code' => $data['country_code'] ?? null,
            ]);
        } catch (RegistrarApiException $e) {
            return response()->json(['message' => 'The registry rejected that change — please check the details, or contact us.'], 422);
        }

        DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => 'whois_contact_updated',
            'request'   => ['by_user' => auth()->id(), 'contact_id' => $contactId],
            'status'    => 'success',
        ]);

        return response()->json(['message' => 'WHOIS contact details updated.']);
    }

    // ── WHM DNS for domains with no hosting account of their own ────────────
    //
    // For a domain that DOES have a hosting_accounts row on one of our WHM
    // servers, HostingAccountController::dnsZone()/addDnsRecord() already
    // cover it (its zone was created automatically when the account was
    // provisioned). This section is only for a domain with no such account
    // — mainly FRED-registered .tz domains — where staff explicitly asks us
    // to create a standalone DNS-only zone on one of our servers and manage
    // it here. Add/edit/remove — see WhmService::editDnsRecord()'s doc
    // comment for the live-rescan safety mechanism edit/remove rely on.
    //
    // Deliberately domain-centric, not a loop over every server: rather than
    // silently probing parse_dns_zone against each of the tenant's servers
    // (which could find a same-named zone that happens to exist on a server
    // for an unrelated reason, or hide a slow/erroring server behind a
    // false "no zone" result), staff explicitly picks the server once, and
    // that choice is remembered on the domain itself (meta.whm_dns) — a
    // nullable dns_server_id column would work as well, but Domain already
    // keeps this kind of "which external thing manages this" fact in meta
    // (whmcs_registrar, sponsoring_registrar, namecom, unmanaged, …), so
    // meta keeps this consistent with that existing convention rather than
    // adding a schema column for one more fact of the same shape.

    /** Tenant's active WHM servers for the "create DNS zone" picker — no credentials in the response. */
    public function dnsServers()
    {
        $tenantId = auth()->user()->tenant_id;

        $servers = Server::where('tenant_id', $tenantId)->where('is_active', true)
            ->orderBy('name')->get(['id', 'name', 'hostname', 'nameservers']);

        return response()->json(['data' => $servers]);
    }

    /**
     * Whether a WHM DNS zone already exists for this domain — true only if
     * staff created one through createDnsZone() below (meta.whm_dns.server_id
     * recorded then). We never guess by probing servers; see this section's
     * header comment for why.
     */
    public function dnsZoneStatus(Domain $domain)
    {
        $tenantId = auth()->user()->tenant_id;
        $serverId = data_get($domain->meta, 'whm_dns.server_id');

        if (!$serverId) {
            return response()->json(['data' => ['exists' => false]]);
        }

        $server = Server::where('tenant_id', $tenantId)->find($serverId);
        if (!$server) {
            // The server was removed/reassigned since — treat as "not set up" rather than error.
            return response()->json(['data' => ['exists' => false]]);
        }

        return response()->json(['data' => [
            'exists'      => true,
            'server_id'   => $server->id,
            'server_name' => $server->name,
            'ip'          => data_get($domain->meta, 'whm_dns.ip'),
            'nameservers' => $server->nameservers ?? [],
        ]]);
    }

    /**
     * Creates a new DNS-only zone on a server staff picks explicitly
     * (WhmService::createDnsZone() — WHM's `adddns`). Records which server
     * now hosts this domain's DNS in meta.whm_dns so every later read/add
     * call knows where to go without staff re-picking it. Optionally also
     * adds a "www" A record pointing at the same IP (root is already
     * covered — WHM's own zone template auto-generates the bare domain's A
     * record as part of adddns itself, so adding another here would just
     * create a duplicate).
     */
    public function createDnsZone(Request $request, Domain $domain)
    {
        $tenantId = auth()->user()->tenant_id;

        if (data_get($domain->meta, 'whm_dns.server_id')) {
            return response()->json(['message' => 'A DNS zone is already set up for this domain here.'], 422);
        }

        $data = $request->validate([
            'server_id'       => ['required', 'uuid', Rule::exists('servers', 'id')->where('tenant_id', $tenantId)],
            'ip'              => ['required', 'ip'],
            'point_to_server' => ['nullable', 'boolean'],
        ]);

        $server = Server::where('tenant_id', $tenantId)->findOrFail($data['server_id']);
        $whm = new WhmService($server);

        try {
            $whm->createDnsZone($domain->name, $data['ip']);
        } catch (WhmApiException $e) {
            return response()->json(['message' => 'Server rejected the request: ' . $e->getMessage()], 422);
        }

        $domain->update(['meta' => array_merge($domain->meta ?? [], [
            'whm_dns' => [
                'server_id'  => $server->id,
                'ip'         => $data['ip'],
                'created_at' => now()->toIso8601String(),
                'created_by' => auth()->id(),
            ],
        ])]);

        $wwwAdded = false;
        if (!array_key_exists('point_to_server', $data) || $data['point_to_server']) {
            try {
                $whm->addDnsRecord($domain->name, 'A', "www.{$domain->name}.", 14400, ['address' => $data['ip']]);
                $wwwAdded = true;
            } catch (WhmApiException) {
                // Non-fatal — the zone itself was created successfully; staff can add it by hand from the records table.
            }
        }

        return response()->json([
            'message' => 'DNS zone created on ' . $server->name . '.',
            'data'    => ['server_id' => $server->id, 'server_name' => $server->name, 'www_record_added' => $wwwAdded],
        ]);
    }

    /** Reads this domain's DNS zone from whichever server createDnsZone() recorded it on. */
    public function dnsZone(Domain $domain)
    {
        $tenantId = auth()->user()->tenant_id;
        $serverId = data_get($domain->meta, 'whm_dns.server_id');
        abort_unless($serverId, 404, 'No DNS zone has been created for this domain yet.');

        $server = Server::where('tenant_id', $tenantId)->find($serverId);
        abort_unless($server, 404, 'The server this domain\'s DNS zone was created on is no longer available.');

        try {
            $records = (new WhmService($server))->dnsZone($domain->name);
        } catch (WhmApiException) {
            return response()->json(['message' => 'Could not reach the server right now — please try again shortly.'], 422);
        }

        return response()->json(['data' => $records]);
    }

    /** Adds one DNS zone record for this domain. */
    public function addDnsRecord(Request $request, Domain $domain)
    {
        $tenantId = auth()->user()->tenant_id;
        $serverId = data_get($domain->meta, 'whm_dns.server_id');
        abort_unless($serverId, 404, 'No DNS zone has been created for this domain yet.');

        $server = Server::where('tenant_id', $tenantId)->find($serverId);
        abort_unless($server, 404, 'The server this domain\'s DNS zone was created on is no longer available.');

        $data = $request->validate([
            'type'     => ['required', Rule::in(['A', 'AAAA', 'CNAME', 'TXT', 'MX'])],
            'name'     => 'required|string|max:255',
            'ttl'      => 'required|integer|min:60|max:2592000',
            'value'    => 'required_unless:type,MX|nullable|string|max:1024',
            'priority' => 'required_if:type,MX|nullable|integer|min:0|max:65535',
        ]);

        $name = str_ends_with($data['name'], '.') ? $data['name'] : "{$data['name']}.";
        $fields = WhmService::zoneRecordFields($data['type'], $data['value'] ?? null, $data['priority'] ?? null);

        try {
            (new WhmService($server))->addDnsRecord($domain->name, $data['type'], $name, $data['ttl'], $fields);
        } catch (WhmApiException $e) {
            return response()->json(['message' => 'Server rejected the record: ' . $e->getMessage()], 422);
        }

        return response()->json(['message' => 'DNS record added.']);
    }

    /**
     * Edits one existing DNS zone record's TTL/value (type and name are
     * fixed — picking a record to edit, not retargeting it). `old` must be
     * the exact {type, name, data} the client last saw for this record
     * (dnsZone()'s own shape) — WhmService::editDnsRecord() re-verifies it
     * against the live zone immediately before mutating, so a record that
     * changed or was removed since the page was loaded is refused rather
     * than mis-targeted. See that method's doc comment for how this was
     * verified reliable live, after two past incidents with a naive
     * line-number approach.
     */
    public function editDnsRecord(Request $request, Domain $domain)
    {
        $tenantId = auth()->user()->tenant_id;
        $serverId = data_get($domain->meta, 'whm_dns.server_id');
        abort_unless($serverId, 404, 'No DNS zone has been created for this domain yet.');

        $server = Server::where('tenant_id', $tenantId)->find($serverId);
        abort_unless($server, 404, 'The server this domain\'s DNS zone was created on is no longer available.');

        $data = $this->validateEditOrRemove($request, true);
        $name = self::fullHostname($data['old']['name'], $domain->name);
        $fields = WhmService::zoneRecordFields($data['old']['type'], $data['value'] ?? null, $data['priority'] ?? null);

        try {
            (new WhmService($server))->editDnsRecord($domain->name, $data['old'], $data['old']['type'], $name, $data['ttl'], $fields);
        } catch (WhmApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'DNS record updated.']);
    }

    /** Removes one existing DNS zone record — same live re-verified targeting as editDnsRecord() above. */
    public function removeDnsRecord(Request $request, Domain $domain)
    {
        $tenantId = auth()->user()->tenant_id;
        $serverId = data_get($domain->meta, 'whm_dns.server_id');
        abort_unless($serverId, 404, 'No DNS zone has been created for this domain yet.');

        $server = Server::where('tenant_id', $tenantId)->find($serverId);
        abort_unless($server, 404, 'The server this domain\'s DNS zone was created on is no longer available.');

        $data = $this->validateEditOrRemove($request, false);

        try {
            (new WhmService($server))->removeDnsRecord($domain->name, $data['old']);
        } catch (WhmApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'DNS record removed.']);
    }

    /** Shared edit/remove request shape — SOA/NS (the zone's own structural records) are never editable/removable here. */
    private function validateEditOrRemove(Request $request, bool $withNewValues): array
    {
        $rules = [
            'old.type'   => ['required', Rule::in(['A', 'AAAA', 'CNAME', 'TXT', 'MX'])],
            'old.name'   => 'required|string|max:255',
            'old.data'   => 'required|array|min:1',
            'old.data.*' => 'required|string',
        ];
        if ($withNewValues) {
            $rules += [
                'ttl'      => 'required|integer|min:60|max:2592000',
                'value'    => 'required_unless:old.type,MX|nullable|string|max:1024',
                'priority' => 'required_if:old.type,MX|nullable|integer|min:0|max:65535',
            ];
        }

        return $request->validate($rules);
    }

    /** dnsZone()'s `name` is already the full "sub.domain.tld." for a root record, or a bare label ("www") for a sub-record — normalise to the full hostname addzonerecord/editzonerecord both require. */
    private static function fullHostname(string $name, string $domainName): string
    {
        return str_ends_with($name, '.') ? $name : "{$name}.{$domainName}.";
    }
}
