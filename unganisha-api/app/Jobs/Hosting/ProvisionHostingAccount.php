<?php

namespace App\Jobs\Hosting;

use App\Models\ClientSubscription;
use App\Models\HostingAccount;
use App\Notifications\HostingAccountProvisionedNotification;
use App\Services\Hosting\LinodeDnsMatcher;
use App\Services\WhmService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ProvisionHostingAccount extends BaseHostingJob
{
    public function __construct(public ClientSubscription $subscription) {}

    public function handle(): void
    {
        $sub     = $this->subscription->fresh(['client']);
        $product = $sub?->productService()->withTrashed()->with('server')->first();
        $server  = $product?->server;

        if (!$sub || !$product || !$server || $product->provisioning_type !== 'whm_cpanel') {
            // Previously a silent no-op — a subscription that got here (debited and
            // dispatched by TenantWalletGateService::retryHeld()) but then failed
            // this guard left no trace anywhere: no HostingAccount row (none created
            // yet), no log line, nothing on any page. Exactly what happened to
            // nyumbapp.co.tz on 2026-12-06 — charged, never provisioned, invisible
            // until found by hand.
            Log::warning('ProvisionHostingAccount: guard failed, nothing provisioned', [
                'subscription_id' => $this->subscription->id,
                'sub_loaded'      => (bool) $sub,
                'product_loaded'  => (bool) $product,
                'server_loaded'   => (bool) $server,
                'provisioning_type' => $product?->provisioning_type,
            ]);
            if ($sub) {
                $meta = $sub->metadata ?? [];
                $meta['provision_failed'] = ['reason' => 'guard_failed', 'error' => 'Missing product/server, or wrong provisioning_type', 'at' => now()->toIso8601String()];
                ClientSubscription::withoutGlobalScopes()->whereKey($sub->id)->update(['metadata' => $meta]);
            }
            return;
        }
        if ($sub->hostingAccount()->exists()) {
            return; // already provisioned/adopted
        }
        if ($sub->metadata['not_on_whm'] ?? $sub->metadata['hosted_elsewhere'] ?? false) {
            return; // customer hosted outside WHM (local systems) — never auto-create
        }

        $meta   = $sub->metadata ?? [];
        $domain = $meta['domain'] ?? $sub->label;
        if (!$domain) {
            Log::warning("ProvisionHostingAccount: subscription {$sub->id} has no domain — skipped");
            return;
        }

        // Imported-from-WHMCS services already exist on the server — adopt, don't create.
        if (!empty($meta['cpanel_username'])) {
            // Idempotent: the account may already be in MoBilling (earlier
            // import, or a native record) — link it instead of colliding on
            // the (server, username) unique key.
            $existing = HostingAccount::withoutGlobalScopes()
                ->where('server_id', $server->id)
                ->where('cpanel_username', $meta['cpanel_username'])
                ->first();

            if ($existing) {
                if (!$existing->client_subscription_id) {
                    $existing->update(['client_subscription_id' => $sub->id]);
                }
                return;
            }

            HostingAccount::create([
                'tenant_id'              => $sub->tenant_id,
                'client_subscription_id' => $sub->id,
                'server_id'              => $server->id,
                'domain'                 => $domain,
                'cpanel_username'        => $meta['cpanel_username'],
                'package'                => $product->cpanel_package,
                'status'                 => $sub->status === 'suspended' ? 'suspended' : 'active',
                'meta'                   => ['adopted_from_whmcs' => true],
            ]);
            return;
        }

        // Domain's DNS already lives on Linode (shared infra or a dedicated
        // VPS) — a fresh cPanel account here would just be dead weight
        // nobody uses. Doesn't apply to email-only packages: mail is routed
        // by MX, not the apex A record, so they're unrelated to where the
        // website itself is hosted. Confirmed live for leruma.co.tz /
        // mainstore.co.tz's "Web Plus Hosting" subscription.
        $packageName = (string) ($product->cpanel_package ?? '');
        if (!str_contains(strtolower($packageName), 'e-mail')) {
            $pointsTo = app(LinodeDnsMatcher::class)->domainPointsAwayFromServer($domain, $server);
            if ($pointsTo) {
                Log::info("ProvisionHostingAccount: {$domain} DNS already points to Linode, skipping cPanel provisioning", [
                    'subscription_id' => $sub->id,
                    'points_to'       => $pointsTo,
                ]);
                $meta = $sub->metadata ?? [];
                $meta['provision_skipped'] = ['reason' => 'dns_points_to_linode', 'points_to' => $pointsTo, 'at' => now()->toIso8601String()];
                ClientSubscription::withoutGlobalScopes()->whereKey($sub->id)->update(['metadata' => $meta]);
                return;
            }
        }

        $username = $this->usernameFor($domain, $server->id);
        $password = Str::password(20, symbols: false) . '#9a'; // cPanel-safe strength

        $account = HostingAccount::create([
            'tenant_id'              => $sub->tenant_id,
            'client_subscription_id' => $sub->id,
            'server_id'              => $server->id,
            'domain'                 => $domain,
            'cpanel_username'        => $username,
            'package'                => $product->cpanel_package,
            'status'                 => 'pending',
        ]);

        $this->guard($account, function () use ($account, $sub, $product, $username, $domain, $password) {
            $this->whm($account)->createAccount(
                $username, $domain, $password,
                $product->cpanel_package ?? 'default',
                $sub->client?->email
            );

            $account->update(['status' => 'active']);

            // Credentials are sent once and never stored. A client with only a
            // phone still gets the WhatsApp/SMS welcome — don't gate on email.
            // credentials_sent_at/credentials_send_error are shown on the
            // invoice so staff don't have to assume this silently worked.
            if ($sub->client && ($sub->client->email || $sub->client->phone)) {
                try {
                    $sub->client->notify(new HostingAccountProvisionedNotification($account, $password));
                    $account->update(['credentials_sent_at' => now(), 'credentials_send_error' => null]);
                } catch (\Throwable $e) {
                    Log::warning("Provision welcome failed for {$account->id}: {$e->getMessage()}");
                    $account->update(['credentials_send_error' => $e->getMessage()]);
                }
            } else {
                $account->update(['credentials_send_error' => 'Client has no email or phone on file']);
            }
        });
    }

    /** WHM username rules: starts with a letter, alphanumeric, max 16 chars, unique per server. */
    private function usernameFor(string $domain, string $serverId): string
    {
        $base = substr(preg_replace('/[^a-z0-9]/', '', strtolower(explode('.', $domain)[0])), 0, 12) ?: 'site';
        if (!preg_match('/^[a-z]/', $base)) {
            $base = 'c' . substr($base, 0, 11);
        }

        $candidate = $base;
        $i = 1;
        while (HostingAccount::withoutGlobalScopes()
            ->where('server_id', $serverId)->where('cpanel_username', $candidate)->exists()) {
            $candidate = substr($base, 0, 12) . $i++;
        }

        return $candidate;
    }
}
