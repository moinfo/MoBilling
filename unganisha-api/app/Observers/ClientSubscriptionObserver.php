<?php

namespace App\Observers;

use App\Jobs\Hosting\ProvisionHostingAccount;
use App\Jobs\Hosting\ReactivateHostingAccount;
use App\Jobs\Hosting\SuspendHostingAccount;
use App\Jobs\Linode\ProvisionLinodeVpsInstance;
use App\Jobs\Linode\ReactivateLinodeVpsInstance;
use App\Jobs\Linode\SuspendLinodeVpsInstance;
use App\Models\ClientSubscription;

/**
 * Single hook point mapping subscription status transitions to hosting jobs
 * (docs/IMPLEMENTATION_PLAN.md §A3). Note design decision Q3: cancellation
 * SUSPENDS the account; termination is a manual, permission-gated admin action.
 */
class ClientSubscriptionObserver
{
    public function updated(ClientSubscription $sub): void
    {
        if (!$sub->wasChanged('status')) {
            return;
        }

        // withTrashed(): a product can be archived (soft-deleted) after a
        // subscription already references it — that subscription must keep
        // provisioning/suspending normally, not silently no-op because the
        // plain relation hides soft-deleted rows. Confirmed live: a hosting
        // order on 2026-12-21 against an already-deleted product never
        // provisioned anything, with no log line at all, because this used
        // to return null here and hit the early `return` below.
        $product = $sub->productService()->withTrashed()->first();

        // Linode Server products are MANUAL, billing-only: a status change only changes
        // billing state. We deliberately do NOT touch the Linode server (no shutdown/
        // delete/API call of any kind); staff are alerted via the Linode audit log + app log.
        if ($product && $product->provisioning_type === 'linode') {
            app(\App\Services\Linode\LinodeBilling::class)->noteStatusChange($sub);
            return;
        }

        // Linode VPS products auto-provision a real, billable VPS — same
        // wallet gate and active/suspended/cancelled mapping as WHM hosting
        // below, just against a LinodeResource instead of a HostingAccount.
        if ($product && $product->provisioning_type === 'linode_vps') {
            $resource = $sub->linodeResource;

            match ($sub->status) {
                'active'    => $resource
                                ? ReactivateLinodeVpsInstance::dispatch($resource)
                                : (app(\App\Services\TenantWalletGateService::class)->allowHostingProvision($sub) ? ProvisionLinodeVpsInstance::dispatch($sub) : null),
                'suspended' => $resource ? SuspendLinodeVpsInstance::dispatch($resource, 'Unpaid invoice') : null,
                'cancelled' => $resource ? SuspendLinodeVpsInstance::dispatch($resource, 'Subscription cancelled') : null,
                default     => null,
            };
            return;
        }

        if (!$product || $product->provisioning_type !== 'whm_cpanel') {
            return;
        }

        $account = $sub->hostingAccount;

        match ($sub->status) {
            // White-label reseller tenants (Tenant::is_wallet_gated) only: a fresh
            // provision must be paid for at cost from the tenant's wallet first —
            // see TenantWalletGateService. Every other tenant's allowHostingProvision()
            // returns true immediately, so this changes nothing for them.
            // skip_auto_provision (set per-subscription, e.g. after staff
            // terminate a stale cPanel account for a client who actually
            // lives on Linode) blocks a fresh provision from an auto
            // transition back to active — reactivating an EXISTING account
            // still goes through, since that's an explicit admin action
            // (unsuspendHosting), not an unwanted re-create.
            'active'    => $account
                            ? ReactivateHostingAccount::dispatch($account)
                            : ((!data_get($sub->metadata, 'skip_auto_provision') && $product->auto_provision && app(\App\Services\TenantWalletGateService::class)->allowHostingProvision($sub)) ? ProvisionHostingAccount::dispatch($sub) : null),
            'suspended' => $account ? SuspendHostingAccount::dispatch($account, 'Unpaid invoice') : null,
            'cancelled' => $account ? SuspendHostingAccount::dispatch($account, 'Subscription cancelled') : null,
            default     => null,
        };
    }
}
