import { useState } from 'react';
import {
  Title, Stack, Group, Tabs, Table, Badge, Text, Paper, Select, Loader,
  Center, Modal, Button, Textarea, Pagination, Anchor, SimpleGrid,
} from '@mantine/core';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { notifications } from '@mantine/notifications';
import { IconServerBolt, IconCheck, IconFlag, IconSend, IconExternalLink, IconCalendar, IconX } from '@tabler/icons-react';
import dayjs from 'dayjs';
import {
  getSiteHealth, getSiteHealthStats, notifySiteHealthClient, SiteHealthRow, FAULT_LABELS,
} from '../api/siteHealth';
import {
  getDomainReviews, getDomainReviewStats, getDomainReviewSchedule, markDomainReviewOk, flagDomainReview, DomainReviewRow,
} from '../api/domainReviews';
import { usePermissions } from '../hooks/usePermissions';

export default function SiteHealth() {
  const [tab, setTab] = useState<string | null>('monitoring');
  const [scheduleDueDate, setScheduleDueDate] = useState<string | null>(null);

  return (
    <Stack>
      <Title order={2}>
        <Group gap="xs"><IconServerBolt size={22} /> Site Health</Group>
      </Title>

      <Tabs value={tab} onChange={setTab} keepMounted={false}>
        <Tabs.List>
          <Tabs.Tab value="monitoring">Automated Monitoring</Tabs.Tab>
          <Tabs.Tab value="reviews">Manual Content Reviews</Tabs.Tab>
          <Tabs.Tab value="schedule" leftSection={<IconCalendar size={14} />}>Review Schedule</Tabs.Tab>
        </Tabs.List>
        <Tabs.Panel value="monitoring" pt="md"><MonitoringTab /></Tabs.Panel>
        <Tabs.Panel value="reviews" pt="md">
          <ReviewsTab dueDateFilter={scheduleDueDate} onClearDueDateFilter={() => setScheduleDueDate(null)} />
        </Tabs.Panel>
        <Tabs.Panel value="schedule" pt="md">
          <ScheduleTab onPickDay={(date) => { setScheduleDueDate(date); setTab('reviews'); }} />
        </Tabs.Panel>
      </Tabs>
    </Stack>
  );
}

// ── Automated Monitoring ──────────────────────────────────────────────────

function MonitoringTab() {
  const { can } = usePermissions();
  const [status, setStatus] = useState<string>('');
  const [page, setPage] = useState(1);
  const [notifyRow, setNotifyRow] = useState<SiteHealthRow | null>(null);

  const { data: statsData } = useQuery({ queryKey: ['site-health-stats'], queryFn: getSiteHealthStats });
  const stats = statsData?.data;

  const { data, isLoading } = useQuery({
    queryKey: ['site-health', status, page],
    queryFn: () => getSiteHealth({ status: status || undefined, page }),
  });
  const rows = data?.data?.data?.data ?? [];
  const lastPage = data?.data?.data?.last_page ?? 1;

  return (
    <Stack>
      <Text size="sm" c="dimmed">
        Checked every 15 minutes. "Client issue" means DNS or the account state point away from us —
        reviewed by staff before anyone messages the client. "Investigate" is auto-escalated to a ticket
        because nothing on our side explains why the site won't load.
      </Text>

      {stats && (
        <SimpleGrid cols={{ base: 3 }}>
          <StatBadge color="green" label="Healthy" value={stats.healthy} active={status === 'healthy'} onClick={() => { setStatus((s) => (s === 'healthy' ? '' : 'healthy')); setPage(1); }} />
          <StatBadge color="orange" label="Client issue" value={stats.client_issue} active={status === 'client_issue'} onClick={() => { setStatus((s) => (s === 'client_issue' ? '' : 'client_issue')); setPage(1); }} />
          <StatBadge color="red" label="Investigate" value={stats.investigate} active={status === 'investigate'} onClick={() => { setStatus((s) => (s === 'investigate' ? '' : 'investigate')); setPage(1); }} />
        </SimpleGrid>
      )}

      {isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : rows.length === 0 ? (
        <Center py="xl"><Text c="dimmed">Nothing to show here.</Text></Center>
      ) : (
        <Paper withBorder radius="md">
          <Table.ScrollContainer minWidth={760}>
            <Table highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Domain</Table.Th>
                  <Table.Th>Client</Table.Th>
                  <Table.Th>Issue</Table.Th>
                  <Table.Th>Failures</Table.Th>
                  <Table.Th>Last checked</Table.Th>
                  <Table.Th>Ticket</Table.Th>
                  {can('site_health.manage') && <Table.Th />}
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {rows.map((r) => (
                  <Table.Tr key={r.id}>
                    <Table.Td>
                      <Anchor size="sm" href={`https://${r.domain}`} target="_blank" rel="noopener noreferrer">
                        {r.domain}
                      </Anchor>
                    </Table.Td>
                    <Table.Td><Text size="sm">{r.client?.name ?? '—'}</Text></Table.Td>
                    <Table.Td>
                      <Badge size="sm" color={r.status === 'investigate' ? 'red' : 'orange'} variant="light">
                        {r.fault ? (FAULT_LABELS[r.fault] ?? r.fault) : '—'}
                      </Badge>
                    </Table.Td>
                    <Table.Td><Text size="sm">{r.consecutive_failures}</Text></Table.Td>
                    <Table.Td><Text size="xs" c="dimmed">{r.last_checked_at ? dayjs(r.last_checked_at).format('D MMM HH:mm') : '—'}</Text></Table.Td>
                    <Table.Td>
                      {r.ticket ? <Badge size="xs" variant="light" color="gray">{r.ticket.ticket_number}</Badge> : '—'}
                    </Table.Td>
                    {can('site_health.manage') && (
                      <Table.Td>
                        {r.status === 'client_issue' && (
                          <Button size="xs" variant="light" leftSection={<IconSend size={13} />}
                            onClick={() => setNotifyRow(r)}>
                            {r.client_notified_at ? 'Notify again' : 'Notify client'}
                          </Button>
                        )}
                      </Table.Td>
                    )}
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Paper>
      )}

      {lastPage > 1 && (
        <Group justify="center"><Pagination value={page} onChange={setPage} total={lastPage} size="sm" /></Group>
      )}

      <NotifyClientModal row={notifyRow} onClose={() => setNotifyRow(null)} />
    </Stack>
  );
}

function NotifyClientModal({ row, onClose }: { row: SiteHealthRow | null; onClose: () => void }) {
  const qc = useQueryClient();
  const [message, setMessage] = useState('');

  const mutation = useMutation({
    mutationFn: () => notifySiteHealthClient(row!.id, message),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['site-health'] });
      notifications.show({ message: 'Client notified.', color: 'green' });
      onClose();
    },
    onError: (e: any) => notifications.show({ message: e.response?.data?.message || 'Failed to notify client.', color: 'red' }),
  });

  return (
    <Modal opened={!!row} onClose={onClose} title={row ? `Notify client about ${row.domain}` : ''} size="md"
      onExitTransitionEnd={() => setMessage('')}>
      {row && (
        <Stack gap="md">
          <Text size="sm" c="dimmed">Review and edit before sending — this goes out by email/SMS/WhatsApp per the client's usual channels.</Text>
          <Textarea autosize minRows={4} value={message || row.suggested_message || ''} onChange={(e) => setMessage(e.currentTarget.value)} />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>Cancel</Button>
            <Button leftSection={<IconSend size={16} />} loading={mutation.isPending}
              onClick={() => mutation.mutate()}>
              Send
            </Button>
          </Group>
        </Stack>
      )}
    </Modal>
  );
}

// ── Review Schedule ───────────────────────────────────────────────────────

function ScheduleTab({ onPickDay }: { onPickDay: (date: string) => void }) {
  const { data, isLoading } = useQuery({ queryKey: ['domain-review-schedule'], queryFn: getDomainReviewSchedule });
  const s = data?.data;

  return (
    <Stack>
      <Text size="sm" c="dimmed">
        {s ? (
          <>
            <strong>{s.month}</strong> — {s.days_remaining} day(s) left. {s.total_pending_this_month} review(s) are
            scheduled to be done before the month ends. A new month's schedule builds itself automatically once
            it starts — new domains are spread across whatever days are left then.
          </>
        ) : 'Loading…'}
      </Text>

      {isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : (
        <Paper withBorder radius="md">
          <Table highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Day</Table.Th>
                <Table.Th>Reviews due</Table.Th>
                <Table.Th />
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {s?.days.map((d) => (
                <Table.Tr key={d.date} bg={d.is_today ? 'var(--mantine-color-blue-light)' : undefined}>
                  <Table.Td>
                    <Text size="sm" fw={d.is_today ? 600 : 400}>{d.label}</Text>
                  </Table.Td>
                  <Table.Td>
                    <Group gap={6}>
                      <Badge color={d.count > 0 ? 'blue' : 'gray'} variant="light">{d.count}</Badge>
                      {d.overdue_included > 0 && (
                        <Badge size="xs" color="red" variant="light">{d.overdue_included} overdue included</Badge>
                      )}
                    </Group>
                  </Table.Td>
                  <Table.Td>
                    {d.count > 0 && (
                      <Button size="xs" variant="subtle" onClick={() => onPickDay(d.date)}>View</Button>
                    )}
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Paper>
      )}
    </Stack>
  );
}

// ── Manual Content Reviews ───────────────────────────────────────────────

function ReviewsTab({ dueDateFilter, onClearDueDateFilter }: { dueDateFilter?: string | null; onClearDueDateFilter?: () => void }) {
  const { can } = usePermissions();
  const [status, setStatus] = useState('pending');
  const [page, setPage] = useState(1);
  const [flagRow, setFlagRow] = useState<DomainReviewRow | null>(null);
  const qc = useQueryClient();

  const [showAll, setShowAll] = useState(false);

  const { data: statsData } = useQuery({ queryKey: ['domain-review-stats'], queryFn: getDomainReviewStats });
  const stats = statsData?.data;

  const { data, isLoading } = useQuery({
    queryKey: ['domain-reviews', status, page, showAll, dueDateFilter],
    queryFn: () => getDomainReviews({ status, page, due: showAll ? 'all' : undefined, due_date: dueDateFilter ?? undefined }),
  });
  const rows = data?.data?.data?.data ?? [];
  const lastPage = data?.data?.data?.last_page ?? 1;

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: ['domain-reviews'] });
    qc.invalidateQueries({ queryKey: ['domain-review-stats'] });
  };

  const okMutation = useMutation({
    mutationFn: (id: string) => markDomainReviewOk(id),
    onSuccess: () => { invalidate(); notifications.show({ message: 'Marked OK.', color: 'green' }); },
  });

  return (
    <Stack>
      <Text size="sm" c="dimmed">
        Every active domain gets a review task roughly every 10 days (~3/month) — check the site actually
        in a browser and confirm it isn't being used for anything illegal or abusive. Flagging opens a
        ticket for another staff member to decide on; nothing is taken down automatically.
      </Text>

      {stats && (
        <SimpleGrid cols={{ base: 4 }}>
          <StatBadge color="teal" label="Due today" value={stats.due_today} active={status === 'pending' && !showAll} onClick={() => { setStatus('pending'); setShowAll(false); setPage(1); }} />
          <StatBadge color="blue" label="Pending (all upcoming)" value={stats.pending} active={status === 'pending' && showAll} onClick={() => { setStatus('pending'); setShowAll(true); setPage(1); }} />
          <StatBadge color="red" label="Overdue" value={stats.overdue} active={false} onClick={() => { setStatus('pending'); setShowAll(false); setPage(1); }} />
          <StatBadge color="orange" label="Flagged" value={stats.flagged} active={status === 'flagged'} onClick={() => { setStatus((s) => (s === 'flagged' ? 'pending' : 'flagged')); setPage(1); }} />
        </SimpleGrid>
      )}

      <Group gap="sm">
        <Select
          size="xs" w={160} value={status} onChange={(v) => { setStatus(v ?? 'pending'); setPage(1); }}
          data={[{ value: 'pending', label: 'Pending' }, { value: 'ok', label: 'OK' }, { value: 'flagged', label: 'Flagged' }]}
        />
        {dueDateFilter ? (
          <Badge size="lg" variant="light" color="blue" rightSection={
            <IconX size={12} style={{ cursor: 'pointer' }} onClick={() => { onClearDueDateFilter?.(); setPage(1); }} />
          }>
            Due {dayjs(dueDateFilter).format('D MMM YYYY')}
          </Badge>
        ) : status === 'pending' && (
          <Button size="xs" variant="subtle" onClick={() => { setShowAll((v) => !v); setPage(1); }}>
            {showAll ? "Show today's queue only" : 'Show all upcoming this month'}
          </Button>
        )}
      </Group>

      {isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : rows.length === 0 ? (
        <Center py="xl"><Text c="dimmed">Nothing to show here.</Text></Center>
      ) : (
        <Paper withBorder radius="md">
          <Table.ScrollContainer minWidth={760}>
            <Table highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Domain</Table.Th>
                  <Table.Th>Client</Table.Th>
                  <Table.Th>Due date</Table.Th>
                  <Table.Th>Status</Table.Th>
                  <Table.Th>Reviewed by</Table.Th>
                  {can('site_health.manage') && <Table.Th />}
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {rows.map((r) => (
                  <Table.Tr key={r.id}>
                    <Table.Td>
                      <Anchor size="sm" href={`https://${r.domain}`} target="_blank" rel="noopener noreferrer">
                        <Group gap={4} wrap="nowrap">{r.domain}<IconExternalLink size={12} /></Group>
                      </Anchor>
                    </Table.Td>
                    <Table.Td><Text size="sm">{r.client?.name ?? '—'}</Text></Table.Td>
                    <Table.Td>
                      <Group gap={6}>
                        <Text size="sm">{dayjs(r.due_date).format('D MMM YYYY')}</Text>
                        {r.days_overdue > 0 && <Badge size="xs" color="red" variant="light">{r.days_overdue}d overdue</Badge>}
                      </Group>
                    </Table.Td>
                    <Table.Td>
                      <Badge size="sm" variant="light" color={r.status === 'ok' ? 'green' : r.status === 'flagged' ? 'red' : 'blue'}>
                        {r.status}
                      </Badge>
                    </Table.Td>
                    <Table.Td><Text size="xs" c="dimmed">{r.reviewed_by ?? '—'}</Text></Table.Td>
                    {can('site_health.manage') && (
                      <Table.Td>
                        {r.status === 'pending' && (
                          <Group gap={6} wrap="nowrap">
                            <Button size="xs" variant="light" color="green" leftSection={<IconCheck size={13} />}
                              loading={okMutation.isPending && okMutation.variables === r.id}
                              onClick={() => okMutation.mutate(r.id)}>
                              OK
                            </Button>
                            <Button size="xs" variant="light" color="red" leftSection={<IconFlag size={13} />}
                              onClick={() => setFlagRow(r)}>
                              Flag
                            </Button>
                          </Group>
                        )}
                        {r.ticket && <Badge size="xs" variant="light" color="gray">{r.ticket.ticket_number}</Badge>}
                      </Table.Td>
                    )}
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Paper>
      )}

      {lastPage > 1 && (
        <Group justify="center"><Pagination value={page} onChange={setPage} total={lastPage} size="sm" /></Group>
      )}

      <FlagReviewModal row={flagRow} onClose={() => setFlagRow(null)} onDone={invalidate} />
    </Stack>
  );
}

function FlagReviewModal({ row, onClose, onDone }: { row: DomainReviewRow | null; onClose: () => void; onDone: () => void }) {
  const [notes, setNotes] = useState('');

  const mutation = useMutation({
    mutationFn: () => flagDomainReview(row!.id, notes),
    onSuccess: () => {
      onDone();
      notifications.show({ message: 'Flagged — a ticket has been opened for review.', color: 'orange' });
      onClose();
    },
    onError: (e: any) => notifications.show({ message: e.response?.data?.message || 'Failed to flag.', color: 'red' }),
  });

  return (
    <Modal opened={!!row} onClose={onClose} title={row ? `Flag ${row.domain}` : ''} size="md"
      onExitTransitionEnd={() => setNotes('')}>
      {row && (
        <Stack gap="md">
          <Text size="sm" c="dimmed">
            Describe what you found. This opens an internal ticket for another staff member to decide on —
            nothing is suspended or taken down automatically.
          </Text>
          <Textarea autosize minRows={4} placeholder="e.g. homepage shows adult content / looks like a phishing page impersonating a bank…"
            value={notes} onChange={(e) => setNotes(e.currentTarget.value)} required />
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>Cancel</Button>
            <Button color="red" leftSection={<IconFlag size={16} />} loading={mutation.isPending}
              disabled={!notes.trim()} onClick={() => mutation.mutate()}>
              Flag & open ticket
            </Button>
          </Group>
        </Stack>
      )}
    </Modal>
  );
}

function StatBadge({ color, label, value, active, onClick }: {
  color: string; label: string; value: number; active: boolean; onClick: () => void;
}) {
  return (
    <Paper withBorder radius="md" p="sm" style={{ cursor: 'pointer', borderColor: active ? `var(--mantine-color-${color}-6)` : undefined }} onClick={onClick}>
      <Group gap="sm" wrap="nowrap">
        <Badge size="lg" circle color={color} variant={active ? 'filled' : 'light'}>{value}</Badge>
        <Text size="sm" c="dimmed">{label}</Text>
      </Group>
    </Paper>
  );
}
