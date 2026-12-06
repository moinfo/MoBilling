<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClientSubscription;
use App\Models\Domain;
use App\Models\DomainLog;
use App\Models\HostingAccount;
use App\Models\Tenant;
use Illuminate\Http\Request;

/**
 * Cross-tenant visibility into auto-provisioning that's stuck or failed.
 * Before this, each case was only discoverable one tenant at a time (open
 * that tenant's Domains/Hosting page) or by grepping laravel.log — exactly
 * how the Lucham Cloud / mttcharlz.co.tz case sat unnoticed for two months
 * (TenantWalletGateService held it silently on a wallet admin-notify that
 * never reached anyone, then the eventual retry found the name already
 * taken at the registry). Four real sources, normalized into one list:
 *  - Domain: status='failed' (registry rejected the action) or
 *    meta->wallet_hold (TenantWalletGateService held it for insufficient
 *    reseller-tenant wallet balance)
 *  - ClientSubscription: metadata->wallet_hold (hosting/VPS held the same way)
 *  - ClientSubscription: metadata->provision_failed (Linode VPS creation
 *    threw before any LinodeResource row existed to carry a status of its
 *    own — see ProvisionLinodeVpsInstance's catch block)
 *  - HostingAccount: status='failed' (a WHM call threw)
 */
class ProvisioningIssuesController extends Controller
{
    private function authorize(): void
    {
        if (!auth()->user()->isSuperAdmin()) {
            abort(403, 'Unauthorized');
        }
    }

    public function index(Request $request)
    {
        $this->authorize();

        $rows = collect();

        $domains = Domain::withoutGlobalScopes()
            ->where(fn ($q) => $q->where('status', 'failed')->orWhereNotNull('meta->wallet_hold'))
            ->with('client:id,name,email')
            ->get();

        foreach ($domains as $d) {
            $hold = $d->meta['wallet_hold'] ?? null;
            $rows->push([
                'kind'        => 'domain',
                'tenant_id'   => $d->tenant_id,
                'client_name' => $d->client?->name,
                'label'       => $d->name,
                'reason'      => $hold['reason'] ?? 'registry_failed',
                'amount'      => $hold['amount_needed'] ?? null,
                'status'      => $hold ? 'held' : 'failed',
                'detail'      => $hold ? null : $this->lastDomainError($d->id),
                'at'          => $hold['at'] ?? $d->updated_at,
            ]);
        }

        $subs = ClientSubscription::withoutGlobalScopes()
            ->where(fn ($q) => $q->whereNotNull('metadata->wallet_hold')->orWhereNotNull('metadata->provision_failed'))
            ->with(['client:id,name,email', 'productService:id,name'])
            ->get();

        foreach ($subs as $s) {
            $hold = $s->metadata['wallet_hold'] ?? null;
            $failed = $s->metadata['provision_failed'] ?? null;
            $rows->push([
                'kind'        => 'subscription',
                'tenant_id'   => $s->tenant_id,
                'client_name' => $s->client?->name,
                'label'       => $s->label ?: $s->productService?->name,
                'reason'      => $hold['reason'] ?? ($failed['reason'] ?? 'provision_failed'),
                'amount'      => $hold['amount_needed'] ?? null,
                'status'      => $hold ? 'held' : 'failed',
                'detail'      => $failed['error'] ?? null,
                'at'          => $hold['at'] ?? $failed['at'] ?? $s->updated_at,
            ]);
        }

        $hosting = HostingAccount::withoutGlobalScopes()
            ->where('status', 'failed')
            ->with('subscription.client:id,name,email')
            ->get();

        foreach ($hosting as $h) {
            $rows->push([
                'kind'        => 'hosting_account',
                'tenant_id'   => $h->tenant_id,
                'client_name' => $h->subscription?->client?->name,
                'label'       => $h->domain,
                'reason'      => 'provisioning_failed',
                'amount'      => null,
                'status'      => 'failed',
                'detail'      => null,
                'at'          => $h->updated_at,
            ]);
        }

        if ($request->filled('tenant_id')) {
            $rows = $rows->where('tenant_id', $request->tenant_id);
        }

        $rows = $rows->sortByDesc('at')->values();

        $tenants = Tenant::withoutGlobalScopes()->whereIn('id', $rows->pluck('tenant_id')->unique())->pluck('name', 'id');
        $rows = $rows->map(fn ($r) => $r + ['tenant_name' => $tenants[$r['tenant_id']] ?? 'Unknown']);

        return response()->json(['data' => $rows]);
    }

    private function lastDomainError(string $domainId): ?string
    {
        $log = DomainLog::withoutGlobalScopes()
            ->where('domain_id', $domainId)->where('status', 'failed')
            ->latest()->first();

        return $log ? ($log->response['error'] ?? $log->error) : null;
    }
}
