<?php

namespace App\Http\Controllers;

use App\Models\ClientSubscription;
use App\Models\Domain;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Public, aggregate-only trust stats for the storefront landing page (moinfo
 * Hosting's homepage counters) — real counts instead of hand-typed marketing
 * numbers, so the site never drifts from reality. Resolved from the real
 * Host exactly like PublicCatalogController/PublicDomainController, so a
 * white-label domain sees only its own tenant's numbers.
 *
 * No per-client data is exposed, only totals, and the response is cached
 * briefly — this endpoint has no auth and is cheap to call repeatedly.
 */
class PublicStatsController extends Controller
{
    public function show(Request $request)
    {
        $tenantId = $this->storefrontTenantId($request);
        if (!$tenantId) {
            return response()->json(['domains' => 0, 'hosting_accounts' => 0, 'clients' => 0]);
        }

        $stats = Cache::remember("public-stats:{$tenantId}:v3", now()->addHour(), function () use ($tenantId) {
            // "Domains managed" / "hosting accounts" counts everything we've
            // ever registered or provisioned for this tenant, including
            // since-cancelled ones — this is a track-record figure ("we've
            // worked with this many clients"), not a snapshot of what's
            // currently live.
            $allDomains = Domain::withoutGlobalScopes()->where('tenant_id', $tenantId);

            $allHosting = ClientSubscription::withoutGlobalScopes()->where('tenant_id', $tenantId)
                ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']));

            $domainClientIds = (clone $allDomains)->pluck('client_id');
            $hostingClientIds = (clone $allHosting)->pluck('client_id');

            return [
                'domains' => $allDomains->count(),
                // Distinct clients, not subscription rows — a renewed or
                // upgraded hosting account can leave behind more than one
                // row for the same website.
                'hosting_accounts' => $hostingClientIds->unique()->count(),
                'clients' => $domainClientIds->merge($hostingClientIds)->unique()->count(),
            ];
        });

        return response()->json($stats);
    }

    private function storefrontTenantId(Request $request): ?string
    {
        $host = strtolower(trim($request->getHost()));

        $tenant = $host
            ? Tenant::where('custom_domain', $host)->where('is_active', true)->first()
            : null;

        return $tenant?->id ?? config('portal.storefront_tenant_id');
    }
}
