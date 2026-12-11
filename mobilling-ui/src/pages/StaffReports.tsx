import { useState, useEffect } from 'react';
import {
  Title, Tabs, Stack, Group, Button, Badge, Text, Paper, ActionIcon,
  Textarea, Modal, Loader, Center, ThemeIcon, Select, Divider, Switch,
  SegmentedControl, Avatar, ScrollArea, RingProgress, SimpleGrid,
  NumberInput, Alert, TextInput, Table, Drawer, Chip, Checkbox, Tooltip,
} from '@mantine/core';
import { DatePickerInput, MonthPickerInput, TimeInput } from '@mantine/dates';
import { useDisclosure } from '@mantine/hooks';
import { useForm } from '@mantine/form';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { notifications } from '@mantine/notifications';
import { Rating } from '@mantine/core';
import {
  IconPlus, IconEdit, IconTrash, IconCalendar, IconCheck,
  IconClipboardList, IconUsers, IconStar, IconAlertCircle,
  IconSettings, IconChartBar, IconAlertTriangle, IconMoodHappy,
  IconClock, IconTarget, IconTrendingUp, IconEye, IconArrowLeft,
  IconSearch, IconSend, IconReceiptOff,
} from '@tabler/icons-react';
import dayjs from 'dayjs';
import isoWeek from 'dayjs/plugin/isoWeek';
dayjs.extend(isoWeek);
import {
  getReports, createReport, updateReport, deleteReport, reviewReport, replyToReport,
  getDashboard, getSettings, updateSettings, getSupervisors, updateSupervisor,
  getHolidays, addHoliday, deleteHoliday,
  getPenalties, waivePenalty, unwaivePenalty, bulkWaivePenalties,
  type StaffReport, type ReportSettings, type MonthStats, type StaffStat,
  type StaffWithSupervisor,
  getStaffList, getStaffReportMatrix, exportStaffReportMatrix, type StaffReportMatrix,
  getStaffReportAllMatrix,
} from '../api/staffReports';
import { usePermissions } from '../hooks/usePermissions';

// ── Config ────────────────────────────────────────────────────────────────────

const TYPE_CONFIG = {
  daily:   { color: 'blue',   label: 'Daily'   },
  weekly:  { color: 'teal',   label: 'Weekly'  },
  monthly: { color: 'violet', label: 'Monthly' },
} as const;

const STATUS_CONFIG = {
  submitted: { color: 'orange', label: 'Pending Review' },
  reviewed:  { color: 'green',  label: 'Reviewed'       },
} as const;

const DAY_NAMES: Record<number, string> = {
  1: 'Monday', 2: 'Tuesday', 3: 'Wednesday',
  4: 'Thursday', 5: 'Friday', 6: 'Saturday', 7: 'Sunday',
};

type ReportType = 'daily' | 'weekly' | 'monthly';

// ── Helpers ───────────────────────────────────────────────────────────────────

function normalizePeriodDate(type: ReportType, date: Date): Date {
  const d = dayjs(date);
  if (type === 'weekly')  return d.isoWeekday(1).toDate();
  if (type === 'monthly') return d.startOf('month').toDate();
  return date;
}

function weekRangeLabel(date: Date): string {
  const mon = dayjs(date).isoWeekday(1);
  return `${mon.format('D MMM')} – ${mon.add(6, 'day').format('D MMM YYYY')}`;
}

// ── Main page ─────────────────────────────────────────────────────────────────

export default function StaffReports() {
  const { can } = usePermissions();

  // can see team reports if they can review (assigned subordinates) or view_all (everyone)
  const canSeeTeam = can('staff_reports.review') || can('staff_reports.view_all');
  // Each tab needs its own permission; the page opens on the first tab the user can see.
  const tabAccess = {
    dashboard: can('staff_reports.dashboard'),
    mine: can('staff_reports.submit'),
    team: canSeeTeam,
    report: can('staff_reports.report'),
    deductions: can('staff_reports.deductions'),
    settings: can('staff_reports.settings'),
  };
  const firstTab = (Object.keys(tabAccess) as (keyof typeof tabAccess)[]).find((k) => tabAccess[k]) ?? null;
  const [tab, setTab] = useState<string | null>(null);
  const activeTab = tab && tabAccess[tab as keyof typeof tabAccess] ? tab : firstTab;

  return (
    <Stack>
      <Title order={2}>Staff Reports</Title>
      <Tabs value={activeTab} onChange={setTab} keepMounted={false}>
        <Tabs.List>
          {tabAccess.dashboard && (<Tabs.Tab value="dashboard" leftSection={<IconChartBar size={15} />}>
            Dashboard
          </Tabs.Tab>)}
          {tabAccess.mine && (<Tabs.Tab value="mine" leftSection={<IconClipboardList size={15} />}>
              My Reports
            </Tabs.Tab>)}
          {tabAccess.team && (<Tabs.Tab value="team" leftSection={<IconUsers size={15} />}>
              Team Reports
            </Tabs.Tab>)}
          {tabAccess.report && (<Tabs.Tab value="report" leftSection={<IconChartBar size={15} />}>
              Report
            </Tabs.Tab>)}
          {tabAccess.deductions && (<Tabs.Tab value="deductions" leftSection={<IconReceiptOff size={15} />}>
              Deductions
            </Tabs.Tab>)}
          {tabAccess.settings && (<Tabs.Tab value="settings" leftSection={<IconSettings size={15} />}>
              Settings
            </Tabs.Tab>)}
        </Tabs.List>

        {tabAccess.dashboard && (<Tabs.Panel value="dashboard" pt="md">
          <DashboardTab can={can} canSeeTeam={canSeeTeam} />
        </Tabs.Panel>)}

        {tabAccess.mine && (<Tabs.Panel value="mine" pt="md">
            <MyReportsTab can={can} />
          </Tabs.Panel>)}
        {tabAccess.team && (<Tabs.Panel value="team" pt="md">
            <TeamReportsTab can={can} />
          </Tabs.Panel>)}
        {tabAccess.report && (<Tabs.Panel value="report" pt="md">
            <MatrixReportTab />
          </Tabs.Panel>)}
        {tabAccess.deductions && (<Tabs.Panel value="deductions" pt="md">
            <DeductionsTab />
          </Tabs.Panel>)}
        {tabAccess.settings && (<Tabs.Panel value="settings" pt="md">
            <SettingsTab />
          </Tabs.Panel>)}
      </Tabs>
    </Stack>
  );
}

// ── Dashboard Tab ─────────────────────────────────────────────────────────────

function DashboardTab({ can, canSeeTeam }: { can: (p: string) => boolean; canSeeTeam: boolean }) {
  const { data, isLoading } = useQuery({
    queryKey: ['staff-reports-dashboard'],
    queryFn:  getDashboard,
  });

  const dash = data?.data?.data;

  if (isLoading) return <Center py="xl"><Loader /></Center>;
  if (!dash)     return null;

  const { this_month, recent_reviews, settings, team } = dash;
  const month = dayjs().format('MMMM YYYY');
  const isSupervisor = canSeeTeam;

  return (
    <Stack gap="lg">
      {/* Supervisor: pending review alert */}
      {isSupervisor && team && team.pending_review > 0 && (
        <Alert
          icon={<IconAlertCircle size={16} />}
          color="orange"
          title={`${team.pending_review} report${team.pending_review !== 1 ? 's' : ''} awaiting your review`}
        >
          Open the Team Reports tab to review and leave feedback on your team's submissions.
        </Alert>
      )}

      {/* ── ADMIN: Team overview table ─────────────────────────────────────── */}
      {isSupervisor && team && team.staff.length > 0 && (
        <div>
          <Group gap="xs" mb="sm">
            <ThemeIcon size="sm" variant="light" color="blue" radius="xl">
              <IconTrendingUp size={14} />
            </ThemeIcon>
            <Text size="sm" fw={700} tt="uppercase" c="dimmed">Team Overview — {month}</Text>
          </Group>
          <TeamStatsTable staff={team.staff} />
        </div>
      )}

      {/* ── MY PROGRESS (always shown if user can submit) ─────────────────── */}
      {can('staff_reports.submit') && (
        <div>
          <Text size="sm" fw={600} c="dimmed" mb="sm" tt="uppercase">
            {isSupervisor ? 'My Progress' : month + ' Progress'}
          </Text>
          <SimpleGrid cols={{ base: 1, sm: 3 }} spacing="sm">
            <ProgressCard type="daily"   stats={this_month.daily}   settings={settings} />
            <ProgressCard type="weekly"  stats={this_month.weekly}  settings={settings} />
            <ProgressCard type="monthly" stats={this_month.monthly} settings={settings} />
          </SimpleGrid>
        </div>
      )}

      {/* Deadline info */}
      <Paper withBorder p="sm" radius="md">
        <Text size="xs" fw={600} c="dimmed" tt="uppercase" mb="xs">Submission Deadlines</Text>
        <Group gap="xl" wrap="wrap">
          <DeadlineInfo label="Daily" value={`by ${settings.daily_deadline_time}`} color="blue" />
          <DeadlineInfo
            label="Weekly"
            value={`${DAY_NAMES[settings.weekly_deadline_day]} by ${settings.weekly_deadline_time}`}
            color="teal"
          />
          <DeadlineInfo
            label="Monthly"
            value={`Day ${settings.monthly_deadline_day} by ${settings.monthly_deadline_time}`}
            color="violet"
          />
        </Group>
      </Paper>

      {/* Rules & deductions — so staff know the amounts and the rules */}
      {can('staff_reports.submit') && <RulesAndDeductions settings={settings} />}

      {/* Recent supervisor feedback (staff view) */}
      {!isSupervisor && (
        <>
          {recent_reviews.length > 0 && (
            <div>
              <Text size="sm" fw={600} c="dimmed" mb="sm" tt="uppercase">Recent Feedback from Supervisor</Text>
              <Stack gap="sm">
                {recent_reviews.map(r => (
                  <ReviewFeedbackCard key={r.id} report={r} />
                ))}
              </Stack>
            </div>
          )}
          {recent_reviews.length === 0 && (
            <Center py="md">
              <Text c="dimmed" size="sm">No reviewed reports yet — submit reports to receive supervisor feedback.</Text>
            </Center>
          )}
        </>
      )}
    </Stack>
  );
}

function DeadlineInfo({ label, value, color }: { label: string; value: string; color: string }) {
  return (
    <Group gap="xs">
      <Badge size="sm" color={color} variant="light">{label}</Badge>
      <Group gap={4}>
        <IconClock size={13} />
        <Text size="xs">{value}</Text>
      </Group>
    </Group>
  );
}

// ── Team Stats Table (supervisor dashboard) ───────────────────────────────────

function TeamStatsTable({ staff }: { staff: StaffStat[] }) {
  return (
    <Paper withBorder radius="md" style={{ overflow: 'hidden' }}>
      <div style={{ overflowX: 'auto' }}>
        <table style={{ width: '100%', borderCollapse: 'collapse' }}>
          <thead>
            <tr style={{ borderBottom: '1px solid var(--mantine-color-default-border)' }}>
              <th style={{ padding: '8px 12px', textAlign: 'left' }}>
                <Text size="xs" fw={700} c="dimmed" tt="uppercase">Staff Member</Text>
              </th>
              {(['daily', 'weekly', 'monthly'] as const).map(type => (
                <th key={type} style={{ padding: '8px 12px', textAlign: 'center' }}>
                  <Badge size="xs" color={TYPE_CONFIG[type].color} variant="light">
                    {TYPE_CONFIG[type].label}
                  </Badge>
                </th>
              ))}
              <th style={{ padding: '8px 12px', textAlign: 'center' }}>
                <Text size="xs" fw={700} c="dimmed" tt="uppercase">Late</Text>
              </th>
              <th style={{ padding: '8px 12px', textAlign: 'center' }}>
                <Text size="xs" fw={700} c="dimmed" tt="uppercase">Reviewed</Text>
              </th>
            </tr>
          </thead>
          <tbody>
            {staff.map((row, i) => {
              const totalLate     = row.daily.late + row.weekly.late + row.monthly.late;
              const totalReviewed = row.daily.reviewed + row.weekly.reviewed + row.monthly.reviewed;
              const totalSubmitted = row.daily.submitted + row.weekly.submitted + row.monthly.submitted;
              return (
                <tr key={row.user.id}
                  style={{
                    borderBottom: i < staff.length - 1 ? '1px solid var(--mantine-color-default-border)' : undefined,
                    background: totalSubmitted === 0 ? 'var(--mantine-color-red-light)' : undefined,
                  }}
                >
                  <td style={{ padding: '10px 12px' }}>
                    <Group gap="xs" wrap="nowrap">
                      <Avatar size="xs" radius="xl" color="blue">{row.user.name[0]}</Avatar>
                      <Text size="sm" fw={500}>{row.user.name}</Text>
                    </Group>
                  </td>
                  {(['daily', 'weekly', 'monthly'] as const).map(type => (
                    <td key={type} style={{ padding: '10px 12px', textAlign: 'center' }}>
                      <StatCell stat={row[type]} color={TYPE_CONFIG[type].color} />
                    </td>
                  ))}
                  <td style={{ padding: '10px 12px', textAlign: 'center' }}>
                    {totalLate > 0 ? (
                      <Badge size="sm" color="red" variant="light">{totalLate}</Badge>
                    ) : (
                      <Text size="xs" c="dimmed">—</Text>
                    )}
                  </td>
                  <td style={{ padding: '10px 12px', textAlign: 'center' }}>
                    {totalReviewed > 0 ? (
                      <Badge size="sm" color="green" variant="light">{totalReviewed}</Badge>
                    ) : (
                      <Text size="xs" c="dimmed">—</Text>
                    )}
                  </td>
                </tr>
              );
            })}
          </tbody>
        </table>
      </div>
    </Paper>
  );
}

function StatCell({ stat, color }: { stat: MonthStats; color: string }) {
  const ratio = stat.target > 0 ? stat.submitted / stat.target : 0;
  const cellColor = ratio >= 1 ? 'green' : ratio >= 0.6 ? color : ratio > 0 ? 'orange' : 'red';
  const met = ratio >= 1;

  return (
    <Group gap={4} justify="center" wrap="nowrap">
      <Text size="sm" fw={600} c={cellColor}>
        {stat.submitted}/{stat.target}
      </Text>
      {met && (
        <ThemeIcon size={14} color="green" variant="transparent">
          <IconCheck size={11} />
        </ThemeIcon>
      )}
    </Group>
  );
}

function ProgressCard({ type, stats, settings }: {
  type: ReportType; stats: MonthStats; settings: ReportSettings;
}) {
  const cfg      = TYPE_CONFIG[type];
  const expected = stats.expected ?? 0;
  const missing  = stats.missing ?? Math.max(0, expected - stats.submitted);
  // progress against what's DUE by today (not the whole-month target)
  const pct      = expected > 0 ? Math.min(stats.submitted / expected, 1) * 100 : 100;
  const over     = missing === 0;

  const deadlineLabel = type === 'daily'
    ? `by ${settings.daily_deadline_time} daily`
    : type === 'weekly'
      ? `${DAY_NAMES[settings.weekly_deadline_day]} by ${settings.weekly_deadline_time}`
      : `Day ${settings.monthly_deadline_day} by ${settings.monthly_deadline_time}`;

  return (
    <Paper withBorder p="md" radius="md">
      <Group justify="space-between" align="flex-start" wrap="nowrap">
        <Stack gap={2} style={{ flex: 1 }}>
          <Badge size="sm" color={cfg.color} variant="light">{cfg.label}</Badge>
          <Group gap={4} mt={4}>
            <Text size="xl" fw={800} lh={1}>{stats.submitted}</Text>
            <Text size="sm" c="dimmed" mt={4}>/ {stats.target}</Text>
          </Group>
          <Text size="xs" c="dimmed">target this month</Text>

          {/* Progress relative to today, not the whole month */}
          <Group gap={6} mt={6} wrap="wrap">
            <Badge size="xs" variant="light" color="gray">{stats.submitted}/{expected} due by today</Badge>
            {missing > 0 && (
              <Badge size="xs" variant="light" color="red">{missing} missing</Badge>
            )}
          </Group>

          <Group gap="xs" mt={6} wrap="wrap">
            {stats.reviewed > 0 && (
              <Group gap={3}>
                <ThemeIcon size={14} color="green" variant="transparent">
                  <IconCheck size={12} />
                </ThemeIcon>
                <Text size="xs" c="green">{stats.reviewed} reviewed</Text>
              </Group>
            )}
            {stats.late > 0 && (
              <Group gap={3}>
                <ThemeIcon size={14} color="red" variant="transparent">
                  <IconAlertTriangle size={12} />
                </ThemeIcon>
                <Text size="xs" c="red">{stats.late} late</Text>
              </Group>
            )}
          </Group>

          <Text size="xs" c="dimmed" mt={2}>{deadlineLabel}</Text>
        </Stack>

        <RingProgress
          size={70}
          thickness={7}
          roundCaps
          sections={[{
            value: pct,
            color: over ? 'green' : pct >= 75 ? cfg.color : pct >= 40 ? 'yellow' : 'red',
          }]}
          label={
            <Text ta="center" size="xs" fw={700} c={over ? 'green' : 'dimmed'}>
              {Math.round(pct)}%
            </Text>
          }
        />
      </Group>
    </Paper>
  );
}

// Reply thread — lets staff respond to supervisor feedback (and vice-versa)
function ReplyThread({ report }: { report: StaffReport }) {
  const qc = useQueryClient();
  const [msg, setMsg] = useState('');
  const replies = report.replies ?? [];

  const mutation = useMutation({
    mutationFn: () => replyToReport(report.id, msg.trim()),
    onSuccess: () => {
      setMsg('');
      qc.invalidateQueries({ queryKey: ['staff-reports-dashboard'] });
      qc.invalidateQueries({ queryKey: ['staff-reports'] });
      notifications.show({ message: 'Reply sent — your supervisor has been notified.', color: 'green' });
    },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Failed to send reply.', color: 'red' }),
  });

  return (
    <Stack gap={6} mt={8}>
      {replies.map(rep => (
        <Paper key={rep.id} withBorder p={6} radius="sm"
          style={{ background: rep.is_reviewer ? 'var(--mantine-color-blue-light)' : 'var(--mantine-color-gray-0)' }}>
          <Group gap={6} mb={2} wrap="nowrap">
            <Text size="xs" fw={700}>{rep.user.name}</Text>
            <Badge size="xs" variant="light" color={rep.is_reviewer ? 'blue' : 'gray'}>
              {rep.is_reviewer ? 'Supervisor' : 'Staff'}
            </Badge>
            <Text size="xs" c="dimmed">{dayjs(rep.created_at).format('D MMM HH:mm')}</Text>
          </Group>
          <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{rep.message}</Text>
        </Paper>
      ))}
      <Group gap={6} align="flex-end" wrap="nowrap">
        <Textarea style={{ flex: 1 }} placeholder="Respond to your supervisor…" autosize minRows={1} maxRows={4}
          value={msg} onChange={e => setMsg(e.currentTarget.value)} />
        <Button size="xs" disabled={!msg.trim()} loading={mutation.isPending}
          onClick={() => mutation.mutate()} leftSection={<IconSend size={13} />}>Reply</Button>
      </Group>
    </Stack>
  );
}

// ── Deductions Tab (supervisor/admin) — see everyone's deductions + waive ──


function MatrixReportTab() {
  const [view, setView] = useState<'single' | 'all'>('single');
  const [month, setMonth] = useState<Date>(new Date());
  const [userId, setUserId] = useState<string | null>(null);
  const [exporting, setExporting] = useState<'pdf' | 'csv' | null>(null);
  const m = month.getMonth() + 1;
  const y = month.getFullYear();

  const { data: staffRes } = useQuery({ queryKey: ['sr-staff-list'], queryFn: getStaffList });
  const staff = staffRes?.data?.data ?? [];

  const { data, isLoading } = useQuery({
    queryKey: ['sr-matrix', userId, m, y],
    queryFn: () => getStaffReportMatrix(userId!, m, y),
    enabled: !!userId,
  });
  const r: StaffReportMatrix | undefined = data?.data?.data;

  const doExport = async (format: 'pdf' | 'csv') => {
    if (!userId) return;
    setExporting(format);
    try {
      const res = await exportStaffReportMatrix(userId, m, y, format);
      const name = staff.find((s) => s.id === userId)?.name ?? 'staff';
      const url = window.URL.createObjectURL(new Blob([res.data]));
      const a = window.document.createElement('a');
      a.href = url;
      a.download = `staff-report-${name.replace(/\s+/g, '-')}-${y}-${String(m).padStart(2, '0')}.${format === 'pdf' ? 'pdf' : 'csv'}`;
      a.click();
      window.URL.revokeObjectURL(url);
    } catch {
      notifications.show({ message: 'Export failed.', color: 'red' });
    } finally {
      setExporting(null);
    }
  };

  const statusBadge = (st: string) => (
    <Badge size="sm" variant="light"
      color={st === 'submitted' ? 'teal' : st === 'late' ? 'orange' : st === 'pending' ? 'gray' : 'red'}>
      {st}
    </Badge>
  );

  return (
    <Stack>
      <SegmentedControl size="xs" value={view} onChange={(v) => setView(v as 'single' | 'all')}
        data={[{ value: 'single', label: 'Single staff' }, { value: 'all', label: 'All staff' }]} w={220} />

      {view === 'all' ? (
        <AllStaffDailyMatrix month={month} setMonth={setMonth} />
      ) : (
        <>
      <Group wrap="wrap">
        <Select label="Staff" placeholder="Select staff" w={240} searchable
          data={staff.map((s) => ({ value: s.id, label: s.name }))}
          value={userId} onChange={setUserId} />
        <MonthPickerInput label="Month" value={month} maxDate={new Date()}
          onChange={(v) => v && setMonth(new Date(v as unknown as string))} w={160} />
        {userId && r && (
          <Group gap="xs" mt={22}>
            <Button size="xs" variant="light" loading={exporting === 'pdf'} onClick={() => doExport('pdf')}>PDF</Button>
            <Button size="xs" variant="light" color="teal" loading={exporting === 'csv'} onClick={() => doExport('csv')}>Excel</Button>
          </Group>
        )}
      </Group>

      {!userId ? (
        <Paper withBorder p="xl" radius="md"><Text c="dimmed" ta="center">Select a staff member to see their report submissions.</Text></Paper>
      ) : isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : r && (
        <>
          <Group gap="xs" wrap="wrap">
            <Badge size="lg" variant="light" color="teal">Daily: {r.totals.daily_written}/{r.totals.daily_expected}</Badge>
            <Badge size="lg" variant="light" color="red">Missing: {r.totals.daily_missing}</Badge>
            <Badge size="lg" variant="light" color="blue">Weekly: {r.totals.weekly_covered}/{r.totals.weekly_expected}</Badge>
            <Badge size="lg" variant="light" color="orange">Late: {r.totals.late}</Badge>
            <Badge size="lg" variant="filled" color={r.totals.deduction_total > 0 ? 'red' : 'gray'}>
              Deductions: TZS {r.totals.deduction_total.toLocaleString()}
            </Badge>
          </Group>

          <Text size="sm" fw={700} tt="uppercase" c="dimmed">Daily reports</Text>
          <Paper withBorder radius="md">
            <Table.ScrollContainer minWidth={520}>
              <Table highlightOnHover verticalSpacing={4} fz="sm">
                <Table.Thead>
                  <Table.Tr><Table.Th>Date</Table.Th><Table.Th>Status</Table.Th><Table.Th>Submitted</Table.Th><Table.Th ta="right">Deduction</Table.Th></Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {r.daily.map((d) => (
                    <Table.Tr key={d.date}>
                      <Table.Td fw={500}>{dayjs(d.date).format('DD MMM')} <Text span size="xs" c="dimmed">{d.weekday}</Text></Table.Td>
                      <Table.Td>{statusBadge(d.status)}</Table.Td>
                      <Table.Td>{d.submitted_at ?? '—'}</Table.Td>
                      <Table.Td ta="right" fw={600} c={d.deduction > 0 ? 'red' : 'dimmed'}>{d.deduction > 0 ? `−${d.deduction.toLocaleString()}` : '—'}</Table.Td>
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
            </Table.ScrollContainer>
          </Paper>

          <Text size="sm" fw={700} tt="uppercase" c="dimmed">Weekly reports</Text>
          <Paper withBorder radius="md">
            <Table verticalSpacing={4} fz="sm">
              <Table.Thead>
                <Table.Tr><Table.Th>Week</Table.Th><Table.Th>Status</Table.Th><Table.Th>Submitted</Table.Th><Table.Th ta="right">Deduction</Table.Th></Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {r.weekly.map((w) => (
                  <Table.Tr key={w.week_label}>
                    <Table.Td fw={500}>{w.week_label}</Table.Td>
                    <Table.Td>{statusBadge(w.status)}</Table.Td>
                    <Table.Td>{w.submitted_at ?? '—'}</Table.Td>
                    <Table.Td ta="right" fw={600} c={w.deduction > 0 ? 'red' : 'dimmed'}>{w.deduction > 0 ? `−${w.deduction.toLocaleString()}` : '—'}</Table.Td>
                  </Table.Tr>
                ))}
                <Table.Tr>
                  <Table.Td fw={500}>Monthly · {r.monthly.label}</Table.Td>
                  <Table.Td>{statusBadge(r.monthly.status)}</Table.Td>
                  <Table.Td>{r.monthly.submitted_at ?? '—'}</Table.Td>
                  <Table.Td ta="right" fw={600} c={r.monthly.deduction > 0 ? 'red' : 'dimmed'}>{r.monthly.deduction > 0 ? `−${r.monthly.deduction.toLocaleString()}` : '—'}</Table.Td>
                </Table.Tr>
              </Table.Tbody>
            </Table>
          </Paper>
        </>
      )}
        </>
      )}
    </Stack>
  );
}

const srMatrixLabelColor: Record<string, string> = { Submitted: 'teal', Late: 'orange', Missing: 'red', Pending: 'gray' };

function AllStaffDailyMatrix({ month, setMonth }: { month: Date; setMonth: (d: Date) => void }) {
  const m = month.getMonth() + 1;
  const y = month.getFullYear();
  const { data, isLoading } = useQuery({
    queryKey: ['sr-all-matrix', m, y],
    queryFn: () => getStaffReportAllMatrix(m, y),
  });
  const r = data?.data?.data;

  return (
    <Stack>
      <Group wrap="wrap">
        <MonthPickerInput label="Month" value={month} maxDate={new Date()}
          onChange={(v) => v && setMonth(new Date(v as unknown as string))} w={160} />
      </Group>

      {isLoading ? <Center py="xl"><Loader /></Center> : r && (
        <Paper withBorder radius="md">
          <Table.ScrollContainer minWidth={700}>
            <Table highlightOnHover verticalSpacing={4} fz="xs" striped>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th style={{ position: 'sticky', left: 0, zIndex: 1, background: 'var(--mantine-color-body)' }}>Staff</Table.Th>
                  {Array.from({ length: r.days_in_month }, (_, i) => i + 1).map((day) => (
                    <Table.Th key={day} ta="center" style={{ minWidth: 34 }}>{day}</Table.Th>
                  ))}
                  <Table.Th ta="right">Deductions</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {r.staff.map((row) => (
                  <Table.Tr key={row.user.id}>
                    <Table.Td fw={600} style={{ position: 'sticky', left: 0, zIndex: 1, background: 'var(--mantine-color-body)', whiteSpace: 'nowrap' }}>
                      {row.user.name}
                    </Table.Td>
                    {Array.from({ length: r.days_in_month }, (_, i) => i + 1).map((day) => {
                      const cell = row.cells[String(day)];
                      const label = cell?.label ?? '';
                      return (
                        <Table.Td key={day} ta="center">
                          {label && (
                            <Tooltip label={label} openDelay={300}>
                              <Badge size="xs" variant="light" color={srMatrixLabelColor[label] ?? 'gray'} style={{ cursor: 'default' }}>
                                {label === 'Submitted' ? 'S' : label === 'Missing' ? 'M' : label.slice(0, 1)}
                              </Badge>
                            </Tooltip>
                          )}
                        </Table.Td>
                      );
                    })}
                    <Table.Td ta="right" fw={600} c={row.totals.deduction_total > 0 ? 'red' : 'dimmed'}>
                      {row.totals.deduction_total > 0 ? `TZS ${row.totals.deduction_total.toLocaleString()}` : '—'}
                    </Table.Td>
                  </Table.Tr>
                ))}
                {r.staff.length === 0 && (
                  <Table.Tr><Table.Td colSpan={r.days_in_month + 2}><Text c="dimmed" ta="center" py="md">No staff found.</Text></Table.Td></Table.Tr>
                )}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Paper>
      )}
      <Text size="xs" c="dimmed">S = submitted, M = missing. Blank = not a working day for them. Weekly/monthly reports aren't shown here — see "Single staff" for those. Hover a badge for the full status.</Text>
    </Stack>
  );
}

function DeductionsTab() {
  const qc = useQueryClient();
  const [month, setMonth] = useState<Date>(new Date());
  const [detailId, setDetailId] = useState<string | null>(null);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const m = month.getMonth() + 1;
  const y = month.getFullYear();

  const { data, isLoading } = useQuery({
    queryKey: ['staff-penalties', m, y],
    queryFn: () => getPenalties(m, y),
  });
  const res = data?.data?.data;
  const detail = res?.staff.find((s) => s.user.id === detailId) ?? null;
  const unwaivedIds = (detail?.items ?? []).filter((i) => !i.waived).map((i) => i.id);

  const openDetail = (id: string) => { setDetailId(id); setSelected(new Set()); };

  const invalidate = () => qc.invalidateQueries({ queryKey: ['staff-penalties'] });
  const waiveMut = useMutation({
    mutationFn: ({ id, reason }: { id: string; reason?: string }) => waivePenalty(id, reason),
    onSuccess: () => { invalidate(); notifications.show({ message: 'Deduction waived.', color: 'green' }); },
  });
  const unwaiveMut = useMutation({
    mutationFn: (id: string) => unwaivePenalty(id),
    onSuccess: () => { invalidate(); notifications.show({ message: 'Deduction reinstated.', color: 'gray' }); },
  });
  const bulkWaiveMut = useMutation({
    mutationFn: (ids: string[]) => bulkWaivePenalties(ids),
    onSuccess: (res) => {
      invalidate();
      setSelected(new Set());
      notifications.show({ message: `${res.data.waived} waived.`, color: 'green' });
    },
  });
  const toggleSelected = (id: string) => setSelected((s) => {
    const next = new Set(s);
    next.has(id) ? next.delete(id) : next.add(id);
    return next;
  });

  return (
    <Stack>
      <Group justify="space-between" wrap="wrap">
        <MonthPickerInput value={month} onChange={(v) => v && setMonth(new Date(v as any))}
          maxDate={new Date()} maxLevel="decade" w={160} size="sm" />
        {res && <Badge size="lg" color="red" variant="light">Total this month: TZS {res.grand_total.toLocaleString()}</Badge>}
      </Group>

      {isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : !res || res.staff.length === 0 ? (
        <Paper withBorder p="xl" radius="md"><Text c="dimmed" ta="center">No deductions for {res?.month_label ?? 'this month'}.</Text></Paper>
      ) : (
        <Paper withBorder radius="md">
          <Table.ScrollContainer minWidth={680}>
            <Table highlightOnHover verticalSpacing="sm">
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Staff</Table.Th>
                  <Table.Th ta="center">Daily</Table.Th>
                  <Table.Th ta="center">Weekly</Table.Th>
                  <Table.Th ta="center">Monthly</Table.Th>
                  <Table.Th ta="center">Late</Table.Th>
                  <Table.Th ta="right">Total</Table.Th>
                  <Table.Th />
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {res.staff.map((s) => (
                  <Table.Tr key={s.user.id}>
                    <Table.Td fw={500}>{s.user.name}</Table.Td>
                    <Table.Td ta="center">{s.by_type.daily || '—'}</Table.Td>
                    <Table.Td ta="center">{s.by_type.weekly || '—'}</Table.Td>
                    <Table.Td ta="center">{s.by_type.monthly || '—'}</Table.Td>
                    <Table.Td ta="center">{s.late || '—'}</Table.Td>
                    <Table.Td ta="right" fw={700} c="red">TZS {s.total.toLocaleString()}</Table.Td>
                    <Table.Td ta="right">
                      <Button size="compact-xs" variant="light" onClick={() => openDetail(s.user.id)}>View / waive</Button>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Paper>
      )}

      <Drawer opened={!!detailId} onClose={() => setDetailId(null)} position="right" size="lg"
        title={detail ? `${detail.user.name} — ${res?.month_label}` : ''}>
        {detail && (
          <Stack gap="xs">
            {unwaivedIds.length > 0 && (
              <Paper withBorder radius="sm" p="xs">
                <Group justify="space-between" wrap="wrap">
                  <Checkbox
                    label={selected.size > 0 ? `${selected.size} of ${unwaivedIds.length} selected` : `Select all ${unwaivedIds.length} unwaived`}
                    checked={selected.size === unwaivedIds.length}
                    indeterminate={selected.size > 0 && selected.size < unwaivedIds.length}
                    onChange={() => setSelected(selected.size === unwaivedIds.length ? new Set() : new Set(unwaivedIds))}
                  />
                  <Button size="compact-sm" color="teal" disabled={selected.size === 0}
                    loading={bulkWaiveMut.isPending} onClick={() => bulkWaiveMut.mutate([...selected])}>
                    Waive selected
                  </Button>
                </Group>
              </Paper>
            )}
            {detail.items.map((it) => (
              <Paper key={it.id} withBorder p="xs" radius="sm" style={{ opacity: it.waived ? 0.55 : 1 }}>
                <Group justify="space-between" wrap="nowrap" align="flex-start">
                  <Group gap={8} wrap="nowrap" align="flex-start" style={{ minWidth: 0, flex: 1 }}>
                    {!it.waived && <Checkbox mt={2} checked={selected.has(it.id)} onChange={() => toggleSelected(it.id)} />}
                    <div style={{ minWidth: 0 }}>
                      <Group gap={6} wrap="nowrap">
                        <Badge size="xs" variant="light" color={it.penalty_type === 'late' ? 'orange' : 'red'}>{it.penalty_type}</Badge>
                        <Text size="sm" truncate>{it.notes ?? it.report_type}</Text>
                      </Group>
                      <Text size="xs" c="dimmed">
                        {dayjs(it.period_date).format('D MMM YYYY')}
                        {it.waived && it.waive_reason ? ` · waived: ${it.waive_reason}` : it.waived ? ' · waived' : ''}
                      </Text>
                    </div>
                  </Group>
                  <Group gap="xs" wrap="nowrap">
                    <Text size="sm" fw={600} c={it.waived ? 'dimmed' : 'red'} td={it.waived ? 'line-through' : undefined}>
                      −TZS {it.amount.toLocaleString()}
                    </Text>
                    {it.waived ? (
                      <Button size="compact-xs" variant="subtle" color="gray"
                        loading={unwaiveMut.isPending} onClick={() => unwaiveMut.mutate(it.id)}>Reinstate</Button>
                    ) : (
                      <Button size="compact-xs" variant="light" color="teal" loading={waiveMut.isPending}
                        onClick={() => {
                          const reason = window.prompt('Reason for waiving this deduction (optional):') ?? undefined;
                          waiveMut.mutate({ id: it.id, reason: reason || undefined });
                        }}>Waive</Button>
                    )}
                  </Group>
                </Group>
              </Paper>
            ))}
          </Stack>
        )}
      </Drawer>
    </Stack>
  );
}

// Rules + deduction amounts — visible to staff so they know what applies
function RulesAndDeductions({ settings }: { settings: ReportSettings }) {
  const enabled = settings.penalties_enabled ?? true;
  const fmt = (n?: number) => (n != null ? `TZS ${Number(n).toLocaleString()}` : '—');

  const rows: { label: string; amount?: number; color: string; when: string }[] = [
    { label: 'Missing daily report',   amount: settings.penalty_missing_daily,   color: 'red',    when: 'each weekday with no report, after the deadline' },
    { label: 'Late report',            amount: settings.penalty_late,            color: 'orange', when: 'any report submitted after its deadline' },
    { label: 'Missing weekly report',  amount: settings.penalty_missing_weekly,  color: 'red',    when: 'each week with no report, after the deadline' },
    { label: 'Missing monthly report', amount: settings.penalty_missing_monthly, color: 'red',    when: 'the month with no report, after the deadline' },
  ];

  return (
    <Paper withBorder p="md" radius="md" style={{ borderLeft: '3px solid var(--mantine-color-red-5)' }}>
      <Group gap="xs" mb="xs">
        <ThemeIcon size="sm" variant="light" color="red" radius="xl"><IconAlertTriangle size={14} /></ThemeIcon>
        <Text size="sm" fw={700} tt="uppercase" c="dimmed">Report Rules &amp; Deductions</Text>
      </Group>

      <Stack gap={4} mb="sm">
        <Text size="xs" c="dimmed">• Submit each report <b>before its deadline</b> — a late report is charged, and a day/week/month with no report is charged after the deadline passes.</Text>
        <Text size="xs" c="dimmed">• Once its day/period passes, a report <b>can no longer be edited or deleted</b>.</Text>
        <Text size="xs" c="dimmed">• Your deductions for the month are shown on your main dashboard under <b>“My Report Deductions”</b>.</Text>
      </Stack>

      {enabled ? (
        <SimpleGrid cols={{ base: 1, sm: 2 }} spacing="xs">
          {rows.map((r) => (
            <Paper key={r.label} withBorder p="xs" radius="sm">
              <Group justify="space-between" wrap="nowrap">
                <div style={{ minWidth: 0 }}>
                  <Text size="sm" fw={600} truncate>{r.label}</Text>
                  <Text size="xs" c="dimmed">{r.when}</Text>
                </div>
                <Badge color={r.color} variant="light" size="lg" radius="sm" style={{ flexShrink: 0 }}>
                  −{fmt(r.amount)}
                </Badge>
              </Group>
            </Paper>
          ))}
        </SimpleGrid>
      ) : (
        <Badge color="gray" variant="light">Deductions are currently disabled</Badge>
      )}
    </Paper>
  );
}

// Card shown in Recent Feedback section of dashboard
function ReviewFeedbackCard({ report: r }: { report: StaffReport }) {
  const typeCfg = TYPE_CONFIG[r.report_type];
  return (
    <Paper withBorder p="sm" radius="md" style={{ borderLeft: '3px solid var(--mantine-color-green-5)' }}>
      <Group justify="space-between" wrap="nowrap">
        <Group gap="xs" wrap="nowrap">
          <Badge size="sm" color={typeCfg.color} variant="light">{typeCfg.label}</Badge>
          <Text size="sm" fw={600}>{r.period_label}</Text>
        </Group>
        <Group gap="xs" wrap="nowrap">
          {r.rating && <Rating value={r.rating} readOnly size="xs" />}
          <Text size="xs" c="dimmed">{dayjs(r.reviewed_at!).format('D MMM')}</Text>
        </Group>
      </Group>
      {r.review_notes && (
        <Text size="sm" c="dimmed" fs="italic" mt={6}>
          <IconMoodHappy size={12} style={{ marginRight: 4, verticalAlign: 'middle' }} />
          "{r.review_notes}"
          <Text span size="xs" c="dimmed" ml={6}>— {r.reviewer?.name}</Text>
        </Text>
      )}
      {!r.review_notes && (
        <Group gap={4} mt={4}>
          <ThemeIcon size={14} color="green" variant="transparent"><IconCheck size={12} /></ThemeIcon>
          <Text size="xs" c="dimmed">Reviewed by {r.reviewer?.name} — no written feedback</Text>
        </Group>
      )}
      <ReplyThread report={r} />
    </Paper>
  );
}

// ── My Reports Tab ────────────────────────────────────────────────────────────

function MyReportsTab({ can }: { can: (p: string) => boolean }) {
  const qc = useQueryClient();
  const [typeFilter, setTypeFilter] = useState('');
  const [editing, setEditing]       = useState<StaffReport | null>(null);
  const [modal, { open, close }]    = useDisclosure(false);

  const { data, isLoading } = useQuery({
    queryKey: ['staff-reports-mine', typeFilter],
    queryFn:  () => getReports({ report_type: typeFilter || undefined }),
  });
  const reports: StaffReport[] = data?.data?.data ?? [];

  const deleteMutation = useMutation({
    mutationFn: deleteReport,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['staff-reports-mine'] });
      qc.invalidateQueries({ queryKey: ['staff-reports-dashboard'] });
      notifications.show({ message: 'Report deleted.', color: 'green' });
    },
    onError: (err: any) => {
      notifications.show({ message: err?.response?.data?.message ?? 'Cannot delete this report.', color: 'red' });
    },
  });

  return (
    <Stack>
      <Group justify="space-between" wrap="nowrap">
        <SegmentedControl
          size="xs"
          value={typeFilter}
          onChange={setTypeFilter}
          data={[
            { value: '',        label: 'All'     },
            { value: 'daily',   label: 'Daily'   },
            { value: 'weekly',  label: 'Weekly'  },
            { value: 'monthly', label: 'Monthly' },
          ]}
        />
        {can('staff_reports.submit') && (
          <Button size="sm" leftSection={<IconPlus size={16} />}
            onClick={() => { setEditing(null); open(); }}>
            Submit Report
          </Button>
        )}
      </Group>

      {isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : reports.length === 0 ? (
        <Center py="xl">
          <Stack align="center" gap="xs">
            <ThemeIcon size="xl" variant="light" color="gray" radius="xl">
              <IconClipboardList size={24} />
            </ThemeIcon>
            <Text c="dimmed">No reports submitted yet.</Text>
            {can('staff_reports.submit') && (
              <Button size="xs" variant="light" leftSection={<IconPlus size={14} />}
                onClick={() => { setEditing(null); open(); }}>
                Submit your first report
              </Button>
            )}
          </Stack>
        </Center>
      ) : (
        <Stack gap="sm">
          {reports.map(r => (
            <ReportCard key={r.id} report={r}
              actions={
                r.status === 'submitted' ? (
                  <Group gap="xs" wrap="nowrap">
                    {can('staff_reports.submit') && (
                      <ActionIcon size="sm" variant="subtle"
                        onClick={() => { setEditing(r); open(); }}>
                        <IconEdit size={14} />
                      </ActionIcon>
                    )}
                    {can('staff_reports.submit') && (
                      <ActionIcon size="sm" variant="subtle" color="red"
                        onClick={() => deleteMutation.mutate(r.id)}>
                        <IconTrash size={14} />
                      </ActionIcon>
                    )}
                  </Group>
                ) : null
              }
            />
          ))}
        </Stack>
      )}

      <ReportFormModal opened={modal} onClose={close} existing={editing}
        onSaved={() => {
          qc.invalidateQueries({ queryKey: ['staff-reports-mine'] });
          qc.invalidateQueries({ queryKey: ['staff-reports-dashboard'] });
        }} />
    </Stack>
  );
}

// ── Team Reports Tab ──────────────────────────────────────────────────────────

type TeamUser = StaffReport['user'];

interface StaffSummary {
  user:     TeamUser;
  reports:  StaffReport[];
  total:    number;
  pending:  number;
  reviewed: number;
  late:     number;
  lastDate: string; // ISO of most recent submission
}

function TeamReportsTab({ can }: { can: (p: string) => boolean }) {
  const qc = useQueryClient();
  const [typeFilter, setTypeFilter]     = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [search, setSearch]             = useState('');
  const [selectedId, setSelectedId]     = useState<string | null>(null);
  const [reviewing, setReviewing]       = useState<StaffReport | null>(null);
  const [reviewModal, { open: openReview, close: closeReview }] = useDisclosure(false);

  const { data, isLoading } = useQuery({
    queryKey: ['staff-reports-team', typeFilter, statusFilter],
    queryFn:  () => getReports({
      report_type: typeFilter  || undefined,
      status:      statusFilter || undefined,
    }),
  });
  const reports: StaffReport[] = data?.data?.data ?? [];

  // Group reports by staff member and build a per-staff summary
  const summaries: StaffSummary[] = Object.values(
    reports.reduce<Record<string, StaffSummary>>((acc, r) => {
      const s = (acc[r.user.id] ??= {
        user: r.user, reports: [], total: 0, pending: 0, reviewed: 0, late: 0, lastDate: '',
      });
      s.reports.push(r);
      s.total += 1;
      if (r.status === 'submitted') s.pending  += 1;
      if (r.status === 'reviewed')  s.reviewed += 1;
      if (r.is_late)                s.late     += 1;
      if (!s.lastDate || r.created_at > s.lastDate) s.lastDate = r.created_at;
      return acc;
    }, {})
  ).sort((a, b) => b.pending - a.pending || a.user.name.localeCompare(b.user.name));

  const filtered = summaries.filter(s =>
    s.user.name.toLowerCase().includes(search.trim().toLowerCase())
  );

  const selected = selectedId ? summaries.find(s => s.user.id === selectedId) : null;

  const reviewActions = (r: StaffReport) =>
    r.status === 'submitted' && can('staff_reports.review') ? (
      <Button size="xs" variant="light" color="green"
        leftSection={<IconCheck size={13} />}
        onClick={() => { setReviewing(r); openReview(); }}>
        Review
      </Button>
    ) : r.status === 'reviewed' && can('staff_reports.review') ? (
      <Button size="xs" variant="subtle" color="gray"
        onClick={() => { setReviewing(r); openReview(); }}>
        Edit review
      </Button>
    ) : null;

  // ── Detail view: one staff member's reports ───────────────────────────────
  if (selected) {
    const ordered = [...selected.reports]; // already period-desc from the API
    return (
      <Stack>
        <Group justify="space-between" wrap="nowrap">
          <Group gap="xs" wrap="nowrap">
            <Button size="xs" variant="subtle" leftSection={<IconArrowLeft size={14} />}
              onClick={() => setSelectedId(null)}>
              All staff
            </Button>
            <Avatar size="sm" radius="xl" color="blue">{selected.user.name[0]}</Avatar>
            <Text size="sm" fw={700}>{selected.user.name}</Text>
          </Group>
          <Group gap="xs">
            {selected.pending > 0 && (
              <Badge size="sm" color="orange" variant="light">{selected.pending} pending</Badge>
            )}
            {selected.late > 0 && (
              <Badge size="sm" color="red" variant="light">{selected.late} late</Badge>
            )}
            <Badge size="sm" color="green" variant="light">{selected.reviewed} reviewed</Badge>
          </Group>
        </Group>

        {/* Keep type/status filters available inside the detail view too */}
        <Group gap="xs">
          <SegmentedControl size="xs" value={typeFilter} onChange={setTypeFilter}
            data={[
              { value: '',        label: 'All types' },
              { value: 'daily',   label: 'Daily'     },
              { value: 'weekly',  label: 'Weekly'    },
              { value: 'monthly', label: 'Monthly'   },
            ]}
          />
          <Select size="xs" placeholder="All statuses" clearable
            value={statusFilter} onChange={v => setStatusFilter(v ?? '')}
            data={[
              { value: 'submitted', label: 'Pending Review' },
              { value: 'reviewed',  label: 'Reviewed'       },
            ]}
            style={{ width: 160 }}
          />
          <Text size="xs" c="dimmed">{ordered.length} report{ordered.length !== 1 ? 's' : ''}</Text>
        </Group>

        {ordered.length === 0 ? (
          <Center py="xl"><Text c="dimmed">No reports for this staff member.</Text></Center>
        ) : (
          <Stack gap="xs">
            {ordered.map(r => (
              <ReportCard key={r.id} report={r} actions={reviewActions(r)} />
            ))}
          </Stack>
        )}

        {reviewing && (
          <ReviewModal report={reviewing} opened={reviewModal}
            onClose={() => { closeReview(); setReviewing(null); }}
            onSaved={() => {
              qc.invalidateQueries({ queryKey: ['staff-reports-team'] });
              qc.invalidateQueries({ queryKey: ['staff-reports-dashboard'] });
            }} />
        )}
      </Stack>
    );
  }

  // ── Summary view: one row per staff member ────────────────────────────────
  return (
    <Stack>
      <Group gap="xs" wrap="wrap">
        <SegmentedControl size="xs" value={typeFilter} onChange={setTypeFilter}
          data={[
            { value: '',        label: 'All types' },
            { value: 'daily',   label: 'Daily'     },
            { value: 'weekly',  label: 'Weekly'    },
            { value: 'monthly', label: 'Monthly'   },
          ]}
        />
        <Select size="xs" placeholder="All statuses" clearable
          value={statusFilter} onChange={v => setStatusFilter(v ?? '')}
          data={[
            { value: 'submitted', label: 'Pending Review' },
            { value: 'reviewed',  label: 'Reviewed'       },
          ]}
          style={{ width: 160 }}
        />
        <TextInput size="xs" placeholder="Find staff…" leftSection={<IconSearch size={13} />}
          value={search} onChange={e => setSearch(e.currentTarget.value)}
          style={{ width: 200 }} />
        <Text size="xs" c="dimmed">
          {filtered.length} staff · {reports.length} report{reports.length !== 1 ? 's' : ''}
        </Text>
      </Group>

      {isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : filtered.length === 0 ? (
        <Center py="xl"><Text c="dimmed">No reports found.</Text></Center>
      ) : (
        <Paper withBorder radius="md" style={{ overflow: 'hidden' }}>
          <Stack gap={0}>
            {filtered.map((s, i) => (
              <Group
                key={s.user.id}
                justify="space-between"
                wrap="nowrap"
                p="sm"
                style={{
                  borderBottom: i < filtered.length - 1 ? '1px solid var(--mantine-color-default-border)' : undefined,
                }}
              >
                <Group gap="xs" wrap="nowrap" style={{ minWidth: 0 }}>
                  <Avatar size="sm" radius="xl" color="blue">{s.user.name[0]}</Avatar>
                  <div style={{ minWidth: 0 }}>
                    <Text size="sm" fw={600} truncate>{s.user.name}</Text>
                    <Text size="xs" c="dimmed">
                      {s.total} report{s.total !== 1 ? 's' : ''}
                      {s.lastDate ? ` · last ${dayjs(s.lastDate).format('D MMM YYYY')}` : ''}
                    </Text>
                  </div>
                </Group>

                <Group gap="xs" wrap="nowrap">
                  {s.pending > 0 && (
                    <Badge size="sm" color="orange" variant="light">{s.pending} pending</Badge>
                  )}
                  {s.late > 0 && (
                    <Badge size="sm" color="red" variant="light">{s.late} late</Badge>
                  )}
                  {s.reviewed > 0 && (
                    <Badge size="sm" color="green" variant="light">{s.reviewed} reviewed</Badge>
                  )}
                  <Button size="xs" variant="light" leftSection={<IconEye size={13} />}
                    onClick={() => setSelectedId(s.user.id)}>
                    View
                  </Button>
                </Group>
              </Group>
            ))}
          </Stack>
        </Paper>
      )}
    </Stack>
  );
}

// ── Settings Tab ──────────────────────────────────────────────────────────────

function SettingsTab() {
  const qc = useQueryClient();

  const { data, isLoading } = useQuery({
    queryKey: ['staff-report-settings'],
    queryFn:  getSettings,
  });
  const settings = data?.data?.data;

  const form = useForm<ReportSettings>({
    initialValues: {
      daily_target: 20, weekly_target: 4, monthly_target: 1,
      daily_deadline_time: '18:00',
      weekly_deadline_day: 5, weekly_deadline_time: '17:00',
      monthly_deadline_day: 28, monthly_deadline_time: '17:00',
      penalties_enabled: true,
      penalty_missing_daily: 5000, penalty_late: 2000,
      penalty_missing_weekly: 7000, penalty_missing_monthly: 10000,
      working_days: [1,2,3,4,5,6],
    },
  });

  useEffect(() => {
    if (settings) form.setValues(settings);
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [settings]);

  const mutation = useMutation({
    mutationFn: updateSettings,
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['staff-report-settings'] });
      qc.invalidateQueries({ queryKey: ['staff-reports-dashboard'] });
      form.setValues(res.data.data);
      notifications.show({ message: 'Settings saved.', color: 'green' });
    },
    onError: () => notifications.show({ message: 'Failed to save settings.', color: 'red' }),
  });

  if (isLoading) return <Center py="xl"><Loader /></Center>;

  return (
    <Stack gap="xl">
      {/* ── Targets + Deadlines ──────────────────────────────────────────── */}
      <form onSubmit={form.onSubmit(v => mutation.mutate(v))}>
        <Stack gap="lg" maw={560}>
          <div>
            <Group gap="xs" mb="xs">
              <ThemeIcon size="sm" variant="light" color="blue" radius="xl">
                <IconTarget size={14} />
              </ThemeIcon>
              <Text size="sm" fw={700}>Monthly Targets (calculated automatically)</Text>
            </Group>
            <Text size="xs" c="dimmed" mb="sm">
              Targets adjust to each month — no need to set them by hand:
            </Text>

            <Text size="xs" fw={600} mb={4}>Working days (which days a daily report is required)</Text>
            <Chip.Group multiple value={(form.values.working_days ?? []).map(String)}
              onChange={(v) => form.setFieldValue('working_days', v.map(Number).sort())}>
              <Group gap={6} mb="sm">
                {[[1, 'Mon'], [2, 'Tue'], [3, 'Wed'], [4, 'Thu'], [5, 'Fri'], [6, 'Sat'], [7, 'Sun']].map(([n, lbl]) => (
                  <Chip key={n} value={String(n)} size="xs" variant="light">{lbl as string}</Chip>
                ))}
              </Group>
            </Chip.Group>

            <SimpleGrid cols={{ base: 1, sm: 3 }} spacing="sm">
              <Paper withBorder p="sm" radius="md">
                <Text size="sm" fw={700}>Daily</Text>
                <Text size="xs" c="dimmed">The <b>working days</b> above in the month, minus any holidays.</Text>
              </Paper>
              <Paper withBorder p="sm" radius="md">
                <Text size="sm" fw={700}>Weekly</Text>
                <Text size="xs" c="dimmed">The number of <b>weeks</b> in the month (usually 4–5).</Text>
              </Paper>
              <Paper withBorder p="sm" radius="md">
                <Text size="sm" fw={700}>Monthly</Text>
                <Text size="xs" c="dimmed"><b>One</b> report for the month.</Text>
              </Paper>
            </SimpleGrid>
          </div>

          <Divider />

          <div>
            <Group gap="xs" mb="xs">
              <ThemeIcon size="sm" variant="light" color="orange" radius="xl">
                <IconClock size={14} />
              </ThemeIcon>
              <Text size="sm" fw={700}>Submission Deadlines</Text>
            </Group>
            <Text size="xs" c="dimmed" mb="sm">
              Reports submitted after these deadlines will be marked as late.
            </Text>
            <Stack gap="md">
              <Paper withBorder p="sm" radius="md">
                <Badge size="sm" color="blue" variant="light" mb="xs">Daily</Badge>
                <Text size="xs" c="dimmed" mb="xs">Submit by this time on the same day.</Text>
                <TimeInput label="Deadline time" leftSection={<IconClock size={14} />}
                  {...form.getInputProps('daily_deadline_time')} style={{ maxWidth: 180 }} />
              </Paper>

              <Paper withBorder p="sm" radius="md">
                <Badge size="sm" color="teal" variant="light" mb="xs">Weekly</Badge>
                <Text size="xs" c="dimmed" mb="xs">Submit by this day and time within the report week (Mon–Sun).</Text>
                <Group gap="sm" align="flex-end">
                  <Select label="Deadline day"
                    data={Object.entries(DAY_NAMES).map(([v, l]) => ({ value: String(v), label: l }))}
                    value={String(form.values.weekly_deadline_day)}
                    onChange={v => form.setFieldValue('weekly_deadline_day', Number(v))}
                    style={{ width: 160 }} />
                  <TimeInput label="Deadline time" leftSection={<IconClock size={14} />}
                    {...form.getInputProps('weekly_deadline_time')} style={{ width: 160 }} />
                </Group>
              </Paper>

              <Paper withBorder p="sm" radius="md">
                <Badge size="sm" color="violet" variant="light" mb="xs">Monthly</Badge>
                <Text size="xs" c="dimmed" mb="xs">Submit by day N of the same reporting month (1–28).</Text>
                <Group gap="sm" align="flex-end">
                  <NumberInput label="Deadline day" min={1} max={28}
                    {...form.getInputProps('monthly_deadline_day')} style={{ width: 160 }} />
                  <TimeInput label="Deadline time" leftSection={<IconClock size={14} />}
                    {...form.getInputProps('monthly_deadline_time')} style={{ width: 160 }} />
                </Group>
              </Paper>
            </Stack>
          </div>

          <Divider />

          {/* ── Deductions / Penalties ─────────────────────────────────── */}
          <div>
            <Group gap="xs" mb="xs" justify="space-between">
              <Group gap="xs">
                <ThemeIcon size="sm" variant="light" color="red" radius="xl">
                  <IconAlertTriangle size={14} />
                </ThemeIcon>
                <Text size="sm" fw={700}>Report Deductions</Text>
              </Group>
              <Switch label="Enabled" checked={!!form.values.penalties_enabled}
                onChange={(e) => form.setFieldValue('penalties_enabled', e.currentTarget.checked)} />
            </Group>
            <Text size="xs" c="dimmed" mb="sm">
              Amounts deducted from a staff member when a report is missed or submitted late.
              Missing-report deductions are applied automatically after each deadline; late deductions at submission.
            </Text>
            <SimpleGrid cols={{ base: 2, sm: 4 }} spacing="sm">
              <NumberInput label="Missing daily" min={0} thousandSeparator="," disabled={!form.values.penalties_enabled}
                {...form.getInputProps('penalty_missing_daily')} />
              <NumberInput label="Late report" min={0} thousandSeparator="," disabled={!form.values.penalties_enabled}
                {...form.getInputProps('penalty_late')} />
              <NumberInput label="Missing weekly" min={0} thousandSeparator="," disabled={!form.values.penalties_enabled}
                {...form.getInputProps('penalty_missing_weekly')} />
              <NumberInput label="Missing monthly" min={0} thousandSeparator="," disabled={!form.values.penalties_enabled}
                {...form.getInputProps('penalty_missing_monthly')} />
            </SimpleGrid>
          </div>

          <Group>
            <Button type="submit" loading={mutation.isPending}>Save Settings</Button>
          </Group>
        </Stack>
      </form>

      <Divider />

      {/* ── Holidays ─────────────────────────────────────────────────────── */}
      <HolidaysManager />

      <Divider />

      {/* ── Supervisor Assignments ───────────────────────────────────────── */}
      <SupervisorAssignments />
    </Stack>
  );
}

// ── Holidays (office-closed days — no daily report required / charged) ─────────

function HolidaysManager() {
  const qc = useQueryClient();
  const [date, setDate] = useState<string | null>(null);
  const [name, setName] = useState('');

  const { data } = useQuery({ queryKey: ['staff-report-holidays'], queryFn: getHolidays });
  const holidays = data?.data?.data ?? [];

  const addMut = useMutation({
    mutationFn: () => addHoliday(date!, name || undefined),
    onSuccess: () => {
      setDate(null); setName('');
      qc.invalidateQueries({ queryKey: ['staff-report-holidays'] });
      qc.invalidateQueries({ queryKey: ['staff-reports-dashboard'] });
      notifications.show({ message: 'Holiday added — that day won’t be required or charged.', color: 'green' });
    },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Failed to add holiday.', color: 'red' }),
  });

  const delMut = useMutation({
    mutationFn: (id: string) => deleteHoliday(id),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['staff-report-holidays'] });
      notifications.show({ message: 'Holiday removed.', color: 'gray' });
    },
  });

  return (
    <Stack gap="sm" maw={560}>
      <div>
        <Group gap="xs" mb="xs">
          <ThemeIcon size="sm" variant="light" color="grape" radius="xl"><IconCalendar size={14} /></ThemeIcon>
          <Text size="sm" fw={700}>Holidays (office closed)</Text>
        </Group>
        <Text size="xs" c="dimmed" mb="sm">
          On these days no daily report is required, and no missing-daily deduction is charged.
          Adding a day also refunds any daily deduction already recorded for it.
        </Text>
      </div>

      <Group align="flex-end" gap="xs" wrap="wrap">
        <DatePickerInput label="Date" placeholder="Pick a day" value={date} onChange={(v) => setDate(v as any)}
          valueFormat="DD/MM/YYYY" style={{ minWidth: 170 }} />
        <TextInput label="Name (optional)" placeholder="e.g. Eid, Saba Saba" value={name}
          onChange={(e) => setName(e.currentTarget.value)} style={{ flex: 1, minWidth: 180 }} />
        <Button disabled={!date} loading={addMut.isPending} onClick={() => addMut.mutate()}
          leftSection={<IconPlus size={15} />}>Add</Button>
      </Group>

      {holidays.length > 0 ? (
        <Paper withBorder radius="md">
          <Stack gap={0}>
            {holidays.map((h) => (
              <Group key={h.id} justify="space-between" p="xs"
                style={{ borderBottom: '1px solid var(--mantine-color-default-border)' }}>
                <Group gap="sm">
                  <Badge variant="light" color="grape">{dayjs(h.date).format('ddd, D MMM YYYY')}</Badge>
                  <Text size="sm">{h.name ?? '—'}</Text>
                </Group>
                <ActionIcon variant="subtle" color="red" onClick={() => delMut.mutate(h.id)}>
                  <IconTrash size={15} />
                </ActionIcon>
              </Group>
            ))}
          </Stack>
        </Paper>
      ) : (
        <Text size="sm" c="dimmed">No holidays added yet.</Text>
      )}
    </Stack>
  );
}

// ── Supervisor Assignments (within Settings) ───────────────────────────────────

// Everyone works Mon–Fri; the only thing that varies per person is whether
// they also work Saturday and/or Sunday — so the override is just those two
// extra days, not a full 7-day picker.
const BASE_WEEKDAYS = [1, 2, 3, 4, 5];

function SupervisorAssignments() {
  const qc = useQueryClient();

  const { data, isLoading } = useQuery({
    queryKey: ['staff-supervisors'],
    queryFn:  getSupervisors,
  });
  const staff: StaffWithSupervisor[] = data?.data?.data ?? [];

  const mutation = useMutation({
    mutationFn: ({ userId, ...changes }: { userId: string; supervisor_id?: string | null; working_days?: number[] | null }) =>
      updateSupervisor(userId, changes),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['staff-supervisors'] });
      notifications.show({ message: 'Updated.', color: 'green' });
    },
    onError: () => notifications.show({ message: 'Failed to update.', color: 'red' }),
  });

  // All users can be chosen as supervisor (any user in the tenant)
  const supervisorOptions = staff.map(u => ({ value: u.id, label: u.name }));

  return (
    <div>
      <Group gap="xs" mb="xs">
        <ThemeIcon size="sm" variant="light" color="teal" radius="xl">
          <IconUsers size={14} />
        </ThemeIcon>
        <Text size="sm" fw={700}>Staff Supervisor Assignments</Text>
      </Group>
      <Text size="xs" c="dimmed" mb="md">
        Assign a supervisor to each staff member. Supervisors can review and track the reports of their assigned staff.
        Everyone works Mon–Fri by default — tick "+ Sat" / "+ Sun" only for someone who also works that day.
      </Text>

      {isLoading ? (
        <Center py="md"><Loader size="sm" /></Center>
      ) : (
        <Paper withBorder radius="md" style={{ overflow: 'hidden' }}>
          <Stack gap={0}>
            {staff.map((member, i) => (
              <Group
                key={member.id}
                justify="space-between"
                wrap="nowrap"
                p="sm"
                style={{
                  borderBottom: i < staff.length - 1 ? '1px solid var(--mantine-color-default-border)' : undefined,
                }}
              >
                <Group gap="xs" wrap="nowrap" style={{ flex: '0 0 auto' }}>
                  <Avatar size="sm" radius="xl" color="blue">{member.name[0]}</Avatar>
                  <Text size="sm" fw={500}>{member.name}</Text>
                </Group>
                <Group gap="xs" wrap="nowrap">
                  {(() => {
                    const days = member.working_days ?? BASE_WEEKDAYS;
                    const worksSat = days.includes(6);
                    const worksSun = days.includes(7);
                    const setExtra = (sat: boolean, sun: boolean) => {
                      const next = sat || sun
                        ? [...BASE_WEEKDAYS, ...(sat ? [6] : []), ...(sun ? [7] : [])]
                        : null;
                      mutation.mutate({ userId: member.id, working_days: next });
                    };
                    return (
                      <>
                        <Checkbox
                          size="xs" label="+ Sat" checked={worksSat}
                          onChange={e => setExtra(e.currentTarget.checked, worksSun)}
                          disabled={mutation.isPending}
                        />
                        <Checkbox
                          size="xs" label="+ Sun" checked={worksSun}
                          onChange={e => setExtra(worksSat, e.currentTarget.checked)}
                          disabled={mutation.isPending}
                        />
                      </>
                    );
                  })()}
                  <Select
                    size="xs"
                    placeholder="No supervisor"
                    clearable
                    searchable
                    data={supervisorOptions.filter(o => o.value !== member.id)}
                    value={member.supervisor?.id ?? null}
                    onChange={v => mutation.mutate({ userId: member.id, supervisor_id: v ?? null })}
                    style={{ width: 180 }}
                    disabled={mutation.isPending}
                  />
                </Group>
              </Group>
            ))}
            {staff.length === 0 && (
              <Center py="md">
                <Text c="dimmed" size="sm">No staff members found.</Text>
              </Center>
            )}
          </Stack>
        </Paper>
      )}
    </div>
  );
}

// ── Shared Report Card ─────────────────────────────────────────────────────────

function ReportCard({ report: r, actions }: { report: StaffReport; actions?: React.ReactNode }) {
  const [expanded, setExpanded] = useState(false);
  const typeCfg   = TYPE_CONFIG[r.report_type];
  const statusCfg = STATUS_CONFIG[r.status];

  return (
    <Paper withBorder p="sm" radius="md" style={{
      cursor: 'pointer',
      borderLeft: r.status === 'reviewed' ? '3px solid var(--mantine-color-green-5)' : undefined,
    }}
      onClick={() => setExpanded(e => !e)}>
      <Stack gap="xs">
        {/* Header row */}
        <Group justify="space-between" wrap="nowrap">
          <Group gap="xs" wrap="nowrap" style={{ flex: 1, minWidth: 0 }}>
            <Badge size="sm" color={typeCfg.color} variant="light">{typeCfg.label}</Badge>
            <Text size="sm" fw={600}>{r.period_label}</Text>
            {r.is_late && (
              <Badge size="xs" color="red" variant="light" leftSection={<IconAlertTriangle size={10} />}>
                Late
              </Badge>
            )}
          </Group>
          <Group gap="xs" wrap="nowrap" onClick={e => e.stopPropagation()}>
            <Badge size="sm" color={statusCfg.color} variant="dot">{statusCfg.label}</Badge>
            {r.rating && <Rating value={r.rating} readOnly size="xs" />}
            {actions}
          </Group>
        </Group>

        {/* Reviewed: show feedback preview even when collapsed */}
        {r.status === 'reviewed' && !expanded && r.review_notes && (
          <Group gap="xs" mt={2}>
            <ThemeIcon size={14} color="green" variant="transparent">
              <IconCheck size={12} />
            </ThemeIcon>
            <Text size="xs" c="dimmed" fs="italic" lineClamp={1}>
              "{r.review_notes}" — {r.reviewer?.name}
            </Text>
          </Group>
        )}
        {r.status === 'reviewed' && !expanded && !r.review_notes && (
          <Group gap="xs" mt={2}>
            <ThemeIcon size={14} color="green" variant="transparent">
              <IconCheck size={12} />
            </ThemeIcon>
            <Text size="xs" c="dimmed">Reviewed by {r.reviewer?.name} · {dayjs(r.reviewed_at!).format('D MMM YYYY')}</Text>
          </Group>
        )}

        {/* Preview / expand */}
        {r.achievements && !expanded && r.status !== 'reviewed' && (
          <Text size="xs" c="dimmed" lineClamp={2}>{r.achievements}</Text>
        )}

        {expanded && (
          <Stack gap="sm" mt="xs">
            {r.achievements && (
              <div>
                <Text size="xs" fw={600} c="teal" tt="uppercase" mb={2}>Achievements</Text>
                <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{r.achievements}</Text>
              </div>
            )}
            {r.challenges && (
              <div>
                <Text size="xs" fw={600} c="orange" tt="uppercase" mb={2}>Challenges</Text>
                <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{r.challenges}</Text>
              </div>
            )}
            {r.plans && (
              <div>
                <Text size="xs" fw={600} c="blue" tt="uppercase" mb={2}>Plans for next period</Text>
                <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{r.plans}</Text>
              </div>
            )}
            {r.notes && (
              <div>
                <Text size="xs" fw={600} c="dimmed" tt="uppercase" mb={2}>Additional Notes</Text>
                <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{r.notes}</Text>
              </div>
            )}

            {r.status === 'reviewed' && (
              <>
                <Divider label="Supervisor Review" labelPosition="left" />
                <Paper withBorder p="sm" radius="sm" bg="green.0">
                  <Group gap="xs" align="flex-start">
                    <ThemeIcon size="sm" variant="light" color="green" radius="xl">
                      <IconCheck size={12} />
                    </ThemeIcon>
                    <Stack gap={2} style={{ flex: 1 }}>
                      <Group gap="xs">
                        <Text size="xs" c="dimmed">
                          Reviewed by <Text span fw={600}>{r.reviewer?.name}</Text> · {dayjs(r.reviewed_at!).format('D MMM YYYY HH:mm')}
                        </Text>
                        {r.rating && <Rating value={r.rating} readOnly size="xs" />}
                      </Group>
                      {r.review_notes ? (
                        <Text size="sm" fs="italic">"{r.review_notes}"</Text>
                      ) : (
                        <Text size="xs" c="dimmed">No written feedback provided.</Text>
                      )}
                    </Stack>
                  </Group>
                </Paper>
              </>
            )}

            <Text size="xs" c="dimmed">Submitted {dayjs(r.created_at).format('D MMM YYYY HH:mm')}</Text>
          </Stack>
        )}
      </Stack>
    </Paper>
  );
}

// ── Submit / Edit Modal ────────────────────────────────────────────────────────

function ReportFormModal({ opened, onClose, existing, onSaved }: {
  opened: boolean; onClose: () => void;
  existing: StaffReport | null; onSaved: () => void;
}) {
  const [reportType, setReportType] = useState<ReportType>(existing?.report_type ?? 'daily');
  const [periodDate, setPeriodDate] = useState<Date | null>(new Date());

  const { data: settingsData } = useQuery({
    queryKey: ['staff-report-settings'],
    queryFn:  getSettings,
  });
  const settings = settingsData?.data?.data;

  // Determine if current period + type is past deadline
  const isDeadlinePassed = (): boolean => {
    if (!settings || !periodDate) return false;
    const now = new Date();
    if (reportType === 'daily') {
      const [h, m] = settings.daily_deadline_time.split(':').map(Number);
      const deadline = new Date(periodDate);
      deadline.setHours(h, m, 0, 0);
      return now > deadline;
    }
    if (reportType === 'weekly') {
      const mon = dayjs(periodDate).isoWeekday(1);
      const [h, m] = settings.weekly_deadline_time.split(':').map(Number);
      const deadline = mon.add(settings.weekly_deadline_day - 1, 'day').toDate();
      deadline.setHours(h, m, 0, 0);
      return now > deadline;
    }
    if (reportType === 'monthly') {
      const [h, m] = settings.monthly_deadline_time.split(':').map(Number);
      const deadline = new Date(dayjs(periodDate).startOf('month').toDate());
      deadline.setDate(settings.monthly_deadline_day);
      deadline.setHours(h, m, 0, 0);
      return now > deadline;
    }
    return false;
  };

  const form = useForm({
    initialValues: {
      achievements: existing?.achievements ?? '',
      challenges:   existing?.challenges   ?? '',
      plans:        existing?.plans        ?? '',
      notes:        existing?.notes        ?? '',
    },
    validate: {
      achievements: v => !v.trim() ? 'Achievements are required' : null,
    },
  });

  useEffect(() => {
    if (opened) {
      setReportType(existing?.report_type ?? 'daily');
      if (existing) {
        setPeriodDate(new Date(existing.period_date));
        form.setValues({
          achievements: existing.achievements ?? '',
          challenges:   existing.challenges   ?? '',
          plans:        existing.plans        ?? '',
          notes:        existing.notes        ?? '',
        });
      } else {
        const today = new Date();
        setPeriodDate(normalizePeriodDate(reportType, today));
        form.reset();
      }
    }
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [opened, existing?.id]);

  useEffect(() => {
    if (!existing) {
      const today = new Date();
      setPeriodDate(normalizePeriodDate(reportType, today));
    }
  }, [reportType, existing]);

  const mutation = useMutation({
    mutationFn: (v: ReturnType<typeof form.getValues>) => {
      if (existing) {
        return updateReport(existing.id, {
          achievements: v.achievements || undefined,
          challenges:   v.challenges   || undefined,
          plans:        v.plans        || undefined,
          notes:        v.notes        || undefined,
        });
      }
      const normalized = normalizePeriodDate(reportType, periodDate!);
      return createReport({
        report_type:  reportType,
        period_date:  dayjs(normalized).format('YYYY-MM-DD'),
        achievements: v.achievements || undefined,
        challenges:   v.challenges   || undefined,
        plans:        v.plans        || undefined,
        notes:        v.notes        || undefined,
      });
    },
    onSuccess: () => {
      notifications.show({ message: existing ? 'Report updated.' : 'Report submitted.', color: 'green' });
      onSaved();
      onClose();
    },
    onError: (err: any) => {
      const msg = err?.response?.data?.message ?? 'Failed to save report.';
      notifications.show({ message: msg, color: 'red', title: 'Error' });
    },
  });

  const deadlinePassed = !existing && isDeadlinePassed();

  return (
    <Modal opened={opened} onClose={onClose}
      title={existing ? 'Edit Report' : 'Submit Report'}
      centered size="lg" scrollAreaComponent={ScrollArea.Autosize}>
      <form onSubmit={form.onSubmit(v => mutation.mutate(v))}>
        <Stack gap="md">
          {!existing && (
            <Stack gap="sm">
              <div>
                <Text size="sm" fw={500} mb={6}>Report type</Text>
                <SegmentedControl fullWidth
                  value={reportType}
                  onChange={v => setReportType(v as ReportType)}
                  data={[
                    { value: 'daily',   label: 'Daily'   },
                    { value: 'weekly',  label: 'Weekly'  },
                    { value: 'monthly', label: 'Monthly' },
                  ]}
                />
              </div>

              {reportType === 'monthly' ? (
                <MonthPickerInput
                  label="Month"
                  value={periodDate}
                  onChange={v => setPeriodDate(v ? new Date(v as any) : null)}
                  leftSection={<IconCalendar size={14} />}
                  required
                />
              ) : (
                <DatePickerInput
                  label={reportType === 'weekly' ? 'Any day in the week' : 'Date'}
                  value={periodDate}
                  onChange={v => setPeriodDate(v ? new Date(v as any) : null)}
                  leftSection={<IconCalendar size={14} />}
                  description={reportType === 'weekly' && periodDate
                    ? `Week: ${weekRangeLabel(periodDate)}`
                    : undefined}
                  required
                />
              )}

              {deadlinePassed && (
                <Alert icon={<IconAlertTriangle size={14} />} color="orange" py="xs">
                  The submission deadline for this period has passed. This report will be marked as late.
                </Alert>
              )}
            </Stack>
          )}

          {existing && (
            <Group gap="xs">
              <Badge color={TYPE_CONFIG[existing.report_type].color} variant="light">
                {TYPE_CONFIG[existing.report_type].label}
              </Badge>
              <Text size="sm" fw={500}>{existing.period_label}</Text>
            </Group>
          )}

          <Divider />

          <Textarea
            label="Achievements"
            description="What did you accomplish this period?"
            placeholder="Completed X, delivered Y, resolved Z…"
            minRows={3} autosize maxRows={8}
            required
            {...form.getInputProps('achievements')}
          />

          <Textarea
            label="Challenges"
            description="What obstacles did you face?"
            placeholder="Any difficulties, blockers, or issues encountered…"
            minRows={2} autosize maxRows={6}
            leftSection={<IconAlertCircle size={14} />}
            {...form.getInputProps('challenges')}
          />

          <Textarea
            label="Plans for next period"
            description="What will you focus on next?"
            placeholder="Key priorities and goals for the upcoming period…"
            minRows={2} autosize maxRows={6}
            {...form.getInputProps('plans')}
          />

          <Textarea
            label="Additional notes"
            placeholder="Anything else to share with your manager…"
            minRows={1} autosize maxRows={4}
            {...form.getInputProps('notes')}
          />

          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>Cancel</Button>
            <Button type="submit" loading={mutation.isPending}
              color={deadlinePassed ? 'orange' : undefined}>
              {existing ? 'Update' : deadlinePassed ? 'Submit (Late)' : 'Submit Report'}
            </Button>
          </Group>
        </Stack>
      </form>
    </Modal>
  );
}

// ── Review Modal ───────────────────────────────────────────────────────────────

function ReviewModal({ report, opened, onClose, onSaved }: {
  report: StaffReport; opened: boolean; onClose: () => void; onSaved: () => void;
}) {
  const form = useForm({
    initialValues: {
      rating:       report.rating ?? 0,
      review_notes: report.review_notes ?? '',
    },
  });

  useEffect(() => {
    if (opened) {
      form.setValues({
        rating:       report.rating ?? 0,
        review_notes: report.review_notes ?? '',
      });
    }
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [opened, report.id]);

  const mutation = useMutation({
    mutationFn: (v: ReturnType<typeof form.getValues>) =>
      reviewReport(report.id, {
        rating:       v.rating || undefined,
        review_notes: v.review_notes || undefined,
      }),
    onSuccess: () => {
      notifications.show({ message: 'Review saved.', color: 'green' });
      onSaved();
      onClose();
    },
  });

  const typeCfg = TYPE_CONFIG[report.report_type];

  return (
    <Modal opened={opened} onClose={onClose}
      title={
        <Group gap="xs">
          <Badge color={typeCfg.color} variant="light">{typeCfg.label}</Badge>
          <Text fw={600}>{report.user.name} · {report.period_label}</Text>
          {report.is_late && (
            <Badge size="xs" color="red" variant="light">Late</Badge>
          )}
        </Group>
      }
      centered size="lg" scrollAreaComponent={ScrollArea.Autosize}>
      <Stack gap="md">
        <ScrollArea.Autosize mah={320}>
          <Stack gap="sm">
            {report.achievements && (
              <div>
                <Text size="xs" fw={600} c="teal" tt="uppercase" mb={2}>Achievements</Text>
                <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{report.achievements}</Text>
              </div>
            )}
            {report.challenges && (
              <div>
                <Text size="xs" fw={600} c="orange" tt="uppercase" mb={2}>Challenges</Text>
                <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{report.challenges}</Text>
              </div>
            )}
            {report.plans && (
              <div>
                <Text size="xs" fw={600} c="blue" tt="uppercase" mb={2}>Plans for next period</Text>
                <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{report.plans}</Text>
              </div>
            )}
            {report.notes && (
              <div>
                <Text size="xs" fw={600} c="dimmed" tt="uppercase" mb={2}>Additional notes</Text>
                <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{report.notes}</Text>
              </div>
            )}
          </Stack>
        </ScrollArea.Autosize>

        <Divider label="Your assessment" labelPosition="center" />

        <form onSubmit={form.onSubmit(v => mutation.mutate(v))}>
          <Stack gap="sm">
            <div>
              <Text size="sm" fw={500} mb={6}>Rating</Text>
              <Rating size="lg"
                value={form.values.rating}
                onChange={v => form.setFieldValue('rating', v)}
              />
            </div>

            <Textarea
              label="Feedback"
              placeholder="Share your assessment, commendations, or areas for improvement…"
              minRows={3} autosize maxRows={6}
              leftSection={<IconStar size={14} />}
              {...form.getInputProps('review_notes')}
            />

            <Group justify="flex-end">
              <Button variant="default" onClick={onClose}>Cancel</Button>
              <Button type="submit" loading={mutation.isPending}
                leftSection={<IconCheck size={14} />}>
                Save Review
              </Button>
            </Group>
          </Stack>
        </form>
      </Stack>
    </Modal>
  );
}
