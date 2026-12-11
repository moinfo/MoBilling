import api from './axios';

export interface StaffReport {
  id:           string;
  user:         { id: string; name: string };
  report_type:  'daily' | 'weekly' | 'monthly';
  period_date:  string;
  period_label: string;
  achievements: string | null;
  challenges:   string | null;
  plans:        string | null;
  notes:        string | null;
  status:       'submitted' | 'reviewed';
  is_late:      boolean;
  reviewer:     { id: string; name: string } | null;
  reviewed_at:  string | null;
  review_notes: string | null;
  rating:       number | null;
  created_at:   string;
  replies?:     StaffReportReply[];
}

export interface StaffReportReply {
  id:          string;
  user:        { id: string; name: string };
  is_reviewer: boolean;
  message:     string;
  created_at:  string;
}

export interface ReportSettings {
  daily_target:          number;
  weekly_target:         number;
  monthly_target:        number;
  daily_deadline_time:   string;
  weekly_deadline_day:   number;
  weekly_deadline_time:  string;
  monthly_deadline_day:  number;
  monthly_deadline_time: string;
  penalties_enabled?:        boolean;
  penalty_missing_daily?:    number;
  penalty_late?:             number;
  penalty_missing_weekly?:   number;
  penalty_missing_monthly?:  number;
  working_days?:             number[];
}

export interface MonthStats {
  submitted: number;
  reviewed:  number;
  late:      number;
  target:    number;
  expected?: number;  // how many are due by today
  missing?:  number;  // due-by-today but not written
}

export interface StaffStat {
  user: { id: string; name: string };
  daily:   MonthStats;
  weekly:  MonthStats;
  monthly: MonthStats;
}

export interface DashboardData {
  this_month: { daily: MonthStats; weekly: MonthStats; monthly: MonthStats };
  recent_reviews: StaffReport[];
  settings: ReportSettings;
  team: { pending_review: number; staff: StaffStat[] } | null;
}

export const getReports = (params?: {
  report_type?: string; user_id?: string; status?: string;
}) => api.get<{ data: StaffReport[] }>('/staff-reports', { params });

export const createReport = (data: {
  report_type: string; period_date: string;
  achievements?: string; challenges?: string; plans?: string; notes?: string;
}) => api.post<{ data: StaffReport }>('/staff-reports', data);

export const updateReport = (id: string, data: {
  achievements?: string; challenges?: string; plans?: string; notes?: string;
}) => api.put<{ data: StaffReport }>(`/staff-reports/${id}`, data);

export const deleteReport = (id: string) =>
  api.delete(`/staff-reports/${id}`);

export const replyToReport = (id: string, message: string) =>
  api.post<{ data: StaffReport }>(`/staff-reports/${id}/reply`, { message });

export const reviewReport = (id: string, data: {
  rating?: number; review_notes?: string;
}) => api.post<{ data: StaffReport }>(`/staff-reports/${id}/review`, data);

export const getDashboard = () =>
  api.get<{ data: DashboardData }>('/staff-reports/dashboard');


export interface Holiday { id: string; date: string; name: string | null }

export interface DeductionItem {
  id: string; report_type: 'daily'|'weekly'|'monthly'; penalty_type: 'missing'|'late';
  period_date: string; amount: number; notes: string | null; waived: boolean; waive_reason: string | null;
}
export interface StaffDeductions {
  user: { id: string; name: string };
  total: number; count: number; late: number;
  by_type: { daily: number; weekly: number; monthly: number };
  items: DeductionItem[];
}
export interface DeductionsResponse { month_label: string; grand_total: number; staff: StaffDeductions[] }

export const getPenalties = (month: number, year: number) =>
  api.get<{ data: DeductionsResponse }>('/staff-reports/penalties', { params: { month, year } });
export const waivePenalty = (id: string, reason?: string) =>
  api.post(`/staff-reports/penalties/${id}/waive`, { reason });
export const unwaivePenalty = (id: string) =>
  api.post(`/staff-reports/penalties/${id}/unwaive`);
export const bulkWaivePenalties = (ids: string[], reason?: string) =>
  api.post<{ waived: number; skipped: number }>('/staff-reports/penalties/bulk-waive', { ids, reason });

export const getHolidays = () =>
  api.get<{ data: Holiday[] }>('/staff-reports/holidays');
export const addHoliday = (date: string, name?: string) =>
  api.post<{ data: Holiday }>('/staff-reports/holidays', { date, name });
export const deleteHoliday = (id: string) =>
  api.delete(`/staff-reports/holidays/${id}`);

export const getSettings = () =>
  api.get<{ data: ReportSettings }>('/staff-reports/settings');

export const updateSettings = (data: ReportSettings) =>
  api.put<{ data: ReportSettings }>('/staff-reports/settings', data);

export interface StaffWithSupervisor {
  id:            string;
  name:          string;
  supervisor:    { id: string; name: string } | null;
  // ISO weekdays (1=Mon..7=Sun) this person actually works. null = follow the
  // company-wide "Working days" setting above.
  working_days:  number[] | null;
}

export const getSupervisors = () =>
  api.get<{ data: StaffWithSupervisor[] }>('/staff-reports/supervisors');

export const updateSupervisor = (
  userId: string,
  changes: { supervisor_id?: string | null; working_days?: number[] | null },
) =>
  api.put<{ data: StaffWithSupervisor }>(`/staff-reports/supervisors/${userId}`, changes);

// ── Per-staff monthly report matrix (daily/weekly/monthly status) ──────────
export interface MatrixDaily { date: string; weekday: string; status: 'submitted' | 'late' | 'missing'; submitted_at: string | null; deduction: number }
export interface MatrixWeekly { week_label: string; status: 'submitted' | 'late' | 'missing' | 'pending'; submitted_at: string | null; deduction: number }
export interface StaffReportMatrix {
  user: { id: string; name: string };
  month_label: string;
  daily: MatrixDaily[];
  weekly: MatrixWeekly[];
  monthly: { label: string; status: string; submitted_at: string | null; deduction: number };
  totals: { daily_expected: number; daily_written: number; daily_missing: number; late: number; weekly_expected: number; weekly_covered: number; deduction_total: number };
}
export interface StaffListItem { id: string; name: string }
export const getStaffList = () => api.get<{ data: StaffListItem[] }>('/staff-reports/supervisors');
export const getStaffReportMatrix = (user_id: string, month: number, year: number) =>
  api.get<{ data: StaffReportMatrix }>('/staff-reports/report', { params: { user_id, month, year } });
export const exportStaffReportMatrix = (user_id: string, month: number, year: number, format: 'pdf' | 'csv') =>
  api.get('/staff-reports/report/export', { params: { user_id, month, year, format }, responseType: 'blob' });

// ── All-staff monthly matrix (rows = staff, columns = day of month, daily report only) ──
export interface StaffReportMatrixCell { label: string; deduction: number }
export interface StaffReportMatrixRow {
  user: { id: string; name: string };
  cells: Record<string, StaffReportMatrixCell>; // keyed by day-of-month, e.g. "1".."31"
  totals: StaffReportMatrix['totals'];
}
export interface StaffReportAllMatrix {
  month_label: string;
  days_in_month: number;
  staff: StaffReportMatrixRow[];
}
export const getStaffReportAllMatrix = (month: number, year: number) =>
  api.get<{ data: StaffReportAllMatrix }>('/staff-reports/matrix', { params: { month, year } });
