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

        $stats = Cache::remember("public-stats:{$tenantId}", now()->addHour(), function () use ($tenantId) {
            // Cancelled/transferred-out domains aren't "managed" by us anymore.
            $activeDomains = Domain::withoutGlobalScopes()->where('tenant_id', $tenantId)
                ->whereNotIn('status', ['cancelled', 'transferred_out']);

            $activeHosting = ClientSubscription::withoutGlobalScopes()->where('tenant_id', $tenantId)
                ->whereIn('status', ['active', 'suspended'])
                ->whereHas('productService', fn ($q) => $q->whereIn('category', ['Web Hosting', 'Business E-mail']));

            $domainClientIds = (clone $activeDomains)->pluck('client_id');
            $hostingClientIds = (clone $activeHosting)->pluck('client_id');

            return [
                'domains' => $activeDomains->count(),
                'hosting_accounts' => $activeHosting->count(),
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
