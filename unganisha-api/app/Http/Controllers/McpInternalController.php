<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Portal\PortalOrderController;
use App\Models\Client;
use App\Models\User;
use App\Models\WhatsappCampaign;
use App\Models\WhatsappContact;
use App\Models\WhatsappFollowup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Session-less API for the MCP server: create a client / place a simple
 * order, scoped to one fixed tenant, attributed to one real staff user
 * (config('services.mcp_internal.*')). No addons/coupon/domain-registration/
 * admin-discount here — createOrder forwards to the real
 * PortalOrderController::store() so pricing, tax and invoice numbering never
 * drift from the page staff actually use; it only exposes a deliberately
 * narrow field set (v1 scope: product + client only).
 */
class McpInternalController extends Controller
{
    private function assertKey(Request $request): void
    {
        $key = (string) config('services.mcp_internal.key');
        if ($key === '' || !hash_equals($key, (string) $request->header('X-Mcp-Key'))) {
            abort(401, 'Invalid MCP key');
        }
    }

    private function actingUser(): User
    {
        return User::findOrFail(config('services.mcp_internal.author_id'));
    }

    /** Sets the acting staff user as the current request's auth user, so the
     *  real controllers' tenant scoping, auth()->id() and permission checks
     *  resolve exactly as if that user had made the call themselves. */
    private function impersonate(Request $request): void
    {
        $user = $this->actingUser();
        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);
    }

    public function createClient(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = Validator::make($request->all(), [
            'name'    => 'required|string|max:255',
            'email'   => ['nullable', 'email', 'max:255', Rule::unique('clients')->where('tenant_id', $tenantId)],
            'phone'   => ['nullable', 'string', 'max:20', Rule::unique('clients')->where('tenant_id', $tenantId)],
            'address' => 'nullable|string|max:1000',
            'tax_id'  => 'nullable|string|max:50',
            'first_name'   => 'nullable|string|max:255',
            'last_name'    => 'nullable|string|max:255',
            'company_name' => 'nullable|string|max:255',
            'city'         => 'nullable|string|max:255',
            'country'      => 'nullable|string|size:2',
        ])->validate();

        $client = Client::create($data + ['tenant_id' => $tenantId, 'status' => 'active']);

        return response()->json(['data' => [
            'id'    => $client->id,
            'name'  => $client->name,
            'email' => $client->email,
            'phone' => $client->phone,
        ]], 201);
    }

    private function mcpClientResource(Client $c): array
    {
        return [
            'id' => $c->id, 'name' => $c->name, 'company_name' => $c->company_name,
            'first_name' => $c->first_name, 'last_name' => $c->last_name,
            'email' => $c->email, 'phone' => $c->phone, 'address' => $c->address,
            'city' => $c->city, 'country' => $c->country, 'tax_id' => $c->tax_id,
            'invoices_count' => $c->documents()->where('type', 'invoice')->count(),
            'services_count' => $c->subscriptions()->count(),
        ];
    }

    public function getClient(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');
        $data = $request->validate([
            'client_id' => 'nullable|uuid',
            'search'    => 'nullable|string|max:255',
        ]);
        if (empty($data['client_id']) && empty($data['search'])) {
            return response()->json(['message' => 'Provide client_id or search.'], 422);
        }

        $client = !empty($data['client_id'])
            ? Client::where('tenant_id', $tenantId)->find($data['client_id'])
            : Client::where('tenant_id', $tenantId)->where(function ($q) use ($data) {
                $needle = $data['search'];
                $q->where('name', 'like', "%{$needle}%")
                  ->orWhere('email', 'like', "%{$needle}%")
                  ->orWhere('phone', 'like', "%{$needle}%");
            })->first();

        abort_unless($client, 404, 'Client not found.');

        return response()->json(['data' => $this->mcpClientResource($client)]);
    }

    private const MCP_CLIENT_UPDATE_PREVIEW_TTL_MINUTES = 30;
    private const MCP_CLIENT_UPDATABLE_FIELDS = [
        'name', 'company_name', 'first_name', 'last_name', 'email', 'phone', 'address', 'city', 'country', 'tax_id',
    ];

    /**
     * Read-only: diffs the given fields against the client's current values (a field that is
     * null/absent/unchanged is simply skipped -- "every field is optional", not "clear it"),
     * and flags a uniqueness conflict as a WARNING here (update_client enforces it for real).
     */
    public function previewClientUpdate(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = $request->validate([
            'client_id'    => 'required|uuid',
            'name'         => 'nullable|string|max:255',
            'company_name' => 'nullable|string|max:255',
            'first_name'   => 'nullable|string|max:255',
            'last_name'    => 'nullable|string|max:255',
            'email'        => 'nullable|email|max:255',
            'phone'        => 'nullable|string|max:20',
            'address'      => 'nullable|string|max:1000',
            'city'         => 'nullable|string|max:255',
            'country'      => 'nullable|string|size:2',
            'tax_id'       => 'nullable|string|max:50',
        ]);

        $client = Client::where('tenant_id', $tenantId)->find($data['client_id']);
        abort_unless($client, 404, 'Client not found.');

        $warnings = [];
        $changes = [];
        $before = [];
        $after = [];

        foreach (self::MCP_CLIENT_UPDATABLE_FIELDS as $field) {
            if (!$request->filled($field)) {
                continue;
            }
            $new = $data[$field];
            $old = $client->{$field};
            if ((string) $old === (string) $new) {
                continue;
            }

            if ($field === 'email') {
                $conflict = Client::where('tenant_id', $tenantId)->where('id', '!=', $client->id)
                    ->where('email', $new)->first();
                if ($conflict) {
                    $warnings[] = "email {$new} is already used by {$conflict->name} -- update_client will refuse this.";
                }
                if ($old) {
                    $warnings[] = "Replacing an existing email ({$old}), not just adding one.";
                }
            }
            if ($field === 'phone') {
                $conflict = Client::where('tenant_id', $tenantId)->where('id', '!=', $client->id)
                    ->where('phone', $new)->first();
                if ($conflict) {
                    $warnings[] = "phone {$new} is already used by {$conflict->name} -- update_client will refuse this.";
                }
                if ($old) {
                    $warnings[] = "Replacing an existing phone ({$old}), not just adding one.";
                }
            }
            if (in_array($field, ['name', 'company_name', 'first_name', 'last_name'], true)) {
                $invoiceCount = $client->documents()->where('type', 'invoice')->count();
                if ($invoiceCount > 0) {
                    $warnings[] = "This client has {$invoiceCount} invoice(s) that will display the new {$field}.";
                }
            }

            $changes[$field] = $new;
            $before[$field] = $old;
            $after[$field] = $new;
        }

        if (empty($changes)) {
            return response()->json(['message' => 'No actual changes -- every given field already matches the client\'s current value.'], 422);
        }

        $previewId = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\Cache::put("client_update_preview:{$previewId}", [
            'tenant_id' => $tenantId,
            'client_id' => $client->id,
            'changes'   => $changes,
            'before'    => $before,
        ], now()->addMinutes(self::MCP_CLIENT_UPDATE_PREVIEW_TTL_MINUTES));

        Log::info('MCP preview_client_update', ['client_id' => $client->id, 'fields' => array_keys($changes)]);

        return response()->json(['data' => [
            'client_id' => $client->id,
            'before'    => $before,
            'after'     => $after,
            'preview_id' => $previewId,
            'warnings'  => array_values(array_unique($warnings)),
            'expires_in_minutes' => self::MCP_CLIENT_UPDATE_PREVIEW_TTL_MINUTES,
        ]]);
    }

    public function updateClient(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = $request->validate(['preview_id' => 'required|uuid']);
        $cacheKey = "client_update_preview:{$data['preview_id']}";
        $preview = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if (!$preview) {
            return response()->json(['message' => 'Preview not found or expired (30 min) -- call preview_client_update again.'], 422);
        }

        $client = Client::where('tenant_id', $tenantId)->find($preview['client_id']);
        abort_unless($client, 404, 'Client not found.');

        // Nothing is written if the client's current values have moved since preview.
        foreach ($preview['before'] as $field => $expectedOld) {
            if ((string) $client->{$field} !== (string) $expectedOld) {
                return response()->json(['message' => "This client's {$field} has changed since preview -- call preview_client_update again."], 422);
            }
        }

        if (!empty($preview['changes']['email'])) {
            $conflict = Client::where('tenant_id', $tenantId)->where('id', '!=', $client->id)
                ->where('email', $preview['changes']['email'])->exists();
            if ($conflict) {
                return response()->json(['message' => 'That email is already used by another client -- nothing was written.'], 422);
            }
        }
        if (!empty($preview['changes']['phone'])) {
            $conflict = Client::where('tenant_id', $tenantId)->where('id', '!=', $client->id)
                ->where('phone', $preview['changes']['phone'])->exists();
            if ($conflict) {
                return response()->json(['message' => 'That phone is already used by another client -- nothing was written.'], 422);
            }
        }

        // One-time use regardless of outcome past this point.
        \Illuminate\Support\Facades\Cache::forget($cacheKey);

        $auditLine = sprintf(
            '[MCP update %s] Changed %s by Claude (MCP).',
            now()->toDateTimeString(),
            collect($preview['changes'])->keys()->implode(', '),
        );
        $client->update($preview['changes'] + ['notes' => trim(($client->notes ? $client->notes . "\n" : '') . $auditLine)]);

        Log::info('mcp_internal.update_client', ['client_id' => $client->id, 'fields' => array_keys($preview['changes'])]);

        return response()->json(['data' => $this->mcpClientResource($client->fresh())]);
    }

    /**
     * Simple order: product + client only (no addons/coupon/domain
     * register-transfer/admin-discount) — reuses the real order pipeline so
     * invoice totals/numbering/notifications are identical to a staff-placed
     * WHMCS-style "Add New Order".
     */
    public function createOrder(Request $request)
    {
        $this->assertKey($request);

        $mcpUser = $this->actingUser();
        Auth::setUser($mcpUser);
        $request->setUserResolver(fn () => $mcpUser);

        $tenantId = $mcpUser->tenant_id;
        $mode     = $request->input('domain_mode', 'existing');
        $label    = strtolower(trim((string) $request->input('label', '')));

        // PortalOrderController::store() always adds TWO line items once
        // domain_mode is register/transfer and a DomainTld price resolves:
        // the product's own catalog price, AND the domain-registration
        // price. That is correct for a real hosting product bundled with a
        // domain (two genuinely different charges) — but for a standalone
        // domain-registration product (e.g. "Domain Registration .TZ" or
        // "...COM"), the product IS the domain, so its catalog price on top
        // of the domain-registration line double-charges the exact same
        // thing (confirmed: INV-2026-1098 billed 20,000 for the "Domain
        // Registration TZ" product line + 18,750 for the registration
        // itself, for one single .co.tz registration). It also has no
        // Name.com driver, so a Name.com-managed TLD (e.g. .com here) must
        // be handled separately regardless of product type.
        if (in_array($mode, ['register', 'transfer'], true) && $label !== '' && str_contains($label, '.')) {
            $tld     = strtolower(explode('.', $label, 2)[1]);
            $pricing = \App\Models\DomainTld::priceFor($tenantId, $tld);

            if ($pricing) {
                $product = \App\Models\ProductService::withoutGlobalScopes()
                    ->where('tenant_id', $tenantId)->where('is_active', true)->whereNull('deleted_at')
                    ->find($request->input('product_service_id'));

                if ($product && $product->provisioning_type === 'whm_cpanel') {
                    if ($pricing->registrar !== 'namecom') {
                        // Hosting bundled with a FRED-manageable domain: the
                        // normal two-line bundle (hosting price + domain
                        // price) is correct here — forward unchanged.
                        $response = app(PortalOrderController::class)->store($request);
                        $payload  = $response->getData(true);
                        if ($response->getStatusCode() < 300 && is_array($payload)) {
                            return $this->withInvoiceLinks($payload, $response->getStatusCode());
                        }

                        return $response;
                    }

                    // Bundled hosting + Name.com domain: place the hosting order
                    // without attempting to bundle/charge the domain (so
                    // free_domain never waives it, and it's never mis-registered
                    // via the FRED driver). The domain itself must be ordered
                    // separately against its own "Domain Registration .TLD" product.
                    $request->merge(['domain_mode' => 'existing']);
                    $response = app(PortalOrderController::class)->store($request);
                    $payload  = $response->getData(true);
                    if ($response->getStatusCode() < 300 && is_array($payload)) {
                        $payload['message'] = ($payload['message'] ?? '') .
                            " Note: .{$tld} is Name.com-managed here — NOT bundled or charged with this hosting order. Place a separate create_order against the \"Domain Registration .{$tld}\" product to register {$label}.";

                        return $this->withInvoiceLinks($payload, $response->getStatusCode());
                    }

                    return $response;
                }

                // Standalone domain-registration product (any registrar --
                // e.g. "Domain Registration .TZ" or "...COM") — handled
                // entirely here, mirroring DomainController::order() (Domain
                // + sent invoice with ONE registration-price line, no
                // subscription, no product-catalog-price line; real
                // registration deferred to invoice payment).
                return $this->createDomainOnlyOrder($request, $tenantId, $mcpUser, $pricing, $label, $tld);
            }
        }

        $response = app(PortalOrderController::class)->store($request);
        $payload  = $response->getData(true);
        if ($response->getStatusCode() < 300 && is_array($payload)) {
            return $this->withInvoiceLinks($payload, $response->getStatusCode());
        }

        return $response;
    }

    /**
     * Adds view_url/pdf_url to a create_order-shaped {data:{document_id,...}}
     * payload, when a document_id is present and resolves. Best-effort: if
     * anything about link minting fails, the order's own response is still
     * returned unchanged rather than masking a successful order as an error.
     */
    private function withInvoiceLinks(array $payload, int $status)
    {
        $documentId = $payload['data']['document_id'] ?? null;
        if ($documentId) {
            $doc = \App\Models\Document::withoutGlobalScopes()->find($documentId);
            if ($doc) {
                $payload['data'] = array_merge($payload['data'], $this->publicInvoiceLinks($doc));
            }
        }

        return response()->json($payload, $status);
    }

    /** @see \App\Services\InvoicePublicLinks -- shared with DocumentController::publicLinks() for the staff UI. */
    private function publicInvoiceLinks(\App\Models\Document $document): array
    {
        return \App\Services\InvoicePublicLinks::for($document);
    }

    /**
     * Standalone domain-registration order placed via create_order against
     * a domain-only product (e.g. "Domain Registration .TZ" or "...COM"),
     * for ANY registrar (FRED or Name.com). Mirrors DomainController::order()
     * exactly — Domain (pending) + invoice (sent) with a single
     * registration-price line, no ClientSubscription, no product-catalog
     * price line (the product IS the domain) — because
     * PortalOrderController::store() always adds both a product line and a
     * domain line, which double-charges for a domain-only product, and has
     * no Name.com driver at all. Real registration happens only once the
     * invoice is paid, via the existing registrar-aware branch in
     * DocumentObserver.
     */
    private function createDomainOnlyOrder(
        Request $request,
        string $tenantId,
        User $mcpUser,
        \App\Models\DomainTld $pricing,
        string $domain,
        string $tld
    ) {
        $data = $request->validate([
            'product_service_id' => ['required', 'uuid',
                Rule::exists('product_services', 'id')->where('tenant_id', $tenantId)->where('is_active', true)->whereNull('deleted_at')],
            'client_id'   => ['required', 'uuid', Rule::exists('clients', 'id')->where('tenant_id', $tenantId)],
            'years'       => 'nullable|integer|min:1|max:10',
            'domain_mode' => 'required|in:register,transfer',
            'auth_info'   => 'required_if:domain_mode,transfer|nullable|string|max:255',
        ]);

        $action     = $data['domain_mode'];
        $years      = (int) ($data['years'] ?? 1);
        $viaNameCom = $pricing->registrar === 'namecom';

        if (\App\Models\Domain::withoutGlobalScopes()->where('name', $domain)
            ->whereNotIn('status', ['cancelled', 'transferred_out'])->exists()) {
            return response()->json(['message' => "{$domain} already exists in our system."], 422);
        }
        if ($viaNameCom && $action !== 'register') {
            return response()->json(['message' => "Transfers of .{$tld} (Name.com) are not supported via create_order — use the Domains page."], 422);
        }
        if ($years < $pricing->years_min || $years > $pricing->years_max) {
            return response()->json(['message' => "Registration period must be between {$pricing->years_min} and {$pricing->years_max} years."], 422);
        }

        // Registration orders must be for available names (read-only EPP/Name.com
        // check) — skipped for unmanaged FRED TLDs: no registrar driver exists to
        // ask, staff confirms availability themselves before registering.
        if ($action === 'register' && (!$pricing->is_unmanaged || $viaNameCom)) {
            try {
                $check = app(\App\Services\Registrar\DomainRegistrarManager::class)->checkFor($tenantId, $domain, $pricing);
                if (!$check['available']) {
                    return response()->json(['message' => "{$domain} is not available: " . ($check['reason'] ?? 'taken')], 422);
                }
            } catch (\App\Exceptions\RegistrarApiException $e) {
                return response()->json(['message' => 'Registry check failed: ' . $e->getMessage()], 422);
            }
        }

        $unitPrice = (float) ($action === 'register' ? $pricing->register_price : $pricing->transfer_price);
        $total     = round($unitPrice * $years, 2);

        [$domainModel, $document] = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $domain, $tenantId, $total, $unitPrice, $pricing, $years, $action, $viaNameCom, $mcpUser) {
            $document = \App\Models\Document::withoutGlobalScopes()->create([
                'tenant_id'       => $tenantId,
                'client_id'       => $data['client_id'],
                'type'            => 'invoice',
                'document_number' => app(\App\Services\DocumentNumberService::class)->generate('invoice', $tenantId),
                'date'            => now()->toDateString(),
                'due_date'        => now()->addDays(7)->toDateString(),
                'subtotal'        => $total,
                'discount_amount' => 0,
                'tax_amount'      => 0,
                'total'           => $total,
                'status'          => 'sent',
                'notes'           => 'Domain ' . $action . ": {$domain} ({$years} year(s)) — via MCP",
                'created_by'      => $mcpUser->id,
            ]);

            $document->items()->create([
                'item_type'   => 'service',
                'description' => ucfirst($action) . " domain {$domain} — {$years} year(s)",
                'quantity'    => $years,
                'price'       => $unitPrice,
                'tax_percent' => 0,
                'tax_amount'  => 0,
                'total'       => $total,
            ]);

            $domainModel = \App\Models\Domain::reviveOrCreate([
                'tenant_id'            => $tenantId,
                'client_id'            => $data['client_id'],
                'registrar_account_id' => $viaNameCom ? null : app(\App\Services\Registrar\DomainRegistrarManager::class)->accountFor($tenantId)->id,
                'name'                 => $domain,
                'status'               => 'pending',
                'auto_renew'           => false,
                'epp_auth_info'        => $data['auth_info'] ?? null,
                'meta'                 => [
                    'pending_action'    => $action,
                    'pending_years'     => $years,
                    'order_document_id' => $document->id,
                    'unmanaged'         => $pricing->is_unmanaged,
                ] + ($viaNameCom ? ['registrar' => 'namecom', 'namecom_years' => $years] : []),
            ]);

            return [$domainModel, $document];
        });

        try {
            $document->loadMissing('client');
            if ($document->client && ($document->client->phone || $document->client->email)) {
                $document->client->notifyNow(new \App\Notifications\InvoiceSentNotification($document));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        Log::info('MCP create_order (domain-only)', [
            'domain' => $domain, 'tld' => $tld, 'registrar' => $pricing->registrar, 'action' => $action, 'years' => $years,
            'document_id' => $document->id, 'document_number' => $document->document_number,
        ]);

        $message = $viaNameCom
            ? "Order created — invoice {$document->document_number}. Once paid, {$domain} enters the Name.com registration queue on the Domains page."
            : ($pricing->is_unmanaged
                ? "Order created — invoice {$document->document_number}. No registrar integration for .{$tld}: once paid, {$action} it yourself at your registrar, then mark it registered on the Domains page."
                : "Order created — invoice {$document->document_number}. The domain will be {$action}ed at the registry once the invoice is paid.");

        return $this->withInvoiceLinks([
            'data' => [
                'domain_id'       => $domainModel->id,
                'document_id'     => $document->id,
                'document_number' => $document->document_number,
                'total'           => (float) $document->total,
            ],
            'message' => $message,
        ], 201);
    }

    /**
     * WhatsApp Contacts (leads/CRM): every action below forwards straight
     * into the real WhatsappContactController/WhatsappFollowupController
     * methods — ownership rules (authorizeAccess, view_all), phone-dedup
     * checks and convert-to-client logic stay exactly as staff experience
     * them, just attributed to the one fixed acting user above.
     */
    public function listContacts(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->index($request);
    }

    public function contactStats(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->stats();
    }

    public function storeContact(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->store($request);
    }

    public function updateContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->update($request, WhatsappContact::findOrFail($id));
    }

    public function destroyContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->destroy(WhatsappContact::findOrFail($id));
    }

    public function convertContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->convertToClient($request, WhatsappContact::findOrFail($id));
    }

    public function claimContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->claim(WhatsappContact::findOrFail($id));
    }

    public function unclaimContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->unclaim(WhatsappContact::findOrFail($id));
    }

    public function claimBulkContacts(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->claimBulk($request);
    }

    public function assignContact(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappContactController::class)->assign($request, WhatsappContact::findOrFail($id));
    }

    public function listFollowups(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappFollowupController::class)->index(WhatsappContact::findOrFail($id));
    }

    public function storeFollowup(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappFollowupController::class)->store($request, WhatsappContact::findOrFail($id));
    }

    public function destroyFollowup(Request $request, string $id, string $followupId)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappFollowupController::class)->destroy(
            WhatsappContact::findOrFail($id),
            WhatsappFollowup::findOrFail($followupId)
        );
    }

    /** WhatsApp message history for one contact (by id or phone) -- "nani anatusubiri" support. */
    public function listMessages(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $data = $request->validate([
            'contact_id' => 'nullable|uuid',
            'phone'      => 'nullable|string',
            'limit'      => 'nullable|integer|min:1|max:500',
        ]);

        $query = \App\Models\WhatsappMessage::with('contact:id,name,phone');
        if (!empty($data['contact_id'])) {
            $query->where('whatsapp_contact_id', $data['contact_id']);
        } elseif (!empty($data['phone'])) {
            $digits = preg_replace('/\D+/', '', $data['phone']);
            $query->where('contact_phone', 'like', '%' . substr($digits, -9));
        } else {
            return response()->json(['message' => 'Provide contact_id or phone.'], 422);
        }

        return response()->json(
            $query->orderByDesc('wa_timestamp')->limit($data['limit'] ?? 100)->get()
        );
    }

    /**
     * Sends a real free-text WhatsApp message from +255 689 011 111 via the Cloud API.
     * Only works inside WhatsApp's 24-hour customer-service window (Meta rejects free-text
     * outside it -- a template would be needed, not supported here). Stores the sent message as
     * source=api so it shows in the thread/Messages tab like any other message. Never marks
     * anything paid or financial -- this is messaging only.
     */
    public function sendWhatsappMessage(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $data = $request->validate([
            'contact_id' => 'nullable|uuid',
            'phone'      => 'nullable|string',
            'text'       => 'required|string|max:4096',
        ]);

        if (empty($data['contact_id']) && empty($data['phone'])) {
            return response()->json(['message' => 'Provide contact_id or phone.'], 422);
        }

        $account = \App\Models\WhatsappAccount::where('phone_number_id', '1547708075328655')->first();
        if (!$account) {
            return response()->json(['message' => 'WhatsApp account not configured.'], 422);
        }

        if (!empty($data['contact_id'])) {
            $contact = \App\Models\WhatsappContact::findOrFail($data['contact_id']);
            $phone = preg_replace('/\D+/', '', $contact->phone);
        } else {
            $phone = preg_replace('/\D+/', '', $data['phone']);
            $linker = app(\App\Services\Whatsapp\WhatsappMessageLinker::class);
            $contact = $linker->findOrCreateContact($account, $phone, null, null);
        }

        $ver = config('services.meta_whatsapp.graph_version');
        $resp = \Illuminate\Support\Facades\Http::withToken($account->access_token)
            ->post("https://graph.facebook.com/{$ver}/{$account->phone_number_id}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type'    => 'individual',
                'to'                => $phone,
                'type'              => 'text',
                'text'              => ['body' => $data['text']],
            ]);

        if (!$resp->successful()) {
            $err = $resp->json('error.message') ?? 'Failed to send message.';
            \Illuminate\Support\Facades\Log::warning('mcp_internal.send_whatsapp_message failed', [
                'phone' => $phone, 'error' => $err, 'meta' => $resp->json('error'),
            ]);
            return response()->json(['message' => $err], 422);
        }

        $waMessageId = $resp->json('messages.0.id');

        \App\Models\WhatsappMessage::create([
            'account_id'          => $account->id,
            'wa_message_id'       => $waMessageId,
            'contact_phone'       => $phone,
            'whatsapp_contact_id' => $contact->id,
            'direction'           => 'out',
            'source'              => 'api',
            'msg_type'            => 'text',
            'body'                => $data['text'],
            'is_history'          => false,
            'wa_timestamp'        => now(),
        ]);

        \Illuminate\Support\Facades\Log::info('mcp_internal.send_whatsapp_message', ['phone' => $phone, 'contact_id' => $contact->id]);

        return response()->json([
            'wa_message_id' => $waMessageId,
            'contact_id'    => $contact->id,
            'phone'         => $phone,
            'status'        => 'sent',
        ]);
    }

    private const WA_TEMPLATE_RECIPIENT_LIMIT = 100;
    private const WA_TEMPLATE_PREVIEW_TTL_MINUTES = 30;

    private function whatsappAccountOrFail(): \App\Models\WhatsappAccount
    {
        $account = \App\Models\WhatsappAccount::where('phone_number_id', '1547708075328655')->first();
        if (!$account) {
            abort(422, 'WhatsApp account not configured.');
        }

        return $account;
    }

    /** One template's components reduced to header/body text + its {{n}} variable count. */
    private function summarizeWhatsappTemplate(array $tpl): array
    {
        $header = null;
        $body = null;
        $bodyExample = null;
        foreach ($tpl['components'] ?? [] as $c) {
            if (($c['type'] ?? null) === 'HEADER' && ($c['format'] ?? null) === 'TEXT') {
                $header = $c['text'] ?? null;
            }
            if (($c['type'] ?? null) === 'BODY') {
                $body = $c['text'] ?? null;
                $bodyExample = $c['example']['body_text'][0] ?? null;
            }
        }
        preg_match_all('/\{\{(\d+)\}\}/', (string) $body, $m);
        $variableCount = $m[1] ? max(array_map('intval', $m[1])) : 0;

        return [
            'name' => $tpl['name'] ?? null,
            'language' => $tpl['language'] ?? null,
            'category' => $tpl['category'] ?? null,
            'status' => $tpl['status'] ?? null,
            'header' => $header,
            'body' => $body,
            'variable_count' => $variableCount,
            'example_values' => $bodyExample,
        ];
    }

    /**
     * Lists Meta-approved WhatsApp templates for our +255 689 011 111 WABA, so Claude can see
     * what each one says (and how many {{n}} variables it needs) before proposing it.
     */
    public function listWhatsappTemplates(Request $request)
    {
        $this->assertKey($request);
        $data = $request->validate(['status' => 'nullable|string|in:APPROVED,PENDING,REJECTED']);

        $account = $this->whatsappAccountOrFail();
        $ver = config('services.meta_whatsapp.graph_version');
        $resp = \Illuminate\Support\Facades\Http::withToken($account->access_token)
            ->get("https://graph.facebook.com/{$ver}/{$account->waba_id}/message_templates", [
                'fields' => 'name,language,category,status,components',
                'limit' => 100,
            ]);

        if (!$resp->successful()) {
            return response()->json(['message' => $resp->json('error.message') ?? 'Could not reach Meta.'], 422);
        }

        $templates = collect($resp->json('data') ?? [])
            ->when(!empty($data['status']), fn ($c) => $c->where('status', $data['status']))
            ->map(fn ($t) => $this->summarizeWhatsappTemplate($t))
            ->values();

        return response()->json(['data' => $templates]);
    }

    /** Resolve a preview recipient to an existing contact (by id or phone) WITHOUT creating one -- preview is read-only. */
    private function findWhatsappContactReadOnly(string $tenantId, ?string $contactId, ?string $phoneDigits): ?WhatsappContact
    {
        if ($contactId) {
            return WhatsappContact::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($contactId);
        }
        $last9 = \App\Support\PhoneNumber::last9($phoneDigits);

        return WhatsappContact::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->get(['id', 'phone', 'name', 'client_id', 'followup_opt_out_at'])
            ->first(fn ($c) => \App\Support\PhoneNumber::last9($c->phone) === $last9);
    }

    /** True if this contact received ANY template (this one or another) in the last 24h. */
    private function whatsappMessagedTemplateRecently(string $contactId): bool
    {
        return \App\Models\WhatsappMessage::where('whatsapp_contact_id', $contactId)
            ->where('direction', 'out')
            ->where('msg_type', 'template')
            ->where('wa_timestamp', '>=', now()->subHours(24))
            ->exists();
    }

    /**
     * Read-only: renders exactly what each recipient would see, flags anyone who should not
     * receive it right now, and stashes the resolved recipient list under a preview_id (30 min)
     * for send_whatsapp_template to replay. Never calls Meta's send endpoint.
     */
    public function previewWhatsappTemplate(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = $request->validate([
            'template_name' => 'required|string|max:255',
            'language' => 'required|string|max:10',
            'contact_ids' => 'nullable|array',
            'contact_ids.*' => 'uuid',
            'phones' => 'nullable|array',
            'phones.*' => 'string',
            'variables' => 'nullable|array',
            'variables.*' => 'string',
        ]);

        $contactIds = $data['contact_ids'] ?? [];
        $phones = $data['phones'] ?? [];
        if (empty($contactIds) && empty($phones)) {
            return response()->json(['message' => 'Provide contact_ids or phones.'], 422);
        }
        if (count($contactIds) + count($phones) > self::WA_TEMPLATE_RECIPIENT_LIMIT) {
            return response()->json(['message' => 'At most ' . self::WA_TEMPLATE_RECIPIENT_LIMIT . ' recipients per call.'], 422);
        }

        $account = $this->whatsappAccountOrFail();
        $ver = config('services.meta_whatsapp.graph_version');
        $tplResp = \Illuminate\Support\Facades\Http::withToken($account->access_token)
            ->get("https://graph.facebook.com/{$ver}/{$account->waba_id}/message_templates", [
                'name' => $data['template_name'],
                'fields' => 'name,language,category,status,components',
            ]);
        $tpl = collect($tplResp->json('data') ?? [])->first(fn ($t) => ($t['language'] ?? null) === $data['language']);
        if (!$tpl) {
            return response()->json(['message' => "Template \"{$data['template_name']}\" ({$data['language']}) not found on this WABA."], 422);
        }
        if (($tpl['status'] ?? null) !== 'APPROVED') {
            return response()->json(['message' => "Template is {$tpl['status']}, not APPROVED -- cannot be sent."], 422);
        }
        $summary = $this->summarizeWhatsappTemplate($tpl);
        $variables = $data['variables'] ?? [];

        $recipients = [];
        foreach ($contactIds as $contactId) {
            $contact = $this->findWhatsappContactReadOnly($tenantId, $contactId, null);
            if (!$contact) {
                $recipients[] = ['contact_id' => $contactId, 'phone' => null, 'name' => null, 'error' => 'Contact not found'];
                continue;
            }
            $recipients[] = $this->renderWhatsappTemplateRecipient($contact, null, $variables, $summary);
        }
        foreach ($phones as $rawPhone) {
            $phoneDigits = preg_replace('/\D+/', '', $rawPhone);
            $contact = $this->findWhatsappContactReadOnly($tenantId, null, $phoneDigits);
            $recipients[] = $this->renderWhatsappTemplateRecipient($contact, $phoneDigits, $variables, $summary);
        }

        $previewId = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\Cache::put("wa_template_preview:{$previewId}", [
            'tenant_id' => $tenantId,
            'template_name' => $data['template_name'],
            'language' => $data['language'],
            'variables' => $variables,
            'recipients' => $recipients,
        ], now()->addMinutes(self::WA_TEMPLATE_PREVIEW_TTL_MINUTES));

        return response()->json([
            'preview_id' => $previewId,
            'template_name' => $data['template_name'],
            'language' => $data['language'],
            'body' => $summary['body'],
            'recipients' => $recipients,
            'total' => count($recipients),
            'expires_in_minutes' => self::WA_TEMPLATE_PREVIEW_TTL_MINUTES,
        ]);
    }

    private function renderWhatsappTemplateRecipient(?WhatsappContact $contact, ?string $phoneDigits, array $variables, array $summary): array
    {
        $name = $contact?->name ?: 'Mteja';
        $resolvedParams = array_map(fn ($v) => $v === '{jina}' ? $name : $v, $variables);

        $text = $summary['body'] ?? '';
        foreach ($resolvedParams as $i => $v) {
            $text = str_replace('{{' . ($i + 1) . '}}', $v, $text);
        }

        $warnings = [];
        if ($contact) {
            if ($contact->followup_opt_out_at) {
                $warnings[] = 'opted_out';
            }
            if ($this->whatsappMessagedTemplateRecently($contact->id)) {
                $warnings[] = 'messaged_recently';
            }
            if ($contact->client_id && $summary['category'] === 'MARKETING') {
                $warnings[] = 'paying_client_marketing';
            }
        }

        return [
            'contact_id' => $contact?->id,
            'phone' => $contact->phone ?? $phoneDigits,
            'name' => $contact?->name,
            'text' => $text,
            'resolved_params' => $resolvedParams,
            'warnings' => $warnings,
        ];
    }

    /**
     * Actually sends the template to every non-skipped recipient of a preview, one request per
     * second, at most once per preview_id (the cached preview is deleted after use).
     */
    public function sendWhatsappTemplate(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $data = $request->validate([
            'preview_id' => 'required|uuid',
            'expected_count' => 'required|integer|min:1',
        ]);

        $cacheKey = "wa_template_preview:{$data['preview_id']}";
        $preview = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if (!$preview) {
            return response()->json(['message' => 'Preview not found or expired (30 min) -- call preview_whatsapp_template again.'], 422);
        }
        if (count($preview['recipients']) !== $data['expected_count']) {
            return response()->json(['message' => 'expected_count does not match the preview -- call preview_whatsapp_template again before sending.'], 422);
        }
        \Illuminate\Support\Facades\Cache::forget($cacheKey);

        $account = $this->whatsappAccountOrFail();
        $linker = app(\App\Services\Whatsapp\WhatsappMessageLinker::class);
        $cloud = app(\App\Services\Whatsapp\WhatsappCloudSender::class);

        $sent = [];
        $failed = [];
        $skipped = [];
        $first = true;

        foreach ($preview['recipients'] as $r) {
            if (!empty($r['error']) || empty($r['phone'])) {
                $skipped[] = ['contact_id' => $r['contact_id'] ?? null, 'phone' => $r['phone'] ?? null, 'reason' => $r['error'] ?? 'no phone'];
                continue;
            }

            $contact = $r['contact_id']
                ? WhatsappContact::withoutGlobalScopes()->where('tenant_id', $preview['tenant_id'])->find($r['contact_id'])
                : $this->findWhatsappContactReadOnly($preview['tenant_id'], null, $r['phone']);

            if ($contact?->followup_opt_out_at) {
                $skipped[] = ['contact_id' => $contact->id, 'phone' => $r['phone'], 'reason' => 'opted_out'];
                continue;
            }
            if ($contact && $this->whatsappMessagedTemplateRecently($contact->id)) {
                $skipped[] = ['contact_id' => $contact->id, 'phone' => $r['phone'], 'reason' => 'messaged_recently'];
                continue;
            }

            if (!$contact) {
                $contact = $linker->findOrCreateContact($account, $r['phone'], null, null);
            }

            if (!$first) {
                sleep(1);
            }
            $first = false;

            $result = $cloud->sendTemplate($account, $r['phone'], $preview['template_name'], $preview['language'], $r['resolved_params']);

            if ($result['ok']) {
                \App\Models\WhatsappMessage::create([
                    'tenant_id' => $preview['tenant_id'],
                    'account_id' => $account->id,
                    'wa_message_id' => $result['wa_message_id'],
                    'contact_phone' => $r['phone'],
                    'whatsapp_contact_id' => $contact->id,
                    'direction' => 'out',
                    'source' => 'api',
                    'msg_type' => 'template',
                    'body' => $preview['template_name'],
                    'is_history' => false,
                    'wa_timestamp' => now(),
                ]);
                $sent[] = ['contact_id' => $contact->id, 'phone' => $r['phone'], 'wa_message_id' => $result['wa_message_id']];
            } else {
                $failed[] = ['contact_id' => $contact->id, 'phone' => $r['phone'], 'error' => $result['error']];
            }
        }

        Log::info('mcp_internal.send_whatsapp_template', [
            'template' => $preview['template_name'], 'language' => $preview['language'],
            'sent' => count($sent), 'failed' => count($failed), 'skipped' => count($skipped),
            'preview_id' => $data['preview_id'],
        ]);

        return response()->json(['sent' => $sent, 'failed' => $failed, 'skipped' => $skipped]);
    }

    /**
     * One-time manual import of a customer's old WhatsApp Web chat, for numbers where
     * Meta's smb_app_data history sync isn't available (not onboarded via Embedded
     * Signup). Writes only to our own whatsapp_messages table as is_history=1,
     * source=manual_web — never sends a WhatsApp message, never touches webhook-sourced
     * rows. wa_message_id is a deterministic hash so re-running the same import is a
     * no-op (dedup), not a duplicate.
     */
    public function importWhatsappHistory(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $data = $request->validate([
            'phone'                => 'required|string',
            'contact_name'         => 'nullable|string',
            'messages'             => 'required|array|min:1|max:200',
            'messages.*.direction' => ['required', Rule::in(['in', 'out'])],
            'messages.*.sent_at'   => 'required|date',
            'messages.*.text'      => 'required|string',
            'messages.*.kind'      => ['nullable', Rule::in(['text', 'image', 'document', 'audio', 'video', 'other'])],
        ]);

        foreach ($data['messages'] as $i => $m) {
            if (\Carbon\Carbon::parse($m['sent_at'])->isFuture()) {
                return response()->json(['message' => "messages.$i.sent_at is in the future."], 422);
            }
        }

        $account = \App\Models\WhatsappAccount::where('phone_number_id', '1547708075328655')->first();
        if (!$account) {
            return response()->json(['message' => 'WhatsApp account not configured.'], 422);
        }

        $phone = preg_replace('/\D+/', '', $data['phone']);
        $last9 = \App\Support\PhoneNumber::last9($phone);
        $contactBefore = \App\Models\WhatsappContact::query()
            ->get(['id', 'phone'])
            ->first(fn ($c) => \App\Support\PhoneNumber::last9($c->phone) === $last9);

        $linker = app(\App\Services\Whatsapp\WhatsappMessageLinker::class);
        $contact = $linker->findOrCreateContact($account, $phone, $data['contact_name'] ?? null, null);

        $inserted = 0;
        $skipped = 0;
        foreach ($data['messages'] as $m) {
            $waMessageId = 'hist_' . sha1($phone . '|' . $m['direction'] . '|' . $m['sent_at'] . '|' . $m['text']);
            if (\App\Models\WhatsappMessage::where('wa_message_id', $waMessageId)->exists()) {
                $skipped++;
                continue;
            }
            \App\Models\WhatsappMessage::create([
                'account_id'          => $account->id,
                'wa_message_id'       => $waMessageId,
                'contact_phone'       => $phone,
                'whatsapp_contact_id' => $contact->id,
                'direction'           => $m['direction'],
                'source'              => 'manual_web',
                'msg_type'            => $m['kind'] ?? 'text',
                'body'                => mb_substr($m['text'], 0, 4096),
                'is_history'          => true,
                'wa_timestamp'        => $m['sent_at'],
            ]);
            $inserted++;
        }

        \Illuminate\Support\Facades\Log::info('mcp_internal.import_whatsapp_history', [
            'phone' => $phone,
            'count' => count($data['messages']),
            'inserted' => $inserted,
            'skipped_duplicates' => $skipped,
        ]);

        return response()->json([
            'inserted'           => $inserted,
            'skipped_duplicates' => $skipped,
            'contact_id'         => $contact->id,
            'created_contact'    => !$contactBefore,
        ]);
    }

    /** Read-only: how much manual history has been imported, overall or for one phone. */
    public function whatsappHistoryStatus(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $phone = $request->query('phone');
        $base = \App\Models\WhatsappMessage::where('source', 'manual_web')->where('is_history', true);

        if ($phone) {
            $digits = preg_replace('/\D+/', '', (string) $phone);
            $row = (clone $base)->where('contact_phone', $digits)
                ->selectRaw('count(*) as count, min(wa_timestamp) as oldest, max(wa_timestamp) as newest')
                ->first();
            return response()->json([
                'phone'  => $digits,
                'count'  => (int) $row->count,
                'oldest' => $row->oldest,
                'newest' => $row->newest,
            ]);
        }

        $rows = $base->selectRaw('contact_phone, count(*) as count, min(wa_timestamp) as oldest, max(wa_timestamp) as newest')
            ->groupBy('contact_phone')
            ->orderByDesc('count')
            ->get();

        return response()->json(['by_phone' => $rows]);
    }

    /**
     * Due/overdue call touches from the follow-up cadence -- a "call queue" meant to be pushed
     * into an external calendar (Google Calendar etc.) so a scheduled call is never silently
     * skipped. A touch keeps appearing here every day it stays pending; it only drops off once
     * a real call is logged via add_whatsapp_followup (which closes the oldest pending call
     * touch) or the lead's cadence otherwise stops (converted/opted out/not interested).
     */
    public function listWhatsappCallQueue(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $touches = \App\Models\WhatsappFollowupTouch::where('channel', 'call')
            ->where('status', 'pending')
            ->where('scheduled_for', '<=', now()->toDateString())
            ->with('contact:id,name,phone,label')
            ->orderBy('scheduled_for')
            ->get();

        $queue = $touches->filter(fn ($t) => $t->contact)->map(fn ($t) => [
            'touch_id'      => $t->id,
            'contact_id'    => $t->contact->id,
            'name'          => $t->contact->name,
            'phone'         => $t->contact->phone,
            'label'         => $t->contact->label,
            'day_mark'      => $t->day_mark,
            'scheduled_for' => $t->scheduled_for->toDateString(),
            // scheduled_for is always <= today here, so this is always >= 0 (0 = due today).
            'days_overdue'  => (int) now()->startOfDay()->diffInDays($t->scheduled_for),
        ])->values();

        return response()->json(['queue' => $queue]);
    }

    /** Full follow-up cadence (all 6 touches + any long-term drip ones) for one lead. */
    public function listFollowupTouches(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $contact = \App\Models\WhatsappContact::findOrFail($id);
        $touches = $contact->followupTouches()->orderBy('day_mark')
            ->get(['id', 'channel', 'day_mark', 'scheduled_for', 'status', 'completed_at', 'notes']);

        return response()->json([
            'contact_id'     => $contact->id,
            'cadence_active' => $contact->followupCadenceActive(),
            'opted_out_at'   => $contact->followup_opt_out_at,
            'touches'        => $touches,
        ]);
    }

    /** Overall follow-up cadence health, for monitoring pace/cost rather than any one lead. */
    public function followupCadenceStats(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $base = \App\Models\WhatsappFollowupTouch::query();

        return response()->json([
            'active_leads_in_cadence' => (clone $base)->where('status', 'pending')->distinct('whatsapp_contact_id')->count('whatsapp_contact_id'),
            'sent_today'              => (clone $base)->whereIn('status', ['sent', 'done'])->whereDate('completed_at', now()->toDateString())->count(),
            'sent_this_week'         => (clone $base)->whereIn('status', ['sent', 'done'])->where('completed_at', '>=', now()->subDays(7))->count(),
            // Cast to object: an empty PHP array always encodes as JSON [] -- a record-typed
            // consumer (the MCP tool's output schema) needs {} even when there's nothing yet.
            'sent_by_channel'        => (object) (clone $base)->whereIn('status', ['sent', 'done'])->selectRaw('channel, count(*) as c')->groupBy('channel')->pluck('c', 'channel')->toArray(),
            'calls_due_now'          => (clone $base)->where('channel', 'call')->where('status', 'pending')->where('scheduled_for', '<=', now()->toDateString())->count(),
            'opted_out_leads'        => \App\Models\WhatsappContact::whereNotNull('followup_opt_out_at')->count(),
        ]);
    }

    /** Stop the automated cadence for one lead -- cancels any still-pending touches. */
    public function optOutWhatsappFollowup(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        $contact = \App\Models\WhatsappContact::findOrFail($id);
        $contact->update(['followup_opt_out_at' => now()]);
        $contact->followupTouches()->where('status', 'pending')->update(['status' => 'cancelled']);

        return response()->json(['contact_id' => $contact->id, 'opted_out_at' => $contact->followup_opt_out_at]);
    }

    /**
     * Pesapal payment link for one of our own invoices, so Claude can text the customer a
     * "pay here" link instead of just the invoice number. Forwards to the real public checkout
     * endpoint (no auth — the same one a customer's own browser hits), deliberately NOT
     * impersonated: that endpoint treats a logged-in portal user differently (callback URL), and
     * the payer here is the customer, not staff. This never marks anything paid — Pesapal's own
     * webhook does that once money actually moves.
     */
    public function getPaymentLink(Request $request, string $documentId)
    {
        $this->assertKey($request);

        $tenantId = config('services.mcp_internal.tenant_id');
        $doc = \App\Models\Document::withoutGlobalScopes()->find($documentId);
        if (!$doc || $doc->tenant_id !== $tenantId) {
            abort(404, 'Invoice not found.');
        }

        return app(InvoicePaymentController::class)->checkout($request, $documentId);
    }

    /**
     * view_url + pdf_url for an existing invoice (get_invoice_link), by
     * invoice_id or document_number — same resolution as recordPayment.
     */
    public function getInvoiceLinks(Request $request)
    {
        $this->assertKey($request);
        $mcpUser  = $this->actingUser();
        $tenantId = $mcpUser->tenant_id;

        $doc = $this->findInvoiceForPayment($request, $tenantId);
        abort_unless($doc, 404, 'Invoice not found.');

        return response()->json(['data' => $this->publicInvoiceLinks($doc) + [
            'document_id'     => $doc->id,
            'document_number' => $doc->document_number,
        ]]);
    }

    /** WhatsApp Campaigns ("Ad Campaigns" tab) — same forward-to-real-controller pattern. */
    public function listCampaigns(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappCampaignController::class)->index();
    }

    public function storeCampaign(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappCampaignController::class)->store($request);
    }

    public function updateCampaign(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappCampaignController::class)->update($request, WhatsappCampaign::findOrFail($id));
    }

    public function destroyCampaign(Request $request, string $id)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        return app(WhatsappCampaignController::class)->destroy(WhatsappCampaign::findOrFail($id));
    }

    /**
     * Hosting upgrade/downgrade quote + apply — same math as the portal's own
     * Upgrade/Downgrade screen (PortalHostingController::upgradeOptions/upgrade), because
     * both call the exact same App\Services\Hosting\PlanChangeService methods for the
     * charge/credit. That service has no auth() dependency for the methods used here, so
     * this never needs to impersonate a user the way the other MCP endpoints above do.
     *
     * Downgrades are refused in v1: the admin path applies a downgrade immediately with a
     * live WHM package switch (PlanChangeService::apply(), no invoice, no payment gate) —
     * this endpoint must never trigger that unattended, so staff use the admin panel for those.
     */
    private function findHostingSubscriptions(Request $request, string $tenantId)
    {
        $query = \App\Models\ClientSubscription::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereHas('productService', fn ($q) => $q->withoutGlobalScopes()->where('provisioning_type', 'whm_cpanel'))
            ->with(['productService', 'client']);

        if ($request->filled('service_id')) {
            return $query->where('id', $request->service_id)->get();
        }

        abort_unless($request->filled('label'), 422, 'Provide either service_id or label.');

        return $query->where('label', $request->label)
            ->whereIn('status', ['active', 'suspended'])
            ->get();
    }

    private function ambiguousServicesResponse($matches)
    {
        return response()->json([
            'message'  => 'More than one active hosting service matched that domain — pass service_id.',
            'services' => $matches->map(fn ($s) => [
                'service_id' => $s->id,
                'product'    => $s->productService?->name,
                'status'     => $s->status,
                'expires_at' => $s->expire_date?->toDateString(),
            ])->values(),
        ], 422);
    }

    private function tryPaymentLink(Request $request, string $documentId): ?string
    {
        try {
            $res = app(InvoicePaymentController::class)->checkout($request, $documentId);
            return $res->getData(true)['redirect_url'] ?? null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function previewUpgrade(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $request->validate(['new_product_service_id' => 'required|uuid']);

        $matches = $this->findHostingSubscriptions($request, $tenantId);
        if ($matches->count() > 1) {
            return $this->ambiguousServicesResponse($matches);
        }
        $sub = $matches->first();
        abort_unless($sub, 404, 'Hosting service not found.');
        abort_unless($sub->productService, 422, 'Current product data missing.');

        $new = \App\Models\ProductService::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)->where('is_active', true)
            ->where('provisioning_type', 'whm_cpanel')
            ->find($request->new_product_service_id);
        abort_unless($new, 404, 'Target product not found, inactive, or not a hosting product.');

        $svc = app(\App\Services\Hosting\PlanChangeService::class);
        $direction = $svc->direction($sub, $new);
        $charge = $direction === 'upgrade' ? $svc->proratedCharge($sub, $new) : 0.0;
        $credit = $direction === 'downgrade' ? $svc->proratedCredit($sub, $new) : 0.0;

        $cycleDays = ['monthly' => 30, 'quarterly' => 91, 'half_yearly' => 182, 'yearly' => 365][$sub->productService->billing_cycle ?? 'yearly'] ?? 365;
        $daysRemaining = $sub->expire_date ? max(0, (int) now()->startOfDay()->diffInDays($sub->expire_date, false)) : $cycleDays;

        $warnings = [];
        if (!in_array($sub->status, ['active', 'suspended'], true)) {
            $warnings[] = "Service status is '{$sub->status}', not active.";
        }
        if ($new->category !== $sub->productService->category) {
            $warnings[] = "Target product is in a different category ({$new->category}) than the current plan ({$sub->productService->category}).";
        }
        $pendingDocId = $sub->metadata['pending_plan_change']['document_id'] ?? null;
        if ($pendingDocId) {
            $pendingDoc = \App\Models\Document::withoutGlobalScopes()->find($pendingDocId);
            if ($pendingDoc && !in_array($pendingDoc->status, ['paid', 'cancelled'], true)) {
                $warnings[] = "There is already an upgrade invoice {$pendingDoc->document_number} pending payment for this service.";
            }
        }
        $siblings = \App\Models\ClientSubscription::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)->where('client_id', $sub->client_id)
            ->where('label', $sub->label)->where('id', '!=', $sub->id)
            ->whereIn('status', ['active', 'suspended'])
            ->with('productService')->get();
        foreach ($siblings as $sib) {
            $warnings[] = "{$sub->label} has another active service: {$sib->productService?->name} (expires {$sib->expire_date?->toDateString()}).";
        }

        Log::info('MCP preview_upgrade', [
            'service_id' => $sub->id, 'from' => $sub->productService->name, 'to' => $new->name,
            'direction' => $direction, 'amount_due' => $charge,
        ]);

        return response()->json(['data' => [
            'service_id'              => $sub->id,
            'client_id'               => $sub->client_id,
            'client_name'             => $sub->client?->name,
            'label'                   => $sub->label,
            'current_product'         => $sub->productService->name,
            'current_price_per_year'  => (float) $sub->productService->price,
            'current_period_start'    => $sub->expire_date ? $sub->expire_date->copy()->subDays($cycleDays)->toDateString() : null,
            'current_period_end'      => $sub->expire_date?->toDateString(),
            'new_product'             => $new->name,
            'new_price_per_year'      => (float) $new->price,
            'days_remaining'          => $daysRemaining,
            'amount_due'              => $charge,
            'credit'                  => $credit,
            'next_renewal_amount'     => (float) $new->price,
            'type'                    => $direction,
            'warnings'                => $warnings,
        ]]);
    }

    public function upgradeService(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $request->validate([
            'new_product_service_id' => 'required|uuid',
            'expected_amount'        => 'required|numeric|min:0',
        ]);

        $matches = $this->findHostingSubscriptions($request, $tenantId);
        if ($matches->count() > 1) {
            return $this->ambiguousServicesResponse($matches);
        }
        $sub = $matches->first();
        abort_unless($sub, 404, 'Hosting service not found.');
        abort_unless($sub->productService, 422, 'Current product data missing.');
        abort_unless(in_array($sub->status, ['active', 'suspended'], true), 422, "Service status is '{$sub->status}' — cannot upgrade.");

        $new = \App\Models\ProductService::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)->where('is_active', true)
            ->where('provisioning_type', 'whm_cpanel')
            ->find($request->new_product_service_id);
        abort_unless($new, 404, 'Target product not found, inactive, or not a hosting product.');
        abort_if($new->category !== $sub->productService->category, 422, 'Please choose a plan from the same product category as the current plan.');
        abort_if($sub->product_service_id === $new->id, 422, 'That is already the current plan.');

        $svc = app(\App\Services\Hosting\PlanChangeService::class);
        $direction = $svc->direction($sub, $new);
        abort_if($direction === 'same', 422, 'That is already the current plan.');
        abort_if($direction === 'downgrade', 422, 'Downgrades are not supported by this tool — please use the admin panel.');

        // Idempotency: a pending upgrade to this SAME product hands back its existing
        // invoice unchanged; a pending upgrade to a DIFFERENT product is left alone.
        $pendingDocId = $sub->metadata['pending_plan_change']['document_id'] ?? null;
        $pendingProductId = $sub->metadata['pending_plan_change']['product_service_id'] ?? null;
        if ($pendingDocId) {
            $pendingDoc = \App\Models\Document::withoutGlobalScopes()->find($pendingDocId);
            if ($pendingDoc && !in_array($pendingDoc->status, ['paid', 'cancelled'], true)) {
                if ($pendingProductId === $new->id) {
                    return response()->json([
                        'data' => [
                            'invoice_no'   => $pendingDoc->document_number,
                            'invoice_id'   => $pendingDoc->id,
                            'amount_due'   => (float) $pendingDoc->total,
                            'payment_link' => $this->tryPaymentLink($request, $pendingDoc->id),
                            'status'       => $pendingDoc->status,
                        ],
                        'message' => "There is already a pending upgrade invoice ({$pendingDoc->document_number}) for this exact change — returning it unchanged.",
                    ]);
                }
                return response()->json([
                    'message' => "There is already a different upgrade pending payment for this service (invoice {$pendingDoc->document_number}) — pay or cancel it first.",
                ], 422);
            }
        }

        $charge = $svc->proratedCharge($sub, $new);
        if (abs($charge - (float) $request->expected_amount) > 0.01) {
            return response()->json([
                'message'    => 'The price has changed since preview — nothing was charged. Preview again.',
                'amount_due' => $charge,
            ], 422);
        }

        $document = $svc->createUpgradeInvoice($sub, $new, $charge, $sub->label);

        Log::info('MCP upgrade_service', [
            'service_id' => $sub->id, 'from' => $sub->productService->name, 'to' => $new->name,
            'amount' => $charge, 'invoice_no' => $document->document_number,
        ]);

        return response()->json(['data' => [
            'invoice_no'   => $document->document_number,
            'invoice_id'   => $document->id,
            'amount_due'   => (float) $document->total,
            'payment_link' => $this->tryPaymentLink($request, $document->id),
            'status'       => $document->status,
        ]], 201);
    }

    /**
     * Record a bank/cash/mobile-money payment the owner says they already received —
     * forwards straight into App\Services\OfflinePaymentService::record(), the exact same
     * method behind the admin "Receive Payments" page (ReceivePaymentsController::store),
     * so duplicate detection, invoice status recalculation, subscription activation on full
     * payment and the client receipt email all behave identically either way. This never
     * touches Pesapal/online payment — that is get_payment_link, a different tool.
     */
    public function paymentMethods(Request $request)
    {
        $this->assertKey($request);
        $mcpUser = $this->actingUser();

        return response()->json(['data' => \App\Services\OfflinePaymentService::methodsFor($mcpUser->tenant)]);
    }

    private function findInvoiceForPayment(Request $request, string $tenantId): ?\App\Models\Document
    {
        $query = \App\Models\Document::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)->where('type', 'invoice');

        if ($request->filled('invoice_id')) {
            return $query->find($request->invoice_id);
        }
        if ($request->filled('document_number')) {
            return $query->where('document_number', $request->document_number)->first();
        }

        abort(422, 'Provide either invoice_id or document_number.');
    }

    public function recordPayment(Request $request)
    {
        $this->assertKey($request);
        $mcpUser = $this->actingUser();
        $tenantId = $mcpUser->tenant_id;

        $data = $request->validate([
            'amount'           => 'required|numeric|min:0.01|max:999999999',
            'method'           => 'required|string|max:50',
            'payment_date'     => 'nullable|date|before_or_equal:today',
            'reference'        => 'nullable|string|max:255',
            'notes'            => 'nullable|string|max:1000',
            'allow_excess'     => 'nullable|boolean',
            'confirm_different' => 'nullable|boolean',
            'idempotency_key'  => 'nullable|string|max:100',
        ]);

        $doc = $this->findInvoiceForPayment($request, $tenantId);
        abort_unless($doc, 404, 'Invoice not found.');

        try {
            $r = app(\App\Services\OfflinePaymentService::class)->record($mcpUser, [$doc->id], (float) $data['amount'], [
                'method'           => $data['method'],
                'payment_date'     => $data['payment_date'] ?? now()->toDateString(),
                'reference'        => $data['reference'] ?? null,
                'notes'            => $data['notes'] ?? null,
                'send_receipt'     => true,
                'allow_excess'     => $data['allow_excess'] ?? false,
                'confirm_different' => $data['confirm_different'] ?? false,
                'idempotency_key'  => $data['idempotency_key'] ?? null,
            ]);
        } catch (\App\Services\OfflinePaymentException $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode] + $e->extra, $e->status);
        }

        Log::info('MCP record_payment', [
            'invoice_id' => $doc->id, 'document_number' => $doc->document_number,
            'amount' => $data['amount'], 'method' => $data['method'],
        ]);

        return response()->json([
            'message'       => 'Payment recorded.',
            'invoices'      => $r['invoices'],
            'excess_credit' => $r['excess_credit'],
            'payment_ids'   => collect($r['payments'])->pluck('id')->all(),
        ], ($r['replayed'] ?? false) ? 200 : 201);
    }

    /**
     * Edit one line of an unpaid invoice -- same totals math as the admin "Edit Invoice"
     * screen (App\Services\DocumentTotalsService, extracted from DocumentController::update
     * so the two can never compute a different total for the same items). Only draft/sent/
     * overdue invoices with zero payments recorded may be touched this way; anything with
     * money against it (partial/paid), cancelled, or refunded is refused outright.
     */
    private function findEditableInvoice(Request $request, string $tenantId): \App\Models\Document
    {
        $query = \App\Models\Document::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('type', 'invoice');
        $doc = $request->filled('invoice_id') ? $query->find($request->invoice_id)
            : ($request->filled('invoice_no') ? $query->where('document_number', $request->invoice_no)->first() : null);
        abort_unless($doc, 404, 'Invoice not found.');
        abort_unless(in_array($doc->status, ['draft', 'sent', 'overdue'], true), 422,
            "Invoice status is '{$doc->status}' — only draft, sent, or overdue invoices can be edited this way.");
        abort_if((float) $doc->payments()->sum('amount') > 0, 422,
            'This invoice already has payment(s) recorded — it cannot be edited this way.');

        return $doc;
    }

    /** @param \Illuminate\Support\Collection<int, array> $items */
    private function resolveInvoiceItemIndex($items, Request $request): int
    {
        if ($request->filled('item_index')) {
            $idx = (int) $request->item_index;
            abort_unless($idx >= 0 && $idx < $items->count(), 422, 'item_index out of range.');

            return $idx;
        }
        abort_unless($request->filled('item_description_contains'), 422, 'Provide either item_index or item_description_contains.');
        $needle = mb_strtolower((string) $request->item_description_contains);
        $matches = $items->filter(fn ($i) => str_contains(mb_strtolower((string) $i['description']), $needle))->keys();
        abort_if($matches->isEmpty(), 404, 'No invoice line matched that description.');
        abort_if($matches->count() > 1, 422, 'More than one invoice line matched that description — use item_index instead.');

        return $matches->first();
    }

    /**
     * The one subscription (if exactly one) this invoice line represents. Tries an exact
     * product_service_id match first (safe when nothing has moved since the invoice was
     * raised); falls back to the domain parsed from a " — domain" description suffix,
     * scoped to the same client and the old product's category -- needed whenever the
     * subscription has already moved off that product by the time this runs (e.g. a
     * bandwidth pay-later upgrade already switched it before this invoice gets edited).
     */
    private function findLinkedSubscription(\App\Models\Document $doc, array $item): ?\App\Models\ClientSubscription
    {
        if (empty($item['product_service_id'])) {
            return null;
        }

        $byProduct = \App\Models\ClientSubscription::withoutGlobalScopes()
            ->where('tenant_id', $doc->tenant_id)->where('client_id', $doc->client_id)
            ->where('product_service_id', $item['product_service_id'])
            ->get();
        if ($byProduct->count() === 1) {
            return $byProduct->first();
        }
        if ($byProduct->count() > 1) {
            return null; // genuinely ambiguous -- don't guess
        }

        if (!preg_match('/\s—\s(\S+\.\S+)\s*$/u', (string) $item['description'], $m)) {
            return null;
        }
        $oldProduct = \App\Models\ProductService::withoutGlobalScopes()->find($item['product_service_id']);
        $byDomain = \App\Models\ClientSubscription::withoutGlobalScopes()
            ->where('tenant_id', $doc->tenant_id)->where('client_id', $doc->client_id)
            ->where('label', $m[1])
            ->whereIn('status', ['active', 'suspended'])
            ->when($oldProduct, fn ($q) => $q->whereHas('productService', fn ($q2) => $q2->withoutGlobalScopes()->where('category', $oldProduct->category)))
            ->get();

        return $byDomain->count() === 1 ? $byDomain->first() : null;
    }

    /** @return array{0: array, 1: array, 2: array, 3: string[], 4: ?\App\Models\ClientSubscription} [items, old_item, new_item, warnings, linked_sub] */
    private function buildUpdatedInvoiceItems(\App\Models\Document $doc, array $items, int $idx, Request $request, string $tenantId): array
    {
        $warnings = [];
        $old = $items[$idx];
        $new = $old;
        $linkedSub = $this->findLinkedSubscription($doc, $old);

        $newProduct = null;
        if ($request->filled('new_product_service_id')) {
            $newProduct = \App\Models\ProductService::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)->where('is_active', true)->find($request->new_product_service_id);
            abort_unless($newProduct, 404, 'Target product not found or inactive.');
            $new['product_service_id'] = $newProduct->id;
            $new['tax_percent'] = $newProduct->tax_percent ?? $new['tax_percent'];
        }

        if ($request->filled('new_description')) {
            $new['description'] = $request->new_description;
        } elseif ($newProduct) {
            // Preserve a trailing " — domain"-style suffix from the old description, if any.
            $suffix = preg_match('/\s—\s(.+)$/u', (string) $old['description'], $m) ? " — {$m[1]}" : '';
            $new['description'] = $newProduct->name . $suffix;
        }

        if ($request->filled('new_price')) {
            $new['price'] = (float) $request->new_price;
            if ($newProduct && abs($new['price'] - (float) $newProduct->price) > 0.01) {
                $warnings[] = "new_price ({$new['price']}) differs from {$newProduct->name}'s catalog price (" . (float) $newProduct->price . ').';
            }
        } elseif ($newProduct) {
            $new['price'] = (float) $newProduct->price;
        }

        if ($request->filled('new_service_from')) {
            $new['service_from'] = $request->new_service_from;
        }
        if ($request->filled('new_service_to')) {
            $new['service_to'] = $request->new_service_to;
        }
        if (!empty($new['service_from']) && !empty($new['service_to']) && $new['service_to'] <= $new['service_from']) {
            abort(422, 'new_service_to must be after new_service_from.');
        }

        if (!$linkedSub) {
            $warnings[] = 'Could not uniquely identify one linked service/subscription for this line — only the invoice line would change, no renewal period.';
        } elseif (!empty($old['product_service_id']) && $linkedSub->product_service_id !== $old['product_service_id']) {
            $warnings[] = "The linked service's current product no longer matches this invoice line's product — check before proceeding.";
        } elseif ($linkedSub && !in_array($linkedSub->status, ['active', 'suspended'], true)) {
            $warnings[] = "The linked service is '{$linkedSub->status}', not active.";
        }

        if ($linkedSub && !empty($new['service_from']) && !empty($new['service_to'])) {
            $linkedCategory = $linkedSub->productService?->category;
            $overlap = \App\Models\ClientSubscription::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)->where('client_id', $doc->client_id)
                ->where('label', $linkedSub->label)->where('id', '!=', $linkedSub->id)
                ->whereIn('status', ['active', 'suspended'])
                // Same category only -- a domain registration's own renewal date sharing
                // this label is not a hosting-term overlap and would otherwise false-positive.
                ->when($linkedCategory, fn ($q) => $q->whereHas('productService', fn ($q2) => $q2->withoutGlobalScopes()->where('category', $linkedCategory)))
                ->get()
                ->filter(fn ($s) => $s->expire_date
                    && $s->expire_date->toDateString() >= $new['service_from']
                    && $s->expire_date->toDateString() <= $new['service_to']);
            foreach ($overlap as $o) {
                $warnings[] = "{$linkedSub->label} has another service (expires {$o->expire_date->toDateString()}) whose term falls inside the new period — check for a double charge.";
            }
        }

        $items[$idx] = $new;

        return [$items, $old, $new, $warnings, $linkedSub];
    }

    private function invoiceItemsArray(\App\Models\Document $doc): array
    {
        return $doc->items()->orderBy('id')->get()
            ->map(fn ($i) => $i->only([
                'product_service_id', 'item_type', 'description', 'quantity', 'price',
                'discount_type', 'discount_value', 'tax_percent', 'unit', 'service_from', 'service_to',
            ]))->values()->all();
    }

    public function previewInvoiceUpdate(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $request->validate([
            'item_index'               => 'nullable|integer|min:0',
            'item_description_contains' => 'nullable|string|max:255',
            'new_product_service_id'   => 'nullable|uuid',
            'new_description'          => 'nullable|string|max:500',
            'new_price'                => 'nullable|numeric|min:0',
            'new_service_from'         => 'nullable|date',
            'new_service_to'           => 'nullable|date',
        ]);

        $doc = $this->findEditableInvoice($request, $tenantId);
        $items = $this->invoiceItemsArray($doc);
        $idx = $this->resolveInvoiceItemIndex(collect($items), $request);
        [$newItems, $old, , $warnings, $linkedSub] = $this->buildUpdatedInvoiceItems($doc, $items, $idx, $request, $tenantId);

        $totals = app(\App\Services\DocumentTotalsService::class)->recalculate($newItems);

        Log::info('MCP preview_invoice_update', ['invoice_no' => $doc->document_number, 'item_index' => $idx]);

        return response()->json(['data' => [
            'invoice_no'        => $doc->document_number,
            'old_item'          => $old,
            'new_item'          => $totals['items'][$idx],
            'subtotal'          => $totals['subtotal'],
            'discount_amount'   => $totals['discount_amount'],
            'tax_amount'        => $totals['tax_amount'],
            'total'             => $totals['total'],
            'balance'           => $totals['total'],
            'linked_service_id' => $linkedSub?->id,
            'warnings'          => $warnings,
        ]]);
    }

    public function updateInvoiceItem(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $request->validate([
            'expected_total'           => 'required|numeric|min:0',
            'item_index'               => 'nullable|integer|min:0',
            'item_description_contains' => 'nullable|string|max:255',
            'new_product_service_id'   => 'nullable|uuid',
            'new_description'          => 'nullable|string|max:500',
            'new_price'                => 'nullable|numeric|min:0',
            'new_service_from'         => 'nullable|date',
            'new_service_to'           => 'nullable|date',
        ]);

        $doc = $this->findEditableInvoice($request, $tenantId);
        $itemModels = $doc->items()->orderBy('id')->get();
        $items = $itemModels->map(fn ($i) => $i->only([
            'product_service_id', 'item_type', 'description', 'quantity', 'price',
            'discount_type', 'discount_value', 'tax_percent', 'unit', 'service_from', 'service_to',
        ]))->values()->all();

        $idx = $this->resolveInvoiceItemIndex(collect($items), $request);
        [$newItems, $old, $new, , $linkedSub] = $this->buildUpdatedInvoiceItems($doc, $items, $idx, $request, $tenantId);

        $totals = app(\App\Services\DocumentTotalsService::class)->recalculate($newItems);

        if (abs($totals['total'] - (float) $request->expected_total) > 0.01) {
            return response()->json([
                'message' => 'The total has changed since preview — nothing was written. Preview again.',
                'total'   => $totals['total'],
            ], 422);
        }

        $targetItemModel = $itemModels[$idx];
        $totalsService = app(\App\Services\DocumentTotalsService::class);

        \Illuminate\Support\Facades\DB::transaction(function () use ($doc, $targetItemModel, $totals, $idx, $old, $new, $linkedSub, $totalsService) {
            $newStatus = $totalsService->statusAfterTotalsChange($doc, $totals['total']);
            $auditLine = sprintf(
                '[MCP edit %s] Line "%s" (%s) -> "%s" (%s) by Claude (MCP).',
                now()->toDateTimeString(), $old['description'], number_format((float) $old['price'], 2),
                $totals['items'][$idx]['description'], number_format((float) $totals['items'][$idx]['price'], 2),
            );
            $doc->update([
                'subtotal'        => $totals['subtotal'],
                'discount_amount' => $totals['discount_amount'],
                'tax_amount'      => $totals['tax_amount'],
                'total'           => $totals['total'],
                'status'          => $newStatus,
                'notes'           => trim(($doc->notes ? $doc->notes . "\n" : '') . $auditLine),
            ]);

            $targetItemModel->update(collect($totals['items'][$idx])->only([
                'product_service_id', 'item_type', 'description', 'quantity', 'price',
                'discount_type', 'discount_value', 'tax_percent', 'tax_amount', 'total', 'unit', 'service_from', 'service_to',
            ])->all());

            // Never touch the live cPanel package/server here -- only the billing record
            // (product + renewal period) so a future renewal bills correctly.
            if ($linkedSub) {
                $subUpdate = [];
                if (!empty($new['product_service_id']) && $new['product_service_id'] !== $linkedSub->product_service_id) {
                    $subUpdate['product_service_id'] = $new['product_service_id'];
                    $subUpdate['recurring_amount'] = null;
                }
                if (!empty($new['service_to'])) {
                    $subUpdate['expire_date'] = $new['service_to'];
                }
                if ($subUpdate) {
                    $linkedSub->update($subUpdate);
                }
            }
        });

        Log::info('MCP update_invoice_item', [
            'invoice_no' => $doc->document_number, 'item_index' => $idx,
            'old' => ['description' => $old['description'], 'price' => $old['price']],
            'new' => ['description' => $totals['items'][$idx]['description'], 'price' => $totals['items'][$idx]['price']],
            'linked_service_id' => $linkedSub?->id,
        ]);

        $doc->refresh();

        return response()->json(['data' => [
            'invoice_no' => $doc->document_number,
            'items'      => $doc->items()->orderBy('id')->get(['description', 'quantity', 'price', 'total', 'service_from', 'service_to'])->values(),
            'subtotal'   => (float) $doc->subtotal,
            'total'      => (float) $doc->total,
            'balance'    => (float) $doc->total - (float) $doc->payments()->sum('amount'),
            'status'     => $doc->status,
        ]]);
    }

    /** Same shape v_mcp_products (get_products) returns, so a just-created product matches it exactly. */
    private function mcpProductResource(\App\Models\ProductService $p): array
    {
        return [
            'id' => $p->id, 'name' => $p->name, 'code' => $p->code, 'type' => $p->type,
            'price' => (float) $p->price, 'billing_cycle' => $p->billing_cycle, 'category' => $p->category,
            'unit' => $p->unit, 'provisioning_type' => $p->provisioning_type, 'free_domain' => (bool) $p->free_domain,
            'needs_domain' => $p->provisioning_type === 'whm_cpanel',
        ];
    }

    /**
     * Adds a non-provisioned product/service to the catalog (e.g. "Social Media Setup") --
     * never whm_cpanel/linode/linode_vps, those need real server/plan wiring the admin UI
     * handles. Idempotent by name: returns the existing active product instead of a duplicate.
     */
    public function createProduct(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = $request->validate([
            'name'          => 'required|string|max:255',
            'description'   => 'nullable|string|max:1000',
            'price'         => 'required|numeric|min:0',
            // Real enum (StoreProductServiceRequest) -- "half_yearly"/"yearly", not
            // "semiannually"/"annually".
            'billing_cycle' => 'nullable|in:once,monthly,quarterly,half_yearly,yearly',
            'category'      => 'nullable|string|max:100',
        ]);

        $existing = \App\Models\ProductService::where('tenant_id', $tenantId)
            ->where('is_active', true)->whereNull('deleted_at')
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($data['name'])])
            ->first();
        if ($existing) {
            return response()->json(['data' => $this->mcpProductResource($existing), 'already_existed' => true]);
        }

        $product = \App\Models\ProductService::create([
            'tenant_id'          => $tenantId,
            'type'               => 'service',
            'name'               => $data['name'],
            'description'        => $data['description'] ?? null,
            'price'              => $data['price'],
            'billing_cycle'      => $data['billing_cycle'] ?? 'once',
            // v_mcp_products (get_products) only lists rows with a non-null category.
            'category'           => $data['category'] ?? 'General',
            'provisioning_type'  => 'none',
            'is_active'          => true,
            'portal_visible'     => false,
        ]);

        Log::info('mcp_internal.create_product', ['product_id' => $product->id, 'name' => $product->name]);

        return response()->json(['data' => $this->mcpProductResource($product), 'already_existed' => false]);
    }

    private const MCP_INVOICE_ITEM_PREVIEW_TTL_MINUTES = 30;

    /**
     * Read-only: renders what the invoice would look like with one more line, without
     * writing anything. Stashes the resolved line + target invoice under a preview_id
     * (30 min, one-time use) for add_invoice_item to replay.
     */
    public function previewInvoiceAddItem(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = $request->validate([
            'invoice_no'          => 'nullable|string',
            'invoice_id'          => 'nullable|uuid',
            'product_service_id'  => ['nullable', 'uuid', Rule::exists('product_services', 'id')->where('tenant_id', $tenantId)->where('is_active', true)->whereNull('deleted_at')],
            'description'         => 'nullable|string|max:500',
            'price'               => 'nullable|numeric|min:0',
            'quantity'            => 'nullable|integer|min:1',
        ]);

        $doc = $this->findEditableInvoice($request, $tenantId);

        $product = !empty($data['product_service_id'])
            ? \App\Models\ProductService::withoutGlobalScopes()->find($data['product_service_id'])
            : null;
        if (!$product && (empty($data['description']) || !isset($data['price']))) {
            return response()->json(['message' => 'Provide product_service_id, or both description and price.'], 422);
        }

        $description = $data['description'] ?? $product->name;
        $quantity = (int) ($data['quantity'] ?? 1);
        $warnings = [];

        if (isset($data['price'])) {
            $price = (float) $data['price'];
            if ($product && abs($price - (float) $product->price) > 0.01) {
                $warnings[] = "price ({$price}) differs from {$product->name}'s catalog price (" . (float) $product->price . ').';
            }
        } else {
            $price = (float) $product->price;
        }

        if ($product && $product->billing_cycle && $product->billing_cycle !== 'once') {
            $warnings[] = "{$product->name} is a recurring ({$product->billing_cycle}) product being added to this one-time invoice -- its own subscription will still be created so the next renewal bills correctly.";
        }

        $existingItems = $this->invoiceItemsArray($doc);
        if (collect($existingItems)->contains(fn ($i) => mb_strtolower($i['description']) === mb_strtolower($description))) {
            $warnings[] = 'This invoice already has a line with the same description.';
        }

        $newItem = [
            'product_service_id' => $product?->id,
            'item_type'           => $product?->type ?? 'service',
            'description'         => $description,
            'quantity'            => $quantity,
            'price'               => $price,
            'discount_type'       => 'percent',
            'discount_value'      => 0,
            'tax_percent'         => $product?->tax_percent ?? 0,
            'unit'                => $product?->unit,
            'service_from'        => null,
            'service_to'          => null,
        ];

        $newItems = [...$existingItems, $newItem];
        $totals = app(\App\Services\DocumentTotalsService::class)->recalculate($newItems);

        $previewId = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\Cache::put("invoice_add_item_preview:{$previewId}", [
            'tenant_id'   => $tenantId,
            'document_id' => $doc->id,
            'product_id'  => $product?->id,
            'item'        => $newItem,
        ], now()->addMinutes(self::MCP_INVOICE_ITEM_PREVIEW_TTL_MINUTES));

        Log::info('MCP preview_invoice_add_item', ['invoice_no' => $doc->document_number, 'description' => $description]);

        return response()->json(['data' => [
            'invoice_no'      => $doc->document_number,
            'items_before'    => $existingItems,
            'items_after'     => $totals['items'],
            'subtotal'        => $totals['subtotal'],
            'discount_amount' => $totals['discount_amount'],
            'tax_amount'      => $totals['tax_amount'],
            'total'           => $totals['total'],
            'balance'         => $totals['total'],
            'preview_id'      => $previewId,
            'warnings'        => $warnings,
            'expires_in_minutes' => self::MCP_INVOICE_ITEM_PREVIEW_TTL_MINUTES,
        ]]);
    }

    /**
     * Actually adds the previewed line, recomputes the invoice the same way the admin
     * "Edit Invoice" screen does (DocumentTotalsService), and -- only if the product is
     * recurring -- creates its ClientSubscription (status pending, same expire_date math
     * as a normal order) so the next renewal bills correctly once this invoice is paid.
     */
    public function addInvoiceItem(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = $request->validate([
            'preview_id'     => 'required|uuid',
            'expected_total' => 'required|numeric|min:0',
        ]);

        $cacheKey = "invoice_add_item_preview:{$data['preview_id']}";
        $preview = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if (!$preview) {
            return response()->json(['message' => 'Preview not found or expired (30 min) -- call preview_invoice_add_item again.'], 422);
        }

        $doc = \App\Models\Document::withoutGlobalScopes()->find($preview['document_id']);
        abort_unless($doc && $doc->tenant_id === $tenantId, 404, 'Invoice not found.');
        abort_unless(in_array($doc->status, ['draft', 'sent', 'overdue'], true), 422,
            "Invoice status is now '{$doc->status}' — call preview_invoice_add_item again.");
        abort_if((float) $doc->payments()->sum('amount') > 0, 422,
            'This invoice now has payment(s) recorded — call preview_invoice_add_item again.');

        $existingItems = $this->invoiceItemsArray($doc);
        $newItems = [...$existingItems, $preview['item']];
        $totals = app(\App\Services\DocumentTotalsService::class)->recalculate($newItems);
        $newIndex = count($existingItems);

        if (abs($totals['total'] - (float) $data['expected_total']) > 0.01) {
            return response()->json([
                'message' => 'The total has changed since preview — nothing was written. Preview again.',
                'total'   => $totals['total'],
            ], 422);
        }

        // One-time use regardless of what happens next, same as the WhatsApp template preview.
        \Illuminate\Support\Facades\Cache::forget($cacheKey);

        $product = $preview['product_id'] ? \App\Models\ProductService::withoutGlobalScopes()->find($preview['product_id']) : null;
        $totalsService = app(\App\Services\DocumentTotalsService::class);

        \Illuminate\Support\Facades\DB::transaction(function () use ($doc, $totals, $newIndex, $preview, $product, $totalsService) {
            $newStatus = $totalsService->statusAfterTotalsChange($doc, $totals['total']);
            $auditLine = sprintf(
                '[MCP add-item %s] Added "%s" (%s) by Claude (MCP).',
                now()->toDateTimeString(), $totals['items'][$newIndex]['description'], number_format((float) $totals['items'][$newIndex]['price'], 2),
            );
            $doc->update([
                'subtotal'        => $totals['subtotal'],
                'discount_amount' => $totals['discount_amount'],
                'tax_amount'      => $totals['tax_amount'],
                'total'           => $totals['total'],
                'status'          => $newStatus,
                'notes'           => trim(($doc->notes ? $doc->notes . "\n" : '') . $auditLine),
            ]);

            $doc->items()->create(collect($totals['items'][$newIndex])->only([
                'product_service_id', 'item_type', 'description', 'quantity', 'price',
                'discount_type', 'discount_value', 'tax_percent', 'tax_amount', 'total', 'unit', 'service_from', 'service_to',
            ])->all());

            // Same expire_date rule PortalOrderController::store() uses for a new order --
            // only for a genuinely recurring product, and only "pending" until this
            // invoice is actually paid (mirrors how a normal order's subscription starts).
            if ($product && $product->billing_cycle && $product->billing_cycle !== 'once') {
                $start = now()->startOfDay();
                $expire = match ($product->billing_cycle) {
                    'monthly'     => $start->copy()->addMonth(),
                    'quarterly'   => $start->copy()->addMonths(3),
                    'half_yearly' => $start->copy()->addMonths(6),
                    'yearly'      => $start->copy()->addYear(),
                    default       => null,
                };
                \App\Models\ClientSubscription::create([
                    'tenant_id'          => $doc->tenant_id,
                    'client_id'          => $doc->client_id,
                    'product_service_id' => $product->id,
                    'quantity'           => 1,
                    'start_date'         => $start,
                    'expire_date'        => $expire,
                    'status'             => 'pending',
                    'metadata'           => ['added_via_mcp_invoice_item' => $doc->document_number],
                ]);
            }
        });

        $doc->refresh();

        Log::info('mcp_internal.add_invoice_item', [
            'invoice_no' => $doc->document_number, 'product_id' => $product?->id,
            'description' => $totals['items'][$newIndex]['description'], 'total' => $totals['total'],
        ]);

        return response()->json(['data' => [
            'invoice_no' => $doc->document_number,
            'items'      => $doc->items()->orderBy('id')->get(['description', 'quantity', 'price', 'total'])->values(),
            'subtotal'   => (float) $doc->subtotal,
            'total'      => (float) $doc->total,
            'balance'    => (float) $doc->total - (float) $doc->payments()->sum('amount'),
            'status'     => $doc->status,
            'view_url'   => $this->publicInvoiceLinks($doc)['view_url'] ?? null,
        ]]);
    }

    /** Reject paid/cancelled invoices; unlike findEditableInvoice, an invoice can
     *  already have payments (e.g. already partial) and still get/keep a plan. */
    private function findInstallmentableInvoice(Request $request, string $tenantId): \App\Models\Document
    {
        $query = \App\Models\Document::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('type', 'invoice');
        $doc = $request->filled('invoice_id') ? $query->find($request->invoice_id)
            : ($request->filled('invoice_no') ? $query->where('document_number', $request->invoice_no)->first() : null);
        abort_unless($doc, 404, 'Invoice not found.');
        abort_if(in_array($doc->status, ['paid', 'cancelled'], true), 422,
            "Invoice status is '{$doc->status}' — an installment plan cannot be set on a paid or cancelled invoice.");

        return $doc;
    }

    private const MCP_INVOICE_INSTALLMENTS_PREVIEW_TTL_MINUTES = 30;

    /**
     * Read-only: computes what the installment plan would be, without writing
     * anything. Stashes it under a preview_id (30 min, one-time use) for
     * set_invoice_installments to replay.
     */
    public function previewInvoiceInstallments(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = $request->validate([
            'invoice_no'     => 'nullable|string',
            'invoice_id'     => 'nullable|uuid',
            'installments'   => 'required|array|min:2',
            'installments.*' => 'numeric|min:0.01',
            'unit'           => 'nullable|in:percent,amount',
            'start_after'    => 'required|in:first_installment,full_payment',
        ]);

        $doc = $this->findInstallmentableInvoice($request, $tenantId);
        $unit = $data['unit'] ?? 'percent';

        try {
            $service = app(\App\Services\InstallmentService::class);
            $plan = $unit === 'amount'
                ? $service->buildPlanFromAmounts((float) $doc->total, $data['installments'])
                : $service->buildPlan((float) $doc->total, $data['installments']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $previewId = (string) \Illuminate\Support\Str::uuid();
        \Illuminate\Support\Facades\Cache::put("invoice_installments_preview:{$previewId}", [
            'tenant_id'   => $tenantId,
            'document_id' => $doc->id,
            'plan'        => $plan,
            'start_after' => $data['start_after'],
        ], now()->addMinutes(self::MCP_INVOICE_INSTALLMENTS_PREVIEW_TTL_MINUTES));

        Log::info('MCP preview_invoice_installments', ['invoice_no' => $doc->document_number, 'plan' => $plan]);

        return response()->json(['data' => [
            'invoice_no'         => $doc->document_number,
            'total'              => (float) $doc->total,
            'installments'       => $plan,
            'start_after'        => $data['start_after'],
            'preview_id'         => $previewId,
            'expires_in_minutes' => self::MCP_INVOICE_INSTALLMENTS_PREVIEW_TTL_MINUTES,
        ]]);
    }

    /**
     * Actually saves the previewed plan on the invoice. Does not notify the
     * client (the spec is explicit: staff/Claude Duet decide when/how to tell
     * them). Audits the change into the invoice's own notes, same convention
     * as every other MCP write here.
     */
    public function setInvoiceInstallments(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = $request->validate([
            'preview_id'     => 'required|uuid',
            'expected_total' => 'required|numeric|min:0',
        ]);

        $cacheKey = "invoice_installments_preview:{$data['preview_id']}";
        $preview = \Illuminate\Support\Facades\Cache::get($cacheKey);
        if (!$preview) {
            return response()->json(['message' => 'Preview not found or expired (30 min) — call preview_invoice_installments again.'], 422);
        }

        $doc = \App\Models\Document::withoutGlobalScopes()->find($preview['document_id']);
        abort_unless($doc && $doc->tenant_id === $tenantId, 404, 'Invoice not found.');
        abort_if(in_array($doc->status, ['paid', 'cancelled'], true), 422,
            "Invoice status is now '{$doc->status}' — call preview_invoice_installments again.");

        if (abs((float) $doc->total - (float) $data['expected_total']) > 0.01) {
            return response()->json([
                'message' => 'The invoice total has changed since preview — nothing was written. Preview again.',
                'total'   => (float) $doc->total,
            ], 422);
        }

        // One-time use regardless of what happens next, same as every other MCP preview.
        \Illuminate\Support\Facades\Cache::forget($cacheKey);

        \Illuminate\Support\Facades\DB::transaction(function () use ($doc, $preview) {
            app(\App\Services\InstallmentService::class)->applyPlan($doc, $preview['plan'], $preview['start_after']);

            $labels = collect($preview['plan'])->map(fn ($p) => "{$p['label']}: " . number_format($p['amount'], 2))->implode(', ');
            $auditLine = sprintf(
                '[MCP installments %s] Plan set (%s), starts after %s, by Claude (MCP).',
                now()->toDateTimeString(), $labels, str_replace('_', ' ', $preview['start_after']),
            );
            $doc->update(['notes' => trim(($doc->notes ? $doc->notes . "\n" : '') . $auditLine)]);
        });

        $doc->refresh();

        Log::info('mcp_internal.set_invoice_installments', ['invoice_no' => $doc->document_number]);

        return response()->json(['data' => [
            'invoice_no'   => $doc->document_number,
            'installments' => $doc->installments()->orderBy('sequence')->get(['sequence', 'label', 'percent', 'amount', 'status'])->values(),
            'start_after'  => $doc->installment_start_after,
        ]]);
    }

    /**
     * Read-only: a public, signed, 30-day link to one payment's receipt PDF
     * (there is no public HTML view for a receipt, only a PDF) — for Claude
     * Duet to hand a customer their receipt without staff downloading and
     * re-uploading it by hand.
     */
    public function getReceiptLinks(Request $request)
    {
        $this->assertKey($request);
        $tenantId = config('services.mcp_internal.tenant_id');

        $data = $request->validate([
            'payment_id' => 'nullable|uuid',
            'invoice_no' => 'nullable|string',
            'sequence'   => 'nullable|integer|min:1',
        ]);

        if (!empty($data['payment_id'])) {
            $payment = \App\Models\PaymentIn::withoutGlobalScopes()->where('tenant_id', $tenantId)->find($data['payment_id']);
        } elseif (!empty($data['invoice_no'])) {
            $doc = \App\Models\Document::withoutGlobalScopes()->where('tenant_id', $tenantId)
                ->where('type', 'invoice')->where('document_number', $data['invoice_no'])->first();
            abort_unless($doc, 404, 'Invoice not found.');
            $payments = \App\Models\PaymentIn::withoutGlobalScopes()->where('document_id', $doc->id)->orderBy('payment_date')->get();
            $payment = !empty($data['sequence'])
                ? $payments->values()->get($data['sequence'] - 1)
                : $payments->last();
        } else {
            return response()->json(['message' => 'Provide either payment_id, or invoice_no (optionally with sequence).'], 422);
        }

        abort_unless($payment, 404, 'Payment not found.');

        return response()->json(['data' => \App\Services\ReceiptPublicLinks::for($payment) + [
            'payment_id'      => $payment->id,
            'receipt_number'  => $payment->receipt_number,
            'document_number' => $payment->document?->document_number,
        ]]);
    }

    /**
     * Tenant-scoped Document lookup for the invoice-action tools below —
     * same ownership check getPaymentLink() already does, so a document_id
     * from another tenant 404s instead of being acted on.
     */
    private function findMcpDocument(string $documentId): \App\Models\Document
    {
        $tenantId = config('services.mcp_internal.tenant_id');
        $doc = \App\Models\Document::withoutGlobalScopes()->find($documentId);
        abort_unless($doc && $doc->tenant_id === $tenantId, 404, 'Document not found.');

        return $doc;
    }

    /*
     * Invoice-detail-page actions ("Document Details" card) — each forwards
     * to the exact same DocumentController/RefundController/FollowupController
     * method staff use on that page, impersonated as the fixed MCP staff
     * user, so behaviour (validation, status guards, notifications) never
     * drifts from what staff get in the admin UI.
     */

    /** Download the invoice PDF — same bytes as the "Download PDF" button. */
    public function downloadInvoicePdf(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->downloadPdf($this->findMcpDocument($documentId));
    }

    /** Resend the invoice by email — "Send Email" on the invoice detail page. */
    public function sendInvoice(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->send($request, $this->findMcpDocument($documentId));
    }

    /** Resend the invoice via the WhatsApp template (Pay Now button / PDF attach). */
    public function sendInvoiceWhatsApp(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->sendWhatsApp($request, $this->findMcpDocument($documentId));
    }

    /** Bulk "remind unpaid" nudge — one notification per client, grouping their unpaid invoices. */
    public function remindUnpaidInvoices(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->remindUnpaid($request);
    }

    /** Submit a draft document for approval. */
    public function submitInvoiceForApproval(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->submitForApproval($this->findMcpDocument($documentId));
    }

    /** Approve a document pending approval (optionally sending it to the client — default on). */
    public function approveInvoice(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->approve($request, $this->findMcpDocument($documentId));
    }

    /** Reject a document pending approval, returning it to draft. */
    public function rejectInvoice(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->reject($request, $this->findMcpDocument($documentId));
    }

    /** Return a sent/pending invoice (with zero payments) back to draft. */
    public function returnInvoiceToDraft(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->returnToDraft($this->findMcpDocument($documentId));
    }

    /** Cancel an invoice (not yet fully paid). */
    public function cancelInvoice(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->cancel($this->findMcpDocument($documentId));
    }

    /** Restore a cancelled invoice back to sent/overdue. */
    public function uncancelInvoice(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->uncancel($this->findMcpDocument($documentId));
    }

    /** Delete a draft/rejected/cancelled document with no payments recorded. */
    public function destroyInvoice(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->destroy($this->findMcpDocument($documentId));
    }

    /** Convert a quotation/proforma into the next document type (target_type=proforma|invoice). */
    public function convertInvoice(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->convert($request, $this->findMcpDocument($documentId));
    }

    /** Change the due date of an unpaid invoice. */
    public function updateInvoiceDueDate(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->updateDueDate($request, $this->findMcpDocument($documentId));
    }

    /** Merge two or more of the same client's unpaid invoices into one. */
    public function mergeInvoices(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->merge($request);
    }

    /** Record a refund against a paid/partially-paid invoice. */
    public function refundInvoice(\App\Http\Requests\StoreRefundRequest $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(RefundController::class)->store($request, $this->findMcpDocument($documentId));
    }

    /** Admin sign-off that an unpaid invoice is legitimately owed — required before assignInvoiceToStaff(). */
    public function approveInvoiceForCollection(Request $request, string $documentId)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->approveForCollection($request, $this->findMcpDocument($documentId));
    }

    /** Bulk "approve for collection" over many invoices at once. */
    public function bulkApproveInvoicesForCollection(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(DocumentController::class)->bulkApproveForCollection($request);
    }

    /** Assign an (already collection-approved) invoice to a staff member for follow-up. */
    public function assignInvoiceToStaff(Request $request)
    {
        $this->assertKey($request);
        $this->impersonate($request);

        return app(FollowupController::class)->store($request);
    }
}
