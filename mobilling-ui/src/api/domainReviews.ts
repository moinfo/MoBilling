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

export interface DomainReviewScheduleDay {
  date: string;
  label: string;
  is_today: boolean;
  count: number;
  overdue_included: number;
}

export interface DomainReviewSchedule {
  month: string;
  days_remaining: number;
  total_pending_this_month: number;
  days: DomainReviewScheduleDay[];
}

export const getDomainReviews = (params?: { status?: string; page?: number; per_page?: number; due?: 'all'; due_date?: string }) =>
  api.get<{ data: { data: DomainReviewRow[]; current_page: number; last_page: number } }>('/domain-reviews', { params });

export const getDomainReviewStats = () =>
  api.get<{ pending: number; due_today: number; overdue: number; flagged: number }>('/domain-reviews/stats');

export const getDomainReviewSchedule = () =>
  api.get<DomainReviewSchedule>('/domain-reviews/schedule');

export const markDomainReviewOk = (id: string, notes?: string) =>
  api.post<{ data: DomainReviewRow }>(`/domain-reviews/${id}/ok`, { notes });

export const flagDomainReview = (id: string, notes: string) =>
  api.post<{ data: DomainReviewRow }>(`/domain-reviews/${id}/flag`, { notes });
