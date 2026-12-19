<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Public list of real, currently-active domain names for this tenant — used
 * by the storefront's "Sites We Host" favicon wall. Domain names are already
 * public (anyone can look up or visit them); this exposes nothing else about
 * the client who registered them — no name, email, or other client data.
 * Resolved from the real Host exactly like PublicCatalogController/
 * PublicDomainController, so a white-label domain sees only its own
 * tenant's domains.
 */
class PublicDomainShowcaseController extends Controller
{
    public function index(Request $request)
    {
        $tenantId = $this->storefrontTenantId($request);
        if (!$tenantId) {
            return response()->json(['domains' => []]);
        }

        $domains = Cache::remember("public-domain-showcase:{$tenantId}", now()->addHour(), function () use ($tenantId) {
            return Domain::withoutGlobalScopes()->where('tenant_id', $tenantId)
                ->whereNotIn('status', ['cancelled', 'transferred_out'])
                ->orderBy('name')
                ->pluck('name')
                ->values();
        });

        return response()->json(['domains' => $domains]);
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
