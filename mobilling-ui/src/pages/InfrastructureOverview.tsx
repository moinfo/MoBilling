import { useState } from 'react';
import {
  Title, Stack, Group, Table, Badge, Text, Paper, Select, TextInput, Loader, Center, Pagination, Anchor, Tooltip, Button,
  ActionIcon,
} from '@mantine/core';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { modals } from '@mantine/modals';
import { notifications } from '@mantine/notifications';
import { IconSearch, IconExternalLink, IconArrowsSort, IconArrowUp, IconArrowDown, IconAlertTriangle, IconEraser, IconTool, IconRosetteDiscountCheckFilled, IconRosetteDiscountCheck } from '@tabler/icons-react';
import { useNavigate } from 'react-router-dom';
import dayjs from 'dayjs';
import { getInfrastructureOverview, fixDuplicateBilling } from '../api/infrastructure';
import { cancelDeadHostingRecord } from '../api/hosting';
import { toggleDomainVerified } from '../api/domains';
import { usePermissions } from '../hooks/usePermissions';
import { formatCurrency } from '../utils/formatCurrency';

function ExpiryText({ date }: { date: string | null | undefined }) {
  if (!date) return <Text size="xs" c="dimmed">—</Text>;
  const d = dayjs(date);
  const daysLeft = d.diff(dayjs(), 'day');
  const color = daysLeft < 0 ? 'red' : daysLeft <= 30 ? 'orange' : undefined;
  return <Text size="xs" c={color} fw={color ? 600 : undefined}>{d.format('D MMM YYYY')}</Text>;
}

const SERVER_COLORS: Record<string, string> = { Linode: 'cyan' };
const PLATFORM_COLORS: Record<string, string> = { cPanel: 'violet', Linode: 'cyan' };

function SortableHeader({ column, label, sortBy, sortDir, onSort }: {
  column: string;
  label: string;
  sortBy: string;
  sortDir: 'asc' | 'desc';
  onSort: (column: string) => void;
}) {
  const icon = sortBy !== column
    ? <IconArrowsSort size={14} style={{ opacity: 0.4 }} />
    : sortDir === 'asc'
      ? <IconArrowUp size={14} />
      : <IconArrowDown size={14} />;

  return (
    <Table.Th style={{ cursor: 'pointer', userSelect: 'none' }} onClick={() => onSort(column)}>
      <Group gap={4} wrap="nowrap">
        {label}
        {icon}
      </Group>
    </Table.Th>
  );
}

export default function InfrastructureOverview() {
  const navigate = useNavigate();
  const qc = useQueryClient();
  const { can } = usePermissions();
  const [platformFilter, setPlatformFilter] = useState('');
  const [domainTrackedFilter, setDomainTrackedFilter] = useState('');
  const [removedOnServerOnly, setRemovedOnServerOnly] = useState(false);
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [sortBy, setSortBy] = useState('expires_at');
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>('asc');
  const [verifyingId, setVerifyingId] = useState<string | null>(null);

  const toggleSort = (column: string) => {
    if (sortBy === column) {
      setSortDir((prev) => (prev === 'asc' ? 'desc' : 'asc'));
    } else {
      setSortBy(column);
      // Money columns read naturally highest-first on the first click.
      setSortDir(column === 'total_charge' ? 'desc' : 'asc');
    }
    setPage(1);
  };

  const params: Record<string, string> = {
    page: String(page), per_page: '50', sort_by: sortBy, sort_dir: sortDir,
  };
  if (platformFilter) params.platform = platformFilter;
  if (domainTrackedFilter) params.domain_tracked = domainTrackedFilter;
  if (removedOnServerOnly) params.removed_on_server = '1';
  if (search) params.search = search;

  const { data, isLoading } = useQuery({
    queryKey: ['infrastructure-overview', params],
    queryFn: () => getInfrastructureOverview(params),
  });

  const overview = data?.data?.data;
  const rows = overview?.data ?? [];
  const lastPage = overview?.last_page ?? 1;

  const cancelDeadRecord = (row: { id: string; label: string }) => {
    modals.openConfirmModal({
      title: 'Cancel stale hosting record',
      children: (
        <Text size="sm">
          <Text span fw={600}>{row.label}</Text> was already confirmed gone from the real cPanel
          server (deleted directly in WHM). This only closes out MoBilling's own record — it makes
          no call to the server, since there's nothing left there to delete.
        </Text>
      ),
      labels: { confirm: 'Cancel This Record', cancel: 'Back' },
      confirmProps: { color: 'red' },
      onConfirm: async () => {
        try {
          const res = await cancelDeadHostingRecord(row.id);
          notifications.show({ message: res?.data?.message ?? 'Record cancelled.', color: 'green' });
          qc.invalidateQueries({ queryKey: ['infrastructure-overview'] });
        } catch (e: any) {
          notifications.show({ message: e?.response?.data?.message ?? 'Action failed.', color: 'red' });
        }
      },
    });
  };

  const verifyDomain = async (domainId: string) => {
    setVerifyingId(domainId);
    try {
      const res = await toggleDomainVerified(domainId);
      notifications.show({ message: res?.data?.message ?? 'Updated.', color: 'teal' });
      qc.invalidateQueries({ queryKey: ['infrastructure-overview'] });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Could not update verified status.', color: 'red' });
    } finally {
      setVerifyingId(null);
    }
  };

  const fixDuplicate = (row: { label: string; client_id: string | null; client: string | null; charge_breakdown: string | null }) => {
    if (!row.client_id) return;
    modals.openConfirmModal({
      title: 'Fix duplicate billing',
      children: (
        <Text size="sm">
          <Text span fw={600}>{row.client}</Text> has more than one active subscription in the same
          category for <Text span fw={600}>{row.label}</Text> (currently billed as: {row.charge_breakdown}).
          This cancels the OLDER subscription in each duplicated category and keeps the newer one —
          nothing else changes.
        </Text>
      ),
      labels: { confirm: 'Fix This', cancel: 'Back' },
      confirmProps: { color: 'orange' },
      onConfirm: async () => {
        try {
          const res = await fixDuplicateBilling(row.label, row.client_id!);
          notifications.show({ message: res?.data?.message ?? 'Fixed.', color: 'green' });
          qc.invalidateQueries({ queryKey: ['infrastructure-overview'] });
        } catch (e: any) {
          notifications.show({ message: e?.response?.data?.message ?? 'Action failed.', color: 'red' });
        }
      },
    });
  };

  return (
    <Stack gap="md">
      <Group justify="space-between">
        <Title order={3}>All Infrastructure</Title>
        {overview && (
          <Text size="sm" c="dimmed">
            {overview.cpanel_count} cPanel · {overview.linode_count} Linode
          </Text>
        )}
      </Group>

      <Group gap="xs">
        <TextInput
          size="xs" placeholder="Search domain/label or client…" leftSection={<IconSearch size={13} />}
          value={search} onChange={(e) => { setSearch(e.currentTarget.value); setPage(1); }}
          w={240}
        />
        <Select
          size="xs" placeholder="Platform: All" clearable w={150}
          value={platformFilter || null} onChange={(v) => { setPlatformFilter(v ?? ''); setPage(1); }}
          data={[
            { value: 'cPanel', label: 'cPanel only' },
            { value: 'Linode', label: 'Linode only' },
          ]}
        />
        <Select
          size="xs" placeholder="Domain: All" clearable w={190}
          value={domainTrackedFilter || null} onChange={(v) => { setDomainTrackedFilter(v ?? ''); setPage(1); }}
          data={[
            { value: 'with', label: 'Has one of our domains' },
            { value: 'without', label: "Domain isn't ours (hosting only)" },
          ]}
        />
        <Button
          size="xs" variant={removedOnServerOnly ? 'filled' : 'light'} color="red"
          leftSection={<IconAlertTriangle size={14} />}
          onClick={() => { setRemovedOnServerOnly((v) => !v); setPage(1); }}
        >
          Removed on server
        </Button>
      </Group>

      <Paper withBorder radius="md">
        {isLoading ? (
          <Center p="xl"><Loader size="sm" /></Center>
        ) : (
          <Table.ScrollContainer minWidth={800}>
            <Table striped highlightOnHover verticalSpacing="xs">
              <Table.Thead>
                <Table.Tr>
                  <SortableHeader column="platform" label="Platform" sortBy={sortBy} sortDir={sortDir} onSort={toggleSort} />
                  <SortableHeader column="server" label="Server" sortBy={sortBy} sortDir={sortDir} onSort={toggleSort} />
                  <SortableHeader column="label" label="Domain / Label" sortBy={sortBy} sortDir={sortDir} onSort={toggleSort} />
                  <SortableHeader column="client" label="Client" sortBy={sortBy} sortDir={sortDir} onSort={toggleSort} />
                  <Table.Th>Plan</Table.Th>
                  <Table.Th>Billed for</Table.Th>
                  <SortableHeader column="total_charge" label="Total charge" sortBy={sortBy} sortDir={sortDir} onSort={toggleSort} />
                  <SortableHeader column="status" label="Status" sortBy={sortBy} sortDir={sortDir} onSort={toggleSort} />
                  <SortableHeader column="expires_at" label="Expires" sortBy={sortBy} sortDir={sortDir} onSort={toggleSort} />
                  <Table.Th>Our domain?</Table.Th>
                  <Table.Th></Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {rows.map((r) => (
                  <Table.Tr key={`${r.platform}-${r.id}`}>
                    <Table.Td>
                      <Badge size="sm" variant="light" color={PLATFORM_COLORS[r.platform] ?? 'gray'}>{r.platform}</Badge>
                    </Table.Td>
                    <Table.Td>
                      <Badge size="sm" variant="light" color={SERVER_COLORS[r.server] ?? 'violet'}>{r.server}</Badge>
                      {r.points_to && r.points_to.length > 0 && (
                        <Tooltip label={`cPanel account exists, but DNS now points to: ${r.points_to.join(', ')}`}>
                          <Text size="xs" c="orange" mt={2}>moved from cPanel</Text>
                        </Tooltip>
                      )}
                    </Table.Td>
                    <Table.Td>
                      <Group gap={4} wrap="nowrap">
                        <Text size="sm" fw={500}>{r.label}</Text>
                        {r.domain_id && (
                          r.verified_at ? (
                            <Tooltip label={`Verified ${dayjs(r.verified_at).format('D MMM YYYY')}${can('domains.verify') ? ' — click to un-mark' : ''}`}>
                              <IconRosetteDiscountCheckFilled
                                size={16} color="var(--mantine-color-blue-6)"
                                style={{ cursor: can('domains.verify') ? 'pointer' : 'default', flexShrink: 0 }}
                                onClick={() => can('domains.verify') && r.domain_id && verifyDomain(r.domain_id)}
                              />
                            </Tooltip>
                          ) : can('domains.verify') ? (
                            <Tooltip label="Mark this domain + its hosting as reviewed and confirmed correct">
                              <ActionIcon size="xs" variant="subtle" color="gray" loading={verifyingId === r.domain_id} onClick={() => r.domain_id && verifyDomain(r.domain_id)}>
                                <IconRosetteDiscountCheck size={14} />
                              </ActionIcon>
                            </Tooltip>
                          ) : null
                        )}
                      </Group>
                    </Table.Td>
                    <Table.Td><Text size="sm">{r.client ?? '—'}</Text></Table.Td>
                    <Table.Td><Text size="xs" c="dimmed">{r.plan ?? '—'}</Text></Table.Td>
                    <Table.Td><Text size="xs">{r.billed_for ?? '—'}</Text></Table.Td>
                    <Table.Td>
                      <Group gap={4} wrap="nowrap">
                        {r.total_charge != null ? (
                          <Tooltip label={r.charge_breakdown ?? ''} multiline w={260}>
                            <Text size="xs" fw={500}>{formatCurrency(r.total_charge)}</Text>
                          </Tooltip>
                        ) : (
                          <Text size="xs" c="dimmed">—</Text>
                        )}
                        {r.has_duplicate_billing && can('client_subscriptions.delete') && (
                          <Tooltip label="More than one active subscription in the same category is doubling this charge — fix it">
                            <ActionIcon size="sm" variant="light" color="orange" onClick={() => fixDuplicate(r)}>
                              <IconTool size={13} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                      </Group>
                    </Table.Td>
                    <Table.Td>
                      <Badge size="sm" variant="light">{r.status}</Badge>
                      {r.exists_on_server === false && (
                        r.points_to && r.points_to.length > 0 ? (
                          <Tooltip label="No cPanel account exists here, but that's expected — this domain's real hosting is on Linode (see the Server column). Nothing to fix.">
                            <Badge size="xs" variant="light" color="gray" ml={4}>No cPanel needed</Badge>
                          </Tooltip>
                        ) : (
                          <Tooltip label="MoBilling still has this as an active record, but the account no longer exists on the real cPanel server, and nothing explains why — likely deleted directly in WHM. Needs cleanup.">
                            <Badge size="xs" variant="light" color="red" ml={4}>Removed on server</Badge>
                          </Tooltip>
                        )
                      )}
                    </Table.Td>
                    <Table.Td>
                      {!r.client && !r.expires_at ? (
                        <Badge size="xs" variant="light" color="gray">Internal</Badge>
                      ) : (
                        <ExpiryText date={r.expires_at} />
                      )}
                    </Table.Td>
                    <Table.Td>
                      {r.domain_tracked ? (
                        <Badge size="xs" variant="light" color="teal">Yes</Badge>
                      ) : (
                        <Badge size="xs" variant="light" color="gray">Not ours</Badge>
                      )}
                    </Table.Td>
                    <Table.Td>
                      <Group gap={4} wrap="nowrap">
                        <Anchor size="xs" onClick={() => navigate(r.link)}>
                          Open <IconExternalLink size={11} style={{ verticalAlign: 'middle' }} />
                        </Anchor>
                        {can('hosting.terminate') && r.platform === 'cPanel' && r.exists_on_server === false && !r.points_to && (
                          <Tooltip label="Already gone from the real cPanel server — cancel this stale MoBilling record">
                            <ActionIcon size="sm" variant="light" color="gray" onClick={() => cancelDeadRecord(r)}>
                              <IconEraser size={13} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                      </Group>
                    </Table.Td>
                  </Table.Tr>
                ))}
                {rows.length === 0 && (
                  <Table.Tr><Table.Td colSpan={11}><Center p="md"><Text c="dimmed" size="sm">No results</Text></Center></Table.Td></Table.Tr>
                )}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
      </Paper>

      {lastPage > 1 && <Pagination value={page} onChange={setPage} total={lastPage} size="sm" />}
    </Stack>
  );
}
