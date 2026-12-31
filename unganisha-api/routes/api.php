<?php

use App\Http\Controllers\Admin\AdminClientSearchController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\CurrencyController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\EmailSettingsController as AdminEmailSettingsController;
use App\Http\Controllers\Admin\SmsPackageController;
use App\Http\Controllers\Admin\SmsPurchaseController as AdminSmsPurchaseController;
use App\Http\Controllers\Admin\SmsSettingsController;
use App\Http\Controllers\Admin\PlatformSettingsController;
use App\Http\Controllers\Admin\SubscriptionPlanController;
use App\Http\Controllers\Admin\TemplatesController as AdminTemplatesController;
use App\Http\Controllers\Admin\TenantController;
use App\Http\Controllers\Admin\RoleTemplateController;
use App\Http\Controllers\Admin\TenantPermissionController;
use App\Http\Controllers\Admin\TenantSubscriptionController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\ClientPortalUserController;
use App\Http\Controllers\BroadcastController;
use App\Http\Controllers\McpInternalController;
use App\Http\Controllers\Portal\PortalAuthController;
use App\Http\Controllers\Portal\PortalDashboardController;
use App\Http\Controllers\Portal\PortalDocumentController;
use App\Http\Controllers\Portal\PortalPaymentController;
use App\Http\Controllers\Portal\PortalProfileController;
use App\Http\Controllers\Portal\PortalStatementController;
use App\Http\Controllers\Portal\PortalProductServiceController;
use App\Http\Controllers\Portal\PortalSubscriptionController;
use App\Http\Controllers\EmailSettingsController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\PettyCashController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\BankAccountController;
use App\Http\Controllers\SystemPropertyController;
use App\Http\Controllers\SystemRecordController;
use App\Http\Controllers\SystemRecordExpenseController;
use App\Http\Controllers\SystemVerificationController;
use App\Http\Controllers\SystemVerificationFieldController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\AutomationController;
use App\Http\Controllers\CollectionController;
use App\Http\Controllers\FollowupController;
use App\Http\Controllers\SatisfactionCallController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\BillCategoryController;
use App\Http\Controllers\BillController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\ClientSubscriptionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\NextBillController;
use App\Http\Controllers\PaymentInController;
use App\Http\Controllers\PaymentOutController;
use App\Http\Controllers\InvoicePaymentController;
use App\Http\Controllers\PesapalWebhookController;
use App\Http\Controllers\TenantPesapalWebhookController;
use App\Http\Controllers\ProductServiceController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SmsPurchaseController;
use App\Http\Controllers\StatutoryController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Self-hosted installer — no auth, and the first two steps work with no DB
// connection configured yet (that's the point). Every action re-checks
// isInstalled() itself; this whole surface permanently locks out once a
// tenant exists, so it's inert (and safe) on an already-running instance.
Route::prefix('install')->group(function () {
    Route::get('/status', [\App\Http\Controllers\InstallController::class, 'status']);
    Route::get('/requirements', [\App\Http\Controllers\InstallController::class, 'requirements']);
    Route::post('/database', [\App\Http\Controllers\InstallController::class, 'testDatabase']);
    Route::post('/migrate', [\App\Http\Controllers\InstallController::class, 'migrate']);
    Route::post('/license', [\App\Http\Controllers\InstallController::class, 'checkLicense']);
    Route::post('/tenant', [\App\Http\Controllers\InstallController::class, 'createTenant']);
});

// Public
Route::get('/plans', [SubscriptionController::class, 'plans']);
Route::get('/license-plans', [\App\Http\Controllers\LicensePlanController::class, 'index']);
Route::get('/releases/latest', [\App\Http\Controllers\ReleaseController::class, 'latest']);
Route::get('/license-agreement', [\App\Http\Controllers\LicenseAgreementController::class, 'show']);
Route::post('/license-purchases', [\App\Http\Controllers\LicensePurchaseController::class, 'checkout'])
    ->middleware('throttle:10,1');
Route::get('/license-purchases/{licensePurchase}', [\App\Http\Controllers\LicensePurchaseController::class, 'status']);

// Auth (Public)
Route::post('/auth/register', [RegisterController::class, 'register']);
Route::post('/auth/login', [LoginController::class, 'login']);
Route::post('/auth/forgot-password', [PasswordResetController::class, 'forgotPassword']);
Route::post('/auth/verify-reset-otp', [PasswordResetController::class, 'verifyOtp']);
Route::post('/auth/reset-password', [PasswordResetController::class, 'resetPassword']);
Route::post('/auth/2fa/verify-login', [\App\Http\Controllers\Auth\TwoFactorAuthController::class, 'verifyLogin'])
    ->middleware('throttle:8,1');

// White-label branding by hostname (public)
Route::get('/public/branding', [\App\Http\Controllers\PublicBrandingController::class, 'show']);
Route::get('/public/catalog', [\App\Http\Controllers\PublicCatalogController::class, 'show']);
Route::get('/public/stats', [\App\Http\Controllers\PublicStatsController::class, 'show']);
Route::get('/public/domains/showcase', [\App\Http\Controllers\PublicDomainShowcaseController::class, 'index']);

// Public domain availability search for the moinfo.co.tz search box. Each hit
// costs a live registry call, so it is throttled per IP.
Route::get('/public/domains/check', [\App\Http\Controllers\PublicDomainController::class, 'check'])
    ->middleware('throttle:20,1');
Route::get('/public/domains/suggest', [\App\Http\Controllers\PublicDomainController::class, 'suggest'])
    ->middleware('throttle:30,1');

// Full on-sale TLD list for a dedicated domains/pricing page — a local table
// lookup, no per-request registry call, so a lighter throttle is enough.
Route::get('/public/domains/catalog', [\App\Http\Controllers\PublicDomainController::class, 'catalog'])
    ->middleware('throttle:60,1');

// Portal self-registration (public)
Route::post('/portal/request-otp', [PortalAuthController::class, 'requestOtp']);
Route::post('/portal/verify-register', [PortalAuthController::class, 'verifyAndRegister']);

// Pesapal webhooks (public, no auth)
Route::match(['get', 'post'], '/pesapal/ipn', [PesapalWebhookController::class, 'ipn']);
Route::get('/pesapal/callback', [PesapalWebhookController::class, 'callback']);

// Tenant Pesapal webhooks (public, no auth)
Route::match(['get', 'post'], '/tenant-pesapal/ipn', [TenantPesapalWebhookController::class, 'ipn']);

// Attendance device (HIKVISION) event push — public webhook, token-secured
Route::match(['get', 'post'], '/attendance/device/{token}', [\App\Http\Controllers\DeviceAttendanceController::class, 'capture']);

// MoSMS: client replied "1" to a domain-renewal WhatsApp reminder (public, shared-secret)
Route::post('/webhooks/mosms/renewal-reply', [\App\Http\Controllers\WhatsappRenewalWebhookController::class, 'confirm']);
// MoSMS: any other WhatsApp message from a phone attributed to this tenant (public, shared-secret)
Route::post('/webhooks/mosms/menu', [\App\Http\Controllers\WhatsappRenewalWebhookController::class, 'menu']);
// MoSMS: a message we sent got a real delivery-status update (public, shared-secret)
Route::post('/webhooks/mosms/delivery-status', [\App\Http\Controllers\MosmsDeliveryStatusWebhookController::class, 'update']);

// Meta WhatsApp Cloud API webhook (public, no auth -- verified by hub.verify_token on GET and
// X-Hub-Signature-256 on POST). See docs/whatsapp-coexistence.md.
Route::get('/whatsapp/webhook', [\App\Http\Controllers\WhatsappWebhookController::class, 'verify']);
Route::post('/whatsapp/webhook', [\App\Http\Controllers\WhatsappWebhookController::class, 'receive']);

// Google OAuth callback (public, no auth -- Google redirects the plain browser here; the
// `state` query param it echoes back is a one-time, 10-minute cache token issued by
// GoogleAccountController::redirect(), which is what actually proves this request follows
// a real admin-initiated consent flow for a specific tenant/user).
Route::get('/google-accounts/callback', [\App\Http\Controllers\GoogleAccountController::class, 'callback']);

// Public invoice payment (no auth required)
Route::get('/pay/{document}', [InvoicePaymentController::class, 'show']);
Route::post('/pay/{document}/checkout', [InvoicePaymentController::class, 'checkout']);
Route::get('/pay/{document}/status/{payment}', [InvoicePaymentController::class, 'status']);
Route::get('/pay/status/by-tracking', [InvoicePaymentController::class, 'statusByTracking']);

// Public invoice PDF -- no auth, but requires a valid Laravel signature
// (minted by McpInternalController::publicInvoiceLinks) so a document id
// alone is never enough to fetch someone else's invoice PDF.
Route::get('/invoices/{document}/pdf', [InvoicePaymentController::class, 'publicDownloadPdf'])
    ->middleware('signed')->name('invoices.public-pdf');

// Public receipt PDF -- same reasoning as the invoice PDF route above
// (minted by McpInternalController::getReceiptLinks).
Route::get('/payments-in/{payment}/public-receipt-pdf', [PaymentInController::class, 'publicDownloadReceipt'])
    ->middleware('signed')->name('payments.public-receipt-pdf');

// Public WiFi hotspot voucher checkout (walk-in buyer, no account, no auth)
Route::get('/public/wifi/{router}', [\App\Http\Controllers\Public\WifiCheckoutController::class, 'show']);
Route::post('/public/wifi/{router}/checkout', [\App\Http\Controllers\Public\WifiCheckoutController::class, 'checkout'])
    ->middleware('throttle:10,1');
Route::get('/public/wifi/purchases/{purchase}', [\App\Http\Controllers\Public\WifiCheckoutController::class, 'status']);
Route::get('/public/wifi/{router}/balance', [\App\Http\Controllers\Public\WifiCheckoutController::class, 'balance'])
    ->middleware('throttle:20,1');

// Self-hosted license check-in (no auth — called by an external install, not a logged-in browser)
Route::post('/license/validate', [\App\Http\Controllers\LicenseValidationController::class, 'validate'])
    ->middleware('throttle:30,1');

// Auth (Authenticated, no tenant required)
Route::middleware(['auth:sanctum', 'idle.timeout'])->group(function () {
    Route::post('/auth/logout', [LoginController::class, 'logout']);
    Route::get('/auth/me', [LoginController::class, 'me']);

    // Two-factor authentication (self-service; works for both staff and portal users)
    Route::get('/auth/2fa/status', [\App\Http\Controllers\Auth\TwoFactorAuthController::class, 'status']);
    Route::post('/auth/2fa/enable', [\App\Http\Controllers\Auth\TwoFactorAuthController::class, 'enable']);
    Route::post('/auth/2fa/confirm', [\App\Http\Controllers\Auth\TwoFactorAuthController::class, 'confirm']);
    Route::post('/auth/2fa/disable', [\App\Http\Controllers\Auth\TwoFactorAuthController::class, 'disable']);
    Route::post('/auth/2fa/recovery-codes/regenerate', [\App\Http\Controllers\Auth\TwoFactorAuthController::class, 'regenerateRecoveryCodes']);

    // Push notification device tokens (self-service; works for both staff and portal users)
    Route::post('/device-tokens', [\App\Http\Controllers\DeviceTokenController::class, 'store']);
    Route::delete('/device-tokens', [\App\Http\Controllers\DeviceTokenController::class, 'destroy']);

    // Notifications (available to all authenticated users — tenant + admin)
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllAsRead']);

    // Active currencies (for dropdowns — available to all authenticated users)
    Route::get('/currencies', [CurrencyController::class, 'active']);

    // Subscription (no tenant middleware — expired tenants must access)
    Route::get('/subscription/plans', [SubscriptionController::class, 'plans']);
    Route::get('/subscription/current', [SubscriptionController::class, 'current']);
    Route::get('/license-status', [\App\Http\Controllers\LicenseStatusController::class, 'show']);
    Route::post('/subscription/checkout', [SubscriptionController::class, 'checkout']);
    Route::get('/subscription/history', [SubscriptionController::class, 'history']);
    Route::get('/subscription/{tenantSubscription}/status', [SubscriptionController::class, 'status']);
    Route::get('/subscription/{tenantSubscription}/invoice', [SubscriptionController::class, 'downloadInvoice']);
    Route::post('/subscription/{tenantSubscription}/proof', [SubscriptionController::class, 'uploadProof']);
});

// Super Admin routes (no tenant middleware)
Route::middleware(['auth:sanctum', 'idle.timeout', 'super_admin'])->prefix('admin')->group(function () {
    Route::get('/dashboard', [AdminDashboardController::class, 'summary']);
    Route::apiResource('tenants', TenantController::class)->except(['destroy']);
    Route::patch('/tenants/{tenant}/toggle-active', [TenantController::class, 'toggleActive']);
    Route::post('/tenants/promote-from-client', [TenantController::class, 'promoteFromClient']);
    Route::get('/clients/search', [AdminClientSearchController::class, 'index']);

    // Tenant user management
    Route::get('/tenants/{tenant}/users', [AdminUserController::class, 'index']);
    Route::post('/tenants/{tenant}/users', [AdminUserController::class, 'store']);
    Route::put('/tenants/{tenant}/users/{user}', [AdminUserController::class, 'update']);
    Route::patch('/tenants/{tenant}/users/{user}/toggle-active', [AdminUserController::class, 'toggleActive']);
    Route::post('/tenants/{tenant}/users/{user}/reset-password', [AdminUserController::class, 'resetPassword']);

    // Tenant email settings (super admin)
    Route::get('/tenants/{tenant}/email-settings', [AdminEmailSettingsController::class, 'show']);
    Route::put('/tenants/{tenant}/email-settings', [AdminEmailSettingsController::class, 'update']);
    Route::post('/tenants/{tenant}/email-settings/test', [AdminEmailSettingsController::class, 'test']);

    // Tenant email templates (super admin)
    Route::get('/tenants/{tenant}/templates', [AdminTemplatesController::class, 'show']);
    Route::put('/tenants/{tenant}/templates', [AdminTemplatesController::class, 'update']);

    // Impersonate tenant (as admin) or specific user
    Route::post('/tenants/{tenant}/impersonate', [TenantController::class, 'impersonate']);
    Route::post('/tenants/{tenant}/users/{user}/impersonate', [TenantController::class, 'impersonateUser']);

    // Tenant SMS settings (super admin)
    Route::get('/tenants/{tenant}/sms-settings', [SmsSettingsController::class, 'show']);
    Route::put('/tenants/{tenant}/sms-settings', [SmsSettingsController::class, 'update']);
    Route::post('/tenants/{tenant}/sms-recharge', [SmsSettingsController::class, 'recharge']);
    Route::post('/tenants/{tenant}/sms-deduct', [SmsSettingsController::class, 'deduct']);

    // SMS packages (super admin)
    Route::apiResource('sms-packages', SmsPackageController::class)->except(['show']);

    // Self-hosted licensing (super admin)
    Route::apiResource('licenses', \App\Http\Controllers\Admin\LicenseController::class)->except(['show']);
    Route::post('/licenses/{license}/unbind-domain', [\App\Http\Controllers\Admin\LicenseController::class, 'unbindDomain']);

    // Releases (self-hosted "Check for Updates" catalog)
    Route::apiResource('releases', \App\Http\Controllers\Admin\ReleaseController::class)->except(['show']);

    // Self-hosted license pricing catalog (separate from subscription-plans, which prices MoBilling SaaS itself)
    Route::get('/license-plans', [\App\Http\Controllers\Admin\LicensePlanController::class, 'index']);
    Route::put('/license-plans/{licensePlan}', [\App\Http\Controllers\Admin\LicensePlanController::class, 'update']);

    // SMS purchases (super admin view)
    Route::get('/sms-purchases', [AdminSmsPurchaseController::class, 'index']);

    // Currencies (super admin CRUD)
    Route::apiResource('currencies', CurrencyController::class)->except(['show']);

    // Subscription plans (super admin)
    Route::apiResource('subscription-plans', SubscriptionPlanController::class)->except(['show']);

    // Tenant subscriptions (super admin)
    Route::get('/tenants/{tenant}/subscriptions', [TenantSubscriptionController::class, 'index']);
    Route::post('/tenants/{tenant}/subscriptions/extend', [TenantSubscriptionController::class, 'extend']);

    // Confirm bank transfer payment (super admin)
    Route::post('/subscriptions/{tenantSubscription}/confirm-payment', [TenantController::class, 'confirmSubscriptionPayment']);

    // Platform settings (super admin)
    Route::get('/platform-settings', [PlatformSettingsController::class, 'index']);
    Route::put('/platform-settings', [PlatformSettingsController::class, 'update']);

    // WiFi voucher settlement ledger — platform_collected purchases (super admin)
    Route::get('/wifi-settlements', [\App\Http\Controllers\Admin\WifiSettlementController::class, 'index']);
    Route::get('/wifi-settlements/summary', [\App\Http\Controllers\Admin\WifiSettlementController::class, 'summary']);
    Route::post('/wifi-settlements/{id}/settle', [\App\Http\Controllers\Admin\WifiSettlementController::class, 'settle']);

    // Cross-tenant auto-provisioning holds/failures (super admin)
    Route::get('/provisioning-issues', [\App\Http\Controllers\Admin\ProvisioningIssuesController::class, 'index']);

    // Role templates (super admin)
    Route::get('/role-templates', [RoleTemplateController::class, 'index']);
    Route::get('/role-templates/{type}', [RoleTemplateController::class, 'show']);
    Route::put('/role-templates/{type}', [RoleTemplateController::class, 'update']);

    // Permissions management (super admin)
    Route::get('/permissions', [TenantPermissionController::class, 'allPermissions']);
    Route::get('/permissions/{permission}/tenants', [TenantPermissionController::class, 'permissionTenants']);
    Route::put('/permissions/{permission}/tenants', [TenantPermissionController::class, 'updatePermissionTenants']);
    Route::get('/tenants/{tenant}/permissions', [TenantPermissionController::class, 'tenantPermissions']);
    Route::put('/tenants/{tenant}/permissions', [TenantPermissionController::class, 'updateTenantPermissions']);

    // WhatsApp Business coexistence onboarding (see docs/whatsapp-coexistence.md)
    Route::get('/whatsapp/connection', [\App\Http\Controllers\Admin\WhatsappConnectController::class, 'status']);
    Route::post('/whatsapp/es-log', [\App\Http\Controllers\Admin\WhatsappConnectController::class, 'esLog']);
    Route::post('/whatsapp/es-complete', [\App\Http\Controllers\Admin\WhatsappConnectController::class, 'esComplete']);
    Route::get('/whatsapp/ad-campaign-map', [\App\Http\Controllers\Admin\WhatsappAdCampaignMapController::class, 'index']);
    Route::post('/whatsapp/ad-campaign-map', [\App\Http\Controllers\Admin\WhatsappAdCampaignMapController::class, 'store']);
    Route::delete('/whatsapp/ad-campaign-map/{whatsappAdCampaignMap}', [\App\Http\Controllers\Admin\WhatsappAdCampaignMapController::class, 'destroy']);
});

// Tenant-scoped routes
Route::middleware(['auth:sanctum', 'idle.timeout', 'tenant'])->group(function () {

    // White-label reseller applications (staff review) + tenant wallet (money in/out for reseller tenants)
    Route::middleware('permission:reseller_applications.manage')->prefix('reseller-applications')->group(function () {
        Route::get('/', [\App\Http\Controllers\ResellerApplicationController::class, 'index']);
        Route::get('/{resellerApplication}', [\App\Http\Controllers\ResellerApplicationController::class, 'show']);
        Route::post('/{resellerApplication}/approve', [\App\Http\Controllers\ResellerApplicationController::class, 'approve']);
        Route::post('/{resellerApplication}/reject', [\App\Http\Controllers\ResellerApplicationController::class, 'reject']);
        Route::get('/{resellerApplication}/provision', [\App\Http\Controllers\ResellerApplicationController::class, 'provisionPreview']);
        Route::post('/{resellerApplication}/provision', [\App\Http\Controllers\ResellerApplicationController::class, 'provision']);
        Route::get('/{resellerApplication}/wallet', [\App\Http\Controllers\ResellerApplicationController::class, 'walletShow']);
        Route::post('/{resellerApplication}/wallet/topup', [\App\Http\Controllers\ResellerApplicationController::class, 'walletTopup']);
    });

    // A reseller tenant's OWN admin managing their OWN wallet (self-service Pesapal top-up)
    Route::middleware('permission:credit.manage')->prefix('wallet')->group(function () {
        Route::get('/', [\App\Http\Controllers\TenantWalletController::class, 'show']);
        Route::post('/topup/pesapal', [\App\Http\Controllers\TenantWalletController::class, 'topupPesapal']);
        Route::post('/topup/invoice', [\App\Http\Controllers\TenantWalletController::class, 'topupInvoice']);
        Route::get('/topup/{topup}/invoice', [\App\Http\Controllers\TenantWalletController::class, 'downloadInvoice']);
        Route::get('/topup/{topup}/status', [\App\Http\Controllers\TenantWalletController::class, 'topupStatus']);
    });

    // Clients
    Route::middleware('permission:clients.read')->get('/clients', [ClientController::class, 'index']);
    Route::middleware('permission:clients.read')->get('/clients/stats', [ClientController::class, 'stats']);
    Route::middleware('permission:clients.read')->get('/clients/{client}', [ClientController::class, 'show']);
    Route::middleware('permission:clients.read')->get('/clients/{client}/profile', [ClientController::class, 'profile']);
    Route::middleware('permission:clients.read')->get('/clients/{client}/communications', [ClientController::class, 'communications']);
    Route::middleware('permission:clients.create')->post('/clients', [ClientController::class, 'store']);
    Route::middleware('permission:clients.update')->put('/clients/{client}', [ClientController::class, 'update']);
    Route::middleware('permission:clients.update')->put('/clients/{client}/notes', [ClientController::class, 'updateNotes']);
    Route::middleware('permission:clients.update')->post('/clients/{client}/make-reseller', [ClientController::class, 'makeReseller']);
    Route::middleware('permission:clients.delete')->delete('/clients/{client}', [ClientController::class, 'destroy']);
    Route::middleware('permission:clients.delete')->post('/clients/{client}/merge', [ClientController::class, 'merge']);

    // Client Subscriptions
    Route::middleware('permission:client_subscriptions.read')->get('/client-subscriptions', [ClientSubscriptionController::class, 'index']);
    Route::middleware('permission:client_subscriptions.read')->get('/client-subscriptions-retainers', [ClientSubscriptionController::class, 'retainers']);
    Route::middleware('permission:client_subscriptions.read')->get('/client-subscriptions/{client_subscription}', [ClientSubscriptionController::class, 'show']);
    Route::middleware('permission:client_subscriptions.create')->post('/client-subscriptions', [ClientSubscriptionController::class, 'store']);
    Route::middleware('permission:client_subscriptions.create')->post('/client-subscriptions/bulk', [ClientSubscriptionController::class, 'bulkStore']);
    Route::middleware('permission:client_subscriptions.update')->put('/client-subscriptions/{client_subscription}', [ClientSubscriptionController::class, 'update']);
    Route::middleware('permission:client_subscriptions.create')->post('/client-subscriptions/{client_subscription}/generate-invoice', [ClientSubscriptionController::class, 'generateInvoice']);
    Route::middleware('permission:client_subscriptions.renew')->patch('/client-subscriptions/{client_subscription}/expire-date', [ClientSubscriptionController::class, 'updateExpireDate']);
    Route::middleware('permission:client_subscriptions.delete')->delete('/client-subscriptions/{client_subscription}', [ClientSubscriptionController::class, 'destroy']);

    // Products & Services
    Route::middleware('permission:products.read')->get('/product-services', [ProductServiceController::class, 'index']);
    Route::middleware('permission:products.read')->get('/product-services/{product_service}', [ProductServiceController::class, 'show']);
    Route::middleware('permission:products.read')->get('/products', [ProductServiceController::class, 'products']);
    Route::middleware('permission:products.read')->get('/services', [ProductServiceController::class, 'services']);
    Route::middleware('permission:products.create')->post('/product-services', [ProductServiceController::class, 'store']);
    Route::middleware('permission:products.update')->put('/product-services/{product_service}', [ProductServiceController::class, 'update']);
    Route::middleware('permission:products.update')->post('/product-services/bulk-margin', [ProductServiceController::class, 'bulkMargin']);
    Route::middleware('permission:products.delete')->delete('/product-services/{product_service}', [ProductServiceController::class, 'destroy']);

    // Product Add-ons (paid upsell attachable to products)
    Route::middleware('permission:products.read')->get('/product-addons', [\App\Http\Controllers\ProductAddonController::class, 'index']);
    Route::middleware('permission:products.create')->post('/product-addons', [\App\Http\Controllers\ProductAddonController::class, 'store']);
    Route::middleware('permission:products.update')->put('/product-addons/{product_addon}', [\App\Http\Controllers\ProductAddonController::class, 'update']);
    Route::middleware('permission:products.delete')->delete('/product-addons/{product_addon}', [\App\Http\Controllers\ProductAddonController::class, 'destroy']);

    // Configurable Options (WHMCS-parity option groups attachable to products)
    Route::middleware('permission:products.read')->get('/config-option-groups', [\App\Http\Controllers\ConfigOptionGroupController::class, 'index']);
    Route::middleware('permission:products.create')->post('/config-option-groups', [\App\Http\Controllers\ConfigOptionGroupController::class, 'store']);
    Route::middleware('permission:products.update')->put('/config-option-groups/{config_option_group}', [\App\Http\Controllers\ConfigOptionGroupController::class, 'update']);
    Route::middleware('permission:products.delete')->delete('/config-option-groups/{config_option_group}', [\App\Http\Controllers\ConfigOptionGroupController::class, 'destroy']);

    // Promotions / Coupon codes (WHMCS-parity discount codes attachable to products)
    Route::middleware('permission:products.read')->get('/coupons', [\App\Http\Controllers\CouponController::class, 'index']);
    Route::middleware('permission:products.read')->get('/coupons/{coupon}/redemptions', [\App\Http\Controllers\CouponController::class, 'redemptions']);
    Route::middleware('permission:products.create')->post('/coupons', [\App\Http\Controllers\CouponController::class, 'store']);
    Route::middleware('permission:products.update')->put('/coupons/{coupon}', [\App\Http\Controllers\CouponController::class, 'update']);
    Route::middleware('permission:products.update')->post('/coupons/{coupon}/products', [\App\Http\Controllers\CouponController::class, 'attachProducts']);
    Route::middleware('permission:products.update')->delete('/coupons/{coupon}/products/{productServiceId}', [\App\Http\Controllers\CouponController::class, 'detachProduct']);
    Route::middleware('permission:products.delete')->delete('/coupons/{coupon}', [\App\Http\Controllers\CouponController::class, 'destroy']);

    // Documents
    Route::middleware('permission:documents.read')->get('/documents', [DocumentController::class, 'index']);
    Route::middleware('permission:documents.read')->get('/documents-stats', [DocumentController::class, 'stats']);
    Route::middleware('permission:documents.read')->get('/documents/{document}', [DocumentController::class, 'show']);
    Route::middleware('permission:documents.read')->get('/documents/{document}/public-links', [DocumentController::class, 'publicLinks']);
    Route::middleware('permission:documents.create')->post('/documents', [DocumentController::class, 'store']);
    Route::middleware('permission:documents.update')->put('/documents/{document}', [DocumentController::class, 'update']);
    Route::middleware('permission:documents.delete')->delete('/documents/{document}', [DocumentController::class, 'destroy']);
    Route::middleware('permission:documents.convert')->post('/documents/{document}/convert', [DocumentController::class, 'convert']);
    Route::middleware('permission:documents.download')->get('/documents/{document}/pdf', [DocumentController::class, 'downloadPdf']);
    Route::middleware('permission:documents.send')->post('/documents/{document}/send', [DocumentController::class, 'send']);
    Route::middleware('permission:documents.send')->post('/documents/{document}/send-whatsapp', [DocumentController::class, 'sendWhatsApp']);
    Route::middleware('permission:documents.send')->post('/documents/remind-unpaid', [DocumentController::class, 'remindUnpaid']);
    Route::middleware('permission:documents.create')->post('/documents/merge', [DocumentController::class, 'merge']);
    Route::middleware('permission:documents.send')->patch('/documents/{document}/submit-for-approval', [DocumentController::class, 'submitForApproval']);
    Route::middleware('permission:documents.approve')->patch('/documents/{document}/approve', [DocumentController::class, 'approve']);
    Route::middleware('permission:documents.approve')->patch('/documents/{document}/reject', [DocumentController::class, 'reject']);
    Route::middleware('permission:documents.approve_collection')->post('/documents/bulk-approve-collection', [DocumentController::class, 'bulkApproveForCollection']);
    Route::middleware('permission:documents.approve_collection')->post('/documents/{document}/approve-collection', [DocumentController::class, 'approveForCollection']);
    Route::middleware('permission:documents.update')->patch('/documents/{document}/cancel', [DocumentController::class, 'cancel']);
    Route::middleware('permission:documents.update')->patch('/documents/{document}/uncancel', [DocumentController::class, 'uncancel']);
    Route::middleware('permission:documents.update')->delete('/documents/{document}/items/{item}', [DocumentController::class, 'removeItem']);
    Route::middleware('permission:documents.extend_due_date')->patch('/documents/{document}/due-date', [DocumentController::class, 'updateDueDate']);
    Route::middleware('permission:documents.update')->patch('/documents/{document}/return-to-draft', [DocumentController::class, 'returnToDraft']);

    // Refunds — refund money already paid on an invoice (wallet or external).
    // Gated by payments_in permissions since a refund reverses a payment.
    Route::middleware('permission:payments_in.read')->get('/refunds', [\App\Http\Controllers\RefundController::class, 'index']);
    Route::middleware('permission:payments_in.create')->post('/documents/{invoice}/refunds', [\App\Http\Controllers\RefundController::class, 'store']);

    // Credit Notes — reuse the documents CRUD permissions.
    Route::middleware('permission:documents.read')->get('/credit-notes', [\App\Http\Controllers\CreditNoteController::class, 'index']);
    Route::middleware('permission:documents.read')->get('/credit-notes/{creditNote}', [\App\Http\Controllers\CreditNoteController::class, 'show']);
    Route::middleware('permission:documents.download')->get('/credit-notes/{creditNote}/pdf', [\App\Http\Controllers\CreditNoteController::class, 'downloadPdf']);
    Route::middleware('permission:documents.create')->post('/credit-notes', [\App\Http\Controllers\CreditNoteController::class, 'store']);
    Route::middleware('permission:documents.update')->post('/credit-notes/{creditNote}/issue', [\App\Http\Controllers\CreditNoteController::class, 'issue']);
    Route::middleware('permission:documents.delete')->delete('/credit-notes/{creditNote}', [\App\Http\Controllers\CreditNoteController::class, 'destroy']);

    // Payments In
    Route::middleware('permission:payments_in.read')->get('/payments-in', [PaymentInController::class, 'index']);
    Route::middleware('permission:payments_in.read')->get('/payments-in/{payments_in}', [PaymentInController::class, 'show']);
    Route::middleware('permission:payments_in.create')->post('/payments-in', [PaymentInController::class, 'store']);
    Route::middleware('permission:payments_in.update')->put('/payments-in/{payments_in}', [PaymentInController::class, 'update']);
    Route::middleware('permission:payments_in.delete')->delete('/payments-in/{payments_in}', [PaymentInController::class, 'destroy']);
    // Receive payments (staff: offline bank / mobile-money / lipa namba against unpaid invoices)
    Route::middleware('permission:payments_in.read')->get('/receive-payments/options', [\App\Http\Controllers\ReceivePaymentsController::class, 'options']);
    Route::middleware('permission:payments_in.read')->get('/receive-payments/invoices', [\App\Http\Controllers\ReceivePaymentsController::class, 'invoices']);
    Route::middleware('permission:payments_in.read')->get('/receive-payments/recent', [\App\Http\Controllers\ReceivePaymentsController::class, 'recent']);
    Route::middleware('permission:payments_in.read')->get('/receive-payments/{payment}/proof', [\App\Http\Controllers\ReceivePaymentsController::class, 'proof']);
    Route::middleware('permission:payments_in.create')->post('/receive-payments/parse', [\App\Http\Controllers\ReceivePaymentsController::class, 'parse']);
    Route::middleware('permission:payments_in.create')->post('/receive-payments', [\App\Http\Controllers\ReceivePaymentsController::class, 'store']);
    Route::middleware('permission:payments_in.delete')->delete('/receive-payments/{payment}', [\App\Http\Controllers\ReceivePaymentsController::class, 'undo']);
    Route::middleware('permission:payments_in.resend_receipt')->post('/payments-in/{payments_in}/resend-receipt', [PaymentInController::class, 'resendReceipt']);
    Route::middleware('permission:payments_in.read')->get('/payments-in/{payments_in}/receipt-pdf', [PaymentInController::class, 'downloadReceipt']);

    // Next Bill Schedule
    Route::middleware('permission:client_subscriptions.read')->get('/next-bills', [NextBillController::class, 'index']);

    // Bill Categories
    Route::middleware('permission:bills.read')->get('/bill-categories', [BillCategoryController::class, 'index']);
    Route::middleware('permission:bills.read')->get('/bill-categories/{bill_category}', [BillCategoryController::class, 'show']);
    Route::middleware('permission:bills.create')->post('/bill-categories', [BillCategoryController::class, 'store']);
    Route::middleware('permission:bills.update')->put('/bill-categories/{bill_category}', [BillCategoryController::class, 'update']);
    Route::middleware('permission:bills.delete')->delete('/bill-categories/{bill_category}', [BillCategoryController::class, 'destroy']);

    // Statutory Obligations
    Route::middleware('permission:statutories.read')->get('/statutories', [StatutoryController::class, 'index']);
    Route::middleware('permission:statutories.read')->get('/statutories/{statutory}', [StatutoryController::class, 'show']);
    Route::middleware('permission:statutories.read')->get('/statutory-schedule', [StatutoryController::class, 'schedule']);
    Route::middleware('permission:statutories.create')->post('/statutories', [StatutoryController::class, 'store']);
    Route::middleware('permission:statutories.update')->put('/statutories/{statutory}', [StatutoryController::class, 'update']);
    Route::middleware('permission:statutories.delete')->delete('/statutories/{statutory}', [StatutoryController::class, 'destroy']);

    // Bills (Statutory)
    Route::middleware('permission:bills.read')->get('/bills', [BillController::class, 'index']);
    Route::middleware('permission:bills.read')->get('/bills/{bill}', [BillController::class, 'show']);
    Route::middleware('permission:bills.create')->post('/bills', [BillController::class, 'store']);
    Route::middleware('permission:bills.update')->put('/bills/{bill}', [BillController::class, 'update']);
    Route::middleware('permission:bills.delete')->delete('/bills/{bill}', [BillController::class, 'destroy']);

    // Payments Out
    Route::middleware('permission:payments_out.read')->get('/payments-out', [PaymentOutController::class, 'index']);
    Route::middleware('permission:payments_out.read')->get('/payments-out/{payments_out}', [PaymentOutController::class, 'show']);
    Route::middleware('permission:payments_out.create')->post('/payments-out', [PaymentOutController::class, 'store']);
    Route::middleware('permission:payments_out.update')->put('/payments-out/{payments_out}', [PaymentOutController::class, 'update']);
    Route::middleware('permission:payments_out.delete')->delete('/payments-out/{payments_out}', [PaymentOutController::class, 'destroy']);

    // Expense Categories
    Route::middleware('permission:expense_categories.read')->get('/expense-categories', [ExpenseCategoryController::class, 'index']);
    Route::middleware('permission:expense_categories.read')->get('/expense-categories/{expense_category}', [ExpenseCategoryController::class, 'show']);
    Route::middleware('permission:expense_categories.create')->post('/expense-categories', [ExpenseCategoryController::class, 'store']);
    Route::middleware('permission:expense_categories.update')->put('/expense-categories/{expense_category}', [ExpenseCategoryController::class, 'update']);
    Route::middleware('permission:expense_categories.delete')->delete('/expense-categories/{expense_category}', [ExpenseCategoryController::class, 'destroy']);

    // Expenses
    Route::middleware('permission:expenses.read')->get('/expenses', [ExpenseController::class, 'index']);
    Route::middleware('permission:expenses.read')->get('/expenses/{expense}', [ExpenseController::class, 'show']);
    Route::middleware('permission:expenses.create')->post('/expenses', [ExpenseController::class, 'store']);
    Route::middleware('permission:expenses.update')->put('/expenses/{expense}', [ExpenseController::class, 'update']);
    Route::middleware('permission:expenses.delete')->delete('/expenses/{expense}', [ExpenseController::class, 'destroy']);
    Route::middleware('permission:expenses.approve')->post('/expenses/{expense}/approve', [ExpenseController::class, 'approve']);
    Route::middleware('permission:expenses.approve')->post('/expenses/{expense}/reject', [ExpenseController::class, 'reject']);
    Route::middleware('permission:expenses.approve')->post('/expenses/{expense}/unapprove', [ExpenseController::class, 'unapprove']);
    // Petty cash voucher per expense (download PDF / upload signed copy)
    Route::middleware('permission:expenses.read')->get('/expenses/{expense}/voucher', [ExpenseController::class, 'downloadVoucher']);
    // Recorders (expenses.create) may attach the signed voucher to their own
    // expense — the ownership check lives in the controller.
    Route::middleware('permission:expenses.update,expenses.create')->post('/expenses/{expense}/voucher', [ExpenseController::class, 'uploadVoucher']);

    // Systems (reference list)
    Route::middleware('permission:systems.read')->get('/systems', [SystemController::class, 'index']);
    Route::middleware('permission:systems.read')->get('/systems/{system}', [SystemController::class, 'show']);
    Route::middleware('permission:systems.create')->post('/systems', [SystemController::class, 'store']);
    Route::middleware('permission:systems.update')->put('/systems/{system}', [SystemController::class, 'update']);
    Route::middleware('permission:systems.delete')->delete('/systems/{system}', [SystemController::class, 'destroy']);

    // Bank Accounts (reference list)
    Route::middleware('permission:bank_accounts.read')->get('/bank-accounts', [BankAccountController::class, 'index']);
    Route::middleware('permission:bank_accounts.read')->get('/bank-accounts/{bank_account}', [BankAccountController::class, 'show']);
    Route::middleware('permission:bank_accounts.create')->post('/bank-accounts', [BankAccountController::class, 'store']);
    Route::middleware('permission:bank_accounts.update')->put('/bank-accounts/{bank_account}', [BankAccountController::class, 'update']);
    Route::middleware('permission:bank_accounts.delete')->delete('/bank-accounts/{bank_account}', [BankAccountController::class, 'destroy']);

    // System Properties (reference list)
    Route::middleware('permission:system_properties.read')->get('/system-properties', [SystemPropertyController::class, 'index']);
    Route::middleware('permission:system_properties.read')->get('/system-properties/{system_property}', [SystemPropertyController::class, 'show']);
    Route::middleware('permission:system_properties.create')->post('/system-properties', [SystemPropertyController::class, 'store']);
    Route::middleware('permission:system_properties.update')->put('/system-properties/{system_property}', [SystemPropertyController::class, 'update']);
    Route::middleware('permission:system_properties.delete')->delete('/system-properties/{system_property}', [SystemPropertyController::class, 'destroy']);

    // System Records (the main data-entry CRUD that joins the above)
    Route::middleware('permission:system_records.read')->get('/system-records', [SystemRecordController::class, 'index']);
    Route::middleware('permission:system_records.read')->get('/system-records/{system_record}', [SystemRecordController::class, 'show']);
    Route::middleware('permission:system_records.create')->post('/system-records', [SystemRecordController::class, 'store']);
    Route::middleware('permission:system_records.update')->put('/system-records/{system_record}', [SystemRecordController::class, 'update']);
    Route::middleware('permission:system_records.reconcile')->post('/system-records/{system_record}/toggle-sms-confirmation', [SystemRecordController::class, 'toggleSmsConfirmation']);
    Route::middleware('permission:system_records.reconcile')->post('/system-records/{system_record}/toggle-statement-confirmation', [SystemRecordController::class, 'toggleStatementConfirmation']);
    Route::middleware('permission:system_records.reconcile')->post('/system-records/{system_record}/reconciliation-note', [SystemRecordController::class, 'updateReconciliationNote']);
    Route::middleware('permission:system_records.delete')->delete('/system-records/{system_record}', [SystemRecordController::class, 'destroy']);

    // Withdraw Usage — expenses recorded against a System Records withdraw
    Route::middleware('permission:system_record_expenses.read')->get('/system-record-expenses', [SystemRecordExpenseController::class, 'index']);
    Route::middleware('permission:system_record_expenses.read')->get('/system-record-expenses/{system_record_expense}', [SystemRecordExpenseController::class, 'show']);
    Route::middleware('permission:system_record_expenses.create')->post('/system-record-expenses', [SystemRecordExpenseController::class, 'store']);
    Route::middleware('permission:system_record_expenses.update')->put('/system-record-expenses/{system_record_expense}', [SystemRecordExpenseController::class, 'update']);
    Route::middleware('permission:system_record_expenses.delete')->delete('/system-record-expenses/{system_record_expense}', [SystemRecordExpenseController::class, 'destroy']);

    // Archive — cross-module browse/export of every uploaded file in the system
    Route::middleware('permission:archive.read')->group(function () {
        Route::get('/archive/folders', [\App\Http\Controllers\ArchiveController::class, 'folders']);
        Route::get('/archive/files',   [\App\Http\Controllers\ArchiveController::class, 'files']);
        Route::get('/archive/export',  [\App\Http\Controllers\ArchiveController::class, 'export']);
        Route::get('/archive/download/{source}/{id}/{column}', [\App\Http\Controllers\ArchiveController::class, 'download']);
    });

    Route::middleware('permission:wifi_routers.read')->get('/mikrotik-routers', [\App\Http\Controllers\MikrotikRouterController::class, 'index']);
    Route::middleware('permission:wifi_routers.read')->get('/mikrotik-routers/{mikrotik_router}', [\App\Http\Controllers\MikrotikRouterController::class, 'show']);
    Route::middleware('permission:wifi_routers.create')->post('/mikrotik-routers', [\App\Http\Controllers\MikrotikRouterController::class, 'store']);
    Route::middleware('permission:wifi_routers.update')->put('/mikrotik-routers/{mikrotik_router}', [\App\Http\Controllers\MikrotikRouterController::class, 'update']);
    Route::middleware('permission:wifi_routers.delete')->delete('/mikrotik-routers/{mikrotik_router}', [\App\Http\Controllers\MikrotikRouterController::class, 'destroy']);
    Route::middleware('permission:wifi_routers.update')->post('/mikrotik-routers/{mikrotik_router}/test', [\App\Http\Controllers\MikrotikRouterController::class, 'test']);

    Route::middleware('permission:wifi_plans.read')->get('/wifi-plans', [\App\Http\Controllers\WifiPlanController::class, 'index']);
    Route::middleware('permission:wifi_plans.read')->get('/wifi-plans/{wifi_plan}', [\App\Http\Controllers\WifiPlanController::class, 'show']);
    Route::middleware('permission:wifi_plans.create')->post('/wifi-plans', [\App\Http\Controllers\WifiPlanController::class, 'store']);
    Route::middleware('permission:wifi_plans.update')->put('/wifi-plans/{wifi_plan}', [\App\Http\Controllers\WifiPlanController::class, 'update']);
    Route::middleware('permission:wifi_plans.delete')->delete('/wifi-plans/{wifi_plan}', [\App\Http\Controllers\WifiPlanController::class, 'destroy']);

    Route::middleware('permission:wifi_purchases.read')->get('/wifi-voucher-purchases', [\App\Http\Controllers\WifiVoucherPurchaseController::class, 'index']);
    Route::middleware('permission:wifi_purchases.create')->post('/wifi-voucher-purchases', [\App\Http\Controllers\WifiVoucherPurchaseController::class, 'store']);
    Route::middleware('permission:wifi_purchases.read')->get('/wifi-voucher-purchases/{wifi_voucher_purchase}', [\App\Http\Controllers\WifiVoucherPurchaseController::class, 'show']);
    Route::middleware('permission:wifi_purchases.read')->get('/wifi-voucher-purchases/{wifi_voucher_purchase}/usage', [\App\Http\Controllers\WifiVoucherPurchaseController::class, 'usage']);
    Route::middleware('permission:wifi_purchases.read')->get('/wifi-voucher-purchases/{wifi_voucher_purchase}/message', [\App\Http\Controllers\WifiVoucherPurchaseController::class, 'message']);
    Route::middleware('permission:wifi_purchases.update')->post('/wifi-voucher-purchases/{wifi_voucher_purchase}/resend', [\App\Http\Controllers\WifiVoucherPurchaseController::class, 'resend']);
    Route::middleware('permission:wifi_purchases.update')->post('/wifi-voucher-purchases/{wifi_voucher_purchase}/block', [\App\Http\Controllers\WifiVoucherPurchaseController::class, 'block']);
    Route::middleware('permission:wifi_purchases.update')->post('/wifi-voucher-purchases/{wifi_voucher_purchase}/unblock', [\App\Http\Controllers\WifiVoucherPurchaseController::class, 'unblock']);

    Route::middleware('permission:wifi_purchases.read')->get('/wifi-earnings/summary', [\App\Http\Controllers\WifiEarningsController::class, 'summary']);
    Route::middleware('permission:wifi_purchases.read')->get('/wifi-dashboard-summary', [\App\Http\Controllers\WifiEarningsController::class, 'dashboardSummary']);
    Route::middleware('permission:wifi_purchases.read')->get('/wifi-earnings', [\App\Http\Controllers\WifiEarningsController::class, 'index']);
    Route::middleware('permission:wifi_purchases.read')->post('/wifi-earnings/request-payout', [\App\Http\Controllers\WifiEarningsController::class, 'requestPayout']);

    // System Verifications — admin CRUD on registered systems
    Route::middleware('permission:system_verifications.read')->get('/system-verifications', [SystemVerificationController::class, 'index']);
    Route::middleware('permission:system_verifications.read')->get('/system-verifications/{system_verification}', [SystemVerificationController::class, 'show']);
    Route::middleware('permission:system_verifications.create')->post('/system-verifications', [SystemVerificationController::class, 'store']);
    Route::middleware('permission:system_verifications.update')->put('/system-verifications/{system_verification}', [SystemVerificationController::class, 'update']);
    Route::middleware('permission:system_verifications.delete')->delete('/system-verifications/{system_verification}', [SystemVerificationController::class, 'destroy']);
    Route::middleware('permission:system_verification_reports.read')->get('/system-verifications/{system_verification}/reports', [SystemVerificationController::class, 'listReports']);

    // Staff: see my assigned systems, and submit today's check-in
    Route::middleware('permission:menu.my_verifications')->get('/my-verifications', [SystemVerificationController::class, 'mine']);
    Route::middleware('permission:system_verification_reports.submit')->post('/system-verifications/{system_verification}/reports', [SystemVerificationController::class, 'submitReport']);

    // Admin-defined custom closing figures, beyond the four built-in ones.
    // index is readable by admin OR assigned staff — staff need the labels
    // to render their own submission form, not just admins managing them.
    Route::middleware('permission:system_verifications.read,menu.my_verifications')->get('/system-verification-fields', [SystemVerificationFieldController::class, 'index']);
    Route::middleware('permission:system_verifications.update')->post('/system-verification-fields', [SystemVerificationFieldController::class, 'store']);
    Route::middleware('permission:system_verifications.update')->put('/system-verification-fields/{system_verification_field}', [SystemVerificationFieldController::class, 'update']);
    Route::middleware('permission:system_verifications.update')->delete('/system-verification-fields/{system_verification_field}', [SystemVerificationFieldController::class, 'destroy']);

    // Petty Cash (single pool per tenant)
    Route::middleware('permission:petty_cash.read')->get('/petty-cash', [PettyCashController::class, 'index']);
    Route::middleware('permission:petty_cash.topup')->post('/petty-cash/transactions', [PettyCashController::class, 'storeTransaction']);
    Route::middleware('permission:petty_cash.reconcile')->post('/petty-cash/reconciliations', [PettyCashController::class, 'storeReconciliation']);
    Route::middleware('permission:petty_cash.read')->get('/petty-cash/transactions/{transaction}/voucher', [PettyCashController::class, 'downloadTransactionVoucher']);
    Route::middleware('permission:petty_cash.topup,petty_cash.reconcile')->post('/petty-cash/transactions/{transaction}/voucher', [PettyCashController::class, 'uploadTransactionVoucher']);
    Route::middleware('permission:petty_cash.delete')->delete('/petty-cash/transactions/{transaction}', [PettyCashController::class, 'destroyTransaction']);

    // Dashboard
    Route::middleware('permission:menu.dashboard')->get('/dashboard/summary', [DashboardController::class, 'summary']);

    // Roles & Permissions (tenant)
    Route::middleware('permission:settings.users')->group(function () {
        Route::get('/roles', [RoleController::class, 'index']);
        Route::post('/roles', [RoleController::class, 'store']);
        Route::put('/roles/{role}', [RoleController::class, 'update']);
        Route::delete('/roles/{role}', [RoleController::class, 'destroy']);
    });
    Route::get('/available-permissions', [RoleController::class, 'availablePermissions']);

    // Users (Team)
    Route::get('/users/assignable', [UserController::class, 'assignable']);
    Route::middleware('permission:settings.users')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::patch('/users/{user}/toggle-active', [UserController::class, 'toggleActive']);
        Route::post('/users/{user}/impersonate', [UserController::class, 'impersonate']);
    });

    // Google Contacts sync — connect/disconnect a staff member's Gmail account
    Route::middleware('permission:settings.users')->group(function () {
        Route::get('/settings/google-accounts', [\App\Http\Controllers\GoogleAccountController::class, 'index']);
        Route::get('/settings/google-accounts/redirect', [\App\Http\Controllers\GoogleAccountController::class, 'redirect']);
        Route::put('/settings/google-accounts/{googleAccount}', [\App\Http\Controllers\GoogleAccountController::class, 'update']);
        Route::delete('/settings/google-accounts/{googleAccount}', [\App\Http\Controllers\GoogleAccountController::class, 'destroy']);
    });

    // Active Sessions (staff + client portal logins — visibility into who's
    // still logged in, since Sanctum tokens never expire on their own)
    Route::middleware('permission:settings.users')->group(function () {
        Route::get('/sessions', [\App\Http\Controllers\SessionController::class, 'index']);
        Route::delete('/sessions/{id}', [\App\Http\Controllers\SessionController::class, 'destroy']);
        Route::post('/sessions/revoke-inactive', [\App\Http\Controllers\SessionController::class, 'revokeInactive']);
    });

    // Settings
    Route::put('/settings/company', [SettingsController::class, 'updateCompany']);
    Route::post('/settings/logo', [SettingsController::class, 'uploadLogo']);
    Route::put('/settings/profile', [SettingsController::class, 'updateProfile']);
    Route::get('/settings/reminders', [SettingsController::class, 'getReminderSettings']);
    Route::put('/settings/reminders', [SettingsController::class, 'updateReminderSettings']);
    Route::get('/settings/templates', [SettingsController::class, 'getTemplates']);
    Route::put('/settings/templates', [SettingsController::class, 'updateTemplates']);
    Route::get('/settings/payment-methods', [SettingsController::class, 'getPaymentMethods']);
    Route::put('/settings/payment-methods', [SettingsController::class, 'updatePaymentMethods']);
    Route::get('/settings/subscriptions', [SettingsController::class, 'getSubscriptionSettings']);
    Route::put('/settings/subscriptions', [SettingsController::class, 'updateSubscriptionSettings']);
    Route::get('/settings/late-fee', [SettingsController::class, 'getLateFeeSettings']);
    Route::put('/settings/late-fee', [SettingsController::class, 'updateLateFeeSettings']);
    Route::get('/settings/late-fee/count', [SettingsController::class, 'getLateFeeCount']);
    Route::post('/settings/late-fee/revert', [SettingsController::class, 'revertLateFees']);
    Route::get('/settings/pesapal', [SettingsController::class, 'getPesapal']);
    Route::put('/settings/pesapal', [SettingsController::class, 'updatePesapal']);
    Route::get('/settings/whatsapp', [SettingsController::class, 'getWhatsApp']);
    Route::put('/settings/whatsapp', [SettingsController::class, 'updateWhatsApp']);
    Route::get('/settings/mosms', [\App\Http\Controllers\MosmsController::class, 'status']);
    Route::post('/settings/mosms/link', [\App\Http\Controllers\MosmsController::class, 'link']);
    Route::post('/settings/mosms/register', [\App\Http\Controllers\MosmsController::class, 'register']);
    Route::delete('/settings/mosms', [\App\Http\Controllers\MosmsController::class, 'unlink']);
    Route::post('/settings/mosms/test', [\App\Http\Controllers\MosmsController::class, 'sendTest']);
    Route::get('/settings/mosms/packages', [\App\Http\Controllers\MosmsController::class, 'packages']);
    Route::post('/settings/mosms/purchase', [\App\Http\Controllers\MosmsController::class, 'purchase']);

    // Email settings (tenant admin)
    Route::get('/settings/email', [EmailSettingsController::class, 'show']);
    Route::put('/settings/email', [EmailSettingsController::class, 'update']);
    Route::post('/settings/email/test', [EmailSettingsController::class, 'test']);

    // Collection
    Route::middleware('permission:menu.collection')->get('/collection/dashboard', [CollectionController::class, 'dashboard']);

    // Follow-ups
    Route::middleware('permission:menu.followups')->group(function () {
        Route::get('/followups/dashboard', [FollowupController::class, 'dashboard']);
        Route::get('/followups/unassigned', [FollowupController::class, 'unassigned']);
        Route::post('/followups/bulk-assign', [FollowupController::class, 'bulkAssign']);
        Route::post('/followups/summary', [FollowupController::class, 'summary']);
        Route::get('/followups/staff-performance', [FollowupController::class, 'staffPerformance']);
        Route::get('/followups', [FollowupController::class, 'index']);
        Route::post('/followups', [FollowupController::class, 'store']);
        Route::post('/followups/{followup}/log-call', [FollowupController::class, 'logCall'])->middleware('permission:field_visits.log');
        Route::patch('/followups/{followup}/cancel', [FollowupController::class, 'cancel']);
        // Reassign is a true admin action (takes work away from whoever has it) — gated behind
        // documents.approve_collection on top of the group's menu.followups, same double-gate pattern as log-call.
        Route::patch('/followups/{followup}/reassign', [FollowupController::class, 'reassign'])->middleware('permission:followups.reassign');
        Route::get('/followups/client/{clientId}', [FollowupController::class, 'clientHistory']);
        Route::get('/collection-assignments', [\App\Http\Controllers\CollectionAssignmentController::class, 'index']);
        Route::post('/collection-assignments/bulk-mark-paid', [\App\Http\Controllers\CollectionAssignmentController::class, 'bulkMarkPaid']);
        Route::post('/collection-assignments/{id}/mark-paid', [\App\Http\Controllers\CollectionAssignmentController::class, 'markPaid']);
    });

    // Satisfaction Calls
    Route::middleware('permission:menu.satisfaction_calls')->group(function () {
        Route::get('/satisfaction-calls/dashboard', [SatisfactionCallController::class, 'dashboard']);
        Route::get('/satisfaction-calls', [SatisfactionCallController::class, 'index']);
        Route::get('/satisfaction-calls/client/{clientId}', [SatisfactionCallController::class, 'clientHistory']);
        Route::middleware('permission:satisfaction_calls.log')->post('/satisfaction-calls/{satisfactionCall}/log-call', [SatisfactionCallController::class, 'logCall']);
        Route::middleware('permission:satisfaction_calls.reschedule')->patch('/satisfaction-calls/{satisfactionCall}/reschedule', [SatisfactionCallController::class, 'reschedule']);
        Route::middleware('permission:satisfaction_calls.cancel')->patch('/satisfaction-calls/{satisfactionCall}/cancel', [SatisfactionCallController::class, 'cancel']);
        Route::middleware('permission:satisfaction_calls.assign')->patch('/satisfaction-calls/{satisfactionCall}/assign', [SatisfactionCallController::class, 'assign']);
        Route::get('/satisfaction-calls/appointments', [SatisfactionCallController::class, 'appointments']);
        Route::patch('/satisfaction-calls/{satisfactionCall}/appointment', [SatisfactionCallController::class, 'updateAppointment']);
    });

    // Automation
    Route::middleware('permission:menu.automation')->prefix('automation')->group(function () {
        Route::get('/summary', [AutomationController::class, 'summary']);
        Route::get('/cron-logs', [AutomationController::class, 'cronLogs']);
        Route::get('/communication-logs', [AutomationController::class, 'communicationLogs']);
        Route::get('/upcoming-reminders', [AutomationController::class, 'upcomingReminders']);
        Route::get('/upcoming-reminders/export', [AutomationController::class, 'exportUpcomingReminders']);
    });

    // Reports
    Route::prefix('reports')->group(function () {
        Route::middleware('permission:reports.revenue')->get('/revenue-summary', [ReportController::class, 'revenueSummary']);
        Route::middleware('permission:reports.aging')->get('/outstanding-aging', [ReportController::class, 'outstandingAging']);
        Route::middleware('permission:reports.client_statement')->get('/client-statement', [ReportController::class, 'clientStatement']);
        Route::middleware('permission:reports.payment_collection')->get('/payment-collection', [ReportController::class, 'paymentCollection']);
        Route::middleware('permission:reports.expense')->get('/expense-report', [ReportController::class, 'expenseReport']);
        Route::middleware('permission:reports.system_records')->get('/system-records-report', [ReportController::class, 'systemRecordsReport']);
        Route::middleware('permission:reports.balance_statement')->get('/bank-balance-statement', [ReportController::class, 'bankBalanceStatement']);
        Route::middleware('permission:reports.balance_statement')->get('/bank-balance-statement/pdf', [ReportController::class, 'bankBalanceStatementPdf']);
        Route::middleware('permission:reports.system_verifications')->get('/system-verifications-report', [ReportController::class, 'systemVerificationsReport']);
        Route::middleware('permission:reports.profit_loss')->get('/profit-loss', [ReportController::class, 'profitLoss']);
        Route::middleware('permission:reports.statutory')->get('/statutory-compliance', [ReportController::class, 'statutoryCompliance']);
        Route::middleware('permission:reports.subscription')->get('/subscription-report', [ReportController::class, 'subscriptionReport']);
        Route::middleware('permission:reports.collection')->get('/collection-effectiveness', [ReportController::class, 'collectionEffectiveness']);
        Route::middleware('permission:reports.satisfaction')->get('/satisfaction-calls', [ReportController::class, 'satisfactionReport']);
        Route::middleware('permission:reports.communication')->get('/communication-log', [ReportController::class, 'communicationLog']);
    });

    // Broadcasts (mass email/SMS to all clients — gated: was open to any user)
    Route::middleware('permission:menu.broadcast')->group(function () {
        Route::get('/broadcasts', [BroadcastController::class, 'index']);
        Route::get('/broadcasts/mosms-contacts', [BroadcastController::class, 'mosmsContacts']);
        Route::post('/broadcasts/preview', [BroadcastController::class, 'preview']);
        Route::post('/broadcasts/test', [BroadcastController::class, 'sendTest']);
        Route::post('/broadcasts', [BroadcastController::class, 'send']);
        Route::get('/broadcasts/{broadcast}/recipients', [BroadcastController::class, 'recipients']);
        Route::get('/broadcasts/{broadcast}/delivery-report', [BroadcastController::class, 'deliveryReport']);
        Route::post('/broadcasts/{broadcast}/resend-failed', [BroadcastController::class, 'resendFailed']);
    });

    // WhatsApp Campaigns
    Route::middleware('permission:whatsapp_campaigns.read')->get('/whatsapp-campaigns', [\App\Http\Controllers\WhatsappCampaignController::class, 'index']);
    Route::middleware('permission:whatsapp_campaigns.read')->get('/whatsapp-campaigns/{whatsappCampaign}/payers', [\App\Http\Controllers\WhatsappCampaignController::class, 'payers']);
    Route::middleware('permission:whatsapp_campaigns.create')->post('/whatsapp-campaigns', [\App\Http\Controllers\WhatsappCampaignController::class, 'store']);
    Route::middleware('permission:whatsapp_campaigns.update')->put('/whatsapp-campaigns/{whatsappCampaign}', [\App\Http\Controllers\WhatsappCampaignController::class, 'update']);
    Route::middleware('permission:whatsapp_campaigns.delete')->delete('/whatsapp-campaigns/{whatsappCampaign}', [\App\Http\Controllers\WhatsappCampaignController::class, 'destroy']);

    // Marketing Services (shared picklist for field visits & whatsapp contacts)
    Route::middleware('permission:marketing_services.read')->get('/marketing-services', [\App\Http\Controllers\MarketingServiceController::class, 'index']);
    Route::middleware('permission:marketing_services.create')->post('/marketing-services', [\App\Http\Controllers\MarketingServiceController::class, 'store']);
    Route::middleware('permission:marketing_services.update')->put('/marketing-services/{marketingService}', [\App\Http\Controllers\MarketingServiceController::class, 'update']);
    Route::middleware('permission:marketing_services.delete')->delete('/marketing-services/{marketingService}', [\App\Http\Controllers\MarketingServiceController::class, 'destroy']);
    Route::middleware('permission:marketing_services.update')->post('/marketing-services/reorder', [\App\Http\Controllers\MarketingServiceController::class, 'reorder']);

    // WhatsApp Contacts (Marketing Pipeline)
    Route::middleware('permission:whatsapp_contacts.read')->get('/whatsapp-contacts/stats', [\App\Http\Controllers\WhatsappContactController::class, 'stats']);
    Route::middleware('permission:whatsapp_contacts.read')->get('/whatsapp-contacts', [\App\Http\Controllers\WhatsappContactController::class, 'index']);
    Route::middleware('permission:whatsapp_contacts.create')->post('/whatsapp-contacts', [\App\Http\Controllers\WhatsappContactController::class, 'store']);
    Route::middleware('permission:whatsapp_contacts.view_all')->post('/whatsapp-contacts/claim-bulk', [\App\Http\Controllers\WhatsappContactController::class, 'claimBulk']);
    Route::middleware('permission:whatsapp_contacts.update')->put('/whatsapp-contacts/{whatsappContact}', [\App\Http\Controllers\WhatsappContactController::class, 'update']);
    Route::middleware('permission:whatsapp_contacts.delete')->delete('/whatsapp-contacts/{whatsappContact}', [\App\Http\Controllers\WhatsappContactController::class, 'destroy']);
    Route::middleware('permission:whatsapp_contacts.convert')->post('/whatsapp-contacts/{whatsappContact}/convert', [\App\Http\Controllers\WhatsappContactController::class, 'convertToClient']);
    Route::middleware('permission:whatsapp_contacts.update')->post('/whatsapp-contacts/{whatsappContact}/claim', [\App\Http\Controllers\WhatsappContactController::class, 'claim']);
    Route::middleware('permission:whatsapp_contacts.update')->post('/whatsapp-contacts/{whatsappContact}/unclaim', [\App\Http\Controllers\WhatsappContactController::class, 'unclaim']);
    Route::middleware('permission:whatsapp_contacts.view_all')->post('/whatsapp-contacts/{whatsappContact}/assign', [\App\Http\Controllers\WhatsappContactController::class, 'assign']);
    Route::middleware('permission:whatsapp_contacts.messages')->get('/whatsapp-contacts/{whatsappContact}/messages', [\App\Http\Controllers\WhatsappContactController::class, 'messages']);
    Route::middleware('permission:whatsapp_contacts.messages')->get('/whatsapp-messages/{whatsappMessage}/media', [\App\Http\Controllers\WhatsappContactController::class, 'media']);
    Route::middleware('permission:whatsapp_contacts.log')->get('/whatsapp-followup-calendar', [\App\Http\Controllers\WhatsappFollowupController::class, 'calendar']);
    Route::middleware('permission:whatsapp_contacts.log')->get('/whatsapp-followup-log', [\App\Http\Controllers\WhatsappFollowupController::class, 'log']);
    Route::middleware('permission:whatsapp_contacts.log')->get('/whatsapp-call-queue', [\App\Http\Controllers\WhatsappFollowupController::class, 'callQueue']);
    Route::middleware('permission:whatsapp_contacts.log')->get('/whatsapp-contacts/{whatsappContact}/followups', [\App\Http\Controllers\WhatsappFollowupController::class, 'index']);
    Route::middleware('permission:whatsapp_contacts.log')->post('/whatsapp-contacts/{whatsappContact}/followups', [\App\Http\Controllers\WhatsappFollowupController::class, 'store']);
    Route::middleware('permission:whatsapp_contacts.log')->put('/whatsapp-contacts/{whatsappContact}/followups/{followup}', [\App\Http\Controllers\WhatsappFollowupController::class, 'update']);
    Route::middleware('permission:whatsapp_contacts.log')->post('/whatsapp-contacts/{whatsappContact}/opt-out', [\App\Http\Controllers\WhatsappFollowupController::class, 'optOut']);
    Route::middleware('permission:whatsapp_contacts.log')->post('/whatsapp-contacts/{whatsappContact}/opt-in', [\App\Http\Controllers\WhatsappFollowupController::class, 'optIn']);
    Route::middleware('permission:whatsapp_contacts.log')->delete('/whatsapp-contacts/{whatsappContact}/followups/{followup}', [\App\Http\Controllers\WhatsappFollowupController::class, 'destroy']);

    // ── Hosting (WHM/cPanel provisioning) ────────────────────────────────────
    Route::middleware('permission:hosting.settings')->group(function () {
        Route::get('/servers',                    [\App\Http\Controllers\ServerController::class, 'index']);
        Route::post('/servers',                   [\App\Http\Controllers\ServerController::class, 'store']);
        Route::put('/servers/{server}',           [\App\Http\Controllers\ServerController::class, 'update']);
        Route::delete('/servers/{server}',        [\App\Http\Controllers\ServerController::class, 'destroy']);
        Route::post('/servers/{server}/test',     [\App\Http\Controllers\ServerController::class, 'test']);
        Route::get('/servers/{server}/packages',  [\App\Http\Controllers\ServerController::class, 'packages']);
        Route::get('/servers/{server}/packages-detailed', [\App\Http\Controllers\ServerController::class, 'packagesDetailed']);
        Route::get('/servers/{server}/health',    [\App\Http\Controllers\ServerController::class, 'health']);
        Route::post('/servers/{server}/packages', [\App\Http\Controllers\ServerController::class, 'storePackage']);
        Route::put('/servers/{server}/packages/{package}', [\App\Http\Controllers\ServerController::class, 'updatePackage']);
        Route::delete('/servers/{server}/packages/{package}', [\App\Http\Controllers\ServerController::class, 'destroyPackage']);
    });
    Route::middleware('permission:hosting.read,linode.read')->get('/infrastructure-overview', [\App\Http\Controllers\InfrastructureOverviewController::class, 'index']);
    Route::middleware('permission:client_subscriptions.delete')->post('/infrastructure-overview/fix-duplicate-billing', [\App\Http\Controllers\InfrastructureOverviewController::class, 'fixDuplicateBilling']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts', [\App\Http\Controllers\HostingAccountController::class, 'index']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts-stats', [\App\Http\Controllers\HostingAccountController::class, 'stats']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/held', [\App\Http\Controllers\HostingAccountController::class, 'held']);
    Route::middleware('permission:hosting.create')->post('/hosting-accounts/held/{clientSubscription}/retry', [\App\Http\Controllers\HostingAccountController::class, 'retryHeld']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/discover', [\App\Http\Controllers\HostingAccountController::class, 'discover']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/subdomains', [\App\Http\Controllers\HostingAccountController::class, 'subdomains']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/bandwidth-usage', [\App\Http\Controllers\HostingAccountController::class, 'bandwidthUsage']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/disk-usage', [\App\Http\Controllers\HostingAccountController::class, 'diskUsage']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/backup-status', [\App\Http\Controllers\HostingAccountController::class, 'backupStatus']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/email-accounts', [\App\Http\Controllers\HostingAccountController::class, 'emailAccounts']);
    Route::middleware('permission:hosting.change_package')->post('/hosting-accounts/email-accounts', [\App\Http\Controllers\HostingAccountController::class, 'storeEmailAccount']);
    Route::middleware('permission:hosting.change_package')->post('/hosting-accounts/email-accounts/password', [\App\Http\Controllers\HostingAccountController::class, 'changeEmailPassword']);
    Route::middleware('permission:hosting.suspend')->post('/hosting-accounts/email-accounts/toggle-suspension', [\App\Http\Controllers\HostingAccountController::class, 'toggleEmailSuspension']);
    Route::middleware('permission:hosting.terminate')->post('/hosting-accounts/email-accounts/delete', [\App\Http\Controllers\HostingAccountController::class, 'deleteEmailAccount']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/mysql-databases', [\App\Http\Controllers\HostingAccountController::class, 'mysqlDatabases']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/dns-zone', [\App\Http\Controllers\HostingAccountController::class, 'dnsZone']);
    Route::middleware('permission:hosting.change_package')->post('/hosting-accounts/dns-zone', [\App\Http\Controllers\HostingAccountController::class, 'addDnsRecord']);
    Route::middleware('permission:hosting.change_package')->put('/hosting-accounts/dns-zone', [\App\Http\Controllers\HostingAccountController::class, 'editDnsRecord']);
    Route::middleware('permission:hosting.change_package')->delete('/hosting-accounts/dns-zone', [\App\Http\Controllers\HostingAccountController::class, 'removeDnsRecord']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/cron-jobs', [\App\Http\Controllers\HostingAccountController::class, 'cronJobs']);
    Route::middleware('permission:hosting.change_package')->post('/hosting-accounts/cron-jobs', [\App\Http\Controllers\HostingAccountController::class, 'storeCronJob']);
    Route::middleware('permission:hosting.change_package')->put('/hosting-accounts/cron-jobs', [\App\Http\Controllers\HostingAccountController::class, 'updateCronJob']);
    Route::middleware('permission:hosting.change_package')->delete('/hosting-accounts/cron-jobs', [\App\Http\Controllers\HostingAccountController::class, 'destroyCronJob']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/php-versions', [\App\Http\Controllers\HostingAccountController::class, 'phpVersions']);
    Route::middleware('permission:hosting.change_package')->put('/hosting-accounts/php-versions', [\App\Http\Controllers\HostingAccountController::class, 'updatePhpVersion']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/ftp-accounts', [\App\Http\Controllers\HostingAccountController::class, 'ftpAccounts']);
    Route::middleware('permission:hosting.change_package')->post('/hosting-accounts/ftp-accounts', [\App\Http\Controllers\HostingAccountController::class, 'storeFtpAccount']);
    Route::middleware('permission:hosting.change_package')->put('/hosting-accounts/ftp-accounts/password', [\App\Http\Controllers\HostingAccountController::class, 'updateFtpAccountPassword']);
    Route::middleware('permission:hosting.terminate')->delete('/hosting-accounts/ftp-accounts', [\App\Http\Controllers\HostingAccountController::class, 'destroyFtpAccount']);
    Route::middleware('permission:hosting.create')->post('/hosting-accounts/import', [\App\Http\Controllers\HostingAccountController::class, 'import']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/{hostingAccount}/logs', [\App\Http\Controllers\HostingAccountController::class, 'logs']);
    Route::middleware('permission:hosting.read')->get('/hosting-accounts/{hostingAccount}/invoice-preview', [\App\Http\Controllers\HostingAccountController::class, 'invoicePreview']);
    Route::middleware('permission:documents.create')->post('/hosting-accounts/{hostingAccount}/generate-invoice', [\App\Http\Controllers\HostingAccountController::class, 'generateInvoice']);
    Route::middleware('permission:hosting.create')->post('/client-subscriptions/{clientSubscription}/provision', [\App\Http\Controllers\HostingAccountController::class, 'provision']);
    Route::middleware('permission:hosting.create')->post('/hosting-accounts/{hostingAccount}/retry', [\App\Http\Controllers\HostingAccountController::class, 'retry']);
    Route::middleware('permission:hosting.suspend')->post('/hosting-accounts/{hostingAccount}/suspend', [\App\Http\Controllers\HostingAccountController::class, 'suspend']);
    Route::middleware('permission:hosting.suspend')->post('/hosting-accounts/{hostingAccount}/unsuspend', [\App\Http\Controllers\HostingAccountController::class, 'unsuspend']);
    Route::middleware('permission:hosting.terminate')->post('/hosting-accounts/{hostingAccount}/terminate', [\App\Http\Controllers\HostingAccountController::class, 'terminate']);
    Route::middleware('permission:hosting.terminate')->post('/hosting-accounts/{hostingAccount}/cancel-dead-record', [\App\Http\Controllers\HostingAccountController::class, 'cancelDeadRecord']);
    Route::middleware('permission:hosting.change_package')->post('/hosting-accounts/{hostingAccount}/change-package', [\App\Http\Controllers\HostingAccountController::class, 'changePackage']);
    Route::middleware('permission:hosting.sso')->post('/hosting-accounts/{hostingAccount}/sso', [\App\Http\Controllers\HostingAccountController::class, 'sso']);
    Route::middleware('permission:hosting.change_package')->post('/hosting-accounts/{hostingAccount}/password', [\App\Http\Controllers\HostingServiceController::class, 'changePassword']);
    Route::middleware('permission:hosting.change_package')->post('/hosting-accounts/{hostingAccount}/contact-email', [\App\Http\Controllers\HostingServiceController::class, 'changeContactEmail']);
    Route::middleware('permission:hosting.suspend')->post('/hosting-accounts/{hostingAccount}/clear-bandwidth-suspension', [\App\Http\Controllers\HostingServiceController::class, 'clearBandwidthSuspension']);
    Route::middleware('permission:hosting.change_package')->post('/hosting-accounts/{hostingAccount}/reset-welcome', [\App\Http\Controllers\HostingServiceController::class, 'resetPasswordAndWelcome']);
    Route::middleware('permission:hosting.read')->post('/hosting-accounts/{hostingAccount}/refresh-usage', [\App\Http\Controllers\HostingServiceController::class, 'refreshUsage']);

    // Admin service management (WHMCS Client Profile → Products/Services)
    Route::middleware('permission:client_subscriptions.read')->get('/hosting-services', [\App\Http\Controllers\HostingServiceController::class, 'forClient']);
    Route::middleware('permission:client_subscriptions.read')->get('/hosting-services/{clientSubscription}', [\App\Http\Controllers\HostingServiceController::class, 'show']);
    Route::middleware('permission:client_subscriptions.update')->put('/hosting-services/{clientSubscription}', [\App\Http\Controllers\HostingServiceController::class, 'update']);
    Route::middleware('permission:client_subscriptions.update')->post('/hosting-services/{clientSubscription}/transfer-ownership', [\App\Http\Controllers\HostingServiceController::class, 'transferOwnership']);
    Route::middleware('permission:client_subscriptions.read')->get('/hosting-services/{clientSubscription}/upgrade-options', [\App\Http\Controllers\HostingServiceController::class, 'upgradeOptions']);
    Route::middleware('permission:client_subscriptions.update')->post('/hosting-services/{clientSubscription}/upgrade', [\App\Http\Controllers\HostingServiceController::class, 'upgrade']);
    Route::middleware('permission:client_subscriptions.update')->post('/hosting-services/{clientSubscription}/revert-pay-later-upgrade', [\App\Http\Controllers\HostingServiceController::class, 'revertPayLaterUpgrade']);
    Route::middleware('permission:client_subscriptions.update')->post('/hosting-services/{clientSubscription}/resend-welcome', [\App\Http\Controllers\HostingServiceController::class, 'resendWelcome']);
    Route::middleware('permission:client_subscriptions.update')->post('/hosting-services/{clientSubscription}/send-message', [\App\Http\Controllers\HostingServiceController::class, 'sendMessage']);

    // ── Domains (.tz registrar) ──────────────────────────────────────────────
    // Must be registered before the /domains/{domain} route below — otherwise
    // Laravel matches {domain} first and tries (and fails) to resolve a
    // Domain model named "registry-gap".
    Route::middleware('permission:domains.create')->get('/domains/registry-gap', [\App\Http\Controllers\DomainController::class, 'registryGap']);
    Route::middleware('permission:domains.read')->group(function () {
        Route::get('/domains/check',            [\App\Http\Controllers\DomainController::class, 'check']);
        Route::get('/domains/suggest',          [\App\Http\Controllers\DomainController::class, 'suggest'])->middleware('throttle:60,1,domain-suggest');
        Route::get('/domains/whois',            [\App\Http\Controllers\DomainController::class, 'whois']);
        Route::get('/domains/stats',            [\App\Http\Controllers\DomainController::class, 'stats']);
        Route::get('/domains/activity-log',     [\App\Http\Controllers\DomainController::class, 'activityLog']);
        Route::get('/domains/registrar-credit', [\App\Http\Controllers\DomainController::class, 'registrarCredit']);
        Route::get('/domains/ssl-expiry',       [\App\Http\Controllers\DomainController::class, 'sslExpiry']);
        Route::get('/domains/dns-servers',      [\App\Http\Controllers\DomainController::class, 'dnsServers']);
        Route::get('/registrar-credit-transfers', [\App\Http\Controllers\RegistrarCreditTransferController::class, 'index']);
        Route::get('/domains',                  [\App\Http\Controllers\DomainController::class, 'index']);
        Route::get('/domains/{domain}',         [\App\Http\Controllers\DomainController::class, 'show']);
        Route::get('/domains/{domain}/logs',    [\App\Http\Controllers\DomainController::class, 'logs']);
        Route::post('/domains/{domain}/sync',   [\App\Http\Controllers\DomainController::class, 'sync']);
        Route::get('/domains/{domain}/registrar-info', [\App\Http\Controllers\DomainController::class, 'registrarInfo'])->middleware('throttle:30,1,staff-domain-registrar-info');
    });
    // Name.com (nameserver management for linked domains). Reuses the existing domain permissions.
    Route::middleware('permission:domains.settings')->prefix('namecom')->group(function () {
        Route::get('/account', [\App\Http\Controllers\NameComController::class, 'account']);
        Route::put('/account', [\App\Http\Controllers\NameComController::class, 'saveAccount'])->middleware('throttle:10,1,namecom-account');
        Route::delete('/account', [\App\Http\Controllers\NameComController::class, 'deleteAccount']);
        Route::post('/account/test', [\App\Http\Controllers\NameComController::class, 'test'])->middleware('throttle:10,1,namecom-test');
        $nc = \App\Http\Controllers\NameComController::class;
        Route::get('/accounts', [$nc, 'accountList']);
        Route::post('/accounts', [$nc, 'storeAccount'])->middleware('throttle:10,1');
        Route::put('/accounts/{account}', [$nc, 'updateAccount'])->middleware('throttle:10,1');
        Route::delete('/accounts/{account}', [$nc, 'destroyAccount']);
        Route::post('/accounts/{account}/test', [$nc, 'testAccount'])->middleware('throttle:10,1');
    });
    Route::middleware('permission:domains.settings')->prefix('namecom')->group(function () {
        $c = \App\Http\Controllers\NameComSalesController::class;
        Route::get('/settings', [$c, 'settings']);
        Route::put('/settings', [$c, 'saveSettings'])->middleware('throttle:20,1');
        Route::get('/tlds', [$c, 'tlds']);
        Route::post('/tlds/sync', [$c, 'sync'])->middleware('throttle:6,60,namecom-sync');
        Route::post('/tlds/ack', [$c, 'ackChanges']);
        Route::post('/tlds/recompute', [$c, 'recompute'])->middleware('throttle:10,1');
        Route::put('/tlds/{tld}', [$c, 'updateTld'])->where('tld', '[a-z.]+')->middleware('throttle:120,1');
    });
    Route::middleware('permission:domains.create')->prefix('namecom')->group(function () {
        Route::get('/registration/{domain}', [\App\Http\Controllers\NameComSalesController::class, 'registrationPreview'])->middleware('throttle:30,1,namecom-regprev');
        Route::post('/registration/{domain}', [\App\Http\Controllers\NameComSalesController::class, 'register'])->middleware('throttle:20,1,namecom-register');

        Route::get('/domains', [\App\Http\Controllers\NameComController::class, 'domains'])->middleware('throttle:12,1,namecom-import');
        Route::post('/link', [\App\Http\Controllers\NameComController::class, 'link'])->middleware('throttle:60,1,namecom-link');
        Route::get('/account-options', [\App\Http\Controllers\NameComController::class, 'accountOptions']);
        Route::post('/link-matched', [\App\Http\Controllers\NameComController::class, 'linkMatched'])->middleware('throttle:30,1,namecom-linkmatched');
    });
    // Bulk refresh + public registrar lookup (staff only; chunked, read-only). Own throttle prefixes.
    Route::middleware('permission:domains.settings')->prefix('namecom')->group(function () {
        $b = \App\Http\Controllers\NameComBulkController::class;
        Route::post('/bulk-sync', [$b, 'bulkSync'])->middleware('throttle:60,1,namecom-bulksync');
        Route::post('/registrar-lookup', [$b, 'registrarLookup'])->middleware('throttle:60,1,namecom-rdap-bulk');
        Route::post('/registrar-lookup/{domain}', [$b, 'lookupOne'])->middleware('throttle:30,1,namecom-rdap-one');
    });
    Route::middleware('permission:domains.create')->post('/domains/order', [\App\Http\Controllers\DomainController::class, 'order']);
    Route::middleware('permission:domains.create')->post('/domains/add-existing', [\App\Http\Controllers\DomainController::class, 'addExisting']);
    Route::middleware('permission:domains.create')->post('/domains/{domain}/assign-hosting', [\App\Http\Controllers\DomainController::class, 'assignHosting']);
    Route::middleware('permission:domains.create')->post('/domains/{domain}/sync-hosting-date', [\App\Http\Controllers\DomainController::class, 'syncHostingDate']);
    Route::middleware('permission:domains.create')->post('/domains/{domain}/unsuspend-hosting', [\App\Http\Controllers\DomainController::class, 'unsuspendHosting']);
    Route::middleware('permission:domains.delete')->delete('/domains/{domain}', [\App\Http\Controllers\DomainController::class, 'destroy']);
    Route::middleware('permission:domains.delete')->post('/domains/{domain}/cancel-hosting', [\App\Http\Controllers\DomainController::class, 'cancelHosting']);
    Route::middleware('permission:domains.verify')->post('/domains/{domain}/toggle-verified', [\App\Http\Controllers\DomainController::class, 'toggleVerified']);

    // Admin ordering on behalf of a client (WHMCS-style "Add New Order").
    // Reuses the portal storefront controller; staff pass client_id explicitly.
    Route::middleware('permission:orders.create')->group(function () {
        Route::get('/orders/catalog',       [\App\Http\Controllers\Portal\PortalOrderController::class, 'catalog']);
        Route::get('/orders/domain-tlds',   [\App\Http\Controllers\Portal\PortalOrderController::class, 'tlds']);
        Route::get('/orders/domain-addons', [\App\Http\Controllers\Portal\PortalOrderController::class, 'domainAddons']);
        Route::get('/orders/products/{product}/addons',         [\App\Http\Controllers\Portal\PortalOrderController::class, 'productAddons']);
        Route::get('/orders/products/{product}/config-options', [\App\Http\Controllers\Portal\PortalOrderController::class, 'configOptions']);
        Route::post('/orders/coupons/validate', [\App\Http\Controllers\Portal\PortalOrderController::class, 'validateCoupon']);
        Route::post('/orders', [\App\Http\Controllers\Portal\PortalOrderController::class, 'store']);
    });
    Route::middleware('permission:domains.renew')->post('/domains/{domain}/renew', [\App\Http\Controllers\DomainController::class, 'renew']);
    Route::middleware('permission:domains.renew')->post('/domains/{domain}/bundle-hosting-into-invoice', [\App\Http\Controllers\DomainController::class, 'bundleHostingIntoInvoice']);
    Route::middleware('permission:domains.renew')->post('/domains/{domain}/merge-invoices', [\App\Http\Controllers\DomainController::class, 'mergeInvoices']);
    Route::middleware('permission:domains.create')->post('/domains/{domain}/retry', [\App\Http\Controllers\DomainController::class, 'retry']);
    Route::middleware('permission:domains.create')->post('/domains/{domain}/confirm-manual', [\App\Http\Controllers\DomainController::class, 'confirmManual']);
    Route::middleware('permission:domains.renew')->post('/domains/{domain}/confirm-manual-renewal', [\App\Http\Controllers\DomainController::class, 'confirmManualRenewal']);
    Route::middleware('permission:domains.renew')->put('/domains/{domain}/auto-renew', [\App\Http\Controllers\DomainController::class, 'setAutoRenew']);
    Route::middleware('permission:domains.read')->get('/domains/{domain}/nameservers', [\App\Http\Controllers\DomainController::class, 'nameservers']);
    Route::middleware('permission:domains.manage_dns')->put('/domains/{domain}/nameservers', [\App\Http\Controllers\DomainController::class, 'updateNameservers']);
    Route::middleware('permission:domains.read')->get('/domains/{domain}/whois-contact', [\App\Http\Controllers\DomainController::class, 'whoisContact']);
    Route::middleware('permission:domains.manage_dns')->put('/domains/{domain}/whois-contact', [\App\Http\Controllers\DomainController::class, 'updateWhoisContact']);
    // WHM DNS for a domain with no hosting account of its own (see DomainController's "WHM DNS" section).
    Route::middleware('permission:domains.manage_dns')->group(function () {
        Route::get('/domains/{domain}/dns-zone-status', [\App\Http\Controllers\DomainController::class, 'dnsZoneStatus']);
        Route::get('/domains/{domain}/dns-zone',         [\App\Http\Controllers\DomainController::class, 'dnsZone']);
        Route::post('/domains/{domain}/dns-zone',        [\App\Http\Controllers\DomainController::class, 'createDnsZone']);
        Route::post('/domains/{domain}/dns-zone/records', [\App\Http\Controllers\DomainController::class, 'addDnsRecord']);
        Route::put('/domains/{domain}/dns-zone/records', [\App\Http\Controllers\DomainController::class, 'editDnsRecord']);
        Route::delete('/domains/{domain}/dns-zone/records', [\App\Http\Controllers\DomainController::class, 'removeDnsRecord']);
    });
    // Linode integration (tenant's own Linode account). Token is write-only.
    Route::middleware('permission:linode.read')->prefix('linode')->group(function () {
        Route::get('/accounts', [\App\Http\Controllers\LinodeController::class, 'accounts']);
        Route::get('/servers', [\App\Http\Controllers\LinodeController::class, 'servers']);
        Route::get('/servers/{resource}/status', [\App\Http\Controllers\LinodeController::class, 'serverStatus']);
        Route::get('/servers/{resource}/ssh-fingerprints', [\App\Http\Controllers\LinodeController::class, 'sshFingerprints']);
        Route::get('/domains', [\App\Http\Controllers\LinodeController::class, 'domains']);
        Route::get('/domains/{resource}/records', [\App\Http\Controllers\LinodeController::class, 'records']);
        Route::post('/domains/{resource}/check-nameservers', [\App\Http\Controllers\LinodeController::class, 'checkNameservers']);
    });
    Route::middleware('permission:linode.power')->prefix('linode')->group(function () {
        Route::post('/servers/{resource}/power', [\App\Http\Controllers\LinodeController::class, 'power']);
        Route::post('/servers/{resource}/reset-password', [\App\Http\Controllers\LinodeController::class, 'resetPassword']);
    });
    Route::middleware('permission:linode.manage')->prefix('linode')->group(function () {
        Route::post('/accounts', [\App\Http\Controllers\LinodeController::class, 'storeAccount']);
        Route::put('/accounts/{account}', [\App\Http\Controllers\LinodeController::class, 'updateAccount']);
        Route::delete('/accounts/{account}', [\App\Http\Controllers\LinodeController::class, 'destroyAccount']);
        Route::get('/accounts/{account}/invoices/{invoice}/download', [\App\Http\Controllers\LinodeController::class, 'downloadInvoice']);
        Route::get('/costs', [\App\Http\Controllers\LinodeController::class, 'costs']);
        Route::get('/plan-catalog', [\App\Http\Controllers\LinodeController::class, 'planCatalog']);
        Route::post('/accounts/{account}/verify', [\App\Http\Controllers\LinodeController::class, 'verifyAccount']);
        Route::post('/accounts/{account}/sync', [\App\Http\Controllers\LinodeController::class, 'sync']);
        Route::post('/accounts/{account}/refresh-dns', [\App\Http\Controllers\LinodeController::class, 'refreshDns']);
        Route::get('/domain-requests', [\App\Http\Controllers\LinodeDomainRequestController::class, 'index']);
        Route::post('/domain-requests/{domainRequest}/approve', [\App\Http\Controllers\LinodeDomainRequestController::class, 'approve']);
        Route::post('/domain-requests/{domainRequest}/reject', [\App\Http\Controllers\LinodeDomainRequestController::class, 'reject']);
        Route::post('/domains/auto-map', [\App\Http\Controllers\LinodeController::class, 'autoMapClients']);
        Route::post('/domains', [\App\Http\Controllers\LinodeController::class, 'storeDomain']);
        Route::post('/domains/{resource}/set-nameservers', [\App\Http\Controllers\LinodeController::class, 'setNameservers']);
        Route::post('/domains/{resource}/records', [\App\Http\Controllers\LinodeController::class, 'storeRecord']);
        Route::put('/domains/{resource}/records/{recordId}', [\App\Http\Controllers\LinodeController::class, 'updateRecord']);
        Route::patch('/resources/{resource}/map', [\App\Http\Controllers\LinodeController::class, 'map']);
        Route::post('/domains/{resource}/link-domain', [\App\Http\Controllers\LinodeController::class, 'linkDomain']);
        Route::get('/billing-products', [\App\Http\Controllers\LinodeController::class, 'billingProducts']);
        Route::get('/clients/{client}/subscriptions', [\App\Http\Controllers\LinodeController::class, 'clientSubscriptions']);
        Route::post('/resources/{resource}/link-subscription', [\App\Http\Controllers\LinodeController::class, 'linkSubscription']);
        Route::post('/resources/{resource}/unlink-subscription', [\App\Http\Controllers\LinodeController::class, 'unlinkSubscription']);
        // Creating a subscription also needs the normal subscription-create permission.
        Route::middleware('permission:client_subscriptions.create')->post('/resources/{resource}/bill', [\App\Http\Controllers\LinodeController::class, 'bill']);
    });
    Route::middleware('permission:domains.transfer')->prefix('domains/{domain}/transfer')->group(function () {
        $c = \App\Http\Controllers\DomainTransferController::class;
        Route::get('/', [$c, 'show'])->middleware('throttle:60,1,staff-transfer-state');
        Route::post('/lock', [$c, 'lock'])->middleware('throttle:30,1,staff-transfer-lock');
        Route::post('/unlock', [$c, 'unlock'])->middleware('throttle:30,1,staff-transfer-unlock');
        Route::post('/auth-code', [$c, 'authCode'])->middleware('throttle:20,1,staff-transfer-code');
    });
    Route::middleware('permission:domains.transfer')->get('/domains/{domain}/auth-info', [\App\Http\Controllers\DomainController::class, 'authInfo']);
    Route::middleware('permission:domains.settings')->group(function () {
        Route::get('/registrar-accounts',                       [\App\Http\Controllers\RegistrarAccountController::class, 'index']);
        Route::post('/registrar-accounts',                      [\App\Http\Controllers\RegistrarAccountController::class, 'store']);
        Route::put('/registrar-accounts/{registrarAccount}',    [\App\Http\Controllers\RegistrarAccountController::class, 'update']);
        Route::delete('/registrar-accounts/{registrarAccount}', [\App\Http\Controllers\RegistrarAccountController::class, 'destroy']);
        Route::post('/registrar-accounts/{registrarAccount}/test', [\App\Http\Controllers\RegistrarAccountController::class, 'test']);
        Route::post('/registrar-credit-transfers', [\App\Http\Controllers\RegistrarCreditTransferController::class, 'store']);
        Route::post('/registrar-credit-transfers/{registrarCreditTransfer}/complete', [\App\Http\Controllers\RegistrarCreditTransferController::class, 'complete']);
        Route::post('/registrar-credit-transfers/{registrarCreditTransfer}/cancel', [\App\Http\Controllers\RegistrarCreditTransferController::class, 'cancel']);
        Route::get('/domain-tlds',                  [\App\Http\Controllers\DomainTldController::class, 'index']);
        Route::post('/domain-tlds',                 [\App\Http\Controllers\DomainTldController::class, 'store']);
        Route::put('/domain-tlds/{domainTld}',      [\App\Http\Controllers\DomainTldController::class, 'update']);
        Route::delete('/domain-tlds/{domainTld}',   [\App\Http\Controllers\DomainTldController::class, 'destroy']);
        Route::post('/domain-tlds/bulk-margin',     [\App\Http\Controllers\DomainTldController::class, 'bulkMargin']);
    });

    // ── Support Tickets ──────────────────────────────────────────────────────
    Route::middleware('permission:tickets.read')->group(function () {
        Route::get('/tickets',          [\App\Http\Controllers\TicketController::class, 'index']);
        Route::get('/tickets/stats',    [\App\Http\Controllers\TicketController::class, 'stats']);
        Route::get('/tickets/{ticket}', [\App\Http\Controllers\TicketController::class, 'show']);
    });
    Route::middleware('permission:tickets.reply')->post('/tickets/{ticket}/reply', [\App\Http\Controllers\TicketController::class, 'reply']);
    Route::middleware('permission:tickets.manage')->post('/tickets/{ticket}/status', [\App\Http\Controllers\TicketController::class, 'updateStatus']);
    Route::middleware('permission:tickets.manage')->post('/tickets/{ticket}/assign', [\App\Http\Controllers\TicketController::class, 'assign']);
    Route::middleware('permission:tickets.read')->get('/tickets/attachments/{attachment}/download', [\App\Http\Controllers\TicketController::class, 'downloadAttachment']);

    // ── Site Health (automated outage detection) & Domain Reviews (manual content review) ──
    Route::middleware('permission:site_health.read')->group(function () {
        Route::get('/site-health',       [\App\Http\Controllers\SiteHealthController::class, 'index']);
        Route::get('/site-health/stats', [\App\Http\Controllers\SiteHealthController::class, 'stats']);
        Route::get('/domain-reviews',          [\App\Http\Controllers\DomainReviewController::class, 'index']);
        Route::get('/domain-reviews/stats',    [\App\Http\Controllers\DomainReviewController::class, 'stats']);
        Route::get('/domain-reviews/schedule', [\App\Http\Controllers\DomainReviewController::class, 'schedule']);
    });
    Route::middleware('permission:site_health.manage')->group(function () {
        Route::post('/site-health/{hostingAccountHealth}/notify-client', [\App\Http\Controllers\SiteHealthController::class, 'notifyClient']);
        Route::post('/site-health/{hostingAccountHealth}/acknowledge',   [\App\Http\Controllers\SiteHealthController::class, 'acknowledge']);
        Route::post('/site-health/{hostingAccountHealth}/unacknowledge', [\App\Http\Controllers\SiteHealthController::class, 'unacknowledge']);
        Route::post('/domain-reviews/{domainReview}/ok',    [\App\Http\Controllers\DomainReviewController::class, 'markOk']);
        Route::post('/domain-reviews/{domainReview}/flag',  [\App\Http\Controllers\DomainReviewController::class, 'flag']);
    });

    // Canned replies (staff)
    Route::middleware('permission:tickets.reply')->get('/canned-replies', [\App\Http\Controllers\CannedReplyController::class, 'index']);
    Route::middleware('permission:tickets.manage')->group(function () {
        Route::post('/canned-replies',                 [\App\Http\Controllers\CannedReplyController::class, 'store']);
        Route::put('/canned-replies/{cannedReply}',    [\App\Http\Controllers\CannedReplyController::class, 'update']);
        Route::delete('/canned-replies/{cannedReply}', [\App\Http\Controllers\CannedReplyController::class, 'destroy']);
    });

    // ── Client Credit (wallet) ───────────────────────────────────────────────
    Route::middleware('permission:credit.manage')->group(function () {
        Route::get('/clients/{client}/credit',        [\App\Http\Controllers\ClientCreditController::class, 'show']);
        Route::post('/clients/{client}/credit/adjust', [\App\Http\Controllers\ClientCreditController::class, 'adjust']);
        Route::post('/documents/{document}/apply-credit', [\App\Http\Controllers\ClientCreditController::class, 'applyToInvoice']);
    });

    // ── Announcements ────────────────────────────────────────────────────────
    Route::middleware('permission:announcements.manage')->group(function () {
        Route::get('/announcements',                   [\App\Http\Controllers\AnnouncementController::class, 'index']);
        Route::post('/announcements',                  [\App\Http\Controllers\AnnouncementController::class, 'store']);
        Route::put('/announcements/{announcement}',    [\App\Http\Controllers\AnnouncementController::class, 'update']);
        Route::delete('/announcements/{announcement}', [\App\Http\Controllers\AnnouncementController::class, 'destroy']);

        // Knowledgebase
        Route::get('/kb/categories',                 [\App\Http\Controllers\KbCategoryController::class, 'index']);
        Route::post('/kb/categories',                [\App\Http\Controllers\KbCategoryController::class, 'store']);
        Route::put('/kb/categories/{kbCategory}',    [\App\Http\Controllers\KbCategoryController::class, 'update']);
        Route::delete('/kb/categories/{kbCategory}', [\App\Http\Controllers\KbCategoryController::class, 'destroy']);
        Route::get('/kb/articles',                   [\App\Http\Controllers\KbArticleController::class, 'index']);
        Route::post('/kb/articles',                  [\App\Http\Controllers\KbArticleController::class, 'store']);
        Route::put('/kb/articles/{kbArticle}',       [\App\Http\Controllers\KbArticleController::class, 'update']);
        Route::delete('/kb/articles/{kbArticle}',    [\App\Http\Controllers\KbArticleController::class, 'destroy']);
    });

    // ── Field Marketing (Door-to-Door) ───────────────────────────────────────
    Route::middleware('permission:field_sessions.read')->get('/field-visits-report', [\App\Http\Controllers\FieldMarketingController::class, 'allVisits']);
    Route::middleware('permission:field_sessions.read')->get('/field-sessions', [\App\Http\Controllers\FieldMarketingController::class, 'sessions']);
    Route::middleware('permission:field_sessions.read')->get('/field-sessions/{fieldSession}', [\App\Http\Controllers\FieldMarketingController::class, 'sessionDetail']);
    Route::middleware('permission:field_sessions.create')->post('/field-sessions', [\App\Http\Controllers\FieldMarketingController::class, 'storeSession']);
    Route::middleware('permission:field_sessions.update')->put('/field-sessions/{fieldSession}', [\App\Http\Controllers\FieldMarketingController::class, 'updateSession']);
    Route::middleware('permission:field_sessions.delete')->delete('/field-sessions/{fieldSession}', [\App\Http\Controllers\FieldMarketingController::class, 'destroySession']);

    Route::middleware('permission:field_visits.create')->post('/field-sessions/{fieldSession}/visits', [\App\Http\Controllers\FieldMarketingController::class, 'storeVisit']);
    Route::middleware('permission:field_visits.update')->put('/field-sessions/{fieldSession}/visits/{visit}', [\App\Http\Controllers\FieldMarketingController::class, 'updateVisit']);
    Route::middleware('permission:field_visits.delete')->delete('/field-sessions/{fieldSession}/visits/{visit}', [\App\Http\Controllers\FieldMarketingController::class, 'destroyVisit']);
    Route::middleware('permission:field_visits.convert')->post('/field-sessions/{fieldSession}/visits/{visit}/convert', [\App\Http\Controllers\FieldMarketingController::class, 'convertVisit']);
    Route::middleware('permission:field_visits.log')->get('/field-visits/{visit}/followups', [\App\Http\Controllers\FieldFollowupController::class, 'index']);
    Route::middleware('permission:field_visits.log')->post('/field-visits/{visit}/followups', [\App\Http\Controllers\FieldFollowupController::class, 'store']);
    Route::middleware('permission:field_visits.log')->delete('/field-visits/{visit}/followups/{followup}', [\App\Http\Controllers\FieldFollowupController::class, 'destroy']);

    Route::middleware('permission:field_targets.read')->get('/field-targets', [\App\Http\Controllers\FieldMarketingController::class, 'targets']);
    Route::middleware('permission:field_targets.update')->post('/field-targets', [\App\Http\Controllers\FieldMarketingController::class, 'setTarget']);

    Route::middleware('permission:field_sessions.read')->get('/field-stats', [\App\Http\Controllers\FieldMarketingController::class, 'stats']);

    // Social Media
    Route::middleware('permission:social.read')->get('/social/platforms', [\App\Http\Controllers\SocialMediaController::class, 'platformSettings']);
    Route::middleware('permission:social.targets')->post('/social/platforms', [\App\Http\Controllers\SocialMediaController::class, 'storePlatform']);
    Route::middleware('permission:social.targets')->put('/social/platforms/{socialPlatform}', [\App\Http\Controllers\SocialMediaController::class, 'updatePlatform']);
    Route::middleware('permission:social.targets')->delete('/social/platforms/{socialPlatform}', [\App\Http\Controllers\SocialMediaController::class, 'destroyPlatform']);
    Route::middleware('permission:social.read')->get('/social/posts', [\App\Http\Controllers\SocialMediaController::class, 'posts']);
    Route::middleware('permission:social.read')->get('/social/weekly-summary', [\App\Http\Controllers\SocialMediaController::class, 'weeklySummary']);
    Route::middleware('permission:social.read')->get('/social/targets', [\App\Http\Controllers\SocialMediaController::class, 'targets']);
    Route::middleware('permission:social.create')->post('/social/posts', [\App\Http\Controllers\SocialMediaController::class, 'storePost']);
    Route::middleware('permission:social.update')->put('/social/posts/{socialPost}', [\App\Http\Controllers\SocialMediaController::class, 'updatePost']);
    Route::middleware('permission:social.update')->patch('/social/posts/{socialPost}/design', [\App\Http\Controllers\SocialMediaController::class, 'updateDesign']);
    Route::middleware('permission:social.update')->patch('/social/posts/{socialPost}/content', [\App\Http\Controllers\SocialMediaController::class, 'updateContent']);
    Route::middleware('permission:social.update')->patch('/social/posts/{socialPost}/platform/{platform}', [\App\Http\Controllers\SocialMediaController::class, 'togglePlatform']);
    Route::middleware('permission:social.delete')->delete('/social/posts/{socialPost}', [\App\Http\Controllers\SocialMediaController::class, 'destroyPost']);
    Route::middleware('permission:social.targets')->post('/social/targets', [\App\Http\Controllers\SocialMediaController::class, 'upsertTarget']);
    Route::middleware('permission:social.targets')->delete('/social/targets/{socialTarget}', [\App\Http\Controllers\SocialMediaController::class, 'destroyTarget']);
    Route::middleware('permission:social.read')->get('/social/design-orders', [\App\Http\Controllers\SocialMediaController::class, 'designOrders']);
    Route::middleware('permission:social.create')->post('/social/design-orders', [\App\Http\Controllers\SocialMediaController::class, 'storeDesignOrder']);
    Route::middleware('permission:social.update')->put('/social/design-orders/{clientDesignOrder}', [\App\Http\Controllers\SocialMediaController::class, 'updateDesignOrder']);
    Route::middleware('permission:social.delete')->delete('/social/design-orders/{clientDesignOrder}', [\App\Http\Controllers\SocialMediaController::class, 'destroyDesignOrder']);

    // Served Customers
    Route::middleware('permission:served.read')->get('/served/services', [\App\Http\Controllers\ServedCustomersController::class, 'services']);
    Route::middleware('permission:served.settings')->post('/served/services', [\App\Http\Controllers\ServedCustomersController::class, 'storeService']);
    Route::middleware('permission:served.settings')->put('/served/services/{servedService}', [\App\Http\Controllers\ServedCustomersController::class, 'updateService']);
    Route::middleware('permission:served.settings')->delete('/served/services/{servedService}', [\App\Http\Controllers\ServedCustomersController::class, 'destroyService']);
    Route::middleware('permission:served.read')->get('/served/customers', [\App\Http\Controllers\ServedCustomersController::class, 'customers']);
    Route::middleware('permission:served.create')->post('/served/customers', [\App\Http\Controllers\ServedCustomersController::class, 'storeCustomer']);
    Route::middleware('permission:served.update')->put('/served/customers/{servedCustomer}', [\App\Http\Controllers\ServedCustomersController::class, 'updateCustomer']);
    Route::middleware('permission:served.delete')->delete('/served/customers/{servedCustomer}', [\App\Http\Controllers\ServedCustomersController::class, 'destroyCustomer']);
    Route::middleware('permission:served.create')->post('/served/customers/{servedCustomer}/feedback', [\App\Http\Controllers\ServedCustomersController::class, 'storeFeedback']);
    Route::middleware('permission:served.delete')->delete('/served/customers/{servedCustomer}/feedback/{feedback}', [\App\Http\Controllers\ServedCustomersController::class, 'destroyFeedback']);
    Route::middleware('permission:served.read')->get('/served/target', [\App\Http\Controllers\ServedCustomersController::class, 'target']);
    Route::middleware('permission:served.settings')->post('/served/target', [\App\Http\Controllers\ServedCustomersController::class, 'upsertTarget']);
    Route::middleware('permission:served.read')->get('/served/weekly-summary', [\App\Http\Controllers\ServedCustomersController::class, 'weeklyTargetSummary']);
    Route::middleware('permission:served.read')->get('/served/report', [\App\Http\Controllers\ServedCustomersController::class, 'report']);

    // ── Staff Reports ────────────────────────────────────────────────────────
    Route::get('/staff-reports/dashboard',               [\App\Http\Controllers\StaffReportsController::class, 'dashboard']);
    Route::get('/staff-reports/settings',                [\App\Http\Controllers\StaffReportSettingsController::class, 'show']);
    Route::put('/staff-reports/settings',                [\App\Http\Controllers\StaffReportSettingsController::class, 'update']);
    Route::get('/staff-reports/holidays',                [\App\Http\Controllers\StaffReportSettingsController::class, 'holidays']);
    Route::post('/staff-reports/holidays',               [\App\Http\Controllers\StaffReportSettingsController::class, 'storeHoliday']);
    Route::delete('/staff-reports/holidays/{holiday}',   [\App\Http\Controllers\StaffReportSettingsController::class, 'destroyHoliday']);
    Route::get('/staff-reports/supervisors',             [\App\Http\Controllers\StaffSupervisorController::class, 'index']);
    Route::get('/staff-reports/report',                  [\App\Http\Controllers\StaffReportsController::class, 'report']);
    Route::get('/staff-reports/matrix',                  [\App\Http\Controllers\StaffReportsController::class, 'matrix']);
    Route::get('/staff-reports/report/export',           [\App\Http\Controllers\StaffReportsController::class, 'exportReport']);
    Route::put('/staff-reports/supervisors/{userId}',    [\App\Http\Controllers\StaffSupervisorController::class, 'update']);
    Route::get('/staff-reports',                         [\App\Http\Controllers\StaffReportsController::class, 'index']);
    Route::post('/staff-reports',                        [\App\Http\Controllers\StaffReportsController::class, 'store']);
    Route::put('/staff-reports/{staffReport}',           [\App\Http\Controllers\StaffReportsController::class, 'update']);
    Route::delete('/staff-reports/{staffReport}',        [\App\Http\Controllers\StaffReportsController::class, 'destroy']);
    Route::post('/staff-reports/{staffReport}/review',   [\App\Http\Controllers\StaffReportsController::class, 'review']);
    Route::post('/staff-reports/{staffReport}/reply',    [\App\Http\Controllers\StaffReportsController::class, 'reply']);
    Route::get('/staff-reports/penalties',               [\App\Http\Controllers\StaffReportsController::class, 'penalties']);
    Route::get('/staff-reports/my-penalties',            [\App\Http\Controllers\StaffReportsController::class, 'myPenalties']);
    Route::post('/staff-reports/penalties/bulk-waive',   [\App\Http\Controllers\StaffReportsController::class, 'bulkWaivePenalty']);
    Route::post('/staff-reports/penalties/{staffReportPenalty}/waive',   [\App\Http\Controllers\StaffReportsController::class, 'waivePenalty']);
    Route::post('/staff-reports/penalties/{staffReportPenalty}/unwaive', [\App\Http\Controllers\StaffReportsController::class, 'unwaivePenalty']);

    // Attendance (all staff check in/out; settings gated in-controller)
    Route::get('/attendance/mine',        [\App\Http\Controllers\AttendanceController::class, 'mine']);
    Route::get('/attendance/dashboard',   [\App\Http\Controllers\AttendanceController::class, 'dashboard']);
    Route::get('/attendance/device-config',  [\App\Http\Controllers\DeviceAttendanceController::class, 'config']);
    Route::get('/attendance/device-events',  [\App\Http\Controllers\DeviceAttendanceController::class, 'events']);
    Route::post('/attendance/device-regenerate', [\App\Http\Controllers\DeviceAttendanceController::class, 'regenerate']);
    Route::get('/attendance/report', [\App\Http\Controllers\AttendanceController::class, 'report']);
    Route::get('/attendance/matrix', [\App\Http\Controllers\AttendanceController::class, 'matrix']);
    Route::get('/attendance/my-report', [\App\Http\Controllers\AttendanceController::class, 'myReport']);
    Route::get('/attendance/report/export', [\App\Http\Controllers\AttendanceController::class, 'exportReport']);
    Route::get('/attendance/device-mappings', [\App\Http\Controllers\DeviceAttendanceController::class, 'mappings']);
    Route::post('/attendance/device-mappings', [\App\Http\Controllers\DeviceAttendanceController::class, 'saveMapping']);
    Route::post('/attendance/device-import',  [\App\Http\Controllers\DeviceAttendanceController::class, 'importNow']);
    Route::post('/attendance/import/preview', [\App\Http\Controllers\AttendanceImportController::class, 'preview']);
    Route::post('/attendance/import/commit',  [\App\Http\Controllers\AttendanceImportController::class, 'commit']);
    Route::get('/attendance/day',         [\App\Http\Controllers\AttendanceController::class, 'day']);
    Route::post('/attendance/record',     [\App\Http\Controllers\AttendanceController::class, 'record']);
    Route::get('/attendance/penalties',   [\App\Http\Controllers\AttendanceController::class, 'penalties']);
    Route::post('/attendance/penalties/bulk-waive', [\App\Http\Controllers\AttendanceController::class, 'bulkWaivePenalty']);
    Route::post('/attendance/penalties/{attendancePenalty}/waive',   [\App\Http\Controllers\AttendanceController::class, 'waivePenalty']);
    Route::post('/attendance/penalties/{attendancePenalty}/unwaive', [\App\Http\Controllers\AttendanceController::class, 'unwaivePenalty']);
    Route::get('/attendance/settings',    [\App\Http\Controllers\AttendanceController::class, 'showSettings']);
    Route::put('/attendance/settings',    [\App\Http\Controllers\AttendanceController::class, 'updateSettings']);

    Route::get('/attendance-exceptions',                  [\App\Http\Controllers\AttendanceExceptionController::class, 'index']);
    Route::post('/attendance-exceptions',                 [\App\Http\Controllers\AttendanceExceptionController::class, 'store']);
    Route::post('/attendance-exceptions/bulk-review',     [\App\Http\Controllers\AttendanceExceptionController::class, 'bulkReview']);
    Route::put('/attendance-exceptions/{attendanceExceptionRequest}',  [\App\Http\Controllers\AttendanceExceptionController::class, 'update']);
    Route::post('/attendance-exceptions/{attendanceExceptionRequest}/cancel', [\App\Http\Controllers\AttendanceExceptionController::class, 'cancel']);
    Route::post('/attendance-exceptions/{attendanceExceptionRequest}/review', [\App\Http\Controllers\AttendanceExceptionController::class, 'review']);

    // Geofenced self-check-in — no vendor device, no clerk; the phone's own
    // GPS + a device binding stand in for both.
    Route::post('/attendance/check-in',   [\App\Http\Controllers\AttendanceController::class, 'checkIn']);
    Route::post('/attendance/check-out',  [\App\Http\Controllers\AttendanceController::class, 'checkOut']);
    Route::middleware('permission:attendance.manage')
        ->post('/users/{user}/reset-attendance-device', [\App\Http\Controllers\AttendanceController::class, 'resetDevice']);

    // ── Work locations (offices/sites self-check-in is geofenced against) ──────
    Route::middleware('permission:work_locations.read')->get('/work-locations', [\App\Http\Controllers\WorkLocationController::class, 'index']);
    Route::middleware('permission:work_locations.read')->get('/work-locations/{work_location}', [\App\Http\Controllers\WorkLocationController::class, 'show']);
    Route::middleware('permission:work_locations.create')->post('/work-locations', [\App\Http\Controllers\WorkLocationController::class, 'store']);
    Route::middleware('permission:work_locations.update')->put('/work-locations/{work_location}', [\App\Http\Controllers\WorkLocationController::class, 'update']);
    Route::middleware('permission:work_locations.delete')->delete('/work-locations/{work_location}', [\App\Http\Controllers\WorkLocationController::class, 'destroy']);
    Route::middleware('permission:work_locations.update')->get('/work-locations-staff', [\App\Http\Controllers\WorkLocationController::class, 'staffAssignments']);
    Route::middleware('permission:work_locations.update')->put('/work-locations-staff/{userId}', [\App\Http\Controllers\WorkLocationController::class, 'assignStaff']);

    // ── Staff Targets & Commission ────────────────────────────────────────────
    Route::get('/staff-targets/summary',                          [\App\Http\Controllers\StaffTargetsController::class, 'summary']);
    Route::get('/staff-targets',                                  [\App\Http\Controllers\StaffTargetsController::class, 'index']);
    Route::post('/staff-targets',                                 [\App\Http\Controllers\StaffTargetsController::class, 'store']);
    Route::put('/staff-targets/{staffTarget}',                    [\App\Http\Controllers\StaffTargetsController::class, 'update']);
    Route::delete('/staff-targets/{staffTarget}',                 [\App\Http\Controllers\StaffTargetsController::class, 'destroy']);
    Route::post('/staff-targets/{staffTarget}/self-report',       [\App\Http\Controllers\StaffTargetsController::class, 'selfReport']);
    Route::post('/staff-targets/{staffTarget}/verify',            [\App\Http\Controllers\StaffTargetsController::class, 'verify']);
    Route::get('/staff-targets/{staffTarget}/collections-progress', [\App\Http\Controllers\StaffTargetsController::class, 'collectionsProgress']);
    Route::post('/staff-targets/{staffTarget}/auto-verify-collections', [\App\Http\Controllers\StaffTargetsController::class, 'autoVerifyCollections']);

    // ── HR Phase 1: Employee Profiles & Leave (permission checks in-controller, same as Attendance/Staff Reports above) ──
    Route::get('/employees',            [\App\Http\Controllers\EmployeeProfileController::class, 'index']);
    Route::get('/employees/mine',       [\App\Http\Controllers\EmployeeProfileController::class, 'mine']);
    Route::get('/employees/paye-subscriptions',  [\App\Http\Controllers\EmployeeProfileController::class, 'payeSubscriptions']);
    Route::post('/employees/paye-subscriptions', [\App\Http\Controllers\EmployeeProfileController::class, 'subscribePaye']);
    Route::get('/employees/attendance-penalty-subscriptions',  [\App\Http\Controllers\EmployeeProfileController::class, 'attendancePenaltySubscriptions']);
    Route::post('/employees/attendance-penalty-subscriptions', [\App\Http\Controllers\EmployeeProfileController::class, 'subscribeAttendancePenalty']);
    Route::get('/employees/report-penalty-subscriptions',  [\App\Http\Controllers\EmployeeProfileController::class, 'reportPenaltySubscriptions']);
    Route::post('/employees/report-penalty-subscriptions', [\App\Http\Controllers\EmployeeProfileController::class, 'subscribeReportPenalty']);
    Route::get('/employees/{user}',     [\App\Http\Controllers\EmployeeProfileController::class, 'show']);
    Route::put('/employees/{user}',     [\App\Http\Controllers\EmployeeProfileController::class, 'update']);

    Route::get('/leave-types',                 [\App\Http\Controllers\LeaveTypeController::class, 'index']);
    Route::post('/leave-types',                [\App\Http\Controllers\LeaveTypeController::class, 'store']);
    Route::put('/leave-types/{leaveType}',      [\App\Http\Controllers\LeaveTypeController::class, 'update']);
    Route::delete('/leave-types/{leaveType}',   [\App\Http\Controllers\LeaveTypeController::class, 'destroy']);
    Route::post('/leave-balances',              [\App\Http\Controllers\LeaveTypeController::class, 'setBalance']);
    Route::get('/leave-balances',               [\App\Http\Controllers\LeaveTypeController::class, 'balances']);

    Route::get('/leave-requests',               [\App\Http\Controllers\LeaveRequestController::class, 'index']);
    Route::post('/leave-requests',              [\App\Http\Controllers\LeaveRequestController::class, 'store']);
    Route::get('/leave-requests/my-balance',    [\App\Http\Controllers\LeaveRequestController::class, 'myBalance']);
    Route::post('/leave-requests/{leaveRequest}/cancel', [\App\Http\Controllers\LeaveRequestController::class, 'cancel']);
    Route::post('/leave-requests/{leaveRequest}/review', [\App\Http\Controllers\LeaveRequestController::class, 'review']);

    // ── HR Phase 2: Basic Payroll (permission checks in-controller, same convention as above) ──
    Route::get('/payroll-settings',             [\App\Http\Controllers\PayrollSettingsController::class, 'show']);
    Route::put('/payroll-settings',             [\App\Http\Controllers\PayrollSettingsController::class, 'update']);

    Route::get('/staff-salaries',               [\App\Http\Controllers\StaffSalaryController::class, 'index']);
    Route::post('/staff-salaries',              [\App\Http\Controllers\StaffSalaryController::class, 'store']);
    Route::delete('/staff-salaries/{staffSalary}', [\App\Http\Controllers\StaffSalaryController::class, 'destroy']);

    Route::get('/statutory-rates',                             [\App\Http\Controllers\StatutoryRateController::class, 'index']);
    Route::post('/statutory-rates',                            [\App\Http\Controllers\StatutoryRateController::class, 'store']);
    Route::put('/statutory-rates/{statutoryRate}',              [\App\Http\Controllers\StatutoryRateController::class, 'update']);
    Route::delete('/statutory-rates/{statutoryRate}',           [\App\Http\Controllers\StatutoryRateController::class, 'destroy']);
    Route::get('/statutory-rates/{statutoryRate}/subscriptions',  [\App\Http\Controllers\StatutoryRateController::class, 'subscriptions']);
    Route::post('/statutory-rates/{statutoryRate}/subscriptions', [\App\Http\Controllers\StatutoryRateController::class, 'subscribe']);

    Route::get('/allowances',                             [\App\Http\Controllers\AllowanceController::class, 'index']);
    Route::post('/allowances',                            [\App\Http\Controllers\AllowanceController::class, 'store']);
    Route::put('/allowances/{allowance}',                 [\App\Http\Controllers\AllowanceController::class, 'update']);
    Route::delete('/allowances/{allowance}',              [\App\Http\Controllers\AllowanceController::class, 'destroy']);
    Route::get('/allowances/{allowance}/subscriptions',   [\App\Http\Controllers\AllowanceController::class, 'subscriptions']);
    Route::post('/allowances/{allowance}/subscriptions',  [\App\Http\Controllers\AllowanceController::class, 'subscribe']);

    Route::get('/deductions',                             [\App\Http\Controllers\DeductionController::class, 'index']);
    Route::post('/deductions',                            [\App\Http\Controllers\DeductionController::class, 'store']);
    Route::put('/deductions/{deduction}',                 [\App\Http\Controllers\DeductionController::class, 'update']);
    Route::delete('/deductions/{deduction}',              [\App\Http\Controllers\DeductionController::class, 'destroy']);
    Route::get('/deductions/{deduction}/subscriptions',   [\App\Http\Controllers\DeductionController::class, 'subscriptions']);
    Route::post('/deductions/{deduction}/subscriptions',  [\App\Http\Controllers\DeductionController::class, 'subscribe']);

    Route::get('/payroll-runs',                    [\App\Http\Controllers\PayrollRunController::class, 'index']);
    Route::post('/payroll-runs/generate',          [\App\Http\Controllers\PayrollRunController::class, 'generate']);
    Route::get('/payroll-runs/{payrollRun}',       [\App\Http\Controllers\PayrollRunController::class, 'show']);
    Route::post('/payroll-runs/{payrollRun}/finalize', [\App\Http\Controllers\PayrollRunController::class, 'finalize']);
    Route::get('/payroll-runs/{payrollRun}/payslips/{payslip}/deduction-items', [\App\Http\Controllers\PayrollRunController::class, 'payslipDeductionItems']);
    Route::post('/payroll-runs/{payrollRun}/payslips/{payslip}/recompute',      [\App\Http\Controllers\PayrollRunController::class, 'recomputePayslip']);
    Route::delete('/payroll-runs/{payrollRun}',    [\App\Http\Controllers\PayrollRunController::class, 'destroy']);

    Route::get('/payslips/mine',                   [\App\Http\Controllers\PayslipController::class, 'mine']);
    Route::get('/payslips/mine/{payslip}/pdf',     [\App\Http\Controllers\PayslipController::class, 'downloadMinePdf']);
    Route::get('/payslips/{payslip}',              [\App\Http\Controllers\PayslipController::class, 'show']);
    Route::get('/payslips/{payslip}/pdf',          [\App\Http\Controllers\PayslipController::class, 'downloadPdf']);

    // ── HR Phase 3: Loans & Salary Advances ──
    Route::get('/loans',                    [\App\Http\Controllers\LoanController::class, 'index']);
    Route::post('/loans',                   [\App\Http\Controllers\LoanController::class, 'store']);
    Route::get('/loans/{loan}',             [\App\Http\Controllers\LoanController::class, 'show']);
    Route::get('/loans/{loan}/payments',    [\App\Http\Controllers\LoanController::class, 'payments']);
    Route::post('/loans/{loan}/cancel',     [\App\Http\Controllers\LoanController::class, 'cancel']);

    Route::get('/salary-advances',                 [\App\Http\Controllers\SalaryAdvanceController::class, 'index']);
    Route::post('/salary-advances',                [\App\Http\Controllers\SalaryAdvanceController::class, 'store']);
    Route::get('/salary-advances/{salaryAdvance}',  [\App\Http\Controllers\SalaryAdvanceController::class, 'show']);
    Route::post('/salary-advances/{salaryAdvance}/cancel', [\App\Http\Controllers\SalaryAdvanceController::class, 'cancel']);

    Route::get('/commissions',                 [\App\Http\Controllers\CommissionController::class, 'index']);
    Route::post('/commissions',                [\App\Http\Controllers\CommissionController::class, 'store']);
    Route::get('/commissions/{commission}',    [\App\Http\Controllers\CommissionController::class, 'show']);
    Route::post('/commissions/{commission}/cancel', [\App\Http\Controllers\CommissionController::class, 'cancel']);

    // Employee of the Month — voting is open to any authenticated staff member (self-service, no permission
    // middleware, same convention as /payslips/mine); history/votes/prize-setting are gated in-controller.
    Route::get('/employee-of-month/current',              [\App\Http\Controllers\EmployeeOfMonthController::class, 'current']);
    Route::post('/employee-of-month/vote',                [\App\Http\Controllers\EmployeeOfMonthController::class, 'vote']);
    Route::get('/employee-of-month/cycles',                [\App\Http\Controllers\EmployeeOfMonthController::class, 'index']);
    Route::get('/employee-of-month/cycles/{cycle}/votes',   [\App\Http\Controllers\EmployeeOfMonthController::class, 'votes']);
    Route::put('/employee-of-month/cycles/{cycle}/prize',   [\App\Http\Controllers\EmployeeOfMonthController::class, 'setPrize']);

    // Client Portal Users (tenant admin manages portal access for clients)
    Route::middleware('permission:clients.update')->group(function () {
        Route::get('/portal-users', [ClientPortalUserController::class, 'indexAll']);
        Route::get('/clients/{client}/portal-users', [ClientPortalUserController::class, 'index']);
        Route::post('/clients/{client}/portal-users', [ClientPortalUserController::class, 'store']);
        Route::put('/clients/{client}/portal-users/{portalUser}', [ClientPortalUserController::class, 'update']);
        Route::delete('/clients/{client}/portal-users/{portalUser}', [ClientPortalUserController::class, 'destroy']);
        Route::get('/clients/{client}/contacts', [\App\Http\Controllers\ClientContactController::class, 'index']);
        Route::post('/clients/{client}/contacts', [\App\Http\Controllers\ClientContactController::class, 'store']);
        Route::put('/clients/{client}/contacts/{contact}', [\App\Http\Controllers\ClientContactController::class, 'update']);
        Route::delete('/clients/{client}/contacts/{contact}', [\App\Http\Controllers\ClientContactController::class, 'destroy']);
    });
    Route::middleware('permission:clients.portal_login')
        ->post('/clients/{client}/portal-login', [ClientPortalUserController::class, 'impersonate']);
    Route::middleware('permission:clients.portal_password')
        ->post('/clients/{client}/portal-password', [ClientPortalUserController::class, 'changePassword']);

    // SMS (tenant)
    Route::get('/sms/packages', [SmsPurchaseController::class, 'packages']);
    Route::get('/sms/balance', [SmsPurchaseController::class, 'balance']);
    // Spend actions (buy credit / retry payment / request activation) — gated
    Route::post('/sms/checkout', [SmsPurchaseController::class, 'checkout'])->middleware('permission:menu.sms');
    Route::get('/sms/purchases/{smsPurchase}/status', [SmsPurchaseController::class, 'checkStatus']);
    Route::get('/sms/purchases', [SmsPurchaseController::class, 'history']);
    Route::post('/sms/purchases/{smsPurchase}/retry', [SmsPurchaseController::class, 'retryPayment'])->middleware('permission:menu.sms');
    Route::get('/sms/purchases/{smsPurchase}/receipt', [SmsPurchaseController::class, 'downloadReceipt']);
    Route::get('/sms/purchases/{smsPurchase}/invoice', [SmsPurchaseController::class, 'downloadInvoice']);
    Route::post('/sms/request-activation', [SmsPurchaseController::class, 'requestActivation'])->middleware('permission:menu.sms');
});

// Client Portal routes
Route::middleware(['auth:sanctum', 'idle.timeout', 'client_portal'])->prefix('portal')->group(function () {
    Route::get('/dashboard', [PortalDashboardController::class, 'summary']);
    Route::get('/documents', [PortalDocumentController::class, 'index']);
    Route::get('/documents/{document}', [PortalDocumentController::class, 'show']);
    Route::get('/documents/{document}/pdf', [PortalDocumentController::class, 'downloadPdf']);
    Route::post('/documents/{document}/resend', [PortalDocumentController::class, 'resend']);
    Route::post('/documents/{document}/request-cancellation', [PortalDocumentController::class, 'requestCancellation']);
    Route::get('/payments', [PortalPaymentController::class, 'index']);
    Route::get('/payments/{payment}/receipt', [PortalPaymentController::class, 'downloadReceipt']);
    Route::get('/statement', [PortalStatementController::class, 'index']);
    Route::get('/products-services', [PortalProductServiceController::class, 'index']);
    Route::get('/subscriptions', [PortalSubscriptionController::class, 'index']);
    Route::get('/linode/servers', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'index']);
    Route::get('/linode/servers/{server}', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'show']);
    Route::get('/linode/servers/{server}/ssh-fingerprints', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'sshFingerprints'])->middleware('throttle:20,1');
    Route::post('/linode/servers/{server}/reboot', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'reboot'])->middleware('throttle:10,1');
    Route::post('/linode/servers/{server}/reset-password', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'resetPassword'])->middleware('throttle:5,1');
    Route::post('/linode/servers/{server}/domain-requests', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'requestDomain'])->middleware('throttle:10,1');
    Route::post('/linode/servers/{server}/support-ticket', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'supportTicket'])->middleware('throttle:10,1');
    Route::get('/linode/servers/{server}/domains/{domainResource}', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'dnsDomain'])->middleware('throttle:60,1');
    Route::put('/linode/servers/{server}/domains/{domainResource}/soa', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'dnsSoaUpdate'])->middleware('throttle:20,1');
    Route::get('/linode/servers/{server}/domains/{domainResource}/records', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'dnsRecords'])->middleware('throttle:60,1');
    Route::post('/linode/servers/{server}/domains/{domainResource}/records', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'dnsRecordStore'])->middleware('throttle:20,1');
    Route::put('/linode/servers/{server}/domains/{domainResource}/records/{recordId}', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'dnsRecordUpdate'])->middleware('throttle:20,1');
    Route::post('/linode/servers/{server}/domains/{domainResource}/point-to-server', [\App\Http\Controllers\Portal\PortalLinodeController::class, 'dnsPointToServer'])->middleware('throttle:10,1');
    Route::get('/hosting', [\App\Http\Controllers\Portal\PortalHostingController::class, 'index']);
    Route::post('/hosting/{hostingAccount}/sso', [\App\Http\Controllers\Portal\PortalHostingController::class, 'sso']);
    Route::get('/hosting/{hostingAccount}', [\App\Http\Controllers\Portal\PortalHostingController::class, 'show']);
    Route::post('/hosting/{hostingAccount}/refresh-usage', [\App\Http\Controllers\Portal\PortalHostingController::class, 'refreshUsage']);
    Route::get('/hosting/{hostingAccount}/subdomains', [\App\Http\Controllers\Portal\PortalHostingController::class, 'subdomains']);
    Route::get('/hosting/{hostingAccount}/email-accounts', [\App\Http\Controllers\Portal\PortalHostingController::class, 'emailAccounts']);
    Route::post('/hosting/{hostingAccount}/email-accounts', [\App\Http\Controllers\Portal\PortalHostingController::class, 'storeEmailAccount']);
    Route::put('/hosting/{hostingAccount}/email-accounts/password', [\App\Http\Controllers\Portal\PortalHostingController::class, 'updateEmailPassword']);
    Route::put('/hosting/{hostingAccount}/email-accounts/suspend', [\App\Http\Controllers\Portal\PortalHostingController::class, 'toggleEmailSuspension']);
    Route::delete('/hosting/{hostingAccount}/email-accounts', [\App\Http\Controllers\Portal\PortalHostingController::class, 'destroyEmailAccount']);
    Route::post('/hosting/{hostingAccount}/email-accounts/sso', [\App\Http\Controllers\Portal\PortalHostingController::class, 'emailSso']);
    Route::get('/hosting/{hostingAccount}/mysql-databases', [\App\Http\Controllers\Portal\PortalHostingController::class, 'mysqlDatabases']);
    Route::get('/hosting/{hostingAccount}/php-versions', [\App\Http\Controllers\Portal\PortalHostingController::class, 'phpVersions']);
    Route::put('/hosting/{hostingAccount}/php-versions', [\App\Http\Controllers\Portal\PortalHostingController::class, 'updatePhpVersion']);
    Route::get('/hosting/{hostingAccount}/backups', [\App\Http\Controllers\Portal\PortalHostingController::class, 'backups']);
    Route::post('/hosting/{hostingAccount}/subscribe-backup', [\App\Http\Controllers\Portal\PortalHostingController::class, 'subscribeBackup']);
    Route::get('/hosting/{hostingAccount}/backup-settings', [\App\Http\Controllers\Portal\PortalHostingController::class, 'backupSettings']);
    Route::put('/hosting/{hostingAccount}/backup-settings', [\App\Http\Controllers\Portal\PortalHostingController::class, 'updateBackupSettings']);
    Route::post('/hosting/{hostingAccount}/change-password', [\App\Http\Controllers\Portal\PortalHostingController::class, 'changePassword']);
    Route::post('/hosting/{hostingAccount}/request-cancellation', [\App\Http\Controllers\Portal\PortalHostingController::class, 'requestCancellation']);
    Route::get('/hosting/{hostingAccount}/upgrade-options', [\App\Http\Controllers\Portal\PortalHostingController::class, 'upgradeOptions']);
    Route::post('/hosting/{hostingAccount}/upgrade', [\App\Http\Controllers\Portal\PortalHostingController::class, 'upgrade']);
    Route::get('/hosting/{hostingAccount}/renew-preview', [\App\Http\Controllers\Portal\PortalHostingController::class, 'renewPreview']);
    Route::post('/hosting/{hostingAccount}/renew', [\App\Http\Controllers\Portal\PortalHostingController::class, 'renew']);
    Route::get('/domains', [\App\Http\Controllers\Portal\PortalDomainController::class, 'index']);
    Route::get('/domains/check', [\App\Http\Controllers\Portal\PortalDomainController::class, 'check']);
    Route::get('/domains/suggest', [\App\Http\Controllers\Portal\PortalDomainController::class, 'suggest'])->middleware('throttle:60,1,portal-domain-suggest');
    Route::get('/domains/whois', [\App\Http\Controllers\Portal\PortalDomainController::class, 'whois']);
    Route::post('/domains/order', [\App\Http\Controllers\Portal\PortalDomainController::class, 'order']);
    Route::post('/domains/coupons/validate', [\App\Http\Controllers\Portal\PortalDomainController::class, 'validateCoupon']);
    Route::get('/domains/{domain}', [\App\Http\Controllers\Portal\PortalDomainController::class, 'show']);
    Route::post('/domains/{domain}/renew', [\App\Http\Controllers\Portal\PortalDomainController::class, 'renew']);
    Route::get('/domains/{domain}/transfer', [\App\Http\Controllers\Portal\PortalDomainTransferController::class, 'show'])->middleware('throttle:60,1,portal-transfer-state');
    Route::post('/domains/{domain}/transfer/lock', [\App\Http\Controllers\Portal\PortalDomainTransferController::class, 'lock'])->middleware('throttle:20,1,portal-transfer-lock');
    Route::post('/domains/{domain}/transfer/unlock', [\App\Http\Controllers\Portal\PortalDomainTransferController::class, 'unlock'])->middleware('throttle:20,1,portal-transfer-unlock');
    Route::post('/domains/{domain}/transfer/code', [\App\Http\Controllers\Portal\PortalDomainTransferController::class, 'authCode'])->middleware('throttle:10,1,portal-transfer-code');
    Route::post('/domains/{domain}/epp-code', [\App\Http\Controllers\Portal\PortalDomainController::class, 'eppCode']);
    Route::get('/domains/{domain}/nameservers', [\App\Http\Controllers\Portal\PortalDomainController::class, 'nameservers']);
    Route::get('/domains/{domain}/dns-zone', [\App\Http\Controllers\Portal\PortalDomainController::class, 'dnsZone']);
    Route::post('/domains/{domain}/dns-zone', [\App\Http\Controllers\Portal\PortalDomainController::class, 'createDnsZone']);
    Route::post('/domains/{domain}/dns-zone/records', [\App\Http\Controllers\Portal\PortalDomainController::class, 'addDnsRecord']);
    Route::put('/domains/{domain}/dns-zone/records', [\App\Http\Controllers\Portal\PortalDomainController::class, 'editDnsRecord']);
    Route::delete('/domains/{domain}/dns-zone/records', [\App\Http\Controllers\Portal\PortalDomainController::class, 'removeDnsRecord']);
    Route::put('/domains/{domain}/nameservers', [\App\Http\Controllers\Portal\PortalDomainController::class, 'updateNameservers']);
    Route::put('/domains/{domain}/auto-renew', [\App\Http\Controllers\Portal\PortalDomainController::class, 'setAutoRenew']);
    Route::get('/domains/{domain}/whois-contact', [\App\Http\Controllers\Portal\PortalDomainController::class, 'whoisContact']);
    Route::put('/domains/{domain}/whois-contact', [\App\Http\Controllers\Portal\PortalDomainController::class, 'updateWhoisContact']);
    Route::get('/reseller/status', [\App\Http\Controllers\Portal\PortalResellerController::class, 'status']);
    Route::post('/reseller/subscribe', [\App\Http\Controllers\Portal\PortalResellerController::class, 'subscribe']);
    Route::get('/reseller/domains/check', [\App\Http\Controllers\Portal\PortalResellerController::class, 'check']);
    Route::post('/reseller/domains/order', [\App\Http\Controllers\Portal\PortalResellerController::class, 'order']);
    Route::post('/reseller/domains/{domain}/renew', [\App\Http\Controllers\Portal\PortalResellerController::class, 'renew']);
    Route::get('/reseller-application', [\App\Http\Controllers\Portal\PortalResellerApplicationController::class, 'show']);
    Route::post('/reseller-application', [\App\Http\Controllers\Portal\PortalResellerApplicationController::class, 'store']);
    Route::get('/tickets',                  [\App\Http\Controllers\Portal\PortalTicketController::class, 'index']);
    Route::post('/tickets',                 [\App\Http\Controllers\Portal\PortalTicketController::class, 'store']);
    Route::get('/tickets/{ticket}',         [\App\Http\Controllers\Portal\PortalTicketController::class, 'show']);
    Route::post('/tickets/{ticket}/reply',  [\App\Http\Controllers\Portal\PortalTicketController::class, 'reply']);
    Route::post('/tickets/{ticket}/close',  [\App\Http\Controllers\Portal\PortalTicketController::class, 'close']);
    Route::get('/tickets/attachments/{attachment}/download', [\App\Http\Controllers\Portal\PortalTicketController::class, 'downloadAttachment']);
    Route::get('/catalog',  [\App\Http\Controllers\Portal\PortalOrderController::class, 'catalog']);
    Route::get('/domain-tlds', [\App\Http\Controllers\Portal\PortalOrderController::class, 'tlds']);
    Route::get('/domain-addons', [\App\Http\Controllers\Portal\PortalOrderController::class, 'domainAddons']);
    Route::get('/products/{product}/addons', [\App\Http\Controllers\Portal\PortalOrderController::class, 'productAddons']);
    Route::get('/products/{product}/config-options', [\App\Http\Controllers\Portal\PortalOrderController::class, 'configOptions']);
    Route::post('/coupons/validate', [\App\Http\Controllers\Portal\PortalOrderController::class, 'validateCoupon']);
    Route::post('/orders',  [\App\Http\Controllers\Portal\PortalOrderController::class, 'store']);
    Route::get('/credit',                       [\App\Http\Controllers\Portal\PortalCreditController::class, 'show']);
    Route::post('/credit/topup',                [\App\Http\Controllers\Portal\PortalCreditController::class, 'topup']);
    Route::post('/documents/{document}/apply-credit', [\App\Http\Controllers\Portal\PortalCreditController::class, 'applyToInvoice']);
    Route::get('/announcements', [\App\Http\Controllers\Portal\PortalAnnouncementController::class, 'index']);
    Route::get('/knowledgebase',        [\App\Http\Controllers\Portal\PortalKnowledgebaseController::class, 'index']);
    Route::get('/knowledgebase/{slug}', [\App\Http\Controllers\Portal\PortalKnowledgebaseController::class, 'show']);

    // WiFi hotspot self-management — only for routers a tenant has handed
    // over to this client (MikrotikRouter.client_id); every method is
    // scoped to the caller's own client_id inside PortalWifiController.
    Route::get('/wifi/routers', [\App\Http\Controllers\Portal\PortalWifiController::class, 'routers']);
    Route::get('/wifi/plans', [\App\Http\Controllers\Portal\PortalWifiController::class, 'plans']);
    Route::post('/wifi/plans', [\App\Http\Controllers\Portal\PortalWifiController::class, 'storePlan']);
    Route::put('/wifi/plans/{wifi_plan}', [\App\Http\Controllers\Portal\PortalWifiController::class, 'updatePlan']);
    Route::delete('/wifi/plans/{wifi_plan}', [\App\Http\Controllers\Portal\PortalWifiController::class, 'destroyPlan']);
    Route::get('/wifi/vouchers', [\App\Http\Controllers\Portal\PortalWifiController::class, 'vouchers']);
    Route::get('/wifi/earnings-summary', [\App\Http\Controllers\Portal\PortalWifiController::class, 'earningsSummary']);
    Route::post('/subscriptions/{clientSubscription}/generate-invoice', [PortalSubscriptionController::class, 'generateInvoice']);
    Route::post('/documents/{document}/pay', [InvoicePaymentController::class, 'checkout']);
    Route::get('/documents/{document}/pay/{payment}/status', [InvoicePaymentController::class, 'status']);
    Route::post('/device-tokens', [\App\Http\Controllers\DeviceTokenController::class, 'store']);
    Route::delete('/device-tokens', [\App\Http\Controllers\DeviceTokenController::class, 'destroy']);
    Route::get('/profile', [PortalProfileController::class, 'show']);
    Route::put('/profile', [PortalProfileController::class, 'update']);
    Route::post('/profile/change-password', [PortalProfileController::class, 'changePassword']);
    // Company record (name/email/phone/tax_id/address) — portal admins only,
    // distinct from /profile above which edits the logged-in portal USER.
    Route::put('/company', [PortalProfileController::class, 'updateCompany']);
    Route::get('/users', [PortalProfileController::class, 'listUsers']);
    Route::post('/users', [PortalProfileController::class, 'storeUser']);
    Route::put('/users/{portalUser}', [PortalProfileController::class, 'updateUser']);
    Route::delete('/users/{portalUser}', [PortalProfileController::class, 'deleteUser']);

    // Domain Manager (neutral client feature: DNS records, contacts, forwarding, custom nameserver hosts). Own throttle buckets.
    Route::prefix('domains/{domain}')->group(function () {
        $c = \App\Http\Controllers\Portal\PortalDomainManagerController::class;
        Route::get('/dns', [$c, 'dns'])->middleware('throttle:60,1,dm-read-dns');
        Route::post('/dns/records', [$c, 'recordStore'])->middleware('throttle:30,1,dm-write-dns');
        Route::put('/dns/records/{id}', [$c, 'recordUpdate'])->middleware('throttle:30,1,dm-edit-dns');
        Route::delete('/dns/records/{id}', [$c, 'recordDestroy'])->middleware('throttle:30,1,dm-del-dns');
        Route::post('/dns/use-default-servers', [$c, 'useDefaultServers'])->middleware('throttle:6,1,dm-dns-servers');
        Route::get('/contacts', [$c, 'contacts'])->middleware('throttle:30,1,dm-read-contacts');
        Route::put('/contacts', [$c, 'contactsUpdate'])->middleware('throttle:6,1,dm-write-contacts');
        Route::get('/forwarding', [$c, 'forwarding'])->middleware('throttle:60,1,dm-read-fwd');
        Route::post('/forwarding/url', [$c, 'urlStore'])->middleware('throttle:20,1,dm-write-urlfwd');
        Route::put('/forwarding/url/{id}', [$c, 'urlUpdate'])->middleware('throttle:20,1,dm-edit-urlfwd');
        Route::delete('/forwarding/url/{id}', [$c, 'urlDestroy'])->middleware('throttle:20,1,dm-del-urlfwd');
        Route::post('/forwarding/email', [$c, 'emailStore'])->middleware('throttle:20,1,dm-write-mailfwd');
        Route::put('/forwarding/email/{box}', [$c, 'emailUpdate'])->middleware('throttle:20,1,dm-edit-mailfwd');
        Route::delete('/forwarding/email/{box}', [$c, 'emailDestroy'])->middleware('throttle:20,1,dm-del-mailfwd');
        Route::get('/hosts', [$c, 'hosts'])->middleware('throttle:30,1,dm-read-hosts');
        Route::post('/hosts', [$c, 'hostStore'])->middleware('throttle:10,1,dm-write-hosts');
        Route::put('/hosts/{host}', [$c, 'hostUpdate'])->middleware('throttle:10,1,dm-edit-hosts');
    });
});

// Session-less internal API for the MCP server (mobilling-mcp) — its own
// shared-secret gate (X-Mcp-Key), checked inside the controller; deliberately
// outside the auth:sanctum/tenant group above.
Route::prefix('mcp-internal')->group(function () {
    Route::post('/clients', [McpInternalController::class, 'createClient']);
    Route::post('/orders', [McpInternalController::class, 'createOrder']);
    Route::post('/invoices/{documentId}/payment-link', [McpInternalController::class, 'getPaymentLink']);
    Route::get('/invoices/links', [McpInternalController::class, 'getInvoiceLinks']);
    Route::get('/whatsapp-messages', [McpInternalController::class, 'listMessages']);
    Route::post('/whatsapp-messages/send', [McpInternalController::class, 'sendWhatsappMessage']);
    Route::get('/whatsapp-templates', [McpInternalController::class, 'listWhatsappTemplates']);
    Route::post('/whatsapp-templates/preview', [McpInternalController::class, 'previewWhatsappTemplate']);
    Route::post('/whatsapp-templates/send', [McpInternalController::class, 'sendWhatsappTemplate']);
    Route::post('/products', [McpInternalController::class, 'createProduct']);
    Route::get('/clients/lookup', [McpInternalController::class, 'getClient']);
    Route::post('/clients/preview-update', [McpInternalController::class, 'previewClientUpdate']);
    Route::post('/clients/update', [McpInternalController::class, 'updateClient']);
    Route::post('/invoices/preview-add-item', [McpInternalController::class, 'previewInvoiceAddItem']);
    Route::post('/invoices/add-item', [McpInternalController::class, 'addInvoiceItem']);
    Route::post('/invoices/preview-installments', [McpInternalController::class, 'previewInvoiceInstallments']);
    Route::post('/invoices/set-installments', [McpInternalController::class, 'setInvoiceInstallments']);
    Route::get('/receipts/links', [McpInternalController::class, 'getReceiptLinks']);
    Route::post('/whatsapp-history/import', [McpInternalController::class, 'importWhatsappHistory']);
    Route::get('/whatsapp-history/status', [McpInternalController::class, 'whatsappHistoryStatus']);
    Route::get('/whatsapp-call-queue', [McpInternalController::class, 'listWhatsappCallQueue']);
    Route::get('/whatsapp-followup-stats', [McpInternalController::class, 'followupCadenceStats']);
    Route::get('/whatsapp-contacts/{id}/followup-touches', [McpInternalController::class, 'listFollowupTouches']);
    Route::post('/whatsapp-contacts/{id}/followup-opt-out', [McpInternalController::class, 'optOutWhatsappFollowup']);

    Route::prefix('whatsapp-contacts')->group(function () {
        Route::get('/stats', [McpInternalController::class, 'contactStats']);
        Route::get('/', [McpInternalController::class, 'listContacts']);
        Route::post('/', [McpInternalController::class, 'storeContact']);
        Route::post('/claim-bulk', [McpInternalController::class, 'claimBulkContacts']);
        Route::put('/{id}', [McpInternalController::class, 'updateContact']);
        Route::delete('/{id}', [McpInternalController::class, 'destroyContact']);
        Route::post('/{id}/convert', [McpInternalController::class, 'convertContact']);
        Route::post('/{id}/claim', [McpInternalController::class, 'claimContact']);
        Route::post('/{id}/unclaim', [McpInternalController::class, 'unclaimContact']);
        Route::post('/{id}/assign', [McpInternalController::class, 'assignContact']);
        Route::get('/{id}/followups', [McpInternalController::class, 'listFollowups']);
        Route::post('/{id}/followups', [McpInternalController::class, 'storeFollowup']);
        Route::delete('/{id}/followups/{followupId}', [McpInternalController::class, 'destroyFollowup']);
    });

    Route::post('/hosting/preview-upgrade', [McpInternalController::class, 'previewUpgrade']);
    Route::post('/hosting/upgrade', [McpInternalController::class, 'upgradeService']);
    Route::get('/payments/methods', [McpInternalController::class, 'paymentMethods']);
    Route::post('/payments/record', [McpInternalController::class, 'recordPayment']);
    Route::post('/invoices/preview-update', [McpInternalController::class, 'previewInvoiceUpdate']);
    Route::post('/invoices/update-item', [McpInternalController::class, 'updateInvoiceItem']);

    // Invoice-detail-page actions ("Document Details" card) — each forwards
    // to the exact same staff controller/method used on that page.
    Route::post('/invoices/merge', [McpInternalController::class, 'mergeInvoices']);
    Route::post('/invoices/remind-unpaid', [McpInternalController::class, 'remindUnpaidInvoices']);
    Route::post('/invoices/bulk-approve-collection', [McpInternalController::class, 'bulkApproveInvoicesForCollection']);
    Route::post('/invoices/assign-to-staff', [McpInternalController::class, 'assignInvoiceToStaff']);
    Route::get('/invoices/{documentId}/pdf', [McpInternalController::class, 'downloadInvoicePdf']);
    Route::post('/invoices/{documentId}/send', [McpInternalController::class, 'sendInvoice']);
    Route::post('/invoices/{documentId}/send-whatsapp', [McpInternalController::class, 'sendInvoiceWhatsApp']);
    Route::post('/invoices/{documentId}/submit-for-approval', [McpInternalController::class, 'submitInvoiceForApproval']);
    Route::post('/invoices/{documentId}/approve', [McpInternalController::class, 'approveInvoice']);
    Route::post('/invoices/{documentId}/reject', [McpInternalController::class, 'rejectInvoice']);
    Route::post('/invoices/{documentId}/return-to-draft', [McpInternalController::class, 'returnInvoiceToDraft']);
    Route::post('/invoices/{documentId}/cancel', [McpInternalController::class, 'cancelInvoice']);
    Route::post('/invoices/{documentId}/uncancel', [McpInternalController::class, 'uncancelInvoice']);
    Route::delete('/invoices/{documentId}', [McpInternalController::class, 'destroyInvoice']);
    Route::post('/invoices/{documentId}/convert', [McpInternalController::class, 'convertInvoice']);
    Route::post('/invoices/{documentId}/due-date', [McpInternalController::class, 'updateInvoiceDueDate']);
    Route::post('/invoices/{documentId}/refund', [McpInternalController::class, 'refundInvoice']);
    Route::post('/invoices/{documentId}/approve-collection', [McpInternalController::class, 'approveInvoiceForCollection']);

    Route::prefix('whatsapp-campaigns')->group(function () {
        Route::get('/', [McpInternalController::class, 'listCampaigns']);
        Route::post('/', [McpInternalController::class, 'storeCampaign']);
        Route::put('/{id}', [McpInternalController::class, 'updateCampaign']);
        Route::delete('/{id}', [McpInternalController::class, 'destroyCampaign']);
    });
});
