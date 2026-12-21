import api from './axios';

export interface DomainReviewRow {
  id: string;
  domain: string;
  client: { id: string; name: string } | null;
  due_date: string;
  days_overdue: number;
  status: 'pending' | 'ok' | 'flagged';
  reviewed_by: string | null;
  reviewed_at: string | null;
  notes: string | null;
  ticket: { id: string; ticket_number: string; status: string } | null;
}

export const getDomainReviews = (params?: { status?: string; page?: number; per_page?: number; due?: 'all' }) =>
  api.get<{ data: { data: DomainReviewRow[]; current_page: number; last_page: number } }>('/domain-reviews', { params });

export const getDomainReviewStats = () =>
  api.get<{ pending: number; due_today: number; overdue: number; flagged: number }>('/domain-reviews/stats');

export const markDomainReviewOk = (id: string, notes?: string) =>
  api.post<{ data: DomainReviewRow }>(`/domain-reviews/${id}/ok`, { notes });

export const flagDomainReview = (id: string, notes: string) =>
  api.post<{ data: DomainReviewRow }>(`/domain-reviews/${id}/flag`, { notes });
