<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Models\HostingAccount;
use App\Models\LinodeResource;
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

        $cpanelDomains = HostingAccount::with(['subscription.client:id,name'])
            ->get()
            ->map(fn ($a) => $a->domain)
            ->filter()
            ->unique()
            ->values();
        // Active/expired Domain rows matching any of this page's cPanel
        // account domains — same name-match convention used throughout
        // the hosting integration (no FK between the two tables).
        $trackedCpanelDomains = Domain::where('tenant_id', $tenantId)
            ->whereIn('name', $cpanelDomains->map(fn ($n) => strtolower($n)))
            ->whereNotIn('status', ['cancelled', 'transferred_out'])
            ->pluck('name')
            ->map(fn ($n) => strtolower($n))
            ->flip();

        $cpanelRows = HostingAccount::with(['subscription.client:id,name', 'server:id,name'])
            ->get()
            ->map(function ($a) use ($trackedCpanelDomains) {
                return [
                    'id'             => $a->id,
                    'platform'       => 'cPanel',
                    'server'         => $a->server?->name ?? 'cPanel',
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
        if ($request->filled('search')) {
            $s = strtolower($request->search);
            $all = $all->filter(fn ($r) => str_contains(strtolower((string) $r['label']), $s)
                || str_contains(strtolower((string) $r['client']), $s));
        }

        // Soonest-expiring (or already past due) first — no expiry at all last.
        $all = $all->sortBy(fn ($r) => $r['expires_at'] ?? '9999-99-99')->values();

        $perPage = min((int) $request->get('per_page', 20), 100);
        $page = max((int) $request->get('page', 1), 1);
        $total = $all->count();
        $items = $all->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json(['data' => [
            'data'         => $items,
            'current_page' => $page,
            'last_page'    => max((int) ceil($total / $perPage), 1),
            'total'        => $total,
            'cpanel_count' => $cpanelRows->count(),
            'linode_count' => $linodeRows->count(),
        ]]);
    }
}
