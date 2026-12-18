import { useState } from 'react';
import {
  Title, Stack, Group, Table, Badge, ActionIcon, Tooltip, Text, Paper,
  Select, TextInput, Loader, Center, Drawer, Modal, Button, Pagination, Code, Anchor, Alert, Divider,
  ThemeIcon, SimpleGrid,
} from '@mantine/core';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { notifications } from '@mantine/notifications';
import {
  IconSearch, IconExternalLink, IconPlayerPause, IconPlayerPlay,
  IconTrash, IconPackage, IconHistory, IconWorld, IconReceipt2, IconAlertTriangle, IconRefresh, IconWallet,
  IconEraser, IconRosetteDiscountCheckFilled, IconRosetteDiscountCheck,
  IconHourglass, IconCircleCheck, IconX, IconBan,
} from '@tabler/icons-react';
import {
  getHostingAccounts, getHostingLogs, suspendHosting, unsuspendHosting, retryHosting,
  terminateHosting, cancelDeadHostingRecord, changeHostingPackage, getHostingSso, getServerPackages,
  getHostingInvoicePreview, generateHostingInvoice,
  getHeldHostingSubscriptions, retryHeldHostingSubscription, getHostingAccountStats,
  HostingAccount, ProvisioningLog, HOSTING_STATUS_COLORS,
} from '../api/hosting';
import { toggleDomainVerified } from '../api/domains';
import { usePermissions } from '../hooks/usePermissions';
import { useNavigate } from 'react-router-dom';
import dayjs from 'dayjs';
import { formatCurrency } from '../utils/formatCurrency';

function ExpiryText({ date }: { date: string | null | undefined }) {
  if (!date) return <Text size="xs" c="dimmed">—</Text>;
  const d = dayjs(date);
  const daysLeft = d.diff(dayjs(), 'day');
  const color = daysLeft < 0 ? 'red' : daysLeft <= 30 ? 'orange' : undefined;
  return <Text size="xs" c={color} fw={color ? 600 : undefined}>{d.format('D MMM YYYY')}</Text>;
}

const INVOICE_STATUS_COLORS: Record<string, string> = {
  draft: 'gray', sent: 'blue', overdue: 'orange', partial: 'yellow', paid: 'green', cancelled: 'red',
};

function InvoiceBadge({ account, canGenerate, onGenerate }: {
  account: HostingAccount; canGenerate: boolean; onGenerate: () => void;
}) {
  const navigate = useNavigate();
  const invoice = account.latest_invoice;
  return (
    <Group gap={4} wrap="nowrap">
      {invoice ? (
        <Badge
          size="sm" color={INVOICE_STATUS_COLORS[invoice.status] ?? 'gray'} variant="light"
          style={{ cursor: 'pointer' }}
          onClick={() => navigate(`/invoices?preview=${invoice.id}`)}
        >
          {invoice.document_number} · {invoice.status}
        </Badge>
      ) : (
        <Badge size="sm" color="red" variant="light">No invoice</Badge>
      )}
      {canGenerate && (
        // Always shown, even with an existing invoice — hosting and domain
        // are billed as separate subscriptions, so one having an invoice
        // doesn't mean the other does (e.g. a hosting-only invoice already
        // exists but the domain renewal is still unbilled). The
        // preview/generate action itself figures out what's actually left
        // to bill, so this stays available whenever anything could be.
        <Tooltip label="Check for anything still unbilled (hosting or domain) and generate it">
          <ActionIcon size="sm" variant="light" color="teal" onClick={onGenerate}>
            <IconReceipt2 size={13} />
          </ActionIcon>
        </Tooltip>
      )}
    </Group>
  );
}

function GenerateInvoiceModal({ account, onClose, onGenerated }: {
  account: HostingAccount | null; onClose: () => void; onGenerated: () => void;
}) {
  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['hosting-invoice-preview', account?.id],
    queryFn: () => getHostingInvoicePreview(account!.id),
    enabled: !!account,
  });
  const preview = data?.data?.data;

  const mutation = useMutation({
    mutationFn: () => generateHostingInvoice(account!.id),
    onSuccess: (res) => {
      notifications.show({ title: 'Invoice generated', message: res.data.message, color: 'green' });
      onGenerated();
      onClose();
    },
    onError: (e: any) => notifications.show({
      title: 'Error', message: e?.response?.data?.message ?? 'Could not generate the invoice.', color: 'red',
    }),
  });

  return (
    <Modal opened={!!account} onClose={onClose} title={`Generate Invoice — ${account?.domain ?? ''}`} centered size="md">
      {isLoading ? (
        <Center py="lg"><Loader /></Center>
      ) : isError ? (
        <Alert color="red" variant="light">{(error as any)?.response?.data?.message ?? 'Could not price this invoice.'}</Alert>
      ) : preview ? (
        <Stack gap="sm">
          <Group justify="space-between">
            <Text size="sm" c="dimmed">Client</Text>
            <Text size="sm" fw={600}>{preview.client_name}</Text>
          </Group>
          <Group justify="space-between">
            <Text size="sm" c="dimmed">Products</Text>
            <Text size="sm" fw={600}>{preview.product_name}</Text>
          </Group>
          <Group justify="space-between">
            <Text size="sm" c="dimmed">Due date</Text>
            <Text size="sm" fw={600}>{dayjs(preview.due_date).format('D MMM YYYY')}</Text>
          </Group>
          <Divider />
          {preview.line_items.map((item, i) => (
            <Group key={i} justify="space-between" wrap="nowrap">
              <Text size="sm">{item.description}</Text>
              <Text size="sm">{formatCurrency(item.total)}</Text>
            </Group>
          ))}
          <Divider />
          <Group justify="space-between">
            <Text size="sm" c="dimmed">Subtotal</Text>
            <Text size="sm">{formatCurrency(preview.subtotal)}</Text>
          </Group>
          {preview.discount_amount > 0 && (
            <Group justify="space-between">
              <Text size="sm" c="dimmed">Discount</Text>
              <Text size="sm" c="red">−{formatCurrency(preview.discount_amount)}</Text>
            </Group>
          )}
          {preview.tax_amount > 0 && (
            <Group justify="space-between">
              <Text size="sm" c="dimmed">Tax</Text>
              <Text size="sm">{formatCurrency(preview.tax_amount)}</Text>
            </Group>
          )}
          <Group justify="space-between">
            <Text fw={700}>Total</Text>
            <Text fw={800} size="lg">{formatCurrency(preview.total)}</Text>
          </Group>
          <Alert color="orange" variant="light" mt="xs">
            Check the price above is correct before generating — this creates a real invoice and sends it to the client.
          </Alert>
          <Group justify="flex-end">
            <Button variant="default" onClick={onClose}>Cancel</Button>
            <Button color="teal" loading={mutation.isPending} onClick={() => mutation.mutate()}>
              Confirm & Generate Invoice
            </Button>
          </Group>
        </Stack>
      ) : null}
    </Modal>
  );
}

export default function HostingAccounts() {
  const qc = useQueryClient();
  const { can } = usePermissions();
  const navigate = useNavigate();
  const [statusFilter, setStatusFilter] = useState<string>('');
  const [domainTrackedFilter, setDomainTrackedFilter] = useState<string>('');
  const [search, setSearch] = useState('');
  const [linodeFlaggedOnly, setLinodeFlaggedOnly] = useState(false);
  const [removedOnServerOnly, setRemovedOnServerOnly] = useState(false);
  const [page, setPage] = useState(1);
  const [logsFor, setLogsFor] = useState<HostingAccount | null>(null);
  const [pkgFor, setPkgFor] = useState<HostingAccount | null>(null);
  const [pkgName, setPkgName] = useState('');
  const [terminateFor, setTerminateFor] = useState<HostingAccount | null>(null);
  const [cancelDeadFor, setCancelDeadFor] = useState<HostingAccount | null>(null);
  const [verifyingDomainId, setVerifyingDomainId] = useState<string | null>(null);
  const [invoiceGenFor, setInvoiceGenFor] = useState<HostingAccount | null>(null);

  const params: Record<string, string> = { page: String(page) };
  if (statusFilter) params.status = statusFilter;
  if (search) params.search = search;
  if (linodeFlaggedOnly) params.linode_flagged = '1';
  if (removedOnServerOnly) params.removed_on_server = '1';
  if (domainTrackedFilter) params.domain_tracked = domainTrackedFilter;

  const { data, isLoading } = useQuery({
    queryKey: ['hosting-accounts', params],
    queryFn: () => getHostingAccounts(params),
  });
  const accounts: HostingAccount[] = data?.data?.data?.data ?? [];
  const lastPage: number = data?.data?.data?.last_page ?? 1;

  const { data: heldData } = useQuery({
    queryKey: ['hosting-accounts-held'],
    queryFn: getHeldHostingSubscriptions,
  });
  const held = heldData?.data?.data ?? [];

  const { data: statsData } = useQuery({
    queryKey: ['hosting-accounts-stats'],
    queryFn: getHostingAccountStats,
  });
  const stats = statsData?.data?.data;

  const invalidate = () => {
    qc.invalidateQueries({ queryKey: ['hosting-accounts'] });
    qc.invalidateQueries({ queryKey: ['hosting-accounts-held'] });
  };

  const verifyDomain = async (domainId: string) => {
    setVerifyingDomainId(domainId);
    try {
      const res = await toggleDomainVerified(domainId);
      notifications.show({ message: res?.data?.message ?? 'Updated.', color: 'teal' });
      invalidate();
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Could not update verified status.', color: 'red' });
    } finally {
      setVerifyingDomainId(null);
    }
  };

  const actionMutation = useMutation({
    mutationFn: ({ fn, id }: { fn: (id: string) => Promise<any>; id: string }) => fn(id),
    onSuccess: (res: any) => {
      invalidate();
      notifications.show({ message: res?.data?.message ?? 'Action started.', color: 'green' });
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Action failed.', color: 'red',
    }),
  });

  const pkgMutation = useMutation({
    mutationFn: ({ id, pkg }: { id: string; pkg: string }) => changeHostingPackage(id, pkg),
    onSuccess: () => {
      invalidate();
      notifications.show({ message: 'Package change started.', color: 'green' });
      setPkgFor(null);
      setPkgName('');
    },
    onError: () => notifications.show({ message: 'Package change failed.', color: 'red' }),
  });

  const openCpanel = async (account: HostingAccount) => {
    // Open synchronously on the click so the tab carries user-activation —
    // opening it only after the SSO request resolves gets silently popup-blocked
    // in some browsers. Navigate this held reference once the URL is known.
    const win = window.open('', '_blank');
    try {
      const res = await getHostingSso(account.id);
      if (win) win.location.href = res.data.url;
      else window.open(res.data.url, '_blank', 'noopener');
    } catch (e: any) {
      win?.close();
      notifications.show({
        title: 'cPanel login failed',
        message: e?.response?.data?.message ?? 'Could not create the session.',
        color: 'red',
      });
    }
  };

  return (
    <Stack>
      <Group justify="space-between">
        <Group gap="xs">
          <IconWorld size={22} />
          <Title order={2}>Hosting Accounts</Title>
        </Group>
      </Group>

      {stats && (
        <SimpleGrid cols={{ base: 2, sm: 5 }}>
          <HostingStatCard icon={<IconHourglass size={20} />} color="yellow" label="Pending" value={stats.pending}
            active={statusFilter === 'pending'} onClick={() => { setStatusFilter((s) => (s === 'pending' ? '' : 'pending')); setPage(1); }} />
          <HostingStatCard icon={<IconCircleCheck size={20} />} color={stats.active_real === stats.active ? 'teal' : 'red'}
            label={`Active (${stats.active_real} confirmed on WHM)`} value={`${stats.active_real} / ${stats.active}`}
            active={statusFilter === 'active'} onClick={() => { setStatusFilter((s) => (s === 'active' ? '' : 'active')); setPage(1); }} />
          <HostingStatCard icon={<IconPlayerPause size={20} />} color="orange" label="Suspended" value={stats.suspended}
            active={statusFilter === 'suspended'} onClick={() => { setStatusFilter((s) => (s === 'suspended' ? '' : 'suspended')); setPage(1); }} />
          <HostingStatCard icon={<IconX size={20} />} color="red" label="Failed" value={stats.failed}
            active={statusFilter === 'failed'} onClick={() => { setStatusFilter((s) => (s === 'failed' ? '' : 'failed')); setPage(1); }} />
          <HostingStatCard icon={<IconBan size={20} />} color="gray" label="Terminated" value={stats.terminated}
            active={statusFilter === 'terminated'} onClick={() => { setStatusFilter((s) => (s === 'terminated' ? '' : 'terminated')); setPage(1); }} />
        </SimpleGrid>
      )}

      {held.length > 0 && (
        <Alert color="yellow" icon={<IconWallet size={18} />} title="Held — waiting on wallet balance">
          <Stack gap="xs">
            <Text size="sm">
              Already invoiced and debited from the wallet, but not yet created on the server — the
              wallet balance was too low at the time. Top up, then retry.
            </Text>
            {held.map((h) => (
              <Group key={h.id} justify="space-between" wrap="nowrap">
                <div>
                  <Text size="sm" fw={600}>{h.domain}{h.client_name ? ` — ${h.client_name}` : ''}</Text>
                  <Text size="xs" c="dimmed">
                    {h.product_name ?? 'Hosting'} · needs {h.amount_needed != null ? formatCurrency(h.amount_needed) : 'more balance'}
                  </Text>
                </div>
                <Button size="compact-xs" variant="light" color="yellow" leftSection={<IconRefresh size={13} />}
                  loading={actionMutation.isPending}
                  onClick={() => actionMutation.mutate({ fn: retryHeldHostingSubscription, id: h.id })}>
                  Retry
                </Button>
              </Group>
            ))}
          </Stack>
        </Alert>
      )}

      <Group gap="xs">
        <TextInput
          size="xs" placeholder="Search domain or username…" leftSection={<IconSearch size={13} />}
          value={search} onChange={(e) => { setSearch(e.currentTarget.value); setPage(1); }}
          w={240}
        />
        <Select
          size="xs" placeholder="All statuses" clearable w={150}
          value={statusFilter} onChange={(v) => { setStatusFilter(v ?? ''); setPage(1); }}
          data={[
            { value: 'pending', label: 'Pending' },
            { value: 'active', label: 'Active' },
            { value: 'suspended', label: 'Suspended' },
            { value: 'failed', label: 'Failed' },
            { value: 'terminated', label: 'Terminated' },
          ]}
        />
        <Button
          size="xs" variant={linodeFlaggedOnly ? 'filled' : 'light'} color="orange"
          leftSection={<IconAlertTriangle size={14} />}
          onClick={() => { setLinodeFlaggedOnly((v) => !v); setPage(1); }}
        >
          Moved to Linode
        </Button>
        <Button
          size="xs" variant={removedOnServerOnly ? 'filled' : 'light'} color="red"
          leftSection={<IconAlertTriangle size={14} />}
          onClick={() => { setRemovedOnServerOnly((v) => !v); setPage(1); }}
        >
          Removed on server
        </Button>
        <Select
          size="xs" placeholder="Domain: All" clearable w={190}
          value={domainTrackedFilter || null} onChange={(v) => { setDomainTrackedFilter(v ?? ''); setPage(1); }}
          data={[
            { value: 'with', label: 'Has one of our domains' },
            { value: 'without', label: "Domain isn't ours (hosting only)" },
          ]}
        />
      </Group>

      {isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : accounts.length === 0 ? (
        <Center py="xl">
          <Text c="dimmed">
            {linodeFlaggedOnly ? 'No hosting accounts flagged as moved to Linode.' : 'No hosting accounts found.'}
          </Text>
        </Center>
      ) : (
        <Paper withBorder radius="md">
          <Table.ScrollContainer minWidth={800}>
            <Table highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Domain</Table.Th>
                  <Table.Th>Client</Table.Th>
                  <Table.Th>Username</Table.Th>
                  <Table.Th>Server</Table.Th>
                  <Table.Th>Package</Table.Th>
                  <Table.Th>Disk</Table.Th>
                  <Table.Th>Hosting Expires</Table.Th>
                  <Table.Th>Domain Expires</Table.Th>
                  <Table.Th>Invoice</Table.Th>
                  <Table.Th>Status</Table.Th>
                  <Table.Th></Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {accounts.map((a) => {
                  const manageUrl = a.subscription?.client?.id && a.subscription?.id
                    ? `/hosting/services?client=${a.subscription.client.id}&service=${a.subscription.id}`
                    : null;
                  return (
                  <Table.Tr key={a.id}>
                    <Table.Td fw={500}>
                      <Group gap={6} wrap="nowrap">
                        {manageUrl
                          ? <Anchor size="sm" fw={600} onClick={() => navigate(manageUrl)}>{a.domain}</Anchor>
                          : a.domain}
                        {a.linode_points_to.length > 0 && (
                          <Tooltip label={`DNS no longer points to this cPanel's server — it resolves to ${a.linode_points_to.join(', ')} instead. This account is likely unused.`}>
                            <IconAlertTriangle size={14} color="var(--mantine-color-orange-6)" />
                          </Tooltip>
                        )}
                        {a.domain_id && (
                          a.domain_verified_at ? (
                            <Tooltip label={`Verified ${dayjs(a.domain_verified_at).format('D MMM YYYY')}${can('domains.verify') ? ' — click to un-mark' : ''}`}>
                              <IconRosetteDiscountCheckFilled
                                size={16} color="var(--mantine-color-blue-6)"
                                style={{ cursor: can('domains.verify') ? 'pointer' : 'default', flexShrink: 0 }}
                                onClick={() => can('domains.verify') && a.domain_id && verifyDomain(a.domain_id)}
                              />
                            </Tooltip>
                          ) : can('domains.verify') ? (
                            <Tooltip label="Mark this domain + its hosting as reviewed and confirmed correct">
                              <ActionIcon size="xs" variant="subtle" color="gray" loading={verifyingDomainId === a.domain_id} onClick={() => a.domain_id && verifyDomain(a.domain_id)}>
                                <IconRosetteDiscountCheck size={14} />
                              </ActionIcon>
                            </Tooltip>
                          ) : null
                        )}
                      </Group>
                    </Table.Td>
                    <Table.Td>
                      <Text size="sm">{a.subscription?.client?.name ?? '—'}</Text>
                    </Table.Td>
                    <Table.Td><Code>{a.cpanel_username}</Code></Table.Td>
                    <Table.Td><Text size="sm" c="dimmed">{a.server?.name ?? '—'}</Text></Table.Td>
                    <Table.Td><Text size="sm">{a.meta?.plan ?? a.package ?? '—'}</Text></Table.Td>
                    <Table.Td>
                      <Text size="xs" c="dimmed">
                        {a.meta?.disk_used ? `${a.meta.disk_used} / ${a.meta.disk_limit ?? '∞'}` : '—'}
                      </Text>
                    </Table.Td>
                    <Table.Td><ExpiryText date={a.subscription?.expire_date} /></Table.Td>
                    <Table.Td>
                      {a.domain_expires_at ? <ExpiryText date={a.domain_expires_at} /> : (
                        <Tooltip label="No matching row in our own Domains list — this client's domain isn't registered/tracked with us">
                          <Badge size="xs" variant="light" color="gray">Not ours</Badge>
                        </Tooltip>
                      )}
                    </Table.Td>
                    <Table.Td>
                      <InvoiceBadge account={a} canGenerate={can('documents.create')} onGenerate={() => setInvoiceGenFor(a)} />
                    </Table.Td>
                    <Table.Td>
                      <Badge size="sm" color={HOSTING_STATUS_COLORS[a.status]} variant="light">
                        {a.status}
                      </Badge>
                      {a.exists_on_server === false && (
                        a.linode_points_to.length > 0 ? (
                          <Tooltip label="No cPanel account exists here, but that's expected — this domain's real hosting is on Linode (see the warning icon next to the domain name). Nothing to fix.">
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
                      <Group gap={4} justify="flex-end" wrap="nowrap">
                        {can('hosting.sso') && a.status === 'active' && (
                          <Tooltip label="Login to cPanel">
                            <ActionIcon variant="light" color="teal" onClick={() => openCpanel(a)}>
                              <IconExternalLink size={15} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                        {can('hosting.suspend') && a.status === 'active' && (
                          <Tooltip label="Suspend">
                            <ActionIcon variant="light" color="orange"
                              onClick={() => actionMutation.mutate({ fn: suspendHosting, id: a.id })}>
                              <IconPlayerPause size={15} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                        {can('hosting.suspend') && a.status === 'suspended' && (
                          <Tooltip label="Unsuspend">
                            <ActionIcon variant="light" color="green"
                              onClick={() => actionMutation.mutate({ fn: unsuspendHosting, id: a.id })}>
                              <IconPlayerPlay size={15} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                        {can('hosting.change_package') && ['active', 'suspended'].includes(a.status) && (
                          <Tooltip label="Change package">
                            <ActionIcon variant="light" color="grape"
                              onClick={() => { setPkgFor(a); setPkgName(a.package ?? ''); }}>
                              <IconPackage size={15} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                        {can('hosting.create') && a.status === 'failed' && (
                          <Tooltip label="Retry — create the cPanel account again">
                            <ActionIcon variant="light" color="blue"
                              loading={actionMutation.isPending && actionMutation.variables?.id === a.id}
                              onClick={() => actionMutation.mutate({ fn: retryHosting, id: a.id })}>
                              <IconRefresh size={15} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                        {can('hosting.read') && (
                          <Tooltip label="Provisioning log">
                            <ActionIcon variant="light" onClick={() => setLogsFor(a)}>
                              <IconHistory size={15} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                        {can('hosting.terminate') && a.status !== 'terminated' && (
                          <Tooltip label="Terminate (deletes the account!)">
                            <ActionIcon variant="light" color="red" onClick={() => setTerminateFor(a)}>
                              <IconTrash size={15} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                        {can('hosting.terminate') && a.status !== 'terminated' && a.exists_on_server === false && a.linode_points_to.length === 0 && (
                          <Tooltip label="Already gone from the real cPanel server — cancel this stale MoBilling record (no server call, nothing to delete there)">
                            <ActionIcon variant="light" color="gray" onClick={() => setCancelDeadFor(a)}>
                              <IconEraser size={15} />
                            </ActionIcon>
                          </Tooltip>
                        )}
                      </Group>
                    </Table.Td>
                  </Table.Tr>
                  );
                })}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Paper>
      )}

      {lastPage > 1 && (
        <Group justify="center">
          <Pagination value={page} onChange={setPage} total={lastPage} size="sm" />
        </Group>
      )}

      {/* Provisioning logs */}
      <Drawer opened={!!logsFor} onClose={() => setLogsFor(null)}
        title={`Provisioning log — ${logsFor?.domain ?? ''}`} position="right" size="md">
        {logsFor && <LogsList accountId={logsFor.id} />}
      </Drawer>

      {/* Change package */}
      <Modal opened={!!pkgFor} onClose={() => setPkgFor(null)} title={`Change package — ${pkgFor?.domain}`} centered>
        <ChangePackageForm account={pkgFor} value={pkgName} onChange={setPkgName}
          onCancel={() => setPkgFor(null)} loading={pkgMutation.isPending}
          onSubmit={() => pkgFor && pkgName.trim() && pkgMutation.mutate({ id: pkgFor.id, pkg: pkgName.trim() })} />
      </Modal>

      {/* Terminate confirmation */}
      <Modal opened={!!terminateFor} onClose={() => setTerminateFor(null)} title="Terminate hosting account" centered>
        <Stack>
          <Text size="sm">
            This <Text span fw={700} c="red">permanently deletes</Text> the cPanel account{' '}
            <Text span fw={600}>{terminateFor?.domain}</Text> and all its files, emails, and databases
            from the server. This cannot be undone.
          </Text>
          <Group justify="flex-end">
            <Button variant="default" onClick={() => setTerminateFor(null)}>Cancel</Button>
            <Button color="red"
              onClick={() => {
                if (terminateFor) actionMutation.mutate({ fn: terminateHosting, id: terminateFor.id });
                setTerminateFor(null);
              }}>
              Terminate Account
            </Button>
          </Group>
        </Stack>
      </Modal>

      {/* Cancel dead record confirmation */}
      <Modal opened={!!cancelDeadFor} onClose={() => setCancelDeadFor(null)} title="Cancel stale hosting record" centered>
        <Stack>
          <Text size="sm">
            <Text span fw={600}>{cancelDeadFor?.domain}</Text> was already confirmed gone from the real
            cPanel server (deleted directly in WHM). This only closes out MoBilling's own record — it
            makes no call to the server, since there's nothing left there to delete.
          </Text>
          <Group justify="flex-end">
            <Button variant="default" onClick={() => setCancelDeadFor(null)}>Cancel</Button>
            <Button color="red"
              onClick={() => {
                if (cancelDeadFor) actionMutation.mutate({ fn: cancelDeadHostingRecord, id: cancelDeadFor.id });
                setCancelDeadFor(null);
              }}>
              Cancel This Record
            </Button>
          </Group>
        </Stack>
      </Modal>

      <GenerateInvoiceModal
        account={invoiceGenFor} onClose={() => setInvoiceGenFor(null)}
        onGenerated={invalidate}
      />
    </Stack>
  );
}

function ChangePackageForm({ account, value, onChange, onCancel, onSubmit, loading }: {
  account: HostingAccount | null;
  value: string; onChange: (v: string) => void;
  onCancel: () => void; onSubmit: () => void; loading: boolean;
}) {
  const { data, isLoading, isError } = useQuery({
    queryKey: ['server-packages', account?.server?.id],
    queryFn: () => getServerPackages(account!.server!.id),
    enabled: !!account?.server?.id,
  });
  const packages: string[] = data?.data?.data ?? [];
  // include the current package even if the list can't be fetched
  const options = Array.from(new Set([...(value ? [value] : []), ...packages]))
    .map((p) => ({ value: p, label: p }));

  return (
    <Stack>
      {isError ? (
        <>
          <Alert color="orange" variant="light" p="xs">
            Could not load packages from the server — type the exact WHM package name.
          </Alert>
          <TextInput label="WHM package name" value={value} required
            onChange={(e) => onChange(e.currentTarget.value)} />
        </>
      ) : (
        <Select
          label="WHM package name"
          placeholder={isLoading ? 'Loading packages…' : 'Select a package'}
          data={options}
          value={value || null}
          onChange={(v) => onChange(v ?? '')}
          searchable
          rightSection={isLoading ? <Loader size="xs" /> : undefined}
          required
        />
      )}
      <Group justify="flex-end">
        <Button variant="default" onClick={onCancel}>Cancel</Button>
        <Button color="grape" disabled={!value.trim()} loading={loading} onClick={onSubmit}>
          Change Package
        </Button>
      </Group>
    </Stack>
  );
}

function LogsList({ accountId }: { accountId: string }) {
  const { data, isLoading } = useQuery({
    queryKey: ['hosting-logs', accountId],
    queryFn: () => getHostingLogs(accountId),
  });
  const logs: ProvisioningLog[] = data?.data?.data ?? [];

  if (isLoading) return <Center py="md"><Loader size="sm" /></Center>;
  if (!logs.length) return <Text c="dimmed" size="sm">No log entries yet.</Text>;

  return (
    <Stack gap="xs">
      {logs.map((l) => (
        <Paper key={l.id} withBorder p="xs" radius="sm">
          <Group justify="space-between" wrap="nowrap">
            <Group gap="xs">
              <Badge size="xs" color={l.status === 'success' ? 'green' : 'red'} variant="light">
                {l.status}
              </Badge>
              <Code>{l.action}</Code>
            </Group>
            <Text size="xs" c="dimmed">{dayjs(l.created_at).format('D MMM YYYY HH:mm')}</Text>
          </Group>
          {l.error && <Text size="xs" c="red" mt={4}>{l.error}</Text>}
        </Paper>
      ))}
    </Stack>
  );
}

function HostingStatCard({ icon, color, label, value, active, onClick }: {
  icon: React.ReactNode; color: string; label: string; value: number | string;
  active?: boolean; onClick?: () => void;
}) {
  return (
    <Paper withBorder radius="md" p="sm"
      style={{
        cursor: onClick ? 'pointer' : undefined,
        borderColor: active ? `var(--mantine-color-${color}-6)` : undefined,
      }}
      onClick={onClick}>
      <Group gap="sm" wrap="nowrap">
        <ThemeIcon variant={active ? 'filled' : 'light'} color={color} size={38} radius="md">{icon}</ThemeIcon>
        <div style={{ minWidth: 0 }}>
          <Text size="lg" fw={700} lh={1.2} truncate>{value}</Text>
          <Text size="xs" c="dimmed" truncate>{label}</Text>
        </div>
      </Group>
    </Paper>
  );
}
