import api from './axios';

// Dashboard
export interface PortalDashboard {
  total_invoiced: number;
  total_paid: number;
  total_balance: number;
  overdue_count: number;
  recent_invoices: PortalInvoice[];
  recent_payments: PortalPayment[];
  upcoming_subscriptions?: any[];
}

export interface PortalInvoice {
  id: string;
  document_number: string;
  date: string;
  due_date: string | null;
  total: number;
  paid: number;
  balance: number;
  status: string;
}

export interface PortalPayment {
  id: string;
  payment_date: string;
  amount: number;
  payment_method: string;
  reference: string | null;
  document_number: string | null;
}

export const getPortalDashboard = () =>
  api.get<PortalDashboard>('/portal/dashboard');

// Products & Services
export interface PortalProductService {
  id: string;
  type: string;
  name: string;
  code: string | null;
  description: string | null;
  price: number;
  tax_percent: number;
  unit: string | null;
  category: string | null;
  billing_cycle: string | null;
}

export const getPortalProductServices = (params?: { type?: string; search?: string }) =>
  api.get<{ data: PortalProductService[] }>('/portal/products-services', { params });

// Documents
export interface PortalDocument {
  id: string;
  document_number: string;
  type: string;
  date: string;
  due_date: string | null;
  subtotal?: number;
  discount_amount?: string;
  tax_amount?: string;
  total: number;
  status: string;
  notes: string | null;
  items: {
    id: string;
    description: string;
    quantity: number;
    price: number;
    total: number;
    discount_type?: string;
    discount_value?: number;
    service_from?: string;
    service_to?: string;
  }[];
  payments?: {
    id: string;
    amount: string;
    payment_date: string;
    payment_method: string;
    reference: string | null;
  }[];
  paid_amount?: number;
  balance_due?: number;
}

export const getPortalDocuments = (params: { type?: string; status?: string; search?: string; page?: number; per_page?: number }) =>
  api.get('/portal/documents', { params });

export const getPortalDocument = (id: string) =>
  api.get<{ data: PortalDocument }>(`/portal/documents/${id}`);

export const resendPortalDocument = (id: string) =>
  api.post<{ message: string }>(`/portal/documents/${id}/resend`);

export const requestPortalDocumentCancellation = (id: string, reason: string) =>
  api.post<{ message: string }>(`/portal/documents/${id}/request-cancellation`, { reason });

// Payments
export const getPortalPayments = (params?: { search?: string; page?: number }) =>
  api.get('/portal/payments', { params });

export const downloadPortalReceipt = (paymentId: string) =>
  api.get(`/portal/payments/${paymentId}/receipt`, { responseType: 'blob' });

// Statement
export interface StatementEntry {
  date: string;
  type: 'invoice' | 'payment';
  reference: string;
  description: string;
  debit: number;
  credit: number;
  balance: number;
}

export interface StatementResponse {
  entries: StatementEntry[];
  total_debits: number;
  total_credits: number;
  closing_balance: number;
}

export const getPortalStatement = (params?: { start_date?: string; end_date?: string }) =>
  api.get<StatementResponse>('/portal/statement', { params });

// Subscriptions
export interface PortalSubscription {
  id: string;
  label: string;
  quantity: number;
  start_date: string;
  status: string;
  product_service?: { id: string; name: string; type: string; price: number };
  hosting_account?: { id: string; status: string; cpanel_username: string } | null;
}

export const getPortalSubscriptions = () =>
  api.get<{ data: PortalSubscription[] }>('/portal/subscriptions');

export const generateSubscriptionInvoice = (subscriptionId: string) =>
  api.post<{ message: string; data: { document_id: string; document_number: string } }>(`/portal/subscriptions/${subscriptionId}/generate-invoice`);

// Profile
export const getPortalProfile = () =>
  api.get('/portal/profile');

export const updatePortalProfile = (data: { name?: string; phone?: string }) =>
  api.put('/portal/profile', data);

export const changePortalPassword = (data: { current_password: string; password: string; password_confirmation: string }) =>
  api.post('/portal/profile/change-password', data);

// Company record (name/email/phone/tax_id/address) — portal admins only.
export const updatePortalCompany = (data: { name: string; email?: string; phone?: string; tax_id?: string; address?: string }) =>
  api.put('/portal/company', data);

// Portal Users
export interface PortalUser {
  id: string;
  name: string;
  email: string;
  phone: string | null;
  role: 'admin' | 'viewer';
  is_active: boolean;
  last_login_at: string | null;
}

export const getPortalUsers = () =>
  api.get<{ data: PortalUser[] }>('/portal/users');

export const createPortalUser = (data: { name: string; email: string; password: string; phone?: string; role: string }) =>
  api.post('/portal/users', data);

export const updatePortalUser = (id: string, data: Partial<PortalUser>) =>
  api.put(`/portal/users/${id}`, data);

export const deletePortalUser = (id: string) =>
  api.delete(`/portal/users/${id}`);

// ── Hosting ───────────────────────────────────────────────────────────────────

export interface PortalHostingAccount {
  id: string;
  domain: string;
  cpanel_username: string;
  package: string | null;
  status: 'pending' | 'active' | 'suspended' | 'failed';
  suspension_reason?: 'bandwidth' | 'billing' | 'other' | null;
  disk_used: string | null;
  disk_limit: string | null;
  server_hostname: string | null;
  expires_at: string | null;
  backup_status: 'none' | 'pending' | 'active';
  backup_pending_document: string | null;
}

export const getPortalHosting = () =>
  api.get<{ data: PortalHostingAccount[] }>('/portal/hosting');

export const subscribePortalHostingBackup = (id: string) =>
  api.post<{ data: { document_id: string; document_number: string; total: number }; message: string }>(`/portal/hosting/${id}/subscribe-backup`);

export const portalHostingSso = (id: string, opts?: { service?: 'cpanel' | 'webmail'; goto?: string }) =>
  api.post<{ url: string }>(`/portal/hosting/${id}/sso`, opts ?? {});

export interface PortalHostingRenewPlanOption {
  id: string;
  name: string;
  price: number;
  billing_cycle: string;
  is_current: boolean;
}

export interface PortalHostingRenewPreview {
  product_name: string;
  client_name: string | null;
  line_items: Array<{ description: string; quantity: number; price: number; total: number; service_from: string; service_to: string }>;
  subtotal: number;
  tax_amount: number;
  discount_amount: number;
  total: number;
  due_date: string;
  /** Other plans in the same group the client can renew into instead of the current one. */
  plans: PortalHostingRenewPlanOption[];
  current_product_service_id: string | null;
}

// Bundles the hosting plan and its domain (if any) into one renewal
// invoice — same logic the staff "Generate Invoice" button and the
// WhatsApp self-service flow already use (RenewalBundleService).
export interface PortalHostingRenewBlockedError {
  message: string;
  existing_invoice: { document_id: string; document_number: string; total: number } | null;
}

export const getPortalHostingRenewPreview = (id: string, productServiceId?: string) =>
  api.get<{ data: PortalHostingRenewPreview }>(`/portal/hosting/${id}/renew-preview`, {
    params: productServiceId ? { product_service_id: productServiceId } : undefined,
  });

export const portalRenewHosting = (id: string, productServiceId?: string) =>
  api.post<{ data: { document_id: string; document_number: string; total: number }; message: string }>(
    `/portal/hosting/${id}/renew`,
    productServiceId ? { product_service_id: productServiceId } : undefined,
  );

export interface PortalHostingDetail {
  id: string;
  domain: string;
  cpanel_username: string;
  status: string;
  suspension_reason?: 'bandwidth' | 'billing' | 'other' | null;
  pay_later_upgrade?: PayLaterUpgradeInfo | null;
  package: string | null;
  product_name: string | null;
  product_group: string | null;
  price: number;
  billing_cycle: string | null;
  registered_at: string | null;
  next_due: string | null;
  disk_used: string | null;
  disk_limit: string | null;
  bw_used_bytes: number | null;
  bw_limit_bytes: number | null;
  last_synced_at: string | null;
  shortcuts: string[];
}

export const getPortalHostingDetail = (id: string) =>
  api.get<{ data: PortalHostingDetail }>(`/portal/hosting/${id}`);

export interface PortalSubdomain {
  type: 'sub' | 'addon';
  domain: string | null;
  parent_domain: string | null;
}
export const getPortalHostingSubdomains = (id: string) =>
  api.get<{ data: PortalSubdomain[] }>(`/portal/hosting/${id}/subdomains`);

export interface PortalEmailAccount {
  email: string | null;
  suspended_incoming: boolean;
  suspended_login: boolean;
  used_bytes: number;
  quota_bytes: number | null;
}
export const getPortalHostingEmailAccounts = (id: string) =>
  api.get<{ data: PortalEmailAccount[] }>(`/portal/hosting/${id}/email-accounts`);

export const addPortalHostingEmailAccount = (id: string, data: { email: string; domain: string; password: string; quota_mb: number }) =>
  api.post<{ message: string }>(`/portal/hosting/${id}/email-accounts`, data);

export const updatePortalHostingEmailPassword = (id: string, data: { email: string; password: string }) =>
  api.put<{ message: string }>(`/portal/hosting/${id}/email-accounts/password`, data);

export const togglePortalHostingEmailSuspension = (id: string, data: { email: string; suspend: boolean }) =>
  api.put<{ message: string }>(`/portal/hosting/${id}/email-accounts/suspend`, data);

export const deletePortalHostingEmailAccount = (id: string, email: string) =>
  api.delete<{ message: string }>(`/portal/hosting/${id}/email-accounts`, { data: { email } });

export const portalEmailWebmailSso = (id: string, email: string) =>
  api.post<{ url: string }>(`/portal/hosting/${id}/email-accounts/sso`, { email });

export interface PortalMysqlDatabase {
  database: string | null;
  users: string[];
  disk_usage: number;
}
export const getPortalHostingMysqlDatabases = (id: string) =>
  api.get<{ data: PortalMysqlDatabase[] }>(`/portal/hosting/${id}/mysql-databases`);

export interface PortalBackupFile {
  date: string;
  bytes: number;
}
export const getPortalHostingBackups = (id: string) =>
  api.get<{ data: PortalBackupFile[] }>(`/portal/hosting/${id}/backups`);

export interface PortalBackupSettings {
  has_backup: boolean;
  daily_retention_days: number;
  keep_weekly: boolean;
  keep_monthly: boolean;
}
export const getPortalHostingBackupSettings = (id: string) =>
  api.get<{ data: PortalBackupSettings }>(`/portal/hosting/${id}/backup-settings`);
export const updatePortalHostingBackupSettings = (id: string, data: { daily_retention_days: number; keep_weekly: boolean; keep_monthly: boolean }) =>
  api.put<{ data: PortalBackupSettings }>(`/portal/hosting/${id}/backup-settings`, data);

export interface PortalPhpVhost {
  vhost: string | null;
  version: string | null;
  main_domain: boolean;
}
export const getPortalHostingPhpVersions = (id: string) =>
  api.get<{ data: PortalPhpVhost[]; installed: string[] }>(`/portal/hosting/${id}/php-versions`);
export const updatePortalHostingPhpVersion = (id: string, data: { vhost: string; version: string }) =>
  api.put<{ message: string }>(`/portal/hosting/${id}/php-versions`, data);

export const refreshPortalHostingUsage = (id: string) =>
  api.post<{ data: { disk_used: string | null; disk_limit: string | null; last_synced_at: string } }>(`/portal/hosting/${id}/refresh-usage`);

export const changePortalHostingPassword = (id: string, password: string, password_confirmation: string) =>
  api.post(`/portal/hosting/${id}/change-password`, { password, password_confirmation });

export const requestPortalHostingCancellation = (id: string, reason: string, when: 'immediate' | 'end_of_period') =>
  api.post(`/portal/hosting/${id}/request-cancellation`, { reason, when });

export interface UpgradePlanRow {
  id: string; name: string; price: number; billing_cycle: string | null;
  is_current: boolean; due_now: number; credit: number;
  fixes_suspension?: boolean | null;
  /** Bandwidth-suspended only: "upgrade now, pay within N days" eligibility. */
  pay_later?: { eligible: boolean; reason: string | null; total: number; due_date: string } | null;
}

export interface PayLaterUpgradeInfo { document_id: string; document_number: string; total: number; due_date: string | null }

export interface UpgradeResult {
  document_id?: string; document_number?: string; total?: number; due_date?: string;
  pay_later?: boolean; pay_later_reason?: string | null; restored?: boolean; account_status?: string;
}

export const getPortalUpgradeOptions = (id: string) =>
  api.get<{ data: { current_plan: string; next_due: string | null; pay_later_upgrade?: PayLaterUpgradeInfo | null; plans: UpgradePlanRow[] } }>(`/portal/hosting/${id}/upgrade-options`);

export const requestPortalUpgrade = (id: string, productServiceId: string, mode?: 'pay_first' | 'pay_later') =>
  api.post<{ data?: UpgradeResult; message: string }>(`/portal/hosting/${id}/upgrade`, { product_service_id: productServiceId, ...(mode ? { mode } : {}) });

// ── Domains ───────────────────────────────────────────────────────────────────

export interface PortalDomain {
  id: string;
  name: string;
  status: 'pending' | 'active' | 'expired' | 'failed';
  registered_at: string | null;
  expires_at: string | null;
  auto_renew: boolean;
  expiring_soon: boolean;
  unmanaged: boolean;
  awaiting_manual_registration: boolean;
  ssl_valid: boolean | null;
  ssl_expires_at: string | null;
}

export interface PortalDomainStats {
  active: number;
  expired: number;
  expiring_soon: number;
  pending: number;
}

export const getPortalDomains = () =>
  api.get<{ data: PortalDomain[]; stats: PortalDomainStats }>('/portal/domains');

export const portalRenewDomain = (id: string, years: number) =>
  api.post(`/portal/domains/${id}/renew`, { years });

export interface PortalDomainDetail {
  id: string;
  name: string;
  status: string;
  registered_at: string | null;
  expires_at: string | null;
  auto_renew: boolean;
  unmanaged: boolean;
  nameserver_managed?: boolean;
  transfer_managed?: boolean;
  awaiting_manual_registration: boolean;
  billing: {
    first_payment: number | null;
    recurring: number | null;
    cycle: string;
    payment_method: string | null;
  };
  ssl: {
    valid: boolean | null;
    issuer: string | null;
    starts_at: string | null;
    expires_at: string | null;
    checked_at: string | null;
  };
  registry: {
    registrant_handle: string | null;
    admin_handle: string | null;
    nsset_handle: string | null;
  };
  has_epp_code: boolean;
  activity: { action: string; status: string; created_at: string }[];
}

export const getPortalDomainDetail = (id: string) =>
  api.get<{ data: PortalDomainDetail }>(`/portal/domains/${id}`);

export interface PortalEppCodeResult {
  auth_info?: string;
  sent_by_registry?: boolean;
  contact_hint?: string | null;
  message?: string;
}
export const portalGetEppCode = (id: string) =>
  api.post<PortalEppCodeResult>(`/portal/domains/${id}/epp-code`);

export const getPortalDomainNameservers = (id: string) =>
  api.get<{ data: { nameservers: string[]; editable: boolean; provider?: 'managed' } }>(`/portal/domains/${id}/nameservers`);

/** A record in the WHM-hosted DNS zone (hosting account or standalone whm_dns). Distinct from the richer PortalDnsRecord below, which is the Name.com/Linode Domain Manager's own record shape. */
export interface PortalWhmDnsRecord {
  type: string;
  name: string;
  ttl: number;
  data: string[];
}
export const getPortalDomainDnsZone = (id: string) =>
  api.get<{
    data: PortalWhmDnsRecord[]; hosted_with_us: boolean; can_create: boolean;
    create_nameservers?: string[]; nameservers?: string[];
  }>(`/portal/domains/${id}/dns-zone`);

export const createPortalDomainDnsZone = (id: string, data: { ip: string; point_to_server?: boolean }) =>
  api.post<{ message: string; data: { www_record_added: boolean } }>(`/portal/domains/${id}/dns-zone`, data);

export interface PortalAddDnsRecordPayload {
  type: 'A' | 'AAAA' | 'CNAME' | 'TXT' | 'MX';
  name: string;
  ttl: number;
  value?: string;
  priority?: number;
}
export const addPortalDomainDnsRecord = (id: string, data: PortalAddDnsRecordPayload) =>
  api.post<{ message: string }>(`/portal/domains/${id}/dns-zone/records`, data);

export interface PortalEditDnsRecordPayload {
  old: PortalWhmDnsRecord;
  ttl: number;
  value?: string;
  priority?: number;
}
export const editPortalDomainDnsRecord = (id: string, data: PortalEditDnsRecordPayload) =>
  api.put<{ message: string }>(`/portal/domains/${id}/dns-zone/records`, data);

export const removePortalDomainDnsRecord = (id: string, old: PortalWhmDnsRecord) =>
  api.delete<{ message: string }>(`/portal/domains/${id}/dns-zone/records`, { data: { old } });

export const updatePortalDomainNameservers = (id: string, nameservers: string[]) =>
  api.put<{ data: { nameservers: string[] }; message: string }>(`/portal/domains/${id}/nameservers`, { nameservers });

export const portalSetAutoRenew = (id: string, enabled: boolean) =>
  api.put<{ data: { auto_renew: boolean }; message: string }>(`/portal/domains/${id}/auto-renew`, { enabled });

/** Live WHOIS contact for a domain — null when it isn't one we created for this client (pre-existing/imported handle), so it isn't self-editable here. */
export interface PortalWhoisContact {
  name: string | null;
  org: string | null;
  email: string | null;
  phone: string | null;
  city: string | null;
  street: string[];
  postal_code: string | null;
  country_code: string | null;
}
export const getPortalDomainWhoisContact = (id: string) =>
  api.get<{ data: PortalWhoisContact | null }>(`/portal/domains/${id}/whois-contact`);

export const updatePortalDomainWhoisContact = (id: string, data: Omit<PortalWhoisContact, 'street'> & { street?: string[] }) =>
  api.put<{ message: string }>(`/portal/domains/${id}/whois-contact`, data);

export const portalSuggestDomains: import('./domains').DomainSuggestFn = async (name, opts) => {
  const res = await api.get<{ data: import('./domains').DomainSuggestRow[] }>('/portal/domains/suggest', {
    params: { name, tlds: opts?.tlds?.join(','), check: opts?.check === false ? 0 : undefined },
  });
  return res.data.data;
};

export const portalCheckDomain = (name: string) =>
  api.get('/portal/domains/check', { params: { name } });

export interface PortalWhoisResult {
  domain: string;
  found: boolean;
  raw: string;
  registrar: string | null;
  registrant: string | null;
  statuses: string[];
  admins: string[];
  nsset: string | null;
  nameservers: string[];
  registered: string | null;
  changed: string | null;
  expire: string | null;
}
export const portalWhoisDomain = (name: string) =>
  api.get<{ data: PortalWhoisResult }>('/portal/domains/whois', { params: { name } });

export const portalOrderDomain = (data: { name: string; years: number; action: 'register' | 'transfer'; auth_info?: string; coupon_code?: string }) =>
  api.post('/portal/domains/order', data);

export const validatePortalDomainCoupon = (code: string, tld: string, years: number, action: 'register' | 'transfer') =>
  api.post<CouponValidateResult>('/portal/domains/coupons/validate', { code, tld, years, action });

// ── Support Tickets ───────────────────────────────────────────────────────────

export interface PortalTicket {
  id: string;
  ticket_number: string;
  subject: string;
  department?: string | null;
  related_service?: string | null;
  status: 'open' | 'answered' | 'customer_reply' | 'closed';
  priority: string;
  replies_count: number | null;
  last_reply_at: string | null;
  created_at: string;
  replies?: { id: string; author_type: 'staff' | 'client'; author_name: string; message: string; created_at: string }[];
}

export const getPortalTickets = () => api.get<{ data: PortalTicket[] }>('/portal/tickets');
export const openPortalTicket = (data: { subject: string; message: string; priority?: string; department?: string; related_service?: string }) =>
  api.post('/portal/tickets', data);
export const getPortalTicket = (id: string) => api.get<{ data: PortalTicket }>(`/portal/tickets/${id}`);
export const replyPortalTicket = (id: string, message: string) => api.post<{ data: PortalTicket }>(`/portal/tickets/${id}/reply`, { message });
export const closePortalTicket = (id: string) => api.post(`/portal/tickets/${id}/close`);

// ── Order New Services (shopping cart) ────────────────────────────────────────

export interface CatalogProduct {
  id: string;
  name: string;
  features: string[];
  price: number;
  billing_cycle: string | null;
  needs_domain: boolean;
  free_domain: boolean;
}

export interface CatalogGroup {
  name: string;
  order: number;
  products: CatalogProduct[];
}

export const getPortalCatalog = () =>
  api.get<{ data: CatalogGroup[] }>('/portal/catalog');

export interface OrderConfigOption {
  option_id: string;
  choice_id?: string;
  quantity?: number;
}

export const placePortalOrder = (data: {
  product_service_id: string; label?: string;
  domain_mode?: 'register' | 'transfer' | 'existing'; auth_info?: string;
  years?: number; addons?: string[]; product_addon_ids?: string[];
  config_options?: OrderConfigOption[]; coupon_code?: string;
}) => api.post('/portal/orders', data);

export interface CouponValidateResult {
  valid: boolean;
  discount: number;
  description?: string | null;
  recurring?: boolean;
  message: string;
}

export const validatePortalCoupon = (code: string, productServiceId: string) =>
  api.post<CouponValidateResult>('/portal/coupons/validate', {
    code, product_service_id: productServiceId,
  });

export interface ProductAddonRow {
  id: string; name: string; description: string | null; price: number; billing_cycle: string | null;
}

export const getPortalProductAddons = (productId: string) =>
  api.get<{ data: ProductAddonRow[] }>(`/portal/products/${productId}/addons`);

export type PortalConfigOptionType = 'dropdown' | 'radio' | 'yesno' | 'quantity';

export interface PortalConfigOptionChoice {
  id: string; label: string; price: number;
}

export interface PortalConfigOption {
  id: string;
  name: string;
  option_type: PortalConfigOptionType;
  unit_price: number | null;
  choices: PortalConfigOptionChoice[];
}

export interface PortalConfigGroup {
  id: string;
  name: string;
  description: string | null;
  options: PortalConfigOption[];
}

export const getPortalProductConfigOptions = (productId: string) =>
  api.get<{ data: PortalConfigGroup[] }>(`/portal/products/${productId}/config-options`);

export interface PortalTldRow {
  tld: string; register_price: number; transfer_price: number;
  years_min: number; years_max: number;
  /** Only present with scope=domain — 'namecom' when this TLD is fulfilled via Name.com. */
  via?: 'namecom' | null;
}

/**
 * Omit `scope` for the bundled-hosting-order domain chooser (never includes
 * Name.com TLDs — those are ordered separately). Pass `scope: 'domain'` for a
 * standalone domain register/transfer flow, which needs every TLD actually on
 * sale, Name.com-fulfilled ones included (see OrderDomain.tsx).
 */
export const getPortalDomainTlds = (params?: { scope?: 'domain' }) =>
  api.get<{ data: PortalTldRow[] }>('/portal/domain-tlds', { params });

export interface DomainAddonRow {
  id: string; name: string; description: string | null; price: number; is_free: boolean;
}

export const downloadPortalDocumentPdf = (id: string) =>
  api.get(`/portal/documents/${id}/pdf`, { responseType: 'blob' });

export const getPortalDomainAddons = () =>
  api.get<{ data: DomainAddonRow[] }>('/portal/domain-addons');

// ── Credit wallet ─────────────────────────────────────────────────────────────

export interface CreditLedgerRow {
  id: string;
  type: string;
  amount: number;
  notes: string | null;
  created_at: string;
}

export const getPortalCredit = () =>
  api.get<{ data: { balance: number; ledger: CreditLedgerRow[] } }>('/portal/credit');

export const portalCreditTopup = (amount: number) =>
  api.post('/portal/credit/topup', { amount });

export const portalApplyCredit = (documentId: string) =>
  api.post(`/portal/documents/${documentId}/apply-credit`);

// Linode server self-service (portal): reboot only, domain requests, support ticket
export interface PortalLinodeOverview {
  server: { id: string; name: string; ip: string | null; region: string | null; status: string | null };
  domains: { id: string; registered_domain_id: string | null; name: string; checked_at: string | null; apex_ips: string[]; www_ips: string[]; registered: boolean; registration_status: string | null; expires_at: string | null }[];
  requests: { id: string; domain: string; status: 'pending' | 'approved' | 'rejected'; note: string | null; created_at: string }[];
}
export const getPortalLinodeServer = (id: string) => api.get<{ data: PortalLinodeOverview }>(`/portal/linode/servers/${id}`);
export const portalLinodeReboot = (id: string, confirm_label: string) =>
  api.post<{ message: string; data: PortalLinodeOverview['server'] }>(`/portal/linode/servers/${id}/reboot`, { confirm_label });
export const portalLinodeResetPassword = (id: string, confirm_label: string) =>
  api.post<{ message: string }>(`/portal/linode/servers/${id}/reset-password`, { confirm_label });
export const getPortalLinodeSshFingerprints = (id: string) =>
  api.get<{ data: { type: string; fingerprint: string }[] }>(`/portal/linode/servers/${id}/ssh-fingerprints`);
export interface PortalAddDomainResult { id: string; domain: string; status: string; records_created: number; pointed: boolean; nameservers: string[] }
export const portalLinodeRequestDomain = (id: string, p: { domain: string; soa_email?: string; ttl?: number; point_to_server?: boolean }) =>
  api.post<{ message: string; data: PortalAddDomainResult }>(`/portal/linode/servers/${id}/domain-requests`, p);
export interface PortalDnsRecord { id: number; type: string; name: string; target: string; ttl_sec: number; priority?: number | null; weight?: number | null; port?: number | null; service?: string | null; protocol?: string | null; tag?: string | null; locked: boolean }
export type PortalDnsRecordInput = { type: string; name: string; target: string; ttl_sec: number; priority?: number; weight?: number; port?: number; tag?: string; service?: string; protocol?: string };
const dnsBase = (sid: string, did: string) => `/portal/linode/servers/${sid}/domains/${did}`;
export const getPortalDnsRecords = (sid: string, did: string) =>
  api.get<{ data: PortalDnsRecord[]; meta: { nameservers: string[]; max_records: number } }>(`${dnsBase(sid, did)}/records`);
export interface PortalSoa { domain: string; soa_email: string | null; ttl_sec: number; refresh_sec: number; retry_sec: number; expire_sec: number }
export type PortalSoaInput = { soa_email: string; ttl_sec: number; refresh_sec: number; retry_sec: number; expire_sec: number };
export const getPortalDnsDomain = (sid: string, did: string) => api.get<{ data: PortalSoa }>(dnsBase(sid, did));
export const updatePortalDnsSoa = (sid: string, did: string, p: PortalSoaInput) => api.put<{ message: string; data: PortalSoa }>(`${dnsBase(sid, did)}/soa`, p);
export const addPortalDnsRecord = (sid: string, did: string, p: PortalDnsRecordInput) => api.post<{ message: string }>(`${dnsBase(sid, did)}/records`, p);
export const updatePortalDnsRecord = (sid: string, did: string, rid: number, p: PortalDnsRecordInput) => api.put<{ message: string }>(`${dnsBase(sid, did)}/records/${rid}`, p);
export const portalDnsPointToServer = (sid: string, did: string) => api.post<{ message: string; data: { created: number } }>(`${dnsBase(sid, did)}/point-to-server`);
export const portalLinodeSupportTicket = (id: string, message?: string) =>
  api.post<{ message: string }>(`/portal/linode/servers/${id}/support-ticket`, { message });

export const getPortalLinodeServers = () =>
  api.get<{ data: (PortalLinodeOverview['server'] & { plan: string | null })[] }>('/portal/linode/servers');

// ── domain lock / transfer (neutral wording; code is shown once and never stored) ──
export interface PortalTransferState { locked: boolean | null; transfer_lock_until: string | null; can_transfer: boolean; blocked: boolean; blocked_reason: string | null; is_admin: boolean }
export const getPortalTransfer = (id: string) => api.get<{ data: PortalTransferState }>(`/portal/domains/${id}/transfer`);
export const portalLockDomain = (id: string) => api.post<{ data: PortalTransferState; message: string }>(`/portal/domains/${id}/transfer/lock`);
export const portalUnlockDomain = (id: string, confirm_domain: string) => api.post<{ data: PortalTransferState; message: string }>(`/portal/domains/${id}/transfer/unlock`, { confirm_domain });
export const portalTransferCode = (id: string, confirm_domain: string) => api.post<{ auth_code: string }>(`/portal/domains/${id}/transfer/code`, { confirm_domain });

// ── WiFi hotspot self-management ──────────────────────────────────────────
export interface PortalWifiRouter {
  id: string;
  name: string;
  host: string;
  payment_mode: 'self_managed' | 'platform_collected';
  is_active: boolean;
  last_tested_at: string | null;
  last_test_status: string | null;
  plans_count: number;
}

export interface PortalWifiPlan {
  id: string;
  mikrotik_router_id: string;
  router?: { id: string; name: string };
  name: string;
  duration_value: number | null;
  duration_unit: 'hours' | 'days' | 'weeks' | null;
  data_cap_mb: number | null;
  speed_limit_mbps: number | null;
  price: number;
  hotspot_profile: string | null;
  is_active: boolean;
}

export interface PortalWifiPlanInput {
  mikrotik_router_id: string;
  name: string;
  duration_value?: number | null;
  duration_unit?: 'hours' | 'days' | 'weeks' | null;
  data_cap_mb?: number | null;
  speed_limit_mbps?: number | null;
  price: number;
  hotspot_profile?: string | null;
  is_active?: boolean;
}

export interface PortalWifiVoucher {
  id: string;
  router: { id: string; name: string } | null;
  plan: { id: string; name: string } | null;
  customer_phone: string;
  amount: number;
  commission_amount: number | null;
  net_amount: number | null;
  completed_at: string;
  settled_at: string | null;
}

export const getPortalWifiRouters = () => api.get<{ data: PortalWifiRouter[] }>('/portal/wifi/routers');
export const getPortalWifiPlans = () => api.get<{ data: PortalWifiPlan[] }>('/portal/wifi/plans');
export const createPortalWifiPlan = (data: PortalWifiPlanInput) => api.post<{ data: PortalWifiPlan }>('/portal/wifi/plans', data);
export const updatePortalWifiPlan = (id: string, data: Partial<PortalWifiPlanInput>) => api.put<{ data: PortalWifiPlan }>(`/portal/wifi/plans/${id}`, data);
export const deletePortalWifiPlan = (id: string) => api.delete<{ message: string }>(`/portal/wifi/plans/${id}`);
export const getPortalWifiVouchers = (params?: { page?: number; per_page?: number }) =>
  api.get<{ data: PortalWifiVoucher[]; meta: any }>('/portal/wifi/vouchers', { params });
export const getPortalWifiEarningsSummary = () =>
  api.get<{ data: { owed: number; unsettled_count: number; total_settled: number } }>('/portal/wifi/earnings-summary');
