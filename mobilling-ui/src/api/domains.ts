import api from './axios';

export interface DomainRecord {
  id: string;
  name: string;
  status: 'pending' | 'active' | 'expired' | 'transferred_out' | 'cancelled' | 'failed';
  client: { id: string; name: string } | null;
  registrar_account: { id: string; name: string } | null;
  registered_at: string | null;
  expires_at: string | null;
  auto_renew: boolean;
  meta: Record<string, any> | null;
  created_at: string;
  /** Staff list only: where the domain lives. */
  registrar_view?: RegistrarView;
  /** The latest registration/renewal invoice raised for this domain, if any. */
  latest_invoice: {
    id: string;
    number: string;
    status: 'draft' | 'sent' | 'paid' | 'cancelled' | 'overdue' | string;
    total: number;
    due_date: string | null;
  } | null;
  /** Every real (sent/overdue/partial/paid) invoice touching this domain — its own renewal AND its tracked hosting plan's own invoice, if billed separately (e.g. cahctz.com: domain and hosting each have their own unpaid invoice). */
  invoices: {
    id: string;
    number: string;
    status: 'draft' | 'sent' | 'paid' | 'cancelled' | 'overdue' | string;
    total: number;
    due_date: string | null;
  }[];
  /** Hosting/email plan tracked for this domain (same client + label match a renewal would bundle), if any — the single furthest-dated one, kept for other features. */
  hosting_plan: { name: string; category: string; status: string; expire_date: string | null } | null;
  /** Every hosting/email plan tracked for this domain — a domain can owe both a web hosting plan and a separate email plan at once. */
  hosting_plans: { name: string; category: string; status: string; expire_date: string | null }[];
  /** Staff has manually reviewed this domain + its hosting and confirmed it's correct. */
  verified_at: string | null;
  verified_by: string | null;
  /** Status of the real cPanel account provisioned for this domain, if one exists at all. */
  cpanel_status: 'pending' | 'active' | 'suspended' | 'terminated' | 'failed' | null;
  /** The real HostingAccount's id, for suspend/unsuspend actions straight from this list. */
  cpanel_account_id: string | null;
  /** This domain is tracked as living on a Linode instance yet still has a cPanel account too — almost always stale and should be terminated in WHM. */
  linode_cpanel_conflict: boolean;
  /** Everything the client is billed for this domain overall — its own registration plus any tracked hosting/email plan(s). */
  total_charge: number | null;
  /** e.g. "Domain: 20,000, Web Hosting: 250,000" — what total_charge is made up of. */
  charge_breakdown: string | null;
}

export interface RegistrarView {
  kind: 'tznic' | 'namecom' | 'namecom_unlinked' | 'other' | 'unchecked';
  label: string;
  account?: string | null;
  synced_at?: string | null;
  sync_error?: string | null;
  lookup: { kind: string; name: string | null; iana_id: string | null; checked_at: string | null; error: string | null } | null;
}

export interface BulkSyncChunk {
  processed: number; updated: number; unchanged: number; failed: number; skipped: number;
  failures: { domain: string; reason: string }[]; next: string | null; total: number;
}
export interface LookupChunk {
  processed: number; checked: number; skipped_fresh: number; at_namecom: number; other: number; unknown: number; next: string | null; total: number;
}
export const bulkSyncNameCom = (after: string | null) =>
  api.post<{ data: BulkSyncChunk }>('/namecom/bulk-sync', { after });
export const bulkRegistrarLookup = (after: string | null) =>
  api.post<{ data: LookupChunk }>('/namecom/registrar-lookup', { after });
export const lookupRegistrarOne = (id: string) =>
  api.post(`/namecom/registrar-lookup/${id}`);

export interface DomainCheckResult {
  name: string;
  available: boolean;
  reason: string | null;
  pricing: {
    tld: string;
    register_price: number;
    renew_price: number;
    transfer_price: number;
    years_min: number;
    years_max: number;
  } | null;
}

export interface RegistrarAccountRow {
  id: string;
  name: string;
  driver: string;
  registrar_id: string | null;
  host: string | null;
  has_cert: boolean;
  has_key: boolean;
  is_active: boolean;
  is_sandbox: boolean;
  is_platform: boolean;
  domains_count: number;
}

export interface DomainTldRow {
  id: string;
  tld: string;
  register_price: number;
  renew_price: number;
  transfer_price: number;
  reseller_price: number | null;
  years_min: number;
  years_max: number;
  is_active: boolean;
  is_platform: boolean;
}

export interface DomainLogRow {
  id: string;
  action: string;
  status: 'success' | 'failed';
  error: string | null;
  created_at: string;
}

export const DOMAIN_STATUS_COLORS: Record<DomainRecord['status'], string> = {
  pending: 'blue',
  active: 'green',
  expired: 'red',
  transferred_out: 'gray',
  cancelled: 'gray',
  failed: 'red',
};

export const checkDomain = (name: string) =>
  api.get<DomainCheckResult>('/domains/check', { params: { name } });

export interface WhoisResult {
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
  our_registrar: string | null;
  is_ours: boolean;
}

export const whoisDomain = (name: string) =>
  api.get<{ data: WhoisResult }>('/domains/whois', { params: { name } });

export const getDomains = (params?: Record<string, string>) =>
  api.get('/domains', { params });

export const getDomain = (id: string) =>
  api.get<{ data: DomainRecord & { subscription?: { id: string; label: string | null; expire_date: string | null } | null } }>(`/domains/${id}`);

export interface DomainRegistrarInfo {
  provider: 'namecom' | 'fred';
  label: string | null;
  linked?: boolean;
  error: string | null;
  facts: {
    expires_at: string | null; created_at: string | null;
    locked: boolean | null; autorenew: boolean | null; privacy: boolean | null;
    locks: string[]; transfer_lock_expires_at: string | null; nameservers: string[];
  } | null;
}

export const getDomainRegistrarInfo = (id: string) =>
  api.get<{ data: DomainRegistrarInfo }>(`/domains/${id}/registrar-info`);

// FredHttpDriver logs raw API paths as the action — translate to something readable.
export const describeDomainAction = (action: string): string => {
  if (action === 'auth_info_revealed') return 'Transfer code viewed';
  if (action === 'nameservers_changed' || action === 'namecom_nameservers_changed') return 'Nameservers changed (Name.com)';
  if (action === 'namecom_linked') return 'Linked to Name.com';
  if (action === 'namecom_synced') return 'Synced from Name.com';
  if (action === 'namecom_registered') return 'Registered at Name.com';
  if (action.includes('/nssets/') && action.includes('/update/')) return 'Nameserver set updated';
  if (action.includes('/nssets/create')) return 'Nameserver set created';
  if (action.includes('/nssets/')) return 'Nameserver lookup';
  if (action.includes('/info/')) return 'Registry sync check';
  if (action.includes('/renew/')) return 'Registry renewal';
  if (action.includes('/register/')) return 'Domain registration';
  if (action.includes('/transfer/')) return 'Transfer request';
  if (action.includes('/check/')) return 'Availability check';
  if (action.includes('/update/')) return 'Registry update';
  return action.replace(/_/g, ' ');
};

export interface DomainStats {
  total: number;
  active: number;
  pending: number;
  expired: number;
  cancelled: number;
  failed: number;
  expiring_soon: number;
  overdue_no_invoice: number;
  auto_renew: number;
  our_registrar: string | null;
  ours: number;
  external: number;
  registrar_summary?: {
    linked_namecom: number; unlinked_non_tz: number; at_namecom_unlinked: number; at_other: number; lookup_due: number; last_synced_at: string | null;
  };
}

export interface RegistrarCredit {
  ok: boolean;
  zones: { zone: string; credit: number }[];
  total: number;
  funded_count: number;
  low: string[];
  pending_transfers: CreditTransfer[];
  checked_at: string | null;
  error: string | null;
}
export interface CreditTransfer {
  id: string; from_zone: string; to_zone: string; amount: number;
  status?: string; reference?: string | null; notes?: string | null;
  requested_by: string | null; created_at?: string; completed_at?: string | null;
}
export interface TransferEmail { to: string; subject: string; body: string }

export const getCreditTransfers = () =>
  api.get<{ data: CreditTransfer[] }>('/registrar-credit-transfers');
export const createCreditTransfer = (data: { from_zone: string; to_zone: string; amount: number; notes?: string }) =>
  api.post<{ data: CreditTransfer; email: TransferEmail; message: string }>('/registrar-credit-transfers', data);
export const completeCreditTransfer = (id: string, reference?: string) =>
  api.post<{ message: string }>(`/registrar-credit-transfers/${id}/complete`, { reference });
export const cancelCreditTransfer = (id: string) =>
  api.post<{ message: string }>(`/registrar-credit-transfers/${id}/cancel`);
export const getRegistrarCredit = () =>
  api.get<{ data: RegistrarCredit }>('/domains/registrar-credit');

export const getDomainStats = () =>
  api.get<{ data: DomainStats }>('/domains/stats');

export const getDomainLogs = (id: string) =>
  api.get<{ data: DomainLogRow[] }>(`/domains/${id}/logs`);

export interface DomainActivityRow {
  id: string;
  domain: string | null;
  client: string | null;
  type: 'register' | 'renew';
  years: number | null;
  price: number | null;
  paid_usd: number | null;
  created_at: string;
}

export interface DomainActivitySummary {
  count_register: number;
  count_renew: number;
  total_price: number;
  total_paid_usd: number;
}

export const getDomainActivityLog = (params?: { date_from?: string; date_to?: string; search?: string; type?: 'register' | 'renew'; page?: number }) =>
  api.get<{ data: { data: DomainActivityRow[]; last_page: number; current_page: number }; summary: DomainActivitySummary }>('/domains/activity-log', { params });

export const orderDomain = (data: {
  name: string; client_id: string; years: number;
  action: 'register' | 'transfer'; auth_info?: string;
}) => api.post<{ data: unknown; document: { id: string; document_number: string; total: number }; message: string }>('/domains/order', data);

export const addExistingDomain = (data: {
  name: string; client_id: string; registrar: 'tznic' | 'external';
  expires_at?: string; notes?: string; hosting_product_id?: string;
}) => api.post<{ data: unknown; message: string }>('/domains/add-existing', data);

export const assignHostingToDomain = (domainId: string, data: { product_id: string; expires_at?: string }) =>
  api.post<{ data: unknown; message: string }>(`/domains/${domainId}/assign-hosting`, data);

export const syncHostingDateToDomain = (domainId: string) =>
  api.post<{ data: unknown; message: string }>(`/domains/${domainId}/sync-hosting-date`);

/** Admin-only: remove an expired domain (and any tracked hosting/email plan) from our own records. */
export const deleteExpiredDomain = (domainId: string) =>
  api.delete<{ message: string }>(`/domains/${domainId}`);

/** Admin-only: cancel ONLY this domain's tracked hosting/email plan(s) — the domain itself is left untouched. */
export const cancelDomainHostingOnly = (domainId: string) =>
  api.post<{ message: string }>(`/domains/${domainId}/cancel-hosting`);

/** Reactivates every suspended tracked hosting/email plan for this domain (also un-suspends the real cPanel account behind it). */
export const unsuspendDomainHosting = (domainId: string) =>
  api.post<{ message: string }>(`/domains/${domainId}/unsuspend-hosting`);

/** Toggles manual "reviewed, confirmed correct" status for this domain + its hosting. */
export const toggleDomainVerified = (domainId: string) =>
  api.post<{ data: DomainRecord; message: string }>(`/domains/${domainId}/toggle-verified`);

/** Adds this domain's tracked hosting plan as a line item on its existing open invoice, if not already on it. */
export const bundleHostingIntoInvoice = (domainId: string) =>
  api.post<{ message: string }>(`/domains/${domainId}/bundle-hosting-into-invoice`);

/** Merges every other open invoice touching this domain (e.g. hosting's own separate invoice) into the domain's own renewal invoice. */
export const mergeDomainInvoices = (domainId: string) =>
  api.post<{ message: string }>(`/domains/${domainId}/merge-invoices`);

export interface RegistryGapRow {
  name: string;
  status: string;
  registered_at: string | null;
  expires_at: string | null;
  nsset_id: string | null;
}

/** Every domain the TZNIC/FRED registrant account owns that has no matching row in our own `domains` table. */
export const getDomainRegistryGap = () =>
  api.get<{ data: RegistryGapRow[]; total_at_registry: number }>('/domains/registry-gap');

export interface DomainNameservers {
  provider?: 'namecom';
  nsset: string | null;
  nameservers: string[];
  tech?: string[];
  shared_with: number;
}

export const getDomainNameservers = (id: string) =>
  api.get<{ data: DomainNameservers }>(`/domains/${id}/nameservers`);

export const updateDomainNameservers = (id: string, nameservers: string[]) =>
  api.put<{ data: { nsset: string; nameservers: string[] }; message: string }>(`/domains/${id}/nameservers`, { nameservers });

export const setDomainAutoRenew = (id: string, enabled: boolean) =>
  api.put<{ data: { auto_renew: boolean }; message: string }>(`/domains/${id}/auto-renew`, { enabled });

/** Live WHOIS contact for a domain — null when it isn't a contact MoBilling created for this client (pre-existing/imported handle), so it isn't self-editable here. */
export interface DomainWhoisContact {
  name: string | null;
  org: string | null;
  email: string | null;
  phone: string | null;
  city: string | null;
  street: string[];
  postal_code: string | null;
  country_code: string | null;
}
export const getDomainWhoisContact = (id: string) =>
  api.get<{ data: DomainWhoisContact | null }>(`/domains/${id}/whois-contact`);

export const updateDomainWhoisContact = (id: string, data: Omit<DomainWhoisContact, 'street'> & { street?: string[] }) =>
  api.put<{ message: string }>(`/domains/${id}/whois-contact`, data);

export const renewDomain = (id: string, years: number) =>
  api.post(`/domains/${id}/renew`, { years });

export const retryDomain = (id: string, authInfo?: string) =>
  api.post<{ data: DomainRecord; message: string }>(`/domains/${id}/retry`, authInfo ? { auth_info: authInfo } : {});

/** Re-pulls status/expiry/nameserver-handle from the registry for one domain — for when a domain (e.g. added via "add existing") is missing data. */
export const syncDomain = (id: string) =>
  api.post<{ data: DomainRecord; message: string }>(`/domains/${id}/sync`);

export const confirmManualRegistration = (id: string, data: { registered_at: string; expires_at: string }) =>
  api.post<{ data: DomainRecord; message: string }>(`/domains/${id}/confirm-manual`, data);

export const confirmManualRenewal = (id: string, data: { expires_at: string }) =>
  api.post<{ data: DomainRecord; message: string }>(`/domains/${id}/confirm-manual-renewal`, data);

export interface DomainAuthInfoResult {
  auth_info?: string;
  generated?: boolean;
  sent_by_registry?: boolean;
  contact_hint?: string | null;
  message?: string;
}
export const getDomainAuthInfo = (id: string) =>
  api.get<DomainAuthInfoResult>(`/domains/${id}/auth-info`);

// Settings
export const getRegistrarAccounts = () =>
  api.get<{ data: RegistrarAccountRow[] }>('/registrar-accounts');

export const testRegistrarAccount = (id: string) =>
  api.post<{ ok: boolean; credits: { zone: string; credit: string }[] }>(`/registrar-accounts/${id}/test`);

export interface RegistrarAccountInput {
  name: string;
  registrar_id: string;      // EPP username / handle, e.g. REG-MOINFOTECH
  password?: string;
  certificate?: string;      // PEM contents of the .crt
  private_key?: string;      // PEM contents of the .key
  host?: string;
  port?: number;
  is_sandbox?: boolean;
  is_active?: boolean;
}
export const createRegistrarAccount = (data: RegistrarAccountInput) =>
  api.post('/registrar-accounts', data);

export const updateRegistrarAccount = (id: string, data: Partial<RegistrarAccountInput>) =>
  api.put(`/registrar-accounts/${id}`, data);

export const deleteRegistrarAccount = (id: string) =>
  api.delete(`/registrar-accounts/${id}`);

export const getDomainTlds = () =>
  api.get<{ data: DomainTldRow[] }>('/domain-tlds');

export const createDomainTld = (data: Partial<DomainTldRow>) =>
  api.post('/domain-tlds', data);

export const updateDomainTld = (id: string, data: Partial<DomainTldRow>) =>
  api.put(`/domain-tlds/${id}`, data);

export const deleteDomainTld = (id: string) =>
  api.delete(`/domain-tlds/${id}`);

export const bulkMarginDomainTlds = (margin: number) =>
  api.post<{ updated: number; skipped: number }>('/domain-tlds/bulk-margin', { margin });

export interface SslExpiryRow {
  id: string;
  name: string;
  client: { id: string; name: string } | null;
  ssl_valid: boolean;
  ssl_expires_at: string | null;
  ssl_issuer: string | null;
  days_left: number | null;
}
export const getSslExpiry = (params?: { search?: string; invalid_only?: 0 | 1 }) =>
  api.get<{ data: SslExpiryRow[] }>('/domains/ssl-expiry', { params });

export interface DomainSuggestRow {
  tld: string; name: string; typed: boolean; popular: boolean; offered: boolean;
  status: 'pending' | 'available' | 'taken' | 'unavailable' | 'cannot_check' | 'not_offered' | 'disabled' | 'manual';
  message: string | null; register_price: number | null; years_min: number | null; years_max: number | null;
  can_order: boolean; check_group: 'batch' | 'single'; via?: string | null;
}
export type DomainSuggestFn = (name: string, opts?: { tlds?: string[]; check?: boolean }) => Promise<DomainSuggestRow[]>;

export const suggestDomains: DomainSuggestFn = async (name, opts) => {
  const res = await api.get<{ data: DomainSuggestRow[] }>('/domains/suggest', {
    params: { name, tlds: opts?.tlds?.join(','), check: opts?.check === false ? 0 : undefined },
  });
  return res.data.data;
};

// ── transfer-out readiness for linked Name.com domains (staff) ──
export const getDomainTransfer = (id: string) => api.get<{ data: any }>(`/domains/${id}/transfer`);
export const lockDomainTransfer = (id: string) => api.post<{ data: any; message: string }>(`/domains/${id}/transfer/lock`);
export const unlockDomainTransfer = (id: string) => api.post<{ data: any; message: string }>(`/domains/${id}/transfer/unlock`);
export const getDomainTransferCode = (id: string) => api.post<{ auth_code: string }>(`/domains/${id}/transfer/auth-code`);

// ── WHM DNS for a domain with no hosting account of its own (FRED/.tz domains mainly) ──
export interface DomainDnsServerOption { id: string; name: string; hostname: string; nameservers: string[] }
export const getDomainDnsServers = () => api.get<{ data: DomainDnsServerOption[] }>('/domains/dns-servers');

export interface DomainDnsZoneStatus {
  exists: boolean;
  server_id?: string;
  server_name?: string;
  ip?: string;
  nameservers?: string[];
}
export const getDomainDnsZoneStatus = (domainId: string) =>
  api.get<{ data: DomainDnsZoneStatus }>(`/domains/${domainId}/dns-zone-status`);

export const createDomainDnsZone = (domainId: string, data: { server_id: string; ip: string; point_to_server?: boolean }) =>
  api.post<{ message: string; data: { server_id: string; server_name: string; www_record_added: boolean } }>(`/domains/${domainId}/dns-zone`, data);

export interface DomainDnsZoneRecord { type: string; name: string; ttl: number; data: string[] }
export const getDomainDnsZone = (domainId: string) =>
  api.get<{ data: DomainDnsZoneRecord[] }>(`/domains/${domainId}/dns-zone`);

export interface DomainAddDnsRecordPayload {
  type: 'A' | 'AAAA' | 'CNAME' | 'TXT' | 'MX';
  name: string;
  ttl: number;
  value?: string;
  priority?: number;
}
export const addDomainDnsRecord = (domainId: string, data: DomainAddDnsRecordPayload) =>
  api.post<{ message: string }>(`/domains/${domainId}/dns-zone/records`, data);

export interface DomainEditDnsRecordPayload {
  old: DomainDnsZoneRecord;
  ttl: number;
  value?: string;
  priority?: number;
}
export const editDomainDnsRecord = (domainId: string, data: DomainEditDnsRecordPayload) =>
  api.put<{ message: string }>(`/domains/${domainId}/dns-zone/records`, data);

export const removeDomainDnsRecord = (domainId: string, old: DomainDnsZoneRecord) =>
  api.delete<{ message: string }>(`/domains/${domainId}/dns-zone/records`, { data: { old } });
