<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\ClientSubscription;
use App\Models\Document;
use App\Models\ProductService;
use App\Models\RecurringInvoiceLog;
use App\Services\DocumentNumberService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Client self-service ordering ("Order New Services").
 * Order -> pending subscription + invoice; payment activates it and — for
 * WHM/cPanel products — auto-provisions the hosting account.
 */
class PortalOrderController extends Controller
{
    /**
     * The client an order is placed for. Portal users carry their own
     * client_id; staff (admin ordering on behalf, WHMCS-style) must name the
     * client explicitly.
     */
    private function clientIdFor(Request $request): string
    {
        $user = $request->user();
        if ($user->client_id) {
            return $user->client_id;
        }

        return $request->validate([
            'client_id' => ['required', 'uuid',
                Rule::exists('clients', 'id')->where('tenant_id', $user->tenant_id)],
        ])['client_id'];
    }

    /** Grouped product catalog for the shopping-cart page. */
    public function catalog(Request $request)
    {
        $tenantId = $request->user()->tenant_id;
        // Staff ordering on behalf may pick from the full active catalog, not
        // just what is exposed on the public storefront.
        $isStaff = !$request->user()->client_id;

        // Group ordering is inherited from WHMCS, which is being retired. It is
        // cosmetic — a missing entry just sorts the group last — so a dead or
        // removed WHMCS database must not take the whole catalog (and with it
        // the storefront) down. Fall back to alphabetical.
        try {
            $groupOrder = DB::connection('whmcs')->table('tblproductgroups')->pluck('order', 'name')->all();
        } catch (\Throwable $e) {
            report($e);
            $groupOrder = [];
        }

        $products = ProductService::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            // withoutGlobalScopes() above also lifts the soft-delete scope — an
            // archived (deleted) product must not resurface in the catalog.
            ->whereNull('deleted_at')
            ->when(!$isStaff, fn ($q) => $q->where('portal_visible', true))
            // Linode Server products are billed manually by staff — never in the self-order catalog.
            ->where(fn ($q) => $q->whereNull('provisioning_type')->orWhere('provisioning_type', '!=', 'linode'))
            ->where('price', '>', 0)
            ->whereNotNull('category')
            ->where('category', '!=', 'Server Sync Tool Auto-Created Products')
            // billing variants (WHMCS-P{id}-{cycle}-{amount}) are internal price
            // records, not catalog entries
            ->where(fn ($q) => $q->whereNull('code')->orWhere('code', 'not like', 'WHMCS-P%-%'))
            ->orderBy('price')
            ->get();

        $groups = $products->groupBy('category')
            ->map(fn ($items, $category) => [
                'name'     => $category,
                'order'    => $groupOrder[$category] ?? 999,
                'products' => $items->map(fn ($p) => [
                    'id'            => $p->id,
                    'name'          => $p->name,
                    'features'      => collect(preg_split('/\r\n|\r|\n/', (string) $p->description))
                                        ->map(fn ($l) => trim($l))->filter()->values(),
                    'price'         => (float) $p->price,
                    'billing_cycle' => $p->billing_cycle,
                    'needs_domain'  => $p->provisioning_type === 'whm_cpanel',
                    'free_domain'   => (bool) $p->free_domain,
                ])->values(),
            ])
            ->sortBy([['order', 'asc'], ['name', 'asc']])
            ->values();

        return response()->json(['data' => $groups]);
    }

    /**
     * Offered TLDs for the domain chooser dropdown. Resolves with the same semantics as
     * DomainTld::priceFor: a tenant's own Name.com row is authoritative for its TLD, so a
     * platform placeholder row for that TLD is never listed (on sale or not).
     *
     * - Bundled hosting order (?scope omitted, e.g. OrderCategory.tsx's domain chooser):
     *   only TLDs sold with hosting (never Name.com ones, which are ordered separately
     *   from the standalone Domains order page), neutral wording.
     * - Standalone domain order (?scope=domain — staff or client, e.g. OrderDomain.tsx):
     *   every TLD on sale including Name.com ones (flagged `via`). `off_sale` (Name.com
     *   TLDs the tenant has not switched on yet) is a staff-only internal hint, omitted
     *   for a client caller.
     */
    public function tlds(Request $request)
    {
        $tenantId = $request->user()->tenant_id;
        $isStaff = !$request->user()->client_id;
        $namecomRows = \App\Models\DomainTld::where('tenant_id', $tenantId)->where('registrar', 'namecom')->get(['tld', 'is_active']);

        if ($request->query('scope') === 'domain') {
            $rows = \App\Models\DomainTld::onSaleCatalog($tenantId)->sortBy('tld')->values()
                ->map(fn ($t) => [
                    'tld'            => $t->tld,
                    'register_price' => (float) $t->register_price,
                    'transfer_price' => (float) $t->transfer_price,
                    'years_min'      => $t->years_min,
                    'years_max'      => $t->years_max,
                    'via'            => $t->registrar === 'namecom' ? 'namecom' : null,
                ]);

            $payload = ['data' => $rows];
            if ($isStaff) {
                $payload['off_sale'] = $namecomRows->where('is_active', false)->pluck('tld')->sort()->values();
            }

            return response()->json($payload);
        }

        $rows = \App\Models\DomainTld::where('is_active', true)
            ->where('registrar', '!=', 'namecom') // sold via the Domains page only
            ->whereNotIn('tld', $namecomRows->pluck('tld')->all()) // tenant Name.com row owns the TLD: no placeholder fallback
            ->where(fn ($q) => $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id'))
            ->orderBy('tld')->orderByRaw('tenant_id IS NULL')
            ->get()->unique('tld')->values()
            ->map(fn ($t) => [
                'tld'            => $t->tld,
                'register_price' => (float) $t->register_price,
                'transfer_price' => (float) $t->transfer_price,
                'years_min'      => $t->years_min,
                'years_max'      => $t->years_max,
            ]);

        return response()->json(['data' => $rows]);
    }

    /** Domain addons offered on the configuration step. */
    public function domainAddons(Request $request)
    {
        $tenantId = $request->user()->tenant_id;

        $rows = DB::table('domain_addons')
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id'))
            ->orderBy('sort')
            ->get(['id', 'name', 'description', 'price', 'is_free']);

        return response()->json(['data' => $rows]);
    }

    /** Active paid add-ons offered by a product, for the order configuration step. */
    public function productAddons(Request $request, string $product)
    {
        $tenantId = $request->user()->tenant_id;

        $productModel = ProductService::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $product)
            ->first();

        if (!$productModel) {
            return response()->json(['data' => []]);
        }

        $rows = $productModel->addons()
            ->withoutGlobalScopes()
            ->where('product_addons.tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['product_addons.id', 'name', 'description', 'price', 'billing_cycle'])
            ->map(fn ($a) => [
                'id'            => $a->id,
                'name'          => $a->name,
                'description'   => $a->description,
                'price'         => (float) $a->price,
                'billing_cycle' => $a->billing_cycle,
            ]);

        return response()->json(['data' => $rows]);
    }

    /** Active configurable option groups offered by a product, for the order configuration step. */
    public function configOptions(Request $request, string $product)
    {
        $tenantId = $request->user()->tenant_id;

        $productModel = ProductService::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('id', $product)
            ->first();

        if (!$productModel) {
            return response()->json(['data' => []]);
        }

        $groups = $productModel->configGroups()
            ->withoutGlobalScopes()
            ->where('config_option_groups.tenant_id', $tenantId)
            ->where('is_active', true)
            ->with(['options' => fn ($q) => $q->withoutGlobalScopes()->where('config_options.tenant_id', $tenantId),
                    'options.choices' => fn ($q) => $q->withoutGlobalScopes()->where('config_option_choices.tenant_id', $tenantId)])
            ->orderBy('name')
            ->get()
            ->map(fn ($g) => [
                'id'      => $g->id,
                'name'    => $g->name,
                'description' => $g->description,
                'options' => $g->options->map(fn ($o) => [
                    'id'          => $o->id,
                    'name'        => $o->name,
                    'option_type' => $o->option_type,
                    'unit_price'  => $o->unit_price !== null ? (float) $o->unit_price : null,
                    'choices'     => $o->choices->map(fn ($c) => [
                        'id'    => $c->id,
                        'label' => $c->label,
                        'price' => (float) $c->price,
                    ])->values(),
                ])->values(),
            ]);

        return response()->json(['data' => $groups]);
    }

    /**
     * Validate a promo code against a product before ordering, so the cart can
     * show the discount up-front. The discount is always computed server-side
     * off the product base — a client-sent discount is never trusted.
     */
    public function validateCoupon(Request $request)
    {
        $tenantId = $request->user()->tenant_id;

        $data = $request->validate([
            'code'               => 'required|string|max:64',
            'product_service_id' => ['required', 'uuid',
                Rule::exists('product_services', 'id')->where('tenant_id', $tenantId)->where('is_active', true)->whereNull('deleted_at')],
        ]);

        $product = ProductService::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->find($data['product_service_id']);

        if (!$product) {
            return response()->json(['valid' => false, 'discount' => 0, 'message' => 'Product not found.'], 404);
        }

        $orderBase = (float) $product->price;
        $result = app(\App\Services\CouponService::class)->validateForOrder(
            $data['code'], $tenantId, $product, $orderBase, $this->clientIdFor($request)
        );

        if ($result['error']) {
            return response()->json(['valid' => false, 'discount' => 0, 'message' => $result['error']]);
        }

        return response()->json([
            'valid'       => true,
            'discount'    => round($result['discount'], 2),
            'description' => $result['coupon']->description,
            'recurring'   => (bool) $result['coupon']->recurring,
            'message'     => "Promo code applied — you save Tsh." . number_format($result['discount'], 2) . '.',
        ]);
    }

    /** Place an order: pending subscription + invoice to pay. */
    public function store(Request $request)
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;
        $clientId = $this->clientIdFor($request);
        $isStaff  = !$user->client_id;

        $data = $request->validate([
            'product_service_id' => ['required', 'uuid',
                Rule::exists('product_services', 'id')->where('tenant_id', $tenantId)->where('is_active', true)->whereNull('deleted_at')],
            'label'       => 'nullable|string|max:255',
            'domain_mode' => 'nullable|in:register,transfer,existing',
            'auth_info'   => 'required_if:domain_mode,transfer|nullable|string|max:255',
            'years'       => 'nullable|integer|min:1|max:10',
            'addons'      => 'nullable|array',
            'addons.*'    => 'uuid',
            'product_addon_ids'   => 'nullable|array',
            'product_addon_ids.*' => 'uuid',
            'config_options'              => 'nullable|array',
            'config_options.*.option_id'  => 'required_with:config_options|uuid',
            'config_options.*.choice_id'  => 'nullable|uuid',
            'config_options.*.quantity'   => 'nullable|integer|min:1|max:10000',
            'coupon_code' => 'nullable|string|max:64',
            // Staff-only manual discount (WHMCS-style "Add New Order" override).
            // Validated for anyone, but only ever applied when $isStaff below —
            // a portal client sending these fields gets silently ignored, not a free discount.
            'admin_discount_type'  => 'required_with:admin_discount_value|nullable|in:percent,fixed',
            'admin_discount_value' => 'nullable|numeric|min:0',
            'discount_note'        => 'nullable|string|max:255',
        ]);

        $product = ProductService::withoutGlobalScopes()->find($data['product_service_id']);
        if (!$isStaff && $product && $product->provisioning_type === 'linode') {
            return response()->json(['message' => 'This service cannot be ordered online. Please contact us.'], 422);
        }

        // Promo code: re-validate server-side against THIS product + its base.
        // A tampered/expired code is rejected loudly (422) so the client is never
        // surprised by a different total than the one shown in the cart.
        $coupon = null;
        $couponDiscount = 0.0;
        if (!empty($data['coupon_code'])) {
            $couponResult = app(\App\Services\CouponService::class)->validateForOrder(
                $data['coupon_code'], $tenantId, $product, (float) $product->price, $clientId
            );
            if ($couponResult['error']) {
                return response()->json(['message' => $couponResult['error']], 422);
            }
            $coupon = $couponResult['coupon'];
            $couponDiscount = (float) $couponResult['discount'];
        }

        // Paid product add-ons: only those this product actually offers, for this tenant.
        $productAddons = collect();
        if (!empty($data['product_addon_ids'])) {
            $productAddons = \App\Models\ProductAddon::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereIn('id', $data['product_addon_ids'])
                ->whereHas('products', fn ($q) => $q->where('product_services.id', $product->id))
                ->get();
        }
        // Configurable options: resolve + validate each selection against the
        // product's linked groups, recomputing every price from the DB (never
        // trust a client-sent price). Result is a snapshot list of priced lines.
        $configSelections = collect();
        if (!empty($data['config_options'])) {
            $optionIds = collect($data['config_options'])->pluck('option_id')->unique()->all();

            // Only options belonging to a group linked to THIS product, for this tenant.
            $allowedOptions = \App\Models\ConfigOption::withoutGlobalScopes()
                ->where('config_options.tenant_id', $tenantId)
                ->whereIn('config_options.id', $optionIds)
                ->whereHas('group', fn ($q) => $q->withoutGlobalScopes()
                    ->where('config_option_groups.tenant_id', $tenantId)
                    ->where('is_active', true)
                    ->whereHas('products', fn ($p) => $p->where('product_services.id', $product->id)))
                ->with(['choices' => fn ($q) => $q->withoutGlobalScopes()->where('config_option_choices.tenant_id', $tenantId)])
                ->get()
                ->keyBy('id');

            foreach ($data['config_options'] as $sel) {
                $option = $allowedOptions->get($sel['option_id']);
                if (!$option) {
                    return response()->json(['message' => 'One of the selected options is not available for this product.'], 422);
                }

                if (in_array($option->option_type, ['dropdown', 'radio'])) {
                    $choice = $option->choices->firstWhere('id', $sel['choice_id'] ?? null);
                    if (!$choice) {
                        return response()->json(['message' => "Please choose a valid value for \"{$option->name}\"."], 422);
                    }
                    $configSelections->push([
                        'option_id'     => $option->id,
                        'choice_id'     => $choice->id,
                        'quantity'      => 1,
                        'label'         => "{$option->name}: {$choice->label}",
                        'unit_price'    => (float) $choice->price,
                        'billing_cycle' => $product->billing_cycle ?? 'once',
                        'tax_percent'   => (float) ($product->tax_percent ?? 0),
                    ]);
                } elseif ($option->option_type === 'quantity') {
                    $qty = (int) ($sel['quantity'] ?? 1);
                    if ($qty < 1) {
                        continue;
                    }
                    $configSelections->push([
                        'option_id'     => $option->id,
                        'choice_id'     => null,
                        'quantity'      => $qty,
                        'label'         => "{$option->name} x{$qty}",
                        'unit_price'    => (float) ($option->unit_price ?? 0),
                        'billing_cycle' => $product->billing_cycle ?? 'once',
                        'tax_percent'   => (float) ($product->tax_percent ?? 0),
                    ]);
                } else { // yesno — presence in the payload means "on"
                    $configSelections->push([
                        'option_id'     => $option->id,
                        'choice_id'     => null,
                        'quantity'      => 1,
                        'label'         => $option->name,
                        'unit_price'    => (float) ($option->unit_price ?? 0),
                        'billing_cycle' => $product->billing_cycle ?? 'once',
                        'tax_percent'   => (float) ($product->tax_percent ?? 0),
                    ]);
                }
            }
        }

        $mode    = $data['domain_mode'] ?? 'existing';
        $domain  = strtolower(trim((string) ($data['label'] ?? '')));

        if ($product->provisioning_type === 'whm_cpanel' && $domain === '') {
            return response()->json(['message' => 'Please enter the domain for this hosting service.'], 422);
        }

        // Bundled domain registration/transfer: validate against the registry
        // and the TLD catalog BEFORE creating anything.
        $domainPricing = null;
        if (in_array($mode, ['register', 'transfer']) && $domain !== '') {
            if (\App\Models\Domain::withoutGlobalScopes()->where('name', $domain)
                ->whereNotIn('status', ['cancelled', 'transferred_out'])->exists()) {
                return response()->json(['message' => "{$domain} already exists in our system — choose \"use my existing domain\" instead."], 422);
            }
            $tld = strtolower(explode('.', $domain, 2)[1] ?? '');
            $domainPricing = \App\Models\DomainTld::priceFor($tenantId, $tld);
            if (!$domainPricing || $domainPricing->registrar === 'namecom') {
                return response()->json(['message' => $domainPricing ? "Please order .{$tld} domains separately from the Domains page." : "We don't currently offer .{$tld} — please contact us."], 422);
            }
            $years = (int) ($data['years'] ?? 1);
            if ($years < $domainPricing->years_min || $years > $domainPricing->years_max) {
                return response()->json(['message' => "Registration period must be between {$domainPricing->years_min} and {$domainPricing->years_max} years."], 422);
            }
            try {
                $check = app(\App\Services\Registrar\DomainRegistrarManager::class)->driverFor($tenantId)->check($domain);
                if ($mode === 'register' && !$check['available']) {
                    return response()->json(['message' => "{$domain} is not available to register."], 422);
                }
                if ($mode === 'transfer' && $check['available']) {
                    return response()->json(['message' => "{$domain} is not registered — nothing to transfer."], 422);
                }
            } catch (\App\Exceptions\RegistrarApiException) {
                return response()->json(['message' => 'Could not verify the domain right now — please try again.'], 422);
            }
        }

        $years  = (int) ($data['years'] ?? 1);
        $addons = collect();
        if (!empty($data['addons']) && in_array($mode, ['register', 'transfer'])) {
            $addons = DB::table('domain_addons')->where('is_active', true)
                ->where(fn ($q) => $q->where('tenant_id', $tenantId)->orWhereNull('tenant_id'))
                ->whereIn('id', $data['addons'])->get();
        }

        try {
            [$subscription, $document] = DB::transaction(function () use ($user, $tenantId, $clientId, $isStaff, $product, $data, $mode, $domain, $domainPricing, $years, $addons, $productAddons, $configSelections, $coupon, $couponDiscount) {
            $start = now()->startOfDay();
            $expire = match ($product->billing_cycle) {
                'monthly'     => $start->copy()->addMonth(),
                'quarterly'   => $start->copy()->addMonths(3),
                'half_yearly' => $start->copy()->addMonths(6),
                'yearly'      => $start->copy()->addYear(),
                default       => null,
            };

            $subscription = ClientSubscription::create([
                'tenant_id'          => $tenantId,
                'client_id'          => $clientId,
                'product_service_id' => $product->id,
                'label'              => $data['label'] ?? null,
                'quantity'           => 1,
                'start_date'         => $start,
                'expire_date'        => $expire,
                'status'             => 'pending',
                // Keep the legacy free-text promo_code AND record the real coupon.
                'promo_code'         => $coupon?->code,
                'metadata'           => array_filter([
                    'portal_order' => !$isStaff,
                    'admin_order'  => $isStaff,
                    'ordered_by'   => $isStaff ? $user->id : null,
                    'domain'       => $product->provisioning_type === 'whm_cpanel' ? strtolower($data['label'] ?? '') : null,
                    'applied_coupon' => $coupon ? [
                        'coupon_id' => $coupon->id,
                        'code'      => $coupon->code,
                        'discount'  => round($couponDiscount, 2),
                        'recurring' => (bool) $coupon->recurring,
                    ] : null,
                ]),
            ]);

            $lineBase = (float) $product->price;
            // Coupon discount reduces the product's TAXABLE base (tax computed
            // post-discount), then is also surfaced as the invoice discount.
            $discount = round(min($couponDiscount, $lineBase), 2);
            $netBase  = round($lineBase - $discount, 2);
            $lineTax  = $netBase * ((float) ($product->tax_percent ?? 0) / 100);
            $domainPrice = 0.0;
            if ($domainPricing && in_array($mode, ['register', 'transfer'])) {
                $unit = (float) ($mode === 'register' ? $domainPricing->register_price : $domainPricing->transfer_price);
                $domainPrice = round($unit * $years, 2);
                // Free-domain product: only the first year of a NEW registration is
                // waived — renewals (year 2 onward) and transfers are charged normally.
                if ($mode === 'register' && $product->free_domain) {
                    $domainPrice = max(round($domainPrice - $unit, 2), 0.0);
                }
            }
            $addonsPrice = round((float) $addons->sum(fn ($a) => $a->is_free ? 0 : $a->price), 2);

            // Paid product add-ons: each is its own base + tax line.
            $productAddonsBase = round((float) $productAddons->sum(fn ($a) => (float) $a->price), 2);
            $productAddonsTax  = round((float) $productAddons->sum(
                fn ($a) => (float) $a->price * ((float) ($a->tax_percent ?? 0) / 100)
            ), 2);

            // Configurable options: each selection is its own base + tax line,
            // taxed like the product (snapshot tax_percent = product tax).
            $configBase = round((float) $configSelections->sum(fn ($c) => $c['unit_price'] * $c['quantity']), 2);
            $configTax  = round((float) $configSelections->sum(
                fn ($c) => $c['unit_price'] * $c['quantity'] * ($c['tax_percent'] / 100)
            ), 2);

            // Subtotal stays the gross base (pre-discount); the discount is shown
            // separately (WHMCS-style) and the total nets it out.
            $grossBase = round($lineBase + $domainPrice + $addonsPrice + $productAddonsBase + $configBase, 2);
            $total = round($grossBase - $discount + $lineTax + $productAddonsTax + $configTax, 2);

            // Staff-only manual discount: a flat rebate on top of the coupon,
            // applied to the already-taxed total (not re-taxed) so a quick
            // "knock Tsh X off this order" never has to reason about per-line
            // tax splits. Portal self-service orders never reach this branch.
            $adminDiscount = 0.0;
            if ($isStaff && !empty($data['admin_discount_value'])) {
                $adminDiscount = $data['admin_discount_type'] === 'fixed'
                    ? (float) $data['admin_discount_value']
                    : round($total * ((float) $data['admin_discount_value'] / 100), 2);
                $adminDiscount = round(min($adminDiscount, $total), 2);
                $total = round($total - $adminDiscount, 2);
            }

            $document = Document::withoutGlobalScopes()->create([
                'tenant_id'       => $tenantId,
                'client_id'       => $clientId,
                'type'            => 'invoice',
                'document_number' => app(DocumentNumberService::class)->generate('invoice', $tenantId),
                'date'            => now()->toDateString(),
                'due_date'        => now()->toDateString(),
                'subtotal'        => $grossBase,
                'discount_amount' => round($discount + $adminDiscount, 2),
                'tax_amount'      => round($lineTax + $productAddonsTax + $configTax, 2),
                'total'           => $total,
                'status'          => 'sent',
                'notes'           => ($isStaff ? 'Admin order: new subscription' : 'Portal order: new subscription')
                                     . ($coupon ? " (promo {$coupon->code})" : '')
                                     . ($adminDiscount > 0 ? ' (staff discount applied)' : ''),
            ]);

            $document->items()->create([
                'product_service_id' => $product->id,
                'item_type'          => $product->type,
                'description'        => $product->name . (($data['label'] ?? null) ? " — {$data['label']}" : '')
                                        . ($discount > 0 ? " (promo {$coupon->code})" : ''),
                'quantity'           => 1,
                'price'              => $product->price,
                'discount_type'      => $coupon ? $coupon->type : 'percent',
                'discount_value'     => $coupon ? (float) $coupon->value : 0,
                'tax_percent'        => $product->tax_percent ?? 0,
                'tax_amount'         => round($lineTax, 2),
                'total'              => round($netBase + $lineTax, 2),
            ]);

            if ($adminDiscount > 0) {
                $document->items()->create([
                    'item_type'   => 'service',
                    'description' => 'Staff discount' . (!empty($data['discount_note']) ? " — {$data['discount_note']}" : ''),
                    'quantity'    => 1,
                    'price'       => -$adminDiscount,
                    'tax_percent' => 0,
                    'tax_amount'  => 0,
                    'total'       => -$adminDiscount,
                ]);
            }

            foreach ($productAddons as $addon) {
                $addonTax = round((float) $addon->price * ((float) ($addon->tax_percent ?? 0) / 100), 2);
                $document->items()->create([
                    'item_type'   => 'service',
                    'description' => "Add-on: {$addon->name}" . (($data['label'] ?? null) ? " — {$data['label']}" : ''),
                    'quantity'    => 1,
                    'price'       => $addon->price,
                    'tax_percent' => $addon->tax_percent ?? 0,
                    'tax_amount'  => $addonTax,
                    'total'       => round((float) $addon->price + $addonTax, 2),
                ]);
            }

            foreach ($configSelections as $sel) {
                $selBase = round($sel['unit_price'] * $sel['quantity'], 2);
                $selTax  = round($selBase * ($sel['tax_percent'] / 100), 2);
                $document->items()->create([
                    'item_type'   => 'service',
                    'description' => "Option: {$sel['label']}" . (($data['label'] ?? null) ? " — {$data['label']}" : ''),
                    'quantity'    => $sel['quantity'],
                    'price'       => $sel['unit_price'],
                    'tax_percent' => $sel['tax_percent'],
                    'tax_amount'  => $selTax,
                    'total'       => round($selBase + $selTax, 2),
                ]);
            }

            if ($domainPricing && in_array($mode, ['register', 'transfer'])) {
                $document->items()->create([
                    'item_type'   => 'service',
                    'description' => ucfirst($mode) . " domain {$domain} — {$years} year(s)",
                    'quantity'    => $years,
                    'price'       => round($domainPrice / max($years, 1), 2),
                    'tax_percent' => 0,
                    'tax_amount'  => 0,
                    'total'       => $domainPrice,
                ]);

                foreach ($addons as $addon) {
                    if (!$addon->is_free && (float) $addon->price > 0) {
                        $document->items()->create([
                            'item_type'   => 'service',
                            'description' => "{$addon->name} — {$domain}",
                            'quantity'    => 1,
                            'price'       => $addon->price,
                            'tax_percent' => 0,
                            'tax_amount'  => 0,
                            'total'       => $addon->price,
                        ]);
                    }
                }

                \App\Models\Domain::reviveOrCreate([
                    'tenant_id'            => $tenantId,
                    'client_id'            => $clientId,
                    'registrar_account_id' => app(\App\Services\Registrar\DomainRegistrarManager::class)->accountFor($tenantId)->id,
                    'name'                 => $domain,
                    'status'               => 'pending',
                    'auto_renew'           => true,
                    'epp_auth_info'        => $data['auth_info'] ?? null,
                    'client_subscription_id' => $subscription->id,
                    'meta'                 => [
                        'pending_action'    => $mode,
                        'pending_years'     => $years,
                        'order_document_id' => $document->id,
                        'portal_order'      => !$isStaff,
                        'addons'            => $addons->pluck('name')->values()->all(),
                    ],
                ]);
            }

            // Audit trail for the staff discount (who/how much/why).
            if ($adminDiscount > 0) {
                $meta = $subscription->metadata ?? [];
                $meta['admin_discount'] = [
                    'type'      => $data['admin_discount_type'],
                    'value'     => (float) $data['admin_discount_value'],
                    'amount'    => round($adminDiscount, 2),
                    'note'      => $data['discount_note'] ?? null,
                    'staff_id'  => $user->id,
                ];
                $subscription->update(['metadata' => $meta]);
            }

            // Paid product add-ons: remember what was ordered so payment
            // (DocumentObserver) can attach them to the live service. Snapshot
            // is taken at activation from the current add-on catalog rows.
            if ($productAddons->isNotEmpty()) {
                $meta = $subscription->metadata ?? [];
                $meta['pending_addons'] = [
                    'document_id' => $document->id,
                    'addon_ids'   => $productAddons->pluck('id')->values()->all(),
                ];
                $subscription->update(['metadata' => $meta]);
            }

            // Configurable options: remember the resolved selections so payment
            // (DocumentObserver) can attach them to the live service. Prices are
            // already recomputed from the DB above and snapshotted here.
            if ($configSelections->isNotEmpty()) {
                $meta = $subscription->metadata ?? [];
                $meta['pending_config_options'] = [
                    'document_id' => $document->id,
                    'selections'  => $configSelections->values()->all(),
                ];
                $subscription->update(['metadata' => $meta]);
            }

            // Mark the first cycle as invoiced so the recurring engine doesn't
            // bill it again, and so payment activates this subscription.
            // updateOrCreate: the (tenant, client, product, date) unique key may
            // already hold a historical row (e.g. seeded WHMCS history) — the
            // newest order takes over the linkage so payment activates THIS sub.
            RecurringInvoiceLog::withoutGlobalScopes()->updateOrCreate(
                [
                    'tenant_id'          => $tenantId,
                    'client_id'          => $clientId,
                    'product_service_id' => $product->id,
                    'next_bill_date'     => $start->toDateString(),
                ],
                [
                    'client_subscription_id' => $subscription->id,
                    'document_id'            => $document->id,
                    'invoice_created_at'     => now(),
                    'reminders_sent'         => [],
                ]
            );

            // Consume one coupon use atomically. The conditional UPDATE inside
            // redeem() guards against concurrent orders exceeding max_uses; if it
            // just raced past the cap, abort the whole order so the client isn't
            // charged a discounted total that the coupon can't back.
            if ($coupon && $discount > 0) {
                $ok = app(\App\Services\CouponService::class)
                    ->redeem($coupon, $clientId, $document->id, $discount);
                if (!$ok) {
                    throw new \App\Exceptions\CouponUnavailableException();
                }
            }

            return [$subscription, $document];
        });
        } catch (\App\Exceptions\CouponUnavailableException) {
            return response()->json(['message' => 'This promo code has just reached its usage limit — please try again without it.'], 422);
        }

        // Tell the client about the new invoice (WhatsApp with Pay Now / email /
        // SMS per tenant settings). Best-effort: a delivery failure must not
        // undo an order that already exists.
        try {
            $client = \App\Models\Client::withoutGlobalScopes()->find($clientId);
            if ($client && ($client->phone || $client->email)) {
                $client->notifyNow(new \App\Notifications\InvoiceSentNotification($document));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // Only when the CLIENT placed this themselves — a staff member
        // ordering on a client's behalf already knows about it.
        if (!$isStaff) {
            try {
                $staff = \App\Models\User::withPermission($tenantId, 'orders.create');
                if ($staff->isNotEmpty()) {
                    \Illuminate\Support\Facades\Notification::send(
                        $staff,
                        new \App\Notifications\OrderPlacedNotification($document, $product->name),
                    );
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'data'    => [
                'subscription_id' => $subscription->id,
                'document_id'     => $document->id,
                'document_number' => $document->document_number,
                'total'           => (float) $document->total,
            ],
            'message' => "Order placed — pay invoice {$document->document_number} to activate your service" .
                         ($product->provisioning_type === 'whm_cpanel' ? ' (it will be set up automatically after payment)' : '') . '.',
        ], 201);
    }
}
