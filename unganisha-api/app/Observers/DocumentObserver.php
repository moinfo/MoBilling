<?php

namespace App\Observers;

use App\Jobs\Domains\RegisterDomainJob;
use App\Jobs\Domains\RenewDomainJob;
use App\Jobs\Domains\TransferDomainJob;
use App\Models\Document;
use App\Models\Domain;

/**
 * When an invoice becomes paid, fulfil any domain order attached to it
 * (docs/IMPLEMENTATION_PLAN.md §B3). Single hook point for every payment
 * path: manual PaymentIn recording, Pesapal IPN, portal payment.
 */
class DocumentObserver
{
    public function updated(Document $document): void
    {
        if ($document->wasChanged('status') && in_array($document->status, ['paid', 'cancelled'], true)) {
            try {
                \App\Models\CollectionAssignment::syncForDocument($document);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Collection assignment sync failed', ['error' => $e->getMessage()]);
            }
        }

        // An unpaid order that gets cancelled gives its coupon use back
        // (every cancel path — staff, WhatsApp, merge — goes through here).
        if ($document->wasChanged('status') && $document->status === 'cancelled') {
            try {
                app(\App\Services\CouponService::class)->releaseForDocument($document);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Coupon release failed', ['document_id' => $document->id, 'error' => $e->getMessage()]);
            }
        }

        if (!$document->wasChanged('status') || $document->status !== 'paid') {
            return;
        }

        // WhatsApp lead -> paid client: a contact sharing the paying client's phone (formats vary --
        // "0712345678", "+255712345678", "+255 712 345 678", ... -- compared on the trailing digits
        // only), in the same tenant, not already paid/converted, is marked paid and linked to the
        // client who actually paid. This is what makes a campaign's converted count/revenue reflect
        // real payers instead of only contacts someone remembered to convert by hand.
        try {
            $client = \App\Models\Client::withoutGlobalScopes()->find($document->client_id);
            $clientPhone = self::normalizePhone($client?->phone);
            if ($clientPhone) {
                \App\Models\WhatsappContact::withoutGlobalScopes()
                    ->where('tenant_id', $document->tenant_id)
                    ->whereNotIn('label', ['paid', 'order_complete'])
                    ->get(['id', 'phone'])
                    ->filter(fn ($c) => self::normalizePhone($c->phone) === $clientPhone)
                    ->each(fn ($c) => $c->update(['client_id' => $client->id, 'label' => 'paid']));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        $domains = Domain::withoutGlobalScopes()
            ->where('tenant_id', $document->tenant_id)
            ->where(fn ($q) => $q
                ->where('meta->order_document_id', $document->id)
                ->orWhere('meta->renewal_document_id', $document->id))
            ->whereNotNull('meta->pending_action')
            ->get();

        // Add-funds top-ups: deposit the credit once the invoice is paid.
        $pendingTopups = \App\Models\ClientCredit::withoutGlobalScopes()
            ->where('tenant_id', $document->tenant_id)
            ->where('type', 'topup_pending')
            ->where('document_id', $document->id)
            ->get();

        foreach ($pendingTopups as $topup) {
            $topup->update(['type' => 'topup_consumed']);
            $client = \App\Models\Client::withoutGlobalScopes()->find($topup->client_id);
            if ($client) {
                app(\App\Services\CreditService::class)->adjust(
                    $client, (float) $topup->amount, 'deposit',
                    "Add funds — invoice {$document->document_number}", $document->id
                );
            }
        }

        // Reseller wallet top-up invoices: this Document lives under Moinfotech's
        // OWN tenant (billed to the reseller's Client record there), while the
        // TenantWalletTopup it pays for belongs to the RESELLER's own tenant — so
        // crediting has to go to that other tenant, not $document->tenant_id.
        $walletTopups = \App\Models\TenantWalletTopup::withoutGlobalScopes()
            ->where('document_id', $document->id)
            ->where('status', 'pending')
            ->get();

        foreach ($walletTopups as $topup) {
            $walletTenant = \App\Models\Tenant::withoutGlobalScopes()->find($topup->tenant_id);
            if (!$walletTenant) {
                continue;
            }

            app(\App\Services\TenantWalletService::class)->topUp(
                $walletTenant,
                (float) $topup->amount,
                $document->document_number,
                "Lipa Number invoice {$document->document_number} paid, confirmed via Invoices.",
                null,
            );

            $topup->update([
                'status'               => 'completed',
                'completed_at'         => now(),
                'payment_method_used'  => $topup->order_tracking_id ? 'pesapal' : 'lipa_number',
            ]);
        }

        // Plan upgrades: apply the pending change once its invoice is paid.
        $pendingChanges = \App\Models\ClientSubscription::withoutGlobalScopes()
            ->where('tenant_id', $document->tenant_id)
            ->where('metadata->pending_plan_change->document_id', $document->id)
            ->get();

        foreach ($pendingChanges as $sub) {
            $newProduct = \App\Models\ProductService::withoutGlobalScopes()
                ->find($sub->metadata['pending_plan_change']['product_service_id'] ?? null);
            if ($newProduct) {
                app(\App\Services\Hosting\PlanChangeService::class)->apply($sub, $newProduct);
            }
        }

        // "Upgrade now, pay later": the plan was ALREADY applied when this invoice was issued, so payment
        // only clears the pending marker — never applies the change a second time.
        $payLaterSubs = \App\Models\ClientSubscription::withoutGlobalScopes()
            ->where('tenant_id', $document->tenant_id)
            ->where('metadata->pay_later_upgrade->document_id', $document->id)
            ->get();
        foreach ($payLaterSubs as $sub) {
            try {
                app(\App\Services\Hosting\PayLaterUpgradeService::class)->onPaid($sub, $document);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        // Paid product add-ons: attach ordered add-ons to the service once its
        // invoice is paid, snapshotting name/price/cycle so later catalog edits
        // don't change what an existing service renews at.
        $pendingAddonSubs = \App\Models\ClientSubscription::withoutGlobalScopes()
            ->where('tenant_id', $document->tenant_id)
            ->where('metadata->pending_addons->document_id', $document->id)
            ->get();

        foreach ($pendingAddonSubs as $sub) {
            $addonIds = $sub->metadata['pending_addons']['addon_ids'] ?? [];
            $addons = \App\Models\ProductAddon::withoutGlobalScopes()->withTrashed()
                ->where('tenant_id', $sub->tenant_id)
                ->whereIn('id', $addonIds)
                ->get();

            foreach ($addons as $addon) {
                \App\Models\SubscriptionAddon::withoutGlobalScopes()->firstOrCreate(
                    [
                        'client_subscription_id' => $sub->id,
                        'product_addon_id'       => $addon->id,
                    ],
                    [
                        'tenant_id'     => $sub->tenant_id,
                        'name'          => $addon->name,
                        'price'         => $addon->price,
                        'billing_cycle' => $addon->billing_cycle,
                        'tax_percent'   => $addon->tax_percent,
                        'status'        => 'active',
                    ]
                );
            }

            $meta = $sub->metadata ?? [];
            unset($meta['pending_addons']);
            $sub->update(['metadata' => $meta]);
        }

        // Configurable options: attach ordered selections to the service once
        // its invoice is paid, using the price/label/cycle already snapshotted at
        // order time so later catalog edits don't change existing renewals.
        $pendingConfigSubs = \App\Models\ClientSubscription::withoutGlobalScopes()
            ->where('tenant_id', $document->tenant_id)
            ->where('metadata->pending_config_options->document_id', $document->id)
            ->get();

        foreach ($pendingConfigSubs as $sub) {
            $selections = $sub->metadata['pending_config_options']['selections'] ?? [];

            foreach ($selections as $sel) {
                \App\Models\SubscriptionConfigOption::withoutGlobalScopes()->firstOrCreate(
                    [
                        'client_subscription_id' => $sub->id,
                        'config_option_id'       => $sel['option_id'] ?? null,
                        'choice_id'              => $sel['choice_id'] ?? null,
                    ],
                    [
                        'tenant_id'     => $sub->tenant_id,
                        'label'         => $sel['label'] ?? '',
                        'unit_price'    => $sel['unit_price'] ?? 0,
                        'quantity'      => $sel['quantity'] ?? 1,
                        'billing_cycle' => $sel['billing_cycle'] ?? 'monthly',
                        'tax_percent'   => $sel['tax_percent'] ?? 0,
                        'status'        => 'active',
                    ]
                );
            }

            $meta = $sub->metadata ?? [];
            unset($meta['pending_config_options']);
            $sub->update(['metadata' => $meta]);
        }

        foreach ($domains as $domain) {
            // Unmanaged domains (gTLDs — no registrar driver yet): the paid
            // order needs MANUAL fulfilment at the upstream registrar instead
            // of firing EPP that would fail and mark the domain failed.
            // pending_action is cleared (no job will ever run for it) and
            // replaced with an explicit flag DomainController::confirmManual()
            // clears once staff records the real registration.
            if ($domain->meta['unmanaged'] ?? false) {
                $meta = $domain->meta ?? [];
                $pendingAction = $meta['pending_action'] ?? null;
                unset($meta['pending_action'], $meta['pending_years']);

                if ($pendingAction === 'renew') {
                    // Already registered — this is a renewal invoice, not a
                    // registration. Flag it distinctly so staff know to renew
                    // it by hand at the actual registrar, and don't clobber
                    // registered_at/status the way a fresh registration would.
                    $meta['pending_manual_renewal'] = true;
                    $domain->update(['meta' => $meta]);

                    \App\Models\DomainLog::create([
                        'tenant_id' => $domain->tenant_id,
                        'domain_id' => $domain->id,
                        'action'    => 'renewal_paid_manual_action_needed',
                        'request'   => ['document_id' => $document->id],
                        'status'    => 'success',
                    ]);

                    try {
                        $staff = \App\Models\User::withPermission($domain->tenant_id, 'domains.renew');
                        if ($staff->isNotEmpty()) {
                            \Illuminate\Support\Facades\Notification::send(
                                $staff,
                                new \App\Notifications\DomainManualRenewalPaidNotification($domain, $document),
                            );
                        }
                    } catch (\Throwable $e) {
                        report($e);
                    }
                } else {
                    $pendingYears = $domain->meta['pending_years'] ?? 1;
                    $meta['awaiting_manual_registration'] = true;
                    $domain->update(['meta' => $meta]);

                    // Name.com TLD: never auto-buys by default. Notify staff (and, only if the tenant
                    // enabled it, queue the guarded auto-registration - same service as the manual button).
                    // White-label reseller tenants only: gate this exactly like the FRED path below —
                    // NameComRegistrationService::onOrderPaid() only ever QUEUES the real registrar call
                    // (AutoRegisterNameComDomainJob), so blocking it here means the job is never even
                    // dispatched for an unfunded reseller wallet, not just never run. pending_action/years
                    // are passed explicitly since they were just stripped from meta above.
                    if (($meta['registrar'] ?? null) === 'namecom' && $pendingAction === 'register') {
                        if (app(\App\Services\TenantWalletGateService::class)->allowDomainFulfillment($domain->fresh(), $pendingAction, (int) $pendingYears)) {
                            \App\Services\Registrar\NameComRegistrationService::onOrderPaid($domain->fresh());
                        }
                    }

                    \Illuminate\Support\Facades\Log::info(
                        "Domain order paid but unmanaged (manual fulfilment needed): {$domain->name}"
                    );
                }
                continue;
            }

            // White-label reseller tenants (Tenant::is_wallet_gated) only: pay at
            // cost from the tenant's wallet before EPP fires — see
            // TenantWalletGateService. Every other tenant's allowDomainFulfillment()
            // returns true immediately, so this changes nothing for them.
            if (!app(\App\Services\TenantWalletGateService::class)->allowDomainFulfillment($domain)) {
                continue;
            }

            match ($domain->meta['pending_action'] ?? null) {
                'register' => RegisterDomainJob::dispatch($domain),
                'transfer' => TransferDomainJob::dispatch($domain),
                'renew'    => RenewDomainJob::dispatch($domain),
                default    => null,
            };
        }
    }

    /** Last 9 digits only, so "0712345678", "+255712345678" and "+255 712 345 678" all match. */
    private static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);

        return $digits === '' ? null : substr($digits, -9);
    }
}
