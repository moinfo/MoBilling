<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\LinodeResource;
use App\Services\Hosting\LinodeDnsMatcher;
use App\Services\Hosting\WhmAccountExistenceChecker;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * One combined, platform-agnostic list of every server-side resource a
 * client has with us — cPanel hosting accounts AND Linode VPS instances —
 * which otherwise live in two entirely separate tables/pages with no
 * shared view between them. Read-only; each row still links back to its
 * real record on its own page for any actual action.
 */
class InfrastructureOverviewController extends Controller
{
    public function index(Request $request)
    {
        $tenantId = auth()->user()->tenant_id;

        $cpanelAccounts = HostingAccount::with(['subscription.client:id,name', 'server:id,name,hostname'])->get();
        $cpanelDomains = $cpanelAccounts->map(fn ($a) => $a->domain)->filter()->unique()->values();

        // A cPanel account whose domain's live DNS no longer points at its
        // own cPanel server — the site actually moved to Linode even though
        // its hosting record here still says cPanel (e.g. leruma.co.tz).
        $linodePointsTo = (new LinodeDnsMatcher())->flaggedDomains($cpanelAccounts);
        // Account deleted directly on WHM with nothing telling MoBilling —
        // the row just sits here looking normal forever otherwise.
        $existsOnServer = (new WhmAccountExistenceChecker())->check($cpanelAccounts);
        // Active/expired Domain rows matching any of this page's cPanel
        // account domains — same name-match convention used throughout
        // the hosting integration (no FK between the two tables).
        $trackedCpanelDomains = Domain::where('tenant_id', $tenantId)
            ->whereIn('name', $cpanelDomains->map(fn ($n) => strtolower($n)))
            ->whereNotIn('status', ['cancelled', 'transferred_out'])
            ->pluck('name')
            ->map(fn ($n) => strtolower($n))
            ->flip();

        $cpanelRows = $cpanelAccounts
            ->map(function ($a) use ($trackedCpanelDomains, $linodePointsTo, $existsOnServer) {
                $pointsTo = $linodePointsTo->get($a->id);
                return [
                    'id'             => $a->id,
                    // DNS-flagged as moved to Linode? Then it belongs under
                    // the Linode filter/count too, not cPanel — the Server
                    // column already shows "Linode" for it, so platform
                    // (used for filtering) should agree.
                    'platform'       => $pointsTo ? 'Linode' : 'cPanel',
                    'server'         => $pointsTo ? 'Linode' : ($a->server?->name ?? 'cPanel'),
                    'points_to'      => $pointsTo,
                    'exists_on_server' => $existsOnServer->get($a->id),
                    'label'          => $a->domain,
                    'client'         => $a->subscription?->client?->name,
                    'client_id'      => $a->subscription?->client?->id,
                    'plan'           => $a->package,
                    'status'         => $a->status,
                    'expires_at'     => $a->subscription?->expire_date?->toDateString(),
                    'domain_tracked' => $a->domain ? $trackedCpanelDomains->has(strtolower($a->domain)) : false,
                    'link'           => '/hosting',
                ];
            });

        $linodeRows = LinodeResource::where('type', 'instance')
            ->with(['client:id,name', 'clientSubscription:id,expire_date'])
            ->get()
            ->map(fn ($r) => [
                'id'             => $r->id,
                'platform'       => 'Linode',
                'server'         => 'Linode',
                'points_to'      => null,
                'exists_on_server' => null,
                'label'          => $r->label,
                'client'         => $r->client?->name,
                'client_id'      => $r->client_id,
                'plan'           => $r->plan,
                'status'         => $r->status,
                'expires_at'     => $r->clientSubscription?->expire_date?->toDateString(),
                'domain_tracked' => $r->domain_id !== null,
                'link'           => '/linode',
            ]);

        $all = $cpanelRows->concat($linodeRows);
        $cpanelCount = $all->where('platform', 'cPanel')->count();
        $linodeCount = $all->where('platform', 'Linode')->count();

        if ($request->filled('platform')) {
            $all = $all->where('platform', $request->platform);
        }
        if ($request->filled('domain_tracked')) {
            $want = $request->domain_tracked === 'with';
            $all = $all->where('domain_tracked', $want);
        }
        if ($request->filled('status')) {
            $all = $all->where('status', $request->status);
        }
        if ($request->boolean('removed_on_server')) {
            // Collection::where() uses loose (==) comparison by default,
            // and null == false is true in PHP — would wrongly include
            // every "unknown" row (e.g. real Linode VPS instances, which
            // deliberately carry exists_on_server = null, not false).
            // Also exclude ones already explained by a Linode DNS move
            // (points_to set) — expected, not something to clean up.
            $all = $all->filter(fn ($r) => $r['exists_on_server'] === false && empty($r['points_to']));
        }
        if ($request->filled('search')) {
            $s = strtolower($request->search);
            $all = $all->filter(fn ($r) => str_contains(strtolower((string) $r['label']), $s)
                || str_contains(strtolower((string) $r['client']), $s));
        }

        // What the client is actually billed for this domain overall — not
        // just this one row's own plan — so a "System" (Linode) row and its
        // sibling "Individual E-mail" (cPanel) row for the same domain both
        // show the full picture, e.g. "Domain + Web Hosting + Business
        // E-mail", not just their own slice of it. Computed on the full
        // filtered set (before sort/pagination) so sorting by total_charge
        // itself works correctly.
        $clientIds = $all->pluck('client_id')->filter()->unique();
        $labels = $all->pluck('label')->filter()->map(fn ($l) => strtolower($l))->unique();

        // Staff "reviewed, confirmed correct" mark lives on the Domain
        // record itself (one per domain, not per cPanel/Linode row).
        $domainByLowerName = Domain::where('tenant_id', $tenantId)
            ->whereIn('name', $labels)
            ->get(['id', 'name', 'verified_at'])
            ->keyBy(fn ($d) => strtolower($d->name));

        $bundleSubs = \App\Models\ClientSubscription::where('tenant_id', $tenantId)
            ->whereIn('client_id', $clientIds)
            ->whereNotIn('status', ['cancelled'])
            ->with('productService:id,category,price')
            ->get(['id', 'label', 'client_id', 'product_service_id', 'status', 'quantity', 'recurring_amount', 'metadata']);
        $bundleByKey = $bundleSubs
            ->filter(fn ($s) => $s->label && $labels->contains(strtolower($s->label)))
            ->groupBy(fn ($s) => strtolower($s->label) . '|' . $s->client_id);
        $billedForByKey = $bundleByKey
            ->map(fn ($group) => $group->pluck('productService.category')->filter()->unique()->values()->implode(' + '));
        // Same price-resolution rule as RecurringInvoiceService::buildLineItems()
        // (price_override via metadata + recurring_amount, else the product's
        // own price) — an approximation for display only, not a real invoice.
        $chargeByKey = $bundleByKey->map(function ($group) {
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
        // More than one non-cancelled subscription in the same category for
        // the same domain+client — e.g. two separate "Web Hosting" rows both
        // counted above — doubles the charge shown. Confirmed live across
        // 34 domains, mostly dated around the Jul–Sep 2026 WHMCS migration.
        $hasDuplicateByKey = $bundleByKey->map(fn ($group) => $group
            ->groupBy(fn ($s) => $s->productService->category ?? 'Other')
            ->contains(fn ($catGroup) => $catGroup->count() > 1));

        $all = $all->map(function ($r) use ($billedForByKey, $chargeByKey, $hasDuplicateByKey, $domainByLowerName) {
            $key = strtolower((string) $r['label']) . '|' . $r['client_id'];
            $r['billed_for'] = $billedForByKey->get($key) ?: null;
            $charge = $chargeByKey->get($key);
            $r['total_charge'] = $charge['total'] ?? null;
            $r['charge_breakdown'] = $charge ? $charge['breakdown']->implode(', ') : null;
            $r['has_duplicate_billing'] = $hasDuplicateByKey->get($key, false);
            $domain = $domainByLowerName->get(strtolower((string) $r['label']));
            $r['domain_id'] = $domain?->id;
            $r['verified_at'] = $domain?->verified_at;
            return $r;
        });

        // Default: soonest-expiring (or already past due) first, no expiry
        // at all last. Staff can switch to any other column explicitly.
        $sortable = ['platform', 'server', 'label', 'client', 'expires_at', 'status', 'total_charge'];
        $sortBy = in_array($request->sort_by, $sortable, true) ? $request->sort_by : 'expires_at';
        $sortDir = $request->sort_dir === 'desc' ? 'desc' : 'asc';

        $all = $all->sortBy(function ($r) use ($sortBy) {
            if ($sortBy === 'expires_at') {
                return $r['expires_at'] ?? '9999-99-99';
            }
            if ($sortBy === 'total_charge') {
                return $r['total_charge'] ?? -1;
            }
            return strtolower((string) ($r[$sortBy] ?? ''));
        }, SORT_REGULAR, $sortDir === 'desc')->values();

        $perPage = min((int) $request->get('per_page', 20), 100);
        $page = max((int) $request->get('page', 1), 1);
        $total = $all->count();
        $items = $all->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json(['data' => [
            'data'         => $items,
            'current_page' => $page,
            'last_page'    => max((int) ceil($total / $perPage), 1),
            'total'        => $total,
            'cpanel_count' => $cpanelCount,
            'linode_count' => $linodeCount,
        ]]);
    }

    /**
     * Cancels the older of each pair/group of duplicate non-cancelled
     * subscriptions (same domain + client + product category) — confirmed
     * live across 34 domains, mostly created around the Jul–Sep 2026 WHMCS
     * migration, each one doubling (or tripling) what the client's total
     * charge shows. Keeps the newest in each group; never touches anything
     * if there's nothing to fix, rather than guess on a single survivor.
     */
    public function fixDuplicateBilling(Request $request)
    {
        $tenantId = auth()->user()->tenant_id;
        $data = $request->validate(['domain' => 'required|string', 'client_id' => 'required|uuid']);

        $subs = \App\Models\ClientSubscription::where('tenant_id', $tenantId)
            ->where('client_id', $data['client_id'])
            ->whereRaw('LOWER(label) = ?', [strtolower($data['domain'])])
            ->whereNotIn('status', ['cancelled'])
            ->with('productService:id,category')
            ->get();

        $cancelled = [];
        foreach ($subs->groupBy(fn ($s) => $s->productService->category ?? 'Other') as $category => $group) {
            if ($group->count() <= 1) {
                continue;
            }
            // Prefer the one actually in force, not just the one created
            // last — a later-created row can sit "pending" while an older
            // one is "active" and already matches the real cPanel account
            // (confirmed live: planetgeneralcompany.com's real "Professional"
            // cPanel account matched its OLDER subscription; the newer one
            // was still pending and would have been wrongly kept).
            $statusRank = ['active' => 0, 'suspended' => 1, 'pending' => 2];
            $sorted = $group->sortBy([
                fn ($a, $b) => ($statusRank[$a->status] ?? 3) <=> ($statusRank[$b->status] ?? 3),
                fn ($a, $b) => $b->created_at <=> $a->created_at,
            ])->values();
            $keep = $sorted->first();
            foreach ($sorted->slice(1) as $dup) {
                $dup->update([
                    'status'   => 'cancelled',
                    'metadata' => array_merge($dup->metadata ?? [], [
                        'cancelled_as_duplicate'  => true,
                        'cancelled_at'            => now()->toIso8601String(),
                        'cancelled_by'            => auth()->id(),
                        'kept_subscription_id'    => $keep->id,
                    ]),
                ]);
                $cancelled[] = $category;
            }
        }

        if (empty($cancelled)) {
            return response()->json(['message' => 'No duplicate subscriptions found for this domain.'], 422);
        }

        return response()->json(['message' => 'Cancelled duplicate subscription(s): ' . implode(', ', $cancelled)]);
    }
}
