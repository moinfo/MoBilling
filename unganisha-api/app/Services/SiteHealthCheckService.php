<?php

namespace App\Services;

use App\Models\HostingAccount;
use App\Models\HostingAccountHealth;
use App\Models\Ticket;
use App\Models\User;
use App\Notifications\SiteHealthAlertNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/**
 * Catches hosting outages before a client calls in about them — until now
 * the only signal was a client complaint. Checks every live (active or
 * suspended, not pending/failed/terminated) hosting/email cPanel account:
 * does its domain's DNS actually point at our server, and (for a Web
 * Hosting account whose DNS is ours and whose cPanel account is active)
 * does the site actually answer over HTTP.
 *
 * Deliberately does NOT try to auto-decide "client's fault" with full
 * confidence and act on it alone — see the 3 buckets below. A ticket is
 * only ever auto-created for the 'investigate' bucket (everything on our
 * side looks fine but the site won't load); the 'client_issue' bucket
 * (DNS elsewhere, or suspended for billing/bandwidth) is surfaced to staff
 * to review and message the client manually — see SiteHealthController.
 */
class SiteHealthCheckService
{
    private const CONSECUTIVE_FAILURES_TO_ALERT = 3; // ~45 min of confirmed failures at a 15-min cadence
    private const REALERT_AFTER_HOURS = 6;

    public function checkAll(): array
    {
        // Scoped to Web Hosting / Business E-mail only — other categories (e.g.
        // a bare "Domain" placeholder account with no real server placement)
        // have nothing to check here.
        $accounts = HostingAccount::withoutGlobalScopes()
            ->whereIn('status', ['active', 'suspended'])
            ->whereNotNull('domain')
            ->whereHas('subscription.productService', fn ($q) => $q->withoutGlobalScopes()->whereIn('category', ['Web Hosting', 'Business E-mail']))
            ->with(['server:id,hostname', 'subscription:id,client_id,product_service_id', 'subscription.productService:id,category'])
            ->get();

        $serverIpByServerId = $accounts->pluck('server')->filter()->unique('id')
            ->mapWithKeys(function ($server) {
                $resolved = $server->hostname ? @gethostbyname($server->hostname) : false;
                return [$server->id => ($resolved && $resolved !== $server->hostname) ? $resolved : null];
            });

        $counts = ['checked' => 0, 'healthy' => 0, 'client_issue' => 0, 'investigate' => 0, 'alerted' => 0];

        // HTTP checks are the slow part — fire them all concurrently instead
        // of one at a time, which at ~150 web-hosting accounts could
        // otherwise take minutes and blow past the 15-minute check cycle.
        $httpCandidates = $accounts->filter(function ($a) use ($serverIpByServerId) {
            $category = $a->subscription?->productService?->category;
            $isEmail = str_contains(strtolower((string) $a->package), 'e-mail');
            $domainIp = $a->server_id ? ($serverIpByServerId[$a->server_id] ?? null) : null;
            return $a->status === 'active' && $category === 'Web Hosting' && !$isEmail
                && $domainIp && $this->domainResolvesTo($a->domain, $domainIp);
        })->values();

        $responses = $httpCandidates->isEmpty() ? [] : Http::pool(fn ($pool) => $httpCandidates
            ->map(fn ($a) => $pool->as($a->id)->timeout(8)->withoutVerifying()->get("https://{$a->domain}"))
            ->all());

        foreach ($accounts as $account) {
            $counts['checked']++;
            $health = HostingAccountHealth::withoutGlobalScopes()->firstOrNew(['hosting_account_id' => $account->id]);
            $health->tenant_id = $account->tenant_id;
            $health->domain = $account->domain;

            $category = $account->subscription?->productService?->category;
            $serverIp = $account->server_id ? ($serverIpByServerId[$account->server_id] ?? null) : null;
            $dnsOk = $serverIp && $this->domainResolvesTo($account->domain, $serverIp);

            [$status, $fault, $httpCode, $responseMs] = $this->classify($account, $category, $dnsOk, $responses);

            $wasHealthy = $health->status === 'healthy' || !$health->exists;
            $health->status = $status;
            $health->fault = $fault;
            $health->http_status_code = $httpCode;
            $health->response_time_ms = $responseMs;
            $health->consecutive_failures = $status === 'healthy' ? 0 : $health->consecutive_failures + 1;
            $health->last_checked_at = now();
            if ($status === 'healthy') {
                $health->last_ok_at = now();
            }
            $counts[$status]++;

            // Recovery: tell staff on the ticket (if one exists) that it's back,
            // and let a future recurrence open a fresh one.
            if ($status === 'healthy' && !$wasHealthy && $health->ticket_id) {
                $this->noteRecovery($health);
                $health->ticket_id = null;
            }

            if ($status === 'investigate'
                && $health->consecutive_failures >= self::CONSECUTIVE_FAILURES_TO_ALERT
                && !$health->ticket_id
                && (!$health->last_alerted_at || $health->last_alerted_at->lt(now()->subHours(self::REALERT_AFTER_HOURS)))
            ) {
                $this->raiseAlert($account, $health);
                $counts['alerted']++;
            }

            $health->save();
        }

        return $counts;
    }

    /** @return array{0:string,1:?string,2:?int,3:?int} [status, fault, http_status_code, response_time_ms] */
    private function classify(HostingAccount $account, ?string $category, bool $dnsOk, $responses): array
    {
        if ($account->status === 'suspended') {
            $reason = $account->suspensionReason();
            return $reason === 'other'
                ? ['investigate', 'suspended_unexplained', null, null]
                : ['client_issue', "suspended_{$reason}", null, null];
        }

        // An email-only account never owns the domain's apex A record (mail
        // is routed by MX, not the website IP) — comparing it to our server's
        // IP proves nothing and would false-flag every normal setup. With the
        // account active, that's as healthy as this check can tell. The real
        // WHM package name (not our own catalog's category, which several
        // email accounts here are mis-tagged "Web Hosting" in) is the one
        // field that reliably says "email-only" — see LinodeDnsMatcher, which
        // hit the exact same mislabeling for these same accounts.
        if ($category !== 'Web Hosting' || str_contains(strtolower((string) $account->package), 'e-mail')) {
            return ['healthy', null, null, null];
        }

        if (!$dnsOk) {
            return ['client_issue', $this->dnsFault($account->domain), null, null];
        }

        /** @var \Illuminate\Http\Client\Response|\Throwable|null $resp */
        $resp = $responses[$account->id] ?? null;
        if ($resp instanceof \Throwable || $resp === null) {
            return ['investigate', 'unreachable', null, null];
        }

        $ms = (int) round(($resp->handlerStats()['total_time'] ?? 0) * 1000);
        if ($resp->serverError()) {
            return ['investigate', 'server_error', $resp->status(), $ms ?: null];
        }

        return ['healthy', null, $resp->status(), $ms ?: null];
    }

    private function domainResolvesTo(string $domain, string $expectedIp): bool
    {
        $resolved = @gethostbyname($domain);
        return $resolved && $resolved !== $domain && $resolved === $expectedIp;
    }

    /**
     * 'no_dns': the domain doesn't resolve at all (never configured, or a
     * registration that lapsed). 'dns_elsewhere': it resolves, just not to
     * us — includes the common case of a client running their site through
     * Cloudflare, whose proxy IP will never match our origin server; staff
     * reviewing this bucket need to recognize that rather than treating
     * every entry here as a real problem.
     */
    private function dnsFault(string $domain): string
    {
        $resolved = @gethostbyname($domain);
        return (!$resolved || $resolved === $domain) ? 'no_dns' : 'dns_elsewhere';
    }

    private function raiseAlert(HostingAccount $account, HostingAccountHealth $health): void
    {
        try {
            $ticket = Ticket::createNumbered([
                'tenant_id'       => $account->tenant_id,
                'client_id'       => $account->subscription?->client_id,
                'subject'         => "Possible outage: {$account->domain}",
                'department'      => 'support',
                'related_service' => $account->domain,
                'status'          => 'open',
                'priority'        => 'high',
            ]);
            $health->ticket_id = $ticket->id;
            $health->last_alerted_at = now();

            $staff = User::withPermission($account->tenant_id, 'site_health.manage');
            if ($staff->isNotEmpty()) {
                Notification::send($staff, new SiteHealthAlertNotification($account->domain, $health->fault, $ticket));
            }
        } catch (\Throwable $e) {
            Log::warning("SiteHealthCheckService: failed to raise alert for {$account->domain}: {$e->getMessage()}");
        }
    }

    private function noteRecovery(HostingAccountHealth $health): void
    {
        try {
            $ticket = Ticket::withoutGlobalScopes()->find($health->ticket_id);
            if (!$ticket) {
                return;
            }
            $ticket->replies()->create([
                'tenant_id'   => $ticket->tenant_id,
                'author_type' => 'staff',
                'message'     => "System: {$health->domain} is responding normally again as of " . now()->toDayDateTimeString() . '.',
            ]);
        } catch (\Throwable $e) {
            Log::warning("SiteHealthCheckService: failed to note recovery for {$health->domain}: {$e->getMessage()}");
        }
    }
}
