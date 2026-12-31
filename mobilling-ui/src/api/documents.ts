import api from './axios';
import { Client } from './clients';

export interface DocumentItem {
  id?: string;
  product_service_id: string | null;
  item_type: 'product' | 'service';
  description: string;
  quantity: number;
  price: number;
  discount_type: 'percent' | 'flat';
  discount_value: number;
  tax_percent: number;
  tax_amount?: number;
  total?: number;
  unit: string;
  service_from?: string | null;
  service_to?: string | null;
}

export interface Refund {
  id: string;
  amount: number;
  method: 'wallet' | 'cash' | 'bank' | 'mpesa' | 'pesapal' | 'other';
  reference: string | null;
  notes: string | null;
  created_at: string;
}

export interface LinkedCreditNote {
  id: string;
  document_number: string;
  total: number;
  status: string;
}

export interface Document {
  id: string;
  type: 'quotation' | 'proforma' | 'invoice' | 'credit_note';
  document_number: string;
  client: Client;
  client_id: string;
  parent_id: string | null;
  date: string;
  due_date: string | null;
  subtotal: string;
  discount_amount: string;
  tax_amount: string;
  total: string;
  notes: string | null;
  status: string;
  overdue_stage: string | null;
  reminder_count: number;
  /** Total unpaid invoices (sent/overdue/partial) for this client across the
   * whole account — not just this page/date range. Invoices only. */
  client_unpaid_count?: number;
  paid_amount: number;
  balance_due: number;
  items: DocumentItem[];
  payments?: Payment[];
  allow_installments?: boolean;
  installment_start_after?: 'first_installment' | 'full_payment';
  installments?: Installment[];
  /** The client's own domains/hosting plans (invoices only) — lets the unpaid list show
   * whether a renewal is coming up without opening the Domains page separately. */
  domains?: { name: string; expires_at: string | null }[];
  hosting?: { label: string; product_name: string | null; category: string | null; expire_date: string | null; status: string }[];
  /** Did the hosting this invoice paid for actually get provisioned, and did the client
   * actually get their login details? Invoice detail only (not the list), whm_cpanel products only. */
  hosting_provisioning?: HostingProvisioningStatus[];
  refunds?: Refund[];
  linked_credit_notes?: LinkedCreditNote[];
  collection_reviewed_by?: string | null;
  collection_reviewed_by_name?: string | null;
  collection_reviewed_at?: string | null;
  collection_review_notes?: string | null;
  created_at: string;
  /** The document's own tenant (whitelisted fields only) — present on a single-document fetch
   * (GET /documents/{id}), not on list rows. Authoritative source for outbound branding (company
   * name, payment terms) — prefer this over the logged-in user's own cached tenant object. */
  tenant?: {
    name: string;
    currency: string;
    late_fee_enabled: boolean;
    late_fee_percent: number;
    late_fee_days: number;
    payment_instructions: string | null;
  };
}

export interface Installment {
  sequence: number;
  label: string;
  percent: number | null;
  amount: number;
  status: 'pending' | 'paid';
  paid_at: string | null;
}

export interface HostingProvisioningStatus {
  domain: string;
  status: 'not_provisioned' | 'pending' | 'active' | 'suspended' | 'terminated' | 'failed';
  failure_reason: string | null;
  skipped_reason: string | null;
  adopted_from_whmcs: boolean;
  credentials_sent_at: string | null;
  credentials_send_error: string | null;
}

export interface Payment {
  id: string;
  client_id: string | null;
  document_id: string | null;
  amount: string;
  payment_date: string;
  payment_method: string;
  reference: string | null;
  notes: string | null;
  receipt_number?: string | null;
  installment?: { sequence: number; label: string } | null;
  attachment_url: string | null;
  client?: { name: string; email: string } | null;
  received_by?: { id: string; name: string } | null;
  created_at: string;
}

export interface DocumentFormData {
  client_id: string;
  type: 'quotation' | 'proforma' | 'invoice';
  date: string;
  due_date: string | null;
  notes: string;
  items: DocumentItem[];
  allow_installments?: boolean;
  installment_percentages?: number[];
  installment_start_after?: 'first_installment' | 'full_payment';
}

export const getDocuments = (params?: { type?: string; search?: string; page?: number; status?: string; per_page?: number; date_from?: string; date_to?: string; client_id?: string; followup?: 'overdue'; sort?: 'client' }) =>
  api.get('/documents', { params });

export interface DocumentStats { draft: number; unpaid: number; overdue: number; paid: number }
export const getDocumentStats = (params?: { type?: string; date_from?: string; date_to?: string }) =>
  api.get<{ data: DocumentStats }>('/documents-stats', { params });

export const getDocument = (id: string) =>
  api.get<{ data: Document }>(`/documents/${id}`);

export const createDocument = (data: DocumentFormData) =>
  api.post('/documents', data);

export const updateDocument = (id: string, data: DocumentFormData) =>
  api.put(`/documents/${id}`, data);

export const deleteDocument = (id: string) =>
  api.delete(`/documents/${id}`);

export const convertDocument = (id: string, targetType: string) =>
  api.post(`/documents/${id}/convert`, { target_type: targetType });

export const downloadPdf = (id: string) =>
  api.get(`/documents/${id}/pdf`, { responseType: 'blob' });

/** Public, no-login links for this invoice (view page + signed PDF, valid 30 days) -- safe to paste into WhatsApp/email. */
export const getPublicLinks = (id: string) =>
  api.get<{ data: { view_url: string; pdf_url: string } }>(`/documents/${id}/public-links`);

export const sendDocument = (id: string, send_email = true) =>
  api.post(`/documents/${id}/send`, { send_email });

export const sendDocumentWhatsApp = (id: string) =>
  api.post<{ message: string }>(`/documents/${id}/send-whatsapp`);

export const submitForApproval = (id: string) =>
  api.patch(`/documents/${id}/submit-for-approval`);

export const approveDocument = (id: string, send_email = true) =>
  api.patch(`/documents/${id}/approve`, { send_email });

export const rejectDocument = (id: string, reason?: string) =>
  api.patch(`/documents/${id}/reject`, { reason });

export const updateDocumentDueDate = (id: string, due_date: string) =>
  api.patch(`/documents/${id}/due-date`, { due_date });

export const returnDocumentToDraft = (id: string) =>
  api.patch(`/documents/${id}/return-to-draft`);

export const downloadPaymentReceipt = async (id: string) => {
  const res = await api.get(`/payments-in/${id}/receipt-pdf`, { responseType: 'blob' });
  const url = window.URL.createObjectURL(new Blob([res.data]));
  const link = document.createElement('a');
  link.href = url;
  link.setAttribute('download', `receipt-${id.substring(0, 8)}.pdf`);
  document.body.appendChild(link);
  link.click();
  link.remove();
  window.URL.revokeObjectURL(url);
};

// Payments In
export const getPaymentsIn = (params?: { document_id?: string; page?: number; per_page?: number; search?: string; date_from?: string; date_to?: string }) =>
  api.get('/payments-in', { params });

export const createPaymentIn = (data: {
  client_id: string;
  document_id?: string;
  amount: number;
  payment_date: string;
  payment_method: string;
  reference?: string;
  notes?: string;
  send_email?: boolean;
}) => api.post('/payments-in', data);

export const updatePaymentIn = (id: string, data: {
  client_id: string;
  document_id?: string;
  amount: number;
  payment_date: string;
  payment_method: string;
  reference?: string;
  notes?: string;
}) => api.put(`/payments-in/${id}`, data);

export const deletePaymentIn = (id: string) =>
  api.delete(`/payments-in/${id}`);

export const resendReceipt = (id: string) =>
  api.post(`/payments-in/${id}/resend-receipt`);

export const resendInvoice = (documentId: string) =>
  api.post(`/documents/${documentId}/send`);

export const remindUnpaid = (documentIds: string[], channel: 'email' | 'sms' | 'whatsapp' | 'both') =>
  api.post('/documents/remind-unpaid', { document_ids: documentIds, channel });

// Refunds
export const createRefund = (invoiceId: string, data: {
  amount: number;
  method: 'wallet' | 'cash' | 'bank' | 'mpesa' | 'pesapal' | 'other';
  reference?: string;
  reason?: string;
}) => api.post(`/documents/${invoiceId}/refunds`, data);

export const getRefunds = (params?: { document_id?: string; page?: number; per_page?: number }) =>
  api.get('/refunds', { params });

export const cancelDocument = (id: string) =>
  api.patch(`/documents/${id}/cancel`);

export const uncancelDocument = (id: string) =>
  api.patch(`/documents/${id}/uncancel`);

export const removeDocumentItem = (documentId: string, itemId: string) =>
  api.delete(`/documents/${documentId}/items/${itemId}`);

export const mergeInvoices = (documentIds: string[]) =>
  api.post<{ data: Document; message: string }>('/documents/merge', { document_ids: documentIds });

// Next Bills
export interface NextBillItem {
  subscription_id: string;
  client_id: string;
  client_name: string;
  client_email: string;
  product_service_id: string;
  product_service_name: string;
  billing_cycle: string;
  price: string;
  quantity: number;
  last_billed: string | null;
  next_bill: string | null;
  is_overdue: boolean;
}

export const getNextBills = () =>
  api.get<{ data: NextBillItem[] }>('/next-bills');

/** Admin approves an unpaid invoice as legitimately collectible (required before it can be assigned for follow-up). */
export const approveForCollection = (id: string, notes?: string) =>
  api.post<{ data: Document; message: string }>(`/documents/${id}/approve-collection`, { notes: notes || undefined });

export interface BulkApproveResult {
  approved: string[];
  skipped: { document_id: string; document_number: string | null; reason: string }[];
  message: string;
}

export const bulkApproveForCollection = (documentIds: string[], notes?: string) =>
  api.post<BulkApproveResult>('/documents/bulk-approve-collection', { document_ids: documentIds, notes: notes || undefined });
