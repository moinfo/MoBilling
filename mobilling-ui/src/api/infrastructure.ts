import api from './axios';

export interface InfrastructureRow {
  id: string;
  platform: 'cPanel' | 'Linode';
  server: string;
  points_to: string[] | null;
  exists_on_server: boolean | null;
  billed_for: string | null;
  total_charge: number | null;
  charge_breakdown: string | null;
  has_duplicate_billing: boolean;
  domain_id: string | null;
  verified_at: string | null;
  label: string;
  client: string | null;
  client_id: string | null;
  plan: string | null;
  status: string;
  expires_at: string | null;
  domain_tracked: boolean;
  link: string;
}

export interface InfrastructureOverview {
  data: InfrastructureRow[];
  current_page: number;
  last_page: number;
  total: number;
  cpanel_count: number;
  linode_count: number;
}

export const getInfrastructureOverview = (params: {
  page?: number; per_page?: number; platform?: string; domain_tracked?: string; status?: string; search?: string;
  sort_by?: string; sort_dir?: 'asc' | 'desc'; removed_on_server?: string;
}) => api.get<{ data: InfrastructureOverview }>('/infrastructure-overview', { params });

export const fixDuplicateBilling = (domain: string, clientId: string) =>
  api.post<{ message: string }>('/infrastructure-overview/fix-duplicate-billing', { domain, client_id: clientId });
