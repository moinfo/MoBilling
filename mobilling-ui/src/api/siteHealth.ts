import api from './axios';

export interface SiteHealthRow {
  id: string;
  domain: string;
  status: 'healthy' | 'client_issue' | 'investigate';
  fault: string | null;
  http_status_code: number | null;
  consecutive_failures: number;
  last_checked_at: string | null;
  last_ok_at: string | null;
  client_notified_at: string | null;
  client: { id: string; name: string } | null;
  ticket: { id: string; ticket_number: string; status: string } | null;
  suggested_message: string | null;
}

export const FAULT_LABELS: Record<string, string> = {
  no_dns: "Domain isn't resolving (no DNS configured)",
  dns_elsewhere: 'DNS points away from us (or via a proxy like Cloudflare)',
  suspended_billing: 'Suspended — unpaid invoice',
  suspended_bandwidth: 'Suspended — bandwidth limit reached',
  suspended_unexplained: 'Suspended — reason unclear',
  unreachable: "Site isn't responding",
  server_error: 'Site is returning a server error',
};

export const getSiteHealth = (params?: { status?: string; page?: number; per_page?: number }) =>
  api.get<{ data: { data: SiteHealthRow[]; current_page: number; last_page: number } }>('/site-health', { params });

export const getSiteHealthStats = () =>
  api.get<{ healthy: number; client_issue: number; investigate: number }>('/site-health/stats');

export const notifySiteHealthClient = (id: string, message: string) =>
  api.post(`/site-health/${id}/notify-client`, { message });
