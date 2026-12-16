import api from './axios';

export interface ProductService {
  id: string;
  type: 'product' | 'service';
  name: string;
  code: string | null;
  description: string | null;
  price: string;
  tax_percent: string;
  unit: string;
  category: string | null;
  billing_cycle: string | null;
  invoice_day_of_month: number | null;
  is_active: boolean;
  provisioning_type: 'none' | 'whm_cpanel' | 'linode' | 'linode_vps';
  server_id: string | null;
  cpanel_package: string | null;
  linode_type: string | null;
  linode_region: string | null;
  linode_image: string | null;
  subscriptions_count?: number;
  active_subscriptions_count?: number;
  clients_count?: number;
  auto_provision: boolean;
  portal_visible: boolean;
  free_domain: boolean;
  managed_by_platform: boolean;
  created_at: string;
}

export interface ProductServiceFormData {
  type: 'product' | 'service';
  name: string;
  code: string;
  description: string;
  price: number;
  tax_percent: number;
  unit: string;
  category: string;
  billing_cycle: string;
  invoice_day_of_month?: number | null;
  is_active: boolean;
  provisioning_type?: 'none' | 'whm_cpanel' | 'linode' | 'linode_vps';
  server_id?: string | null;
  cpanel_package?: string;
  linode_type?: string | null;
  linode_region?: string | null;
  linode_image?: string | null;
  auto_provision?: boolean;
  portal_visible?: boolean;
  free_domain?: boolean;
}

export const getProductServices = (params?: { search?: string; type?: string; page?: number; active_only?: boolean; per_page?: number }) =>
  api.get('/product-services', { params });

export const getProductService = (id: string) =>
  api.get<{ data: ProductService }>(`/product-services/${id}`);

export const createProductService = (data: ProductServiceFormData) =>
  api.post('/product-services', data);

export const updateProductService = (id: string, data: ProductServiceFormData) =>
  api.put(`/product-services/${id}`, data);

export const deleteProductService = (id: string) =>
  api.delete(`/product-services/${id}`);

export const bulkMarginProductServices = (margin: number) =>
  api.post<{ updated: number; skipped: number }>('/product-services/bulk-margin', { margin });
