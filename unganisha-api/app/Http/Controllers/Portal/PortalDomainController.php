<?php

namespace App\Http\Controllers\Portal;

use App\Exceptions\RegistrarApiException;
use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\Domain;
use App\Models\DomainTld;
use App\Services\DocumentNumberService;
use App\Services\Registrar\DomainBillingService;
use App\Services\Registrar\DomainRegistrarManager;
use App\Exceptions\WhmApiException;
use App\Models\HostingAccount;
use App\Models\Server;
use App\Services\WhmService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PortalDomainController extends Controller
{
    /** The client's domains + WHMCS-style stats. */
    public function index(Request $request)
    {
        $clientId = $request->user()->client_id;

        $domains = Domain::where('client_id', $clientId)
            ->whereNotIn('status', ['cancelled', 'transferred_out'])
            ->orderBy('name')
            ->get();

        $soonCutoff = now()->addDays(45);

        return response()->json([
            'data' => $domains->map(fn ($d) => [
                'id'             => $d->id,
                'name'           => $d->name,
                'status'         => $d->status,
                'registered_at'  => $d->registered_at?->toDateString(),
                'expires_at'     => $d->expires_at?->toDateString(),
                'auto_renew'     => $d->auto_renew || (bool) ($d->meta['manual_auto_renew_requested'] ?? false),
                'expiring_soon'  => $d->status === 'active' && $d->expires_at && $d->expires_at->lte($soonCutoff),
                'unmanaged'      => (bool) ($d->meta['unmanaged'] ?? false),
                'awaiting_manual_registration' => (bool) ($d->meta['awaiting_manual_registration'] ?? false),
                'ssl_valid'      => $d->meta['ssl_valid'] ?? null,
                'ssl_expires_at' => $d->meta['ssl_expires_at'] ?? null,
            ])->values(),
            'stats' => [
                'active'        => $domains->where('status', 'active')->count(),
                'expired'       => $domains->where('status', 'expired')->count(),
                'expiring_soon' => $domains->filter(fn ($d) => $d->status === 'active' && $d->expires_at && $d->expires_at->lte($soonCutoff))->count(),
                'pending'       => $domains->where('status', 'pending')->count(),
            ],
        ]);
    }

    /** Full detail for the Domain Management page. */
    public function show(Request $request, Domain $domain)
    {
        abort_unless($domain->client_id === $request->user()->client_id, 404);

        $meta = $domain->meta ?? [];
        $tld  = strtolower(explode('.', $domain->name, 2)[1] ?? '');
        $pricing = DomainTld::priceFor($request->user()->tenant_id, $tld);

        // Recurring: native subscription price > imported WHMCS amount > TLD renew price.
        $sub = $domain->subscription()->with('productService')->first();
        $recurring = $sub?->productService?->price
            ?? ($meta['whmcs_recurring_amt'] ?? null)
            ?? $pricing?->renew_price;

        // First payment: the original order invoice when we have it.
        $orderDoc = ($meta['order_document_id'] ?? null)
            ? Document::withoutGlobalScopes()->find($meta['order_document_id'])
            : null;
        $firstPayment = $orderDoc?->total ?? ($meta['whmcs_recurring_amt'] ?? null) ?? $pricing?->register_price;

        // Payment method: how the most recent linked invoice was paid.
        $linkedDocIds = array_filter([$meta['order_document_id'] ?? null, $meta['renewal_document_id'] ?? null]);
        $lastPayment = $linkedDocIds
            ? \App\Models\PaymentIn::withoutGlobalScopes()->whereIn('document_id', $linkedDocIds)
                ->orderByDesc('payment_date')->first()
            : null;

        return response()->json(['data' => [
            'id'             => $domain->id,
            'name'           => $domain->name,
            'status'         => $domain->status,
            'registered_at'  => $domain->registered_at?->toDateString(),
            'expires_at'     => $domain->expires_at?->toDateString(),
            'auto_renew'     => $domain->auto_renew || (bool) ($meta['manual_auto_renew_requested'] ?? false),
            'unmanaged'      => (bool) ($meta['unmanaged'] ?? false),
            'nameserver_managed' => !empty($meta['namecom']),
            'transfer_managed'   => !empty($meta['namecom']),   // neutral flag: lock / transfer-code tools available
            'awaiting_manual_registration' => (bool) ($meta['awaiting_manual_registration'] ?? false),
            'billing'        => [
                'first_payment'  => $firstPayment !== null ? (float) $firstPayment : null,
                'recurring'      => $recurring !== null ? (float) $recurring : null,
                'cycle'          => 'Every 1 Year/s',
                'payment_method' => $lastPayment?->payment_method,
            ],
            'ssl'            => [
                'valid'      => $meta['ssl_valid'] ?? null,
                'issuer'     => $meta['ssl_issuer'] ?? null,
                'starts_at'  => $meta['ssl_starts_at'] ?? null,
                'expires_at' => $meta['ssl_expires_at'] ?? null,
                'checked_at' => $meta['last_synced_at'] ?? null,
            ],
            'registry'       => [
                'registrant_handle' => $domain->registrant_handle,
                'admin_handle'      => $domain->admin_handle,
                'nsset_handle'      => $domain->nsset_handle,
            ],
            'has_epp_code'   => !empty($domain->epp_auth_info),
            // Meaningful events only — routine nightly info checks are noise here.
            'activity'       => $domain->logs()->orderByDesc('created_at')
                ->where('action', 'not like', '%/info/%')
                ->where('action', 'not like', '%/check/%')
                ->where('action', 'not like', '%/nssets/%')
                ->limit(30)->get()
                ->map(fn ($l) => [
                    'action'     => self::friendlyAction($l->action),
                    'status'     => $l->status,
                    'created_at' => $l->created_at->toISOString(),
                ]),
        ]]);
    }

    /** DomainLog actions are raw driver API paths — translate for clients. */
    private static function friendlyAction(string $action): string
    {
        return match (true) {
            $action === 'auth_info_revealed'      => 'Transfer code viewed',
            $action === 'sent_by_registry'        => 'Transfer code requested from registry',
            $action === 'nameservers_changed', $action === 'namecom_nameservers_changed' => 'Nameservers changed',
            $action === 'namecom_registered'      => 'Domain registered',
            str_starts_with($action, 'dm_')       => \App\Services\Registrar\NameComManagerService::activityLabel($action),
            str_contains($action, 'namecom')      => 'Domain updated',
            str_contains($action, '/renew/')      => 'Domain renewed',
            str_contains($action, '/register/')   => 'Domain registered',
            str_contains($action, '/transfer/')   => 'Transfer requested',
            str_contains($action, '/update/')     => 'Registry update',
            default                               => str_replace('_', ' ', $action),
        };
    }

    /** Live nameservers for the client's own domain. */
    public function nameservers(Request $request, Domain $domain)
    {
        abort_unless($domain->client_id === $request->user()->client_id, 404);

        if (\App\Services\Registrar\NameComDomainService::isLinked($domain)) {
            try {
                $ns = app(\App\Services\Registrar\NameComDomainService::class)->nameservers($domain);
            } catch (\App\Exceptions\NameComApiException | RegistrarApiException) {
                return response()->json(['message' => 'Could not read the nameservers right now - please try again shortly.'], 422);
            }
            return response()->json(['data' => [
                'provider'    => 'managed',
                'original_nameservers' => \App\Services\Registrar\NameComDomainService::original($domain),
                'nameservers' => $ns,
                'editable'    => in_array($domain->status, ['active', 'expired']),
            ]]);
        }

        if ($domain->meta['unmanaged'] ?? false) {
            return response()->json(['data' => [
                'nameservers' => $domain->meta['pending_nameserver_request']['nameservers'] ?? [],
                'editable'    => in_array($domain->status, ['active', 'expired']),
            ]]);
        }

        if (!str_ends_with($domain->name, '.tz') || !$domain->nsset_handle) {
            return response()->json(['data' => ['nameservers' => [], 'editable' => false]]);
        }

        try {
            $info = app(\App\Services\Registrar\NameserverService::class)->list($domain);
        } catch (\App\Exceptions\RegistrarApiException) {
            return response()->json(['message' => 'Could not reach the registry — please try again shortly.'], 422);
        }

        return response()->json(['data' => [
            'nameservers' => $info['nameservers'],
            'editable'    => in_array($domain->status, ['active', 'expired']),
        ]]);
    }

    /**
     * The WHM server behind a domain's DNS zone, if we have one: either a
     * real hosting_accounts row (zone was created automatically when the
     * account was provisioned), or a standalone zone a client/staff member
     * created through createDnsZone() below (meta.whm_dns — same mechanism
     * DomainController's staff "Manage DNS (our server)" card uses). We
     * never probe/guess beyond these two recorded facts — same reasoning
     * as DomainController's WHM DNS section header comment.
     */
    private function resolveZoneServer(Domain $domain): ?Server
    {
        $hostingAccount = HostingAccount::withoutGlobalScopes()
            ->where('tenant_id', $domain->tenant_id)
            ->where('domain', $domain->name)
            ->with('server')
            ->first();
        if ($hostingAccount && $hostingAccount->server) {
            return $hostingAccount->server;
        }

        $serverId = data_get($domain->meta, 'whm_dns.server_id');
        if (!$serverId) {
            return null;
        }

        return Server::where('tenant_id', $domain->tenant_id)->find($serverId);
    }

    /**
     * The single server a client's self-service "create a DNS zone" should
     * use — never shown to the client by name. Every tenant today has
     * exactly one active WHM server; if that ever stops being true we bail
     * out to "contact us" rather than guess which one, same caution as
     * everywhere else in this codebase that resolves a server implicitly.
     */
    private function soleActiveServer(string $tenantId): ?Server
    {
        $servers = Server::where('tenant_id', $tenantId)->where('is_active', true)->get();
        return $servers->count() === 1 ? $servers->first() : null;
    }

    /**
     * DNS zone — records straight from WHM when we have one for this
     * domain (either an auto-provisioned hosting account zone, or a
     * standalone zone created below), plus whether the client can create
     * one themselves when we don't.
     */
    public function dnsZone(Request $request, Domain $domain)
    {
        abort_unless($domain->client_id === $request->user()->client_id, 404);

        $server = $this->resolveZoneServer($domain);
        if (!$server) {
            $soleServer = $this->soleActiveServer($domain->tenant_id);
            return response()->json([
                'data'               => [],
                'hosted_with_us'     => false,
                'can_create'         => (bool) $soleServer,
                // Shown to the client before they create a zone — never the server's name/hostname,
                // just the nameservers their domain must already use for the zone to take effect.
                'create_nameservers' => $soleServer?->nameservers ?? [],
            ]);
        }

        try {
            $records = (new WhmService($server))->dnsZone($domain->name);
        } catch (WhmApiException $e) {
            return response()->json(['message' => 'Could not reach the server right now — please try again shortly.'], 422);
        }

        return response()->json([
            'data'           => $records,
            'hosted_with_us' => true,
            'can_create'     => false,
            // Ongoing reminder once a zone exists — records here are silent no-ops until these are the live nameservers.
            'nameservers'    => $server->nameservers ?? [],
        ]);
    }

    /**
     * Self-service: creates a standalone DNS-only zone for a domain with no
     * hosting account of its own here — mirrors DomainController's staff
     * "Manage DNS (our server)" card (WhmService::createDnsZone(), WHM's
     * `adddns`), minus the server picker: the client never sees which
     * server or its name, just the IP to point their domain at (see
     * soleActiveServer()'s doc comment for why we refuse rather than guess
     * when that's ambiguous).
     */
    public function createDnsZone(Request $request, Domain $domain)
    {
        $user = $request->user();
        abort_unless($domain->client_id === $user->client_id, 404);
        abort_unless($user->role === 'admin', 403, 'Only portal administrators can set up DNS.');

        if ($this->resolveZoneServer($domain)) {
            return response()->json(['message' => 'A DNS zone already exists for this domain here.'], 422);
        }

        $server = $this->soleActiveServer($domain->tenant_id);
        if (!$server) {
            return response()->json(['message' => 'DNS setup isn\'t available right now — please contact us.'], 422);
        }

        $data = $request->validate([
            'ip'              => ['required', 'ip'],
            'point_to_server' => ['nullable', 'boolean'],
        ]);

        $whm = new WhmService($server);
        try {
            $whm->createDnsZone($domain->name, $data['ip']);
        } catch (WhmApiException $e) {
            return response()->json(['message' => 'Server rejected the request: ' . $e->getMessage()], 422);
        }

        $domain->update(['meta' => array_merge($domain->meta ?? [], [
            'whm_dns' => [
                'server_id'       => $server->id,
                'ip'              => $data['ip'],
                'created_at'      => now()->toIso8601String(),
                'created_by_portal_user' => $user->id,
            ],
        ])]);

        $wwwAdded = false;
        if (!array_key_exists('point_to_server', $data) || $data['point_to_server']) {
            try {
                $whm->addDnsRecord($domain->name, 'A', "www.{$domain->name}.", 14400, ['address' => $data['ip']]);
                $wwwAdded = true;
            } catch (WhmApiException) {
                // Non-fatal — the zone itself was created; they can add it by hand below.
            }
        }

        \App\Models\DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => 'whm_dns_zone_created_portal',
            'request'   => ['by_portal_user' => $user->id, 'ip' => $data['ip']],
            'status'    => 'success',
        ]);

        return response()->json([
            'message' => 'DNS zone created.',
            'data'    => ['www_record_added' => $wwwAdded],
        ], 201);
    }

    /**
     * Adds one DNS zone record for the client's own domain. Add-only,
     * deliberately — see WhmService::addDnsRecord()'s doc comment for why
     * editing/removing a specific record isn't exposed.
     */
    public function addDnsRecord(Request $request, Domain $domain)
    {
        $user = $request->user();
        abort_unless($domain->client_id === $user->client_id, 404);
        abort_unless($user->role === 'admin', 403, 'Only portal administrators can manage DNS records.');

        $server = $this->resolveZoneServer($domain);
        abort_unless($server, 404, 'No DNS zone has been created for this domain yet.');

        $data = $request->validate([
            'type'     => ['required', Rule::in(['A', 'AAAA', 'CNAME', 'TXT', 'MX'])],
            'name'     => 'required|string|max:255',
            'ttl'      => 'required|integer|min:60|max:2592000',
            'value'    => 'required_unless:type,MX|nullable|string|max:1024',
            'priority' => 'required_if:type,MX|nullable|integer|min:0|max:65535',
        ]);

        $name = str_ends_with($data['name'], '.') ? $data['name'] : "{$data['name']}.";
        $fields = WhmService::zoneRecordFields($data['type'], $data['value'] ?? null, $data['priority'] ?? null);

        try {
            (new WhmService($server))->addDnsRecord($domain->name, $data['type'], $name, $data['ttl'], $fields);
        } catch (WhmApiException $e) {
            return response()->json(['message' => 'Server rejected the record: ' . $e->getMessage()], 422);
        }

        \App\Models\DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => 'whm_dns_record_added_portal',
            'request'   => ['by_portal_user' => $user->id, 'type' => $data['type'], 'name' => $name],
            'status'    => 'success',
        ]);

        return response()->json(['message' => 'DNS record added.'], 201);
    }

    /**
     * Edits one existing DNS zone record's TTL/value (type/name fixed —
     * see WhmService::editDnsRecord()'s doc comment for how `old` is
     * re-verified against the live zone immediately before mutating, so
     * a record changed/removed since the client last read it is refused
     * rather than mis-targeted).
     */
    public function editDnsRecord(Request $request, Domain $domain)
    {
        $user = $request->user();
        abort_unless($domain->client_id === $user->client_id, 404);
        abort_unless($user->role === 'admin', 403, 'Only portal administrators can manage DNS records.');

        $server = $this->resolveZoneServer($domain);
        abort_unless($server, 404, 'No DNS zone has been created for this domain yet.');

        $data = $this->validateEditOrRemove($request, true);
        $name = str_ends_with($data['old']['name'], '.') ? $data['old']['name'] : "{$data['old']['name']}.{$domain->name}.";
        $fields = WhmService::zoneRecordFields($data['old']['type'], $data['value'] ?? null, $data['priority'] ?? null);

        try {
            (new WhmService($server))->editDnsRecord($domain->name, $data['old'], $data['old']['type'], $name, $data['ttl'], $fields);
        } catch (WhmApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        \App\Models\DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => 'whm_dns_record_edited_portal',
            'request'   => ['by_portal_user' => $user->id, 'old' => $data['old'], 'new' => ['ttl' => $data['ttl'], 'value' => $data['value'] ?? null, 'priority' => $data['priority'] ?? null]],
            'status'    => 'success',
        ]);

        return response()->json(['message' => 'DNS record updated.']);
    }

    /** Removes one existing DNS zone record — same live re-verified targeting as editDnsRecord() above. */
    public function removeDnsRecord(Request $request, Domain $domain)
    {
        $user = $request->user();
        abort_unless($domain->client_id === $user->client_id, 404);
        abort_unless($user->role === 'admin', 403, 'Only portal administrators can manage DNS records.');

        $server = $this->resolveZoneServer($domain);
        abort_unless($server, 404, 'No DNS zone has been created for this domain yet.');

        $data = $this->validateEditOrRemove($request, false);

        try {
            (new WhmService($server))->removeDnsRecord($domain->name, $data['old']);
        } catch (WhmApiException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        \App\Models\DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => 'whm_dns_record_removed_portal',
            'request'   => ['by_portal_user' => $user->id, 'old' => $data['old']],
            'status'    => 'success',
        ]);

        return response()->json(['message' => 'DNS record removed.']);
    }

    /** Shared edit/remove request shape — SOA/NS (the zone's own structural records) are never editable/removable here. */
    private function validateEditOrRemove(Request $request, bool $withNewValues): array
    {
        $rules = [
            'old.type'   => ['required', Rule::in(['A', 'AAAA', 'CNAME', 'TXT', 'MX'])],
            'old.name'   => 'required|string|max:255',
            'old.data'   => 'required|array|min:1',
            'old.data.*' => 'required|string',
        ];
        if ($withNewValues) {
            $rules += [
                'ttl'      => 'required|integer|min:60|max:2592000',
                'value'    => 'required_unless:old.type,MX|nullable|string|max:1024',
                'priority' => 'required_if:old.type,MX|nullable|integer|min:0|max:65535',
            ];
        }

        return $request->validate($rules);
    }

    /** Change nameservers (portal admins). Safe for shared nssets — this domain only. */
    public function updateNameservers(Request $request, Domain $domain)
    {
        $user = $request->user();
        abort_unless($domain->client_id === $user->client_id, 404);
        abort_unless($user->role === 'admin', 403, 'Only portal administrators can change nameservers.');
        abort_unless(in_array($domain->status, ['active', 'expired']), 422, 'This domain is not active at the registry.');

        if (\App\Services\Registrar\NameComDomainService::isLinked($domain)) {
            $data = $request->validate(['nameservers' => 'required|array|max:20', 'nameservers.*' => 'required|string|max:253']);
            try {
                $r = app(\App\Services\Registrar\NameComDomainService::class)->updateNameservers($domain, $data['nameservers'], ['by_portal_user' => $user->id]);
            } catch (\InvalidArgumentException | \DomainException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            } catch (\App\Exceptions\NameComApiException | RegistrarApiException) {
                return response()->json(['message' => 'The change could not be applied - please check the hostnames or contact us.'], 422);
            }
            return response()->json([
                'data'    => ['nameservers' => $r['nameservers']],
                'message' => $r['changed']
                    ? 'Nameservers updated. DNS changes can take up to a few hours to propagate worldwide.'
                    : 'No changes — those are already your nameservers.',
            ]);
        }

        $data = $request->validate([
            'nameservers'   => 'required|array|min:2|max:9',
            'nameservers.*' => ['required', 'string', 'max:253', 'distinct',
                'regex:/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i'],
        ]);

        // No registrar driver for this domain — record the request and let
        // staff apply it by hand at wherever it's actually registered. The
        // client sees the exact same success message a managed domain gets.
        if (($domain->meta['unmanaged'] ?? false) || !str_ends_with($domain->name, '.tz')) {
            $meta = $domain->meta ?? [];
            $meta['pending_nameserver_request'] = [
                'nameservers'  => $data['nameservers'],
                'requested_at' => now()->toISOString(),
                'requested_by' => $user->id,
            ];
            $domain->update(['meta' => $meta]);

            \App\Models\DomainLog::create([
                'tenant_id' => $domain->tenant_id,
                'domain_id' => $domain->id,
                'action'    => 'nameservers_change_requested_manual',
                'request'   => ['by_portal_user' => $user->id, 'nameservers' => $data['nameservers']],
                'status'    => 'success',
            ]);

            try {
                $staff = \App\Models\User::withPermission($domain->tenant_id, 'domains.renew');
                if ($staff->isNotEmpty()) {
                    \Illuminate\Support\Facades\Notification::send(
                        $staff,
                        new \App\Notifications\DomainManualNameserverChangeRequestedNotification($domain, $data['nameservers']),
                    );
                }
            } catch (\Throwable $e) {
                report($e);
            }

            return response()->json([
                'data'    => ['nameservers' => $data['nameservers']],
                'message' => 'Nameservers updated. DNS changes can take up to a few hours to propagate worldwide.',
            ]);
        }

        abort_unless($domain->nsset_handle, 422, 'This domain has no nameserver set yet — please contact us.');

        try {
            $result = app(\App\Services\Registrar\NameserverService::class)
                ->update($domain, $data['nameservers'], ['by_portal_user' => $user->id]);
        } catch (\App\Exceptions\RegistrarApiException) {
            return response()->json(['message' => 'The registry rejected the change — please check the hostnames or contact us.'], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data'    => ['nameservers' => $data['nameservers']],
            'message' => $result['changed']
                ? 'Nameservers updated. DNS changes can take up to a few hours to propagate worldwide.'
                : 'No changes — those are already your nameservers.',
        ]);
    }

    /** Reveal the EPP transfer code (portal admins; every access is logged). */
    public function eppCode(Request $request, Domain $domain)
    {
        $user = $request->user();
        abort_unless($domain->client_id === $user->client_id, 404);
        abort_unless($user->role === 'admin', 403, 'Only portal administrators can view the transfer code.');

        // A stored code (rare — usually only set at transfer-in) can be shown
        // straight away. Otherwise, for a .tz domain, ask the registry to
        // send it: EPP's SendAuthInfo delivers the code directly to the
        // domain's registrant contact email on file — we never see it either.
        if (!empty($domain->epp_auth_info)) {
            $this->logAndNotifyAuthInfo($domain, $user);
            return response()->json(['auth_info' => $domain->epp_auth_info]);
        }

        if ($domain->meta['unmanaged'] ?? false) {
            $meta = $domain->meta ?? [];
            $meta['pending_epp_request'] = ['requested_at' => now()->toISOString(), 'requested_by' => $user->id];
            $domain->update(['meta' => $meta]);

            \App\Models\DomainLog::create([
                'tenant_id' => $domain->tenant_id,
                'domain_id' => $domain->id,
                'action'    => 'epp_code_requested_manual',
                'request'   => ['by_portal_user' => $user->id],
                'status'    => 'success',
            ]);

            try {
                $staff = \App\Models\User::withPermission($domain->tenant_id, 'domains.renew');
                if ($staff->isNotEmpty()) {
                    \Illuminate\Support\Facades\Notification::send(
                        $staff,
                        new \App\Notifications\DomainManualEppCodeRequestedNotification($domain),
                    );
                }
            } catch (\Throwable $e) {
                report($e);
            }

            return response()->json([
                'sent_by_registry' => true,
                'contact_hint'     => null,
                'message'          => 'The transfer code has been sent by the registry to this domain\'s registrant contact email.',
            ]);
        }

        try {
            app(DomainRegistrarManager::class)->driverFor($domain->tenant_id, $domain->id)->sendAuthInfo($domain->name);
        } catch (RegistrarApiException $e) {
            return response()->json(['message' => 'Could not request the transfer code from the registry right now — please try again shortly, or contact us.'], 422);
        }

        $this->logAndNotifyAuthInfo($domain, $user, 'sent_by_registry');

        return response()->json([
            'sent_by_registry' => true,
            'contact_hint'     => $this->registrantEmailHint($domain),
            'message'          => 'The transfer code has been sent by the registry to this domain\'s registrant contact email.',
        ]);
    }

    /** Masked hint of where the registry-mediated code actually lands — read-only, staff-scoped lookup. */
    private function registrantEmailHint(Domain $domain): ?string
    {
        if (!$domain->registrant_handle) {
            return null;
        }
        try {
            $info = app(DomainRegistrarManager::class)->driverFor($domain->tenant_id, $domain->id)
                ->contactInfo($domain->registrant_handle);
            $email = $info['email'] ?? null;
            return $email ? \Illuminate\Support\Str::mask($email, '*', 2, -strpos(strrev($email), '@') - 1) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function logAndNotifyAuthInfo(Domain $domain, $user, string $action = 'auth_info_revealed'): void
    {
        \App\Models\DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => $action,
            'request'   => ['by_portal_user' => $user->id],
            'status'    => 'success',
        ]);

        try {
            $client = $domain->client()->withoutGlobalScopes()->first();
            $tenant = \App\Models\Tenant::withoutGlobalScopes()->find($domain->tenant_id);
            if ($client && $tenant && ($client->email || $client->phone)) {
                $client->notify(new \App\Notifications\DomainAuthInfoRevealedNotification($domain, $tenant));
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('AuthInfo notice failed', ['error' => $e->getMessage()]);
        }
    }

    /** Current WHOIS contact details, read live from the registry — null means "not self-manageable here, see the contact-support link". */
    public function whoisContact(Request $request, Domain $domain)
    {
        abort_unless($domain->client_id === $request->user()->client_id, 404);

        $contactId = \App\Services\Registrar\ClientRegistryContact::selfManagedHandle($domain);
        if (!$contactId) {
            return response()->json(['data' => null]);
        }

        try {
            $info = app(DomainRegistrarManager::class)->driverFor($domain->tenant_id, $domain->id)->contactInfo($contactId);
        } catch (\Throwable) {
            return response()->json(['data' => null]);
        }

        return response()->json(['data' => [
            'name'         => $info['name'] ?? null,
            'org'          => $info['org'] ?? null,
            'email'        => $info['email'] ?? null,
            'phone'        => $info['voice'] ?? null,
            'city'         => $info['city'] ?? null,
            'street'       => $info['street'] ?? [],
            'postal_code'  => $info['postal_code'] ?? null,
            'country_code' => $info['country_code'] ?? null,
        ]]);
    }

    /** Update the registry's own record for this domain's contact — same one shared across all this client's domains. */
    public function updateWhoisContact(Request $request, Domain $domain)
    {
        $user = $request->user();
        abort_unless($domain->client_id === $user->client_id, 404);
        abort_unless($user->role === 'admin', 403, 'Only portal administrators can update WHOIS contact details.');

        $contactId = \App\Services\Registrar\ClientRegistryContact::selfManagedHandle($domain);
        abort_unless($contactId, 422, "This domain's WHOIS contact isn't self-manageable here — please contact us to update it.");

        $data = $request->validate([
            'name'         => 'required|string|max:255',
            'email'        => 'required|email|max:255',
            'org'          => 'nullable|string|max:200',
            'phone'        => 'nullable|string|max:20',
            'city'         => 'nullable|string|max:100',
            'street'       => 'nullable|array|max:3',
            'street.*'     => 'string|max:255',
            'postal_code'  => 'nullable|string|max:20',
            'country_code' => 'nullable|string|size:2',
        ]);

        try {
            app(DomainRegistrarManager::class)->driverFor($domain->tenant_id, $domain->id)->updateContact($contactId, [
                'name'         => $data['name'],
                'email'        => $data['email'],
                'org'          => $data['org'] ?? null,
                'phone'        => \App\Services\Registrar\ClientRegistryContact::fredVoice($data['phone'] ?? null),
                'city'         => $data['city'] ?? null,
                'street'       => $data['street'] ?? null,
                'postal_code'  => $data['postal_code'] ?? null,
                'country_code' => $data['country_code'] ?? null,
            ]);
        } catch (RegistrarApiException $e) {
            return response()->json(['message' => 'The registry rejected that change — please check the details, or contact us.'], 422);
        }

        \App\Models\DomainLog::create([
            'tenant_id' => $domain->tenant_id,
            'domain_id' => $domain->id,
            'action'    => 'whois_contact_updated_portal',
            'request'   => ['by_portal_user' => $user->id, 'contact_id' => $contactId],
            'status'    => 'success',
        ]);

        return response()->json(['message' => 'WHOIS contact details updated.']);
    }

    /**
     * Turn auto-renew on/off. When ON, the nightly job invoices the renewal
     * and pays it from the client's credit wallet automatically — so it only
     * completes while the wallet holds enough balance.
     */
    public function setAutoRenew(Request $request, Domain $domain)
    {
        $user = $request->user();
        abort_unless($domain->client_id === $user->client_id, 404);
        abort_unless($user->role === 'admin', 403, 'Only portal administrators can change auto-renew.');

        $data = $request->validate(['enabled' => 'required|boolean']);
        $unmanaged = $domain->meta['unmanaged'] ?? false;

        if ($data['enabled'] && !$unmanaged && !in_array($domain->status, ['active', 'expired'])) {
            return response()->json(['message' => 'Auto-renew is only available for active domains.'], 422);
        }

        if ($unmanaged) {
            // No registrar driver — never set the real column, or the nightly
            // ProcessDomainRenewals cron would try to auto-invoice/auto-pay a
            // renewal nothing can actually fulfil. The client's wish is
            // recorded and displayed instead (see index()/show()).
            $meta = $domain->meta ?? [];
            $meta['manual_auto_renew_requested'] = $data['enabled'];
            $domain->update(['meta' => $meta]);
            $displayedAutoRenew = $data['enabled'];

            if ($data['enabled']) {
                try {
                    $staff = \App\Models\User::withPermission($domain->tenant_id, 'domains.renew');
                    if ($staff->isNotEmpty()) {
                        \Illuminate\Support\Facades\Notification::send(
                            $staff,
                            new \App\Notifications\DomainManualAutoRenewRequestedNotification($domain),
                        );
                    }
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        } else {
            $domain->update(['auto_renew' => $data['enabled']]);
            $displayedAutoRenew = $domain->auto_renew;
        }

        return response()->json([
            'data'    => ['auto_renew' => $displayedAutoRenew],
            'message' => $data['enabled']
                ? "Auto-renew is ON for {$domain->name}. Renewals are paid automatically from your account credit — keep enough balance in your wallet."
                : "Auto-renew is OFF for {$domain->name}. You will need to renew it manually before it expires.",
        ]);
    }

    /** Client-initiated renewal: creates the invoice; registry renew fires on payment. */
    public function renew(Request $request, Domain $domain, DomainBillingService $billing)
    {
        abort_unless($domain->client_id === $request->user()->client_id, 404);

        $data = $request->validate(['years' => 'required|integer|min:1|max:10']);

        try {
            $document = $billing->createRenewalInvoice($domain, $data['years']);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => 'Renewal is not available for this domain — please contact us.'], 422);
        }

        // Ping the client with the renewal invoice (WhatsApp with Pay Now /
        // email / SMS per tenant settings). Best-effort.
        try {
            $document->loadMissing('client');
            if ($document->client && ($document->client->phone || $document->client->email)) {
                $document->client->notifyNow(new \App\Notifications\InvoiceSentNotification($document));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            $staff = \App\Models\User::withPermission($request->user()->tenant_id, 'domains.renew');
            if ($staff->isNotEmpty()) {
                \Illuminate\Support\Facades\Notification::send(
                    $staff,
                    new \App\Notifications\DomainRenewalRequestedNotification($domain, $data['years'], $document),
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'data'    => ['document_id' => $document->id, 'document_number' => $document->document_number, 'total' => (float) $document->total],
            'message' => "Renewal invoice {$document->document_number} created — pay it to renew instantly.",
        ], 201);
    }

    /** Availability check for self-service register/transfer. */
    public function check(Request $request, DomainRegistrarManager $registrar)
    {
        $data = $request->validate(['name' => 'required|string|max:255|regex:/^[a-z0-9][a-z0-9.-]+\.[a-z.]{2,}$/i']);
        $name = strtolower($data['name']);
        $tenantId = $request->user()->tenant_id;

        $pricing = DomainTld::priceFor($tenantId, strtolower(explode('.', $name, 2)[1] ?? ''));

        if (!$pricing && DomainTld::disabledNameCom($tenantId, strtolower(explode('.', $name, 2)[1] ?? ''))) {
            return response()->json(['name' => $name, 'available' => null, 'offered' => false, 'pricing' => null,
                'message' => "We don't currently offer ." . strtolower(explode('.', $name, 2)[1] ?? '') . ' domains.']);
        }

        try {
            $result = $registrar->checkFor($tenantId, $name, $pricing);
        } catch (RegistrarApiException $e) {
            return response()->json(['message' => 'Could not check availability right now — please try again.'], 422);
        }

        return response()->json([
            'name'      => $name,
            'available' => $result['available'],
            'pricing'   => $pricing ? [
                'register_price'     => (float) $pricing->register_price,
                'transfer_price'     => (float) $pricing->transfer_price,
                'transfer_supported' => $pricing->registrar !== 'namecom',
                'years_min'          => $pricing->years_min,
                'years_max'          => $pricing->years_max,
            ] : null,
        ]);
    }

    /** Multi-TLD search: typed TLD first, then the popular on-sale TLDs (see DomainSuggestService). */
    public function suggest(Request $request, \App\Services\Registrar\DomainSuggestService $svc)
    {
        $data = $request->validate(\App\Services\Registrar\DomainSuggestService::rules());
        [$body, $status] = $svc->respond($request->user()->tenant_id, $data, 'portal');

        return response()->json($body, $status);
    }

    /**
     * WHOIS lookup for a .tz domain, straight from the TZNIC registry (port
     * 43) — same data/service as the staff Domains page's lookup
     * (TznicWhoisService), minus the "is this registered through us"
     * internal flag, which isn't the client's business.
     */
    public function whois(Request $request, \App\Services\TznicWhoisService $whois)
    {
        $data = $request->validate(['name' => 'required|string|max:255']);
        $domain = $whois->normalise($data['name']);

        if (!str_ends_with($domain, '.tz') || substr_count($domain, '.') < 1) {
            return response()->json(['message' => 'Enter a .tz domain, e.g. example.co.tz.'], 422);
        }

        return response()->json(['data' => $whois->lookup($domain)]);
    }

    /** Self-service order (register or transfer-in) for the client's own account. */
    /** Re-validate a promo code against the live price for this domain/years/action. */
    public function validateCoupon(Request $request)
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        $data = $request->validate([
            'code'   => 'required|string|max:64',
            'tld'    => 'required|string|max:32',
            'years'  => 'required|integer|min:1|max:10',
            'action' => 'required|in:register,transfer',
        ]);

        $tld = strtolower(ltrim($data['tld'], '.'));
        $pricing = DomainTld::priceFor($tenantId, $tld);
        if (!$pricing) {
            return response()->json(['valid' => false, 'discount' => 0, 'message' => "We don't currently offer .{$tld}."], 404);
        }

        $unitPrice = $data['action'] === 'register' ? $pricing->register_price : $pricing->transfer_price;
        $orderBase = round($unitPrice * $data['years'], 2);

        $result = app(\App\Services\CouponService::class)->validateForDomain(
            $data['code'], $tenantId, $orderBase, $user->client_id
        );

        if ($result['error']) {
            return response()->json(['valid' => false, 'discount' => 0, 'message' => $result['error']]);
        }

        return response()->json([
            'valid'       => true,
            'discount'    => round($result['discount'], 2),
            'description' => $result['coupon']->description,
            'message'     => "Promo code applied — you save Tsh." . number_format($result['discount'], 2) . '.',
        ]);
    }

    public function order(Request $request, DomainRegistrarManager $registrar)
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        $data = $request->validate([
            'name'        => ['required', 'string', 'max:255', 'regex:/^[a-z0-9][a-z0-9.-]+\.[a-z.]{2,}$/i', Rule::unique('domains', 'name')->where(fn ($q) => $q->whereNotIn('status', ['cancelled', 'transferred_out']))],
            'years'       => 'required|integer|min:1|max:10',
            'action'      => 'required|in:register,transfer',
            'auth_info'   => 'required_if:action,transfer|nullable|string|max:255',
            'coupon_code' => 'nullable|string|max:64',
        ]);

        $name = strtolower($data['name']);
        $tld = strtolower(explode('.', $name, 2)[1] ?? '');
        $pricing = DomainTld::priceFor($tenantId, $tld);
        if (!$pricing) {
            return response()->json(['message' => "We don't currently offer .{$tld} — please contact us."], 422);
        }

        $viaNameCom = $pricing->registrar === 'namecom';
        if ($viaNameCom && $data['action'] !== 'register') {
            return response()->json(['message' => "Transfers of .{$tld} domains are handled by our team — please contact us."], 422);
        }

        if ($data['action'] === 'register') {
            try {
                $check = $registrar->checkFor($tenantId, $name, $pricing);
                if (!$check['available']) {
                    return response()->json(['message' => "{$name} is not available."], 422);
                }
            } catch (RegistrarApiException) {
                return response()->json(['message' => 'Could not verify availability — please try again.'], 422);
            }
        }

        $unitPrice = $data['action'] === 'register' ? $pricing->register_price : $pricing->transfer_price;
        $subtotal = round($unitPrice * $data['years'], 2);

        // Promo code: re-validate server-side against THIS order's base — never
        // trust a client-sent discount.
        $coupon = null;
        $couponDiscount = 0.0;
        if (!empty($data['coupon_code'])) {
            $couponResult = app(\App\Services\CouponService::class)->validateForDomain(
                $data['coupon_code'], $tenantId, $subtotal, $user->client_id
            );
            if ($couponResult['error']) {
                return response()->json(['message' => $couponResult['error']], 422);
            }
            $coupon = $couponResult['coupon'];
            $couponDiscount = (float) $couponResult['discount'];
        }
        $total = round($subtotal - $couponDiscount, 2);

        try {
        [$domain, $document] = DB::transaction(function () use ($data, $name, $tenantId, $user, $subtotal, $total, $couponDiscount, $unitPrice, $registrar, $viaNameCom, $coupon) {
            $document = Document::withoutGlobalScopes()->create([
                'tenant_id'       => $tenantId,
                'client_id'       => $user->client_id,
                'type'            => 'invoice',
                'document_number' => app(DocumentNumberService::class)->generate('invoice', $tenantId),
                'date'            => now()->toDateString(),
                'due_date'        => now()->addDays(7)->toDateString(),
                'subtotal'        => $subtotal,
                'discount_amount' => $couponDiscount,
                'tax_amount'      => 0,
                'total'           => $total,
                'status'          => 'sent',
                'notes'           => "Domain {$data['action']} (portal order): {$name} ({$data['years']} year(s))",
            ]);

            $document->items()->create([
                'item_type'   => 'service',
                'description' => ucfirst($data['action']) . " domain {$name} — {$data['years']} year(s)",
                'quantity'    => $data['years'],
                'price'       => $unitPrice,
                'tax_percent' => 0,
                'tax_amount'  => 0,
                'total'       => $subtotal,
            ]);

            $domain = Domain::reviveOrCreate([
                'tenant_id'            => $tenantId,
                'client_id'            => $user->client_id,
                'registrar_account_id' => $viaNameCom ? null : $registrar->accountFor($tenantId)->id,
                'name'                 => $name,
                'status'               => 'pending',
                // off by default — the client opts in (renewals then draw from their wallet)
                'auto_renew'           => false,
                'epp_auth_info'        => $data['auth_info'] ?? null,
                'meta'                 => [
                    'pending_action'    => $data['action'],
                    'pending_years'     => $data['years'],
                    'order_document_id' => $document->id,
                    'portal_order'      => true,
                ] + ($viaNameCom ? ['unmanaged' => true, 'registrar' => 'namecom', 'namecom_years' => (int) $data['years']] : []),
            ]);

            // Consume one coupon use atomically — abort the whole order if it
            // just raced past its usage limit, so the client isn't charged the
            // discounted total for a coupon that can no longer back it.
            if ($coupon && $couponDiscount > 0) {
                $ok = app(\App\Services\CouponService::class)
                    ->redeem($coupon, $user->client_id, $document->id, $couponDiscount);
                if (!$ok) {
                    throw new \App\Exceptions\CouponUnavailableException();
                }
            }

            return [$domain, $document];
        });
        } catch (\App\Exceptions\CouponUnavailableException) {
            return response()->json(['message' => 'This promo code has just reached its usage limit — please try again without it.'], 422);
        }

        // Ping the client with the invoice (WhatsApp with Pay Now / email / SMS
        // per tenant settings). Best-effort — the order already exists.
        try {
            $document->loadMissing('client');
            if ($document->client && ($document->client->phone || $document->client->email)) {
                $document->client->notifyNow(new \App\Notifications\InvoiceSentNotification($document));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        try {
            $staff = \App\Models\User::withPermission($tenantId, 'orders.create');
            if ($staff->isNotEmpty()) {
                \Illuminate\Support\Facades\Notification::send(
                    $staff,
                    new \App\Notifications\OrderPlacedNotification(
                        $document,
                        ucfirst($data['action']) . " domain {$name} ({$data['years']} year(s))",
                    ),
                );
            }
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json([
            'data'    => ['document_id' => $document->id, 'document_number' => $document->document_number, 'total' => (float) $document->total],
            'message' => "Order created — pay invoice {$document->document_number} to complete the {$data['action']}.",
        ], 201);
    }
}
