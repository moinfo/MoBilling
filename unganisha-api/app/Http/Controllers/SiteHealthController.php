<?php

namespace App\Http\Controllers;

use App\Models\HostingAccountHealth;
use Illuminate\Http\Request;

/**
 * Admin view onto SiteHealthCheckService's results. Nothing here ever
 * messages a client automatically — "client_issue" rows are surfaced for a
 * human to look at and decide (see notifyClient()); only the "investigate"
 * bucket auto-opens a staff ticket, from the check itself.
 */
class SiteHealthController extends Controller
{
    private const SUGGESTED_MESSAGES = [
        'no_dns' => "Hi {name}, we noticed {domain} isn't resolving to any server right now — its DNS doesn't appear to be configured. Could you check your domain's nameserver/DNS settings? Let us know if you'd like help.",
        'dns_elsewhere' => "Hi {name}, we noticed {domain}'s DNS is currently pointing away from our servers (or going through a proxy like Cloudflare). If that's intentional, no action needed — otherwise let us know and we can help point it back.",
        'suspended_billing' => "Hi {name}, {domain}'s hosting is currently suspended for a pending payment. Please settle the outstanding invoice to restore access.",
        'suspended_bandwidth' => "Hi {name}, {domain}'s hosting has been automatically suspended after exceeding its bandwidth allowance for this billing period. Please contact us to discuss an upgrade or wait for the next cycle.",
    ];

    public function index(Request $request)
    {
        $query = HostingAccountHealth::with([
            'hostingAccount:id,domain,status,package,client_subscription_id',
            'hostingAccount.subscription:id,client_id',
            'hostingAccount.subscription.client:id,name,phone,email',
            'ticket:id,ticket_number,status',
        ]);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        } else {
            $query->whereIn('status', ['client_issue', 'investigate']);
        }

        $page = $query->orderByDesc('consecutive_failures')->orderByDesc('last_checked_at')
            ->paginate($request->get('per_page', 30));

        $page->getCollection()->transform(function (HostingAccountHealth $h) {
            $client = $h->hostingAccount?->subscription?->client;
            return [
                'id'          => $h->id,
                'domain'      => $h->domain,
                'status'      => $h->status,
                'fault'       => $h->fault,
                'http_status_code'      => $h->http_status_code,
                'consecutive_failures'  => $h->consecutive_failures,
                'last_checked_at'       => $h->last_checked_at?->toISOString(),
                'last_ok_at'            => $h->last_ok_at?->toISOString(),
                'client_notified_at'    => $h->client_notified_at?->toISOString(),
                'client' => $client ? ['id' => $client->id, 'name' => $client->name] : null,
                'ticket' => $h->ticket ? ['id' => $h->ticket->id, 'ticket_number' => $h->ticket->ticket_number, 'status' => $h->ticket->status] : null,
                'suggested_message' => isset(self::SUGGESTED_MESSAGES[$h->fault])
                    ? str_replace(['{name}', '{domain}'], [$client?->name ?? 'there', $h->domain], self::SUGGESTED_MESSAGES[$h->fault])
                    : null,
            ];
        });

        return response()->json(['data' => $page]);
    }

    public function stats(Request $request)
    {
        return response()->json([
            'healthy'      => HostingAccountHealth::where('status', 'healthy')->count(),
            'client_issue' => HostingAccountHealth::where('status', 'client_issue')->count(),
            'investigate'  => HostingAccountHealth::where('status', 'investigate')->count(),
        ]);
    }

    /** Staff-reviewed, staff-triggered message to the client — never automatic. */
    public function notifyClient(Request $request, HostingAccountHealth $hostingAccountHealth)
    {
        $data = $request->validate(['message' => 'required|string|max:2000']);

        $hostingAccountHealth->load(['hostingAccount.subscription.client']);
        $client = $hostingAccountHealth->hostingAccount?->subscription?->client;
        if (!$client || (!$client->email && !$client->phone)) {
            return response()->json(['message' => 'This client has no email or phone on file to notify.'], 422);
        }

        $tenant = \App\Models\Tenant::withoutGlobalScopes()->find($hostingAccountHealth->tenant_id);
        $client->notifyNow(new \App\Notifications\SiteIssueClientNotification($hostingAccountHealth->domain, $data['message'], $tenant));

        $hostingAccountHealth->update(['client_notified_at' => now()]);

        return response()->json(['message' => "Client notified about {$hostingAccountHealth->domain}."]);
    }
}
