import api from './axios';

export interface Client {
  id: string;
  name: string;
  status: 'active' | 'inactive' | string;
  email: string | null;
  portal_emails?: string[];
  phone: string | null;
  address: string | null;
  tax_id: string | null;
  first_name?: string | null;
  last_name?: string | null;
  company_name?: string | null;
  address_1?: string | null;
  address_2?: string | null;
  city?: string | null;
  state?: string | null;
  postcode?: string | null;
  country?: string | null;
  active_subscriptions_count?: number;
  subscription_total?: number;
  created_at: string;
}

export interface ClientFormData {
  name: string;
  email: string;
  phone: string;
  address: string;
  tax_id: string;
  /** Only meaningful when editing (new clients are always created active). 'merged' is a
   * system-set terminal state from the client-merge feature — the form reads it to show a
   * read-only notice, but never sends it back; only 'active'/'inactive' are ever submitted. */
  status?: 'active' | 'inactive' | 'merged';
  first_name?: string;
  last_name?: string;
  company_name?: string;
  address_1?: string;
  address_2?: string;
  city?: string;
  state?: string;
  postcode?: string;
  country?: string;
}

export const getClients = (params?: {
  search?: string;
  page?: number;
  per_page?: number;
  sort?: 'name' | 'subscriptions' | 'amount' | 'newest';
  has_subscriptions?: 1 | 0;
  status?: 'active' | 'inactive' | 'all';
}) => api.get('/clients', { params });

export interface ClientStats {
  total_clients: number;
  active_clients: number;
  inactive_clients: number;
  with_subscriptions: number;
  without_subscriptions: number;
  active_subscriptions: number;
  new_this_month: number;
  subscription_value?: number;
  credit_balance_total?: number;
}

export const getClientStats = () =>
  api.get<{ data: ClientStats }>('/clients/stats');

export const getClient = (id: string) =>
  api.get<{ data: Client }>(`/clients/${id}`);

export const createClient = (data: ClientFormData) =>
  api.post('/clients', data);

export const updateClient = (id: string, data: ClientFormData) =>
  api.put(`/clients/${id}`, data);

export const deleteClient = (id: string) =>
  api.delete(`/clients/${id}`);

export interface ClientCommunicationLog {
  id: string;
  channel: 'email' | 'sms' | 'whatsapp';
  type: string;
  recipient: string;
  subject: string | null;
  message: string | null;
  status: 'sent' | 'failed';
  error: string | null;
  created_at: string;
}

export const getClientCommunications = (clientId: string, opts?: { types?: string[]; limit?: number }) =>
  api.get<{ data: ClientCommunicationLog[] }>(`/clients/${clientId}/communications`, {
    params: {
      types: opts?.types?.length ? opts.types.join(',') : undefined,
      limit: opts?.limit,
    },
  });

export interface ClientProfile {
  client: Client;
  summary: {
    total_invoiced: number;
    total_paid: number;
    balance: number;
    active_subscriptions: number;
    total_subscription_value: number;
  };
  subscriptions: {
    id: string;
    product_service_name: string;
    label: string | null;
    billing_cycle: string;
    quantity: number;
    price: string;
    start_date: string;
    status: string;
    next_bill: string | null;
  }[];
  addons: {
    id: string;
    name: string;
    price: string;
    billing_cycle: string;
    start_date: string | null;
    status: string;
  }[];
  invoices: {
    id: string;
    document_number: string;
    description?: string | null;
    date: string;
    due_date: string | null;
    subtotal: number;
    late_fee: number;
    total: string;
    paid_amount: number;
    balance_due: number;
    status: string;
  }[];
  quotations: {
    id: string;
    document_number: string;
    subject?: string | null;
    date: string;
    valid_until: string | null;
    total: string;
    status: string;
  }[];
  payments: {
    id: string;
    amount: string;
    payment_date: string;
    payment_method: string;
    reference: string | null;
    document_number: string | null;
  }[];
  communication_logs: ClientCommunicationLog[];
  is_reseller?: boolean;
  reseller_membership?: { expire_date: string | null } | null;
  contacts: ClientContact[];
}

export const getClientProfile = (id: string) =>
  api.get<{ data: ClientProfile }>(`/clients/${id}/profile`);

export const makeClientReseller = (clientId: string) =>
  api.post<{ data: { subscription_id: string; document_id: string; document_number: string }; message: string }>(
    `/clients/${clientId}/make-reseller`
  );

// Client Contacts (additional contacts, WHMCS-style)
export interface ClientContact {
  id: string;
  name: string;
  email: string | null;
  phone: string | null;
  role: string | null;
  notes: string | null;
  receives_notifications: boolean;
}

export interface ClientContactFormData {
  name: string;
  email?: string;
  phone?: string;
  role?: string;
  notes?: string;
  receives_notifications?: boolean;
}

export const getClientContacts = (clientId: string) =>
  api.get<{ data: ClientContact[] }>(`/clients/${clientId}/contacts`);

export const createClientContact = (clientId: string, data: ClientContactFormData) =>
  api.post(`/clients/${clientId}/contacts`, data);

export const updateClientContact = (clientId: string, contactId: string, data: Partial<ClientContactFormData>) =>
  api.put(`/clients/${clientId}/contacts/${contactId}`, data);

export const deleteClientContact = (clientId: string, contactId: string) =>
  api.delete(`/clients/${clientId}/contacts/${contactId}`);

// Client Portal Users (tenant admin)
export interface ClientPortalUser {
  id: string;
  name: string;
  email: string;
  phone: string | null;
  role: 'admin' | 'viewer';
  is_active: boolean;
  last_login_at: string | null;
}

export const getClientPortalUsers = (clientId: string) =>
  api.get<{ data: ClientPortalUser[] }>(`/clients/${clientId}/portal-users`);

export const createClientPortalUser = (clientId: string, data: { name: string; email: string; password: string; phone?: string; role: string }) =>
  api.post(`/clients/${clientId}/portal-users`, data);

export const updateClientPortalUser = (clientId: string, userId: string, data: Partial<ClientPortalUser & { password?: string }>) =>
  api.put(`/clients/${clientId}/portal-users/${userId}`, data);

export const deleteClientPortalUser = (clientId: string, userId: string) =>
  api.delete(`/clients/${clientId}/portal-users/${userId}`);

export const portalLoginAsClient = (clientId: string) =>
  api.post<{ user: any; token: string; user_type: string; permissions: string[]; message: string }>(`/clients/${clientId}/portal-login`);

export const changePortalPassword = (clientId: string, password: string, portalUserId?: string) =>
  api.post<{ message: string }>(`/clients/${clientId}/portal-password`, { password, portal_user_id: portalUserId });

// ── Portal user directory (all clients, admin-wide) ─────────────────────────
export interface PortalUserRow extends ClientPortalUser {
  client: { id: string; name: string };
}
export interface PortalUserPage {
  data: PortalUserRow[];
  total: number;
  current_page: number;
  last_page: number;
}
export const getAllPortalUsers = (params?: { search?: string; role?: string; is_active?: 0 | 1; page?: number; per_page?: number }) =>
  api.get<{ data: PortalUserPage }>('/portal-users', { params });

// ── Client credit (staff) ─────────────────────────────────────────────────────

export const getClientCredit = (clientId: string) =>
  api.get<{ data: { balance: number; ledger: { id: string; type: string; amount: number; balance_after: number; notes: string | null; created_at: string }[] } }>(`/clients/${clientId}/credit`);

export const adjustClientCredit = (clientId: string, amount: number, notes: string) =>
  api.post(`/clients/${clientId}/credit/adjust`, { amount, notes });

export const updateClientNotes = (clientId: string, notes: string) =>
  api.put(`/clients/${clientId}/notes`, { notes });

// ── Merge Clients (WHMCS-style) ──────────────────────────────────────────────

export const mergeClients = (firstClientId: string, secondClientId: string, keep: 'first' | 'second') =>
  api.post<{ data: { survivor_id: string; moved: Record<string, number> }; message: string }>(
    `/clients/${firstClientId}/merge`,
    { second_client_id: secondClientId, keep }
  );
