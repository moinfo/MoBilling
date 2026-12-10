import { useState } from 'react';
import {
  Stack, Paper, Title, Text, Group, LoadingOverlay, Grid, Button, NavLink,
  Badge, Divider, Modal, PasswordInput, Textarea, Radio, RingProgress,
  SimpleGrid, UnstyledButton, Anchor, Alert, Table, NumberInput, Switch,
  TextInput, ActionIcon, Pagination,
} from '@mantine/core';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { notifications } from '@mantine/notifications';
import { modals } from '@mantine/modals';
import { useNavigate, useParams } from 'react-router-dom';
import {
  IconStar, IconTool, IconLogin, IconMail, IconKey, IconBan, IconWorldWww,
  IconExternalLink, IconRefresh, IconArrowLeft, IconFolders, IconDatabase,
  IconClock, IconChartBar, IconArrowForward, IconServer, IconArchive,
  IconArrowUp, IconListDetails, IconPlus, IconLock, IconLockOpen,
} from '@tabler/icons-react';
import {
  getPortalHostingDetail, portalHostingSso, refreshPortalHostingUsage,
  changePortalHostingPassword, requestPortalHostingCancellation,
  getPortalUpgradeOptions, requestPortalUpgrade, UpgradePlanRow, UpgradeResult,
  getPortalHostingSubdomains, getPortalHostingEmailAccounts, getPortalHostingMysqlDatabases,
  getPortalHostingBackupSettings, updatePortalHostingBackupSettings, getPortalHostingBackups,
  getPortalHostingPhpVersions, updatePortalHostingPhpVersion, PortalPhpVhost,
  addPortalHostingEmailAccount, updatePortalHostingEmailPassword,
  togglePortalHostingEmailSuspension, portalEmailWebmailSso, PortalEmailAccount,
} from '../../api/portal';
import { Tooltip, Select } from '@mantine/core';
import { useAuth } from '../../context/AuthContext';
import { phpVersionLabel } from '../PhpVersions';

const fmt = (n: number) => n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
const fmtBytes = (bytes: number) => {
  if (bytes <= 0) return '0 MB';
  const gb = bytes / 1_073_741_824;
  return gb >= 1 ? `${gb.toFixed(2)} GB` : `${(bytes / 1_048_576).toFixed(0)} MB`;
};

const cycleLabel: Record<string, string> = {
  once: 'One-time', monthly: 'Monthly', quarterly: 'Quarterly',
  half_yearly: 'Semi-Annually', yearly: 'Annually',
};

const statusColor: Record<string, string> = {
  active: 'green', suspended: 'orange', pending: 'blue', failed: 'red', terminated: 'gray',
};

const SHORTCUTS: { key: string; label: string; icon: React.ReactNode }[] = [
  { key: 'email',      label: 'Email Accounts',    icon: <IconMail size={26} /> },
  { key: 'forwarders', label: 'Forwarders',        icon: <IconArrowForward size={26} /> },
  { key: 'files',      label: 'File Manager',      icon: <IconFolders size={26} /> },
  { key: 'backup',     label: 'Backup',            icon: <IconArchive size={26} /> },
  { key: 'domains',    label: 'Domains',           icon: <IconWorldWww size={26} /> },
  { key: 'cron',       label: 'Cron Jobs',         icon: <IconClock size={26} /> },
  { key: 'mysql',      label: 'MySQL® Databases',  icon: <IconDatabase size={26} /> },
  { key: 'phpmyadmin', label: 'phpMyAdmin',        icon: <IconServer size={26} /> },
  { key: 'stats',      label: 'Awstats',           icon: <IconChartBar size={26} /> },
];

export default function PortalServiceDetails() {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const { user } = useAuth();
  const qc = useQueryClient();
  const isPortalAdmin = (user as any)?.role === 'admin';

  const [pwOpen, setPwOpen] = useState(false);
  const [upgradeOpen, setUpgradeOpen] = useState(false);
  const [cancelOpen, setCancelOpen] = useState(false);
  const [ssoBusy, setSsoBusy] = useState<string | null>(null);

  const { data, isLoading } = useQuery({
    queryKey: ['portal-hosting-detail', id],
    queryFn: () => getPortalHostingDetail(id!),
    enabled: !!id,
  });
  const d = data?.data?.data;

  const { data: subdomainsData, isLoading: subdomainsLoading } = useQuery({
    queryKey: ['portal-hosting-subdomains', id],
    queryFn: () => getPortalHostingSubdomains(id!),
    enabled: !!id && d?.status === 'active',
  });
  const subdomains = subdomainsData?.data?.data ?? [];

  const { data: emailsData, isLoading: emailsLoading } = useQuery({
    queryKey: ['portal-hosting-emails', id],
    queryFn: () => getPortalHostingEmailAccounts(id!),
    enabled: !!id && d?.status === 'active',
  });
  const emails = emailsData?.data?.data ?? [];

  const { data: dbsData, isLoading: dbsLoading } = useQuery({
    queryKey: ['portal-hosting-dbs', id],
    queryFn: () => getPortalHostingMysqlDatabases(id!),
    enabled: !!id && d?.status === 'active',
  });
  const databases = dbsData?.data?.data ?? [];

  const { data: phpData, isLoading: phpLoading } = useQuery({
    queryKey: ['portal-hosting-php', id],
    queryFn: () => getPortalHostingPhpVersions(id!),
    enabled: !!id && d?.status === 'active',
  });
  const phpVhosts = phpData?.data?.data ?? [];
  const phpInstalled = phpData?.data?.installed ?? [];

  const { data: backupData, isLoading: backupLoading } = useQuery({
    queryKey: ['portal-hosting-backup-settings', id],
    queryFn: () => getPortalHostingBackupSettings(id!),
    enabled: !!id && d?.status === 'active',
  });
  const backup = backupData?.data?.data;

  const { data: backupFilesData, isLoading: backupFilesLoading } = useQuery({
    queryKey: ['portal-hosting-backup-files', id],
    queryFn: () => getPortalHostingBackups(id!),
    enabled: !!id && d?.status === 'active' && !!backup?.has_backup,
  });
  const backupFiles = backupFilesData?.data?.data ?? [];

  const refreshMutation = useMutation({
    mutationFn: () => refreshPortalHostingUsage(id!),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['portal-hosting-detail', id] });
      notifications.show({ message: 'Usage refreshed from the server.', color: 'green' });
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Refresh failed.', color: 'red',
    }),
  });

  const invalidateEmails = () => qc.invalidateQueries({ queryKey: ['portal-hosting-emails', id] });

  const [addEmailOpen, setAddEmailOpen] = useState(false);
  const [emailPwFor, setEmailPwFor] = useState<PortalEmailAccount | null>(null);

  const suspendEmailMutation = useMutation({
    mutationFn: (vars: { email: string; suspend: boolean }) => togglePortalHostingEmailSuspension(id!, vars),
    onSuccess: (res) => { notifications.show({ message: res.data.message, color: 'green' }); invalidateEmails(); },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Action failed.', color: 'red' }),
  });

  const [emailSsoBusy, setEmailSsoBusy] = useState<string | null>(null);
  const [emailSearch, setEmailSearch] = useState('');
  const [emailPage, setEmailPage] = useState(1);
  const EMAIL_PAGE_SIZE = 10;

  const openEmailWebmail = async (email: string) => {
    setEmailSsoBusy(email);
    // Open the tab synchronously, in direct response to the click, so it carries
    // the browser's user-activation flag — opening it only after the SSO request
    // resolves (below) made browsers (Safari especially, Chrome sometimes) treat
    // it as an unsolicited popup and silently block it. Navigate this held
    // reference once the real URL is known instead of opening a fresh tab then.
    const win = window.open('', '_blank');
    try {
      const res = await portalEmailWebmailSso(id!, email);
      if (win) win.location.href = res.data.url;
      else window.open(res.data.url, '_blank', 'noopener');
    } catch (e: any) {
      win?.close();
      notifications.show({ message: e?.response?.data?.message ?? 'Could not open webmail.', color: 'red' });
    } finally {
      setEmailSsoBusy(null);
    }
  };

  const openSso = async (opts: { service?: 'cpanel' | 'webmail'; goto?: string }, busyKey: string) => {
    setSsoBusy(busyKey);
    // Same reasoning as openEmailWebmail() above: hold a window opened
    // synchronously on the click, navigate it once the SSO URL comes back.
    const win = window.open('', '_blank');
    try {
      const res = await portalHostingSso(id!, opts);
      if (win) win.location.href = res.data.url;
      else window.open(res.data.url, '_blank', 'noopener');
    } catch (e: any) {
      win?.close();
      notifications.show({ message: e?.response?.data?.message ?? 'Could not open the panel.', color: 'red' });
    } finally {
      setSsoBusy(null);
    }
  };

  if (isLoading || !d) {
    return <Stack pos="relative" mih={300}><LoadingOverlay visible /></Stack>;
  }

  const diskUsed  = parseFloat(String(d.disk_used ?? '').replace(/[^\d.]/g, '')) || 0;
  const diskLimit = parseFloat(String(d.disk_limit ?? '').replace(/[^\d.]/g, '')) || 0;
  const diskPct   = diskLimit > 0 ? Math.min(100, (diskUsed / diskLimit) * 100) : 0;

  const bwUsed  = d.bw_used_bytes ?? 0;
  const bwLimit = d.bw_limit_bytes ?? 0;
  const bwPct   = bwLimit > 0 ? Math.min(100, (bwUsed / bwLimit) * 100) : 0;

  const bwSuspended = d.status === 'suspended' && d.suspension_reason === 'bandwidth';
  const canUpgrade = d.status === 'active' || bwSuspended;
  const upgradeHint = d.status === 'suspended' && !bwSuspended
    ? (d.suspension_reason === 'billing'
      ? 'This account is suspended: please pay your unpaid invoices first.'
      : 'This account is suspended: please contact support.')
    : undefined;

  return (
    <Stack gap="lg">
      <Group gap="xs">
        <Button variant="subtle" size="xs" leftSection={<IconArrowLeft size={14} />}
          onClick={() => navigate('/portal/hosting')}>
          My Hosting
        </Button>
        <Title order={3}>Service Details</Title>
        <Badge color={statusColor[d.status] ?? 'gray'} variant="light">{d.status}</Badge>
      </Group>

      {d.pay_later_upgrade && (
        <Alert color="orange" variant="light" title="Upgrade pending payment">
          <Group justify="space-between" align="center">
            <Text size="sm">
              Your upgrade is active. Invoice {d.pay_later_upgrade.document_number} of TZS {fmt(d.pay_later_upgrade.total)} is due by {d.pay_later_upgrade.due_date}.
            </Text>
            <Button size="xs" variant="light" onClick={() => navigate(`/portal/invoices/${d.pay_later_upgrade!.document_id}`)}>View invoice</Button>
          </Group>
        </Alert>
      )}

      {bwSuspended && (
        <Alert color="blue" variant="light" title="Bandwidth limit reached">
          <Group justify="space-between" align="center">
            <Text size="sm">
              This account is suspended because it reached its bandwidth limit ({fmtBytes(bwUsed)} of {fmtBytes(bwLimit)} used).
              Upgrade your package to restore it.
            </Text>
            {isPortalAdmin && <Button size="xs" onClick={() => setUpgradeOpen(true)}>Upgrade now</Button>}
          </Group>
        </Alert>
      )}

      <Grid gutter="lg">
        {/* ── Sidebar ── */}
        <Grid.Col span={{ base: 12, md: 3 }}>
          <Stack gap="lg">
            <Paper withBorder radius="md" p="xs">
              <Group gap="xs" px="sm" pt="sm" pb="xs"><IconStar size={16} /><Text fw={700}>Overview</Text></Group>
              <NavLink label="Information" active variant="filled" style={{ borderRadius: 8 }} />
            </Paper>

            {isPortalAdmin && (
              <Paper withBorder radius="md" p="xs">
                <Group gap="xs" px="sm" pt="sm" pb="xs"><IconTool size={16} /><Text fw={700}>Actions</Text></Group>
                <NavLink label="Log in to cPanel" leftSection={<IconLogin size={16} />}
                  disabled={d.status !== 'active' || ssoBusy === 'cpanel'}
                  onClick={() => openSso({ service: 'cpanel' }, 'cpanel')} />
                <NavLink label="Log in to Webmail" leftSection={<IconMail size={16} />}
                  disabled={d.status !== 'active' || ssoBusy === 'webmail'}
                  onClick={() => openSso({ service: 'webmail' }, 'webmail')} />
                <NavLink label="Change Password" leftSection={<IconKey size={16} />}
                  disabled={d.status !== 'active'}
                  onClick={() => setPwOpen(true)} />
                <Tooltip label={upgradeHint} disabled={!upgradeHint} position="right">
                  <div>
                    <NavLink label="Upgrade/Downgrade" leftSection={<IconArrowUp size={16} />}
                      disabled={!canUpgrade}
                      onClick={() => setUpgradeOpen(true)} />
                  </div>
                </Tooltip>
                <Tooltip label="No configurable options are available for this product" position="right">
                  <div>
                    <NavLink label="Upgrade/Downgrade Options" leftSection={<IconListDetails size={16} />} disabled />
                  </div>
                </Tooltip>
                <NavLink label="Request Cancellation" leftSection={<IconBan size={16} />} c="red"
                  onClick={() => setCancelOpen(true)} />
              </Paper>
            )}
          </Stack>
        </Grid.Col>

        {/* ── Main ── */}
        <Grid.Col span={{ base: 12, md: 5 }}>
          <Paper withBorder radius="md" p="lg">
            <Stack align="center" gap={4}>
              <Text fs="italic" c="dimmed">{d.product_group ?? 'Hosting'}</Text>
              <Title order={2} ta="center">{d.product_name ?? d.package ?? 'Hosting Service'}</Title>
              <Anchor href={`https://${d.domain}`} target="_blank" c="blue" fw={600}>
                www.{d.domain}
              </Anchor>
              <Group mt="sm">
                <Button variant="default" leftSection={<IconExternalLink size={14} />}
                  onClick={() => window.open(`https://${d.domain}`, '_blank', 'noopener')}>
                  Visit Website
                </Button>
                <Button color="green" leftSection={<IconWorldWww size={14} />}
                  onClick={() => navigate('/portal/domains')}>
                  Manage Domain
                </Button>
              </Group>
            </Stack>

            <Divider my="md" />

            <Stack gap={6}>
              <InfoRow label="Registration Date" value={d.registered_at ?? '—'} />
              <InfoRow label="Recurring Amount" value={`Tsh.${fmt(d.price)}`} />
              <InfoRow label="Billing Cycle" value={cycleLabel[d.billing_cycle ?? ''] ?? d.billing_cycle ?? '—'} />
              <InfoRow label="Next Due Date" value={d.next_due ?? '—'} />
              <InfoRow label="Username" value={d.cpanel_username} />
              <InfoRow label="Package" value={d.package ?? '—'} />
              <Group justify="space-between">
                <Text size="sm" c="dimmed">Status</Text>
                <Badge color={statusColor[d.status] ?? 'gray'} variant="filled" radius="xl" size="sm">
                  {d.status}
                </Badge>
              </Group>
            </Stack>
          </Paper>
        </Grid.Col>

        <Grid.Col span={{ base: 12, md: 4 }}>
          <Paper withBorder radius="md" p="lg">
            <Text fw={700} mb="md">Usage Statistics</Text>
            <Group justify="space-around" wrap="wrap">
              <Stack align="center" gap={4}>
                <RingProgress
                  size={130} thickness={12} roundCaps
                  sections={[{ value: diskPct, color: diskPct > 90 ? 'red' : diskPct > 70 ? 'orange' : 'blue' }]}
                  label={
                    <Text ta="center" fw={700} size="sm">
                      {diskLimit > 0 ? `${Math.round(diskPct)}%` : '—'}
                    </Text>
                  }
                />
                <Text fw={600} size="sm">Disk Usage</Text>
                <Text size="xs" c="dimmed">
                  {d.disk_used ?? '0M'} / {d.disk_limit ?? 'Unlimited'}
                </Text>
              </Stack>
              <Stack align="center" gap={4}>
                <RingProgress
                  size={130} thickness={12} roundCaps
                  sections={[{ value: bwPct, color: bwPct > 90 ? 'red' : bwPct > 70 ? 'orange' : 'teal' }]}
                  label={
                    <Text ta="center" fw={700} size="sm">
                      {bwLimit > 0 ? `${Math.round(bwPct)}%` : '—'}
                    </Text>
                  }
                />
                <Text fw={600} size="sm">Bandwidth</Text>
                <Text size="xs" c="dimmed">
                  {fmtBytes(bwUsed)} / {bwLimit > 0 ? fmtBytes(bwLimit) : 'Unlimited'}
                </Text>
              </Stack>
            </Group>
            <Divider my="md" />
            <Group justify="space-between">
              <Text size="xs" c="dimmed">
                Last updated: {d.last_synced_at ? new Date(d.last_synced_at).toLocaleString('en-GB') : 'never'}
              </Text>
              <Button size="xs" variant="light" leftSection={<IconRefresh size={12} />}
                loading={refreshMutation.isPending}
                onClick={() => refreshMutation.mutate()}>
                Refresh
              </Button>
            </Group>
          </Paper>
        </Grid.Col>
      </Grid>

      {/* Subdomains & addon domains */}
      {d.status === 'active' && (
        <Paper withBorder radius="md" p="lg">
          <Text fw={700} mb="md">Subdomains &amp; Addon Domains</Text>
          {subdomainsLoading ? (
            <Text size="sm" c="dimmed">Loading…</Text>
          ) : subdomains.length === 0 ? (
            <Text size="sm" c="dimmed">No subdomains or addon domains yet.</Text>
          ) : (
            <Table.ScrollContainer minWidth={400}>
              <Table verticalSpacing="xs" fz="sm">
                <Table.Thead>
                  <Table.Tr>
                    <Table.Th>Type</Table.Th>
                    <Table.Th>Domain</Table.Th>
                  </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {subdomains.map((s) => (
                    <Table.Tr key={s.domain}>
                      <Table.Td>
                        <Badge size="sm" variant="light" color={s.type === 'addon' ? 'grape' : 'blue'}>
                          {s.type === 'addon' ? 'Addon' : 'Sub'}
                        </Badge>
                      </Table.Td>
                      <Table.Td>{s.domain}</Table.Td>
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
            </Table.ScrollContainer>
          )}
        </Paper>
      )}

      {/* Email accounts */}
      {d.status === 'active' && (
        <Paper withBorder radius="md" p="lg">
          <Group justify="space-between" mb="md">
            <Text fw={700}>Email Accounts</Text>
            {isPortalAdmin && (
              <Button size="xs" leftSection={<IconPlus size={14} />} onClick={() => setAddEmailOpen(true)}>
                Add Email Account
              </Button>
            )}
          </Group>
          {emailsLoading ? (
            <Text size="sm" c="dimmed">Loading…</Text>
          ) : emails.length === 0 ? (
            <Text size="sm" c="dimmed">No email accounts yet.</Text>
          ) : (
            <>
              {emails.length > EMAIL_PAGE_SIZE && (
                <TextInput
                  placeholder="Search by email…" size="xs" mb="sm" maw={280}
                  value={emailSearch}
                  onChange={(ev) => { setEmailSearch(ev.currentTarget.value); setEmailPage(1); }}
                />
              )}
              {(() => {
                const filtered = emails.filter((e) => (e.email ?? '').toLowerCase().includes(emailSearch.trim().toLowerCase()));
                const totalPages = Math.max(1, Math.ceil(filtered.length / EMAIL_PAGE_SIZE));
                const page = Math.min(emailPage, totalPages);
                const pageEmails = filtered.slice((page - 1) * EMAIL_PAGE_SIZE, page * EMAIL_PAGE_SIZE);

                return filtered.length === 0 ? (
                  <Text size="sm" c="dimmed">No mailbox matches "{emailSearch}".</Text>
                ) : (
                  <>
                    <Table.ScrollContainer minWidth={500}>
                      <Table verticalSpacing="xs" fz="sm">
                        <Table.Thead>
                          <Table.Tr>
                            <Table.Th>Email</Table.Th>
                            <Table.Th>Size</Table.Th>
                            <Table.Th>Status</Table.Th>
                            {isPortalAdmin && <Table.Th w={130}></Table.Th>}
                          </Table.Tr>
                        </Table.Thead>
                        <Table.Tbody>
                          {pageEmails.map((e) => {
                            const suspended = e.suspended_incoming || e.suspended_login;
                            return (
                              <Table.Tr key={e.email}>
                                <Table.Td>{e.email}</Table.Td>
                                <Table.Td c="dimmed">
                                  {fmtBytes(e.used_bytes)} / {e.quota_bytes ? fmtBytes(e.quota_bytes) : 'Unlimited'}
                                </Table.Td>
                                <Table.Td>
                                  {suspended ? (
                                    <Badge size="sm" variant="light" color="orange">Suspended</Badge>
                                  ) : (
                                    <Badge size="sm" variant="light" color="teal">Active</Badge>
                                  )}
                                </Table.Td>
                                {isPortalAdmin && (
                                  <Table.Td>
                                    <Group gap={4} wrap="nowrap">
                                      <Tooltip label="Login to webmail">
                                        <ActionIcon variant="light" size="sm" color="blue"
                                          loading={emailSsoBusy === e.email}
                                          onClick={() => openEmailWebmail(e.email!)}>
                                          <IconLogin size={14} />
                                        </ActionIcon>
                                      </Tooltip>
                                      <Tooltip label="Change password">
                                        <ActionIcon variant="light" size="sm" onClick={() => setEmailPwFor(e)}>
                                          <IconKey size={14} />
                                        </ActionIcon>
                                      </Tooltip>
                                      <Tooltip label={e.suspended_login ? 'Unsuspend login' : 'Suspend login'}>
                                        <ActionIcon variant="light" size="sm" color={e.suspended_login ? 'green' : 'orange'}
                                          loading={suspendEmailMutation.isPending}
                                          onClick={() => suspendEmailMutation.mutate({ email: e.email!, suspend: !e.suspended_login })}>
                                          {e.suspended_login ? <IconLockOpen size={14} /> : <IconLock size={14} />}
                                        </ActionIcon>
                                      </Tooltip>
                                    </Group>
                                  </Table.Td>
                                )}
                              </Table.Tr>
                            );
                          })}
                        </Table.Tbody>
                      </Table>
                    </Table.ScrollContainer>
                    {totalPages > 1 && (
                      <Group justify="center" mt="sm">
                        <Pagination size="sm" total={totalPages} value={page} onChange={setEmailPage} />
                      </Group>
                    )}
                  </>
                );
              })()}
            </>
          )}
        </Paper>
      )}

      {/* MySQL databases */}
      {d.status === 'active' && (
        <Paper withBorder radius="md" p="lg">
          <Text fw={700} mb="md">MySQL® Databases</Text>
          {dbsLoading ? (
            <Text size="sm" c="dimmed">Loading…</Text>
          ) : databases.length === 0 ? (
            <Text size="sm" c="dimmed">No databases yet.</Text>
          ) : (
            <Table.ScrollContainer minWidth={500}>
              <Table verticalSpacing="xs" fz="sm">
                <Table.Thead>
                  <Table.Tr>
                    <Table.Th>Database</Table.Th>
                    <Table.Th>Users</Table.Th>
                    <Table.Th>Size</Table.Th>
                  </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {databases.map((db) => (
                    <Table.Tr key={db.database}>
                      <Table.Td>{db.database}</Table.Td>
                      <Table.Td>
                        <Group gap={4}>
                          {db.users.map((u) => <Badge key={u} size="sm" variant="light" color="grape">{u}</Badge>)}
                        </Group>
                      </Table.Td>
                      <Table.Td c="dimmed">{fmtBytes(db.disk_usage)}</Table.Td>
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
            </Table.ScrollContainer>
          )}
        </Paper>
      )}

      {/* PHP version */}
      {d.status === 'active' && (
        <PhpVersionSection
          id={d.id} vhosts={phpVhosts} installed={phpInstalled} loading={phpLoading} canEdit={isPortalAdmin}
        />
      )}

      {/* Backup settings */}
      {d.status === 'active' && backup?.has_backup && (
        <BackupSettingsSection
          id={d.id} settings={backup} loading={backupLoading} canEdit={isPortalAdmin}
          files={backupFiles} filesLoading={backupFilesLoading}
          onManage={isPortalAdmin ? () => openSso({ service: 'cpanel', goto: 'backup' }, 'backup') : undefined}
          manageBusy={ssoBusy === 'backup'}
        />
      )}

      {/* Quick shortcuts */}
      {isPortalAdmin && d.status === 'active' && (
        <Paper withBorder radius="md" p="lg">
          <Text fw={700} mb="md">Quick Shortcuts</Text>
          <SimpleGrid cols={{ base: 2, sm: 3, md: 5 }} spacing="md">
            {SHORTCUTS.filter((s) => d.shortcuts.includes(s.key)).map((s) => (
              <UnstyledButton key={s.key}
                onClick={() => openSso({ service: 'cpanel', goto: s.key }, s.key)}
                style={{ opacity: ssoBusy === s.key ? 0.5 : 1 }}>
                <Stack align="center" gap={6} p="sm"
                  style={{ border: '1px solid var(--mantine-color-default-border)', borderRadius: 10 }}>
                  <Text c="blue" style={{ display: 'flex' }}>{s.icon}</Text>
                  <Text size="xs" c="blue" fw={600} ta="center">{s.label}</Text>
                </Stack>
              </UnstyledButton>
            ))}
          </SimpleGrid>
        </Paper>
      )}

      <ChangePasswordModal id={d.id} opened={pwOpen} onClose={() => setPwOpen(false)} />
      <UpgradeModal id={d.id} bandwidthSuspended={bwSuspended} opened={upgradeOpen} onClose={() => setUpgradeOpen(false)}
        onInvoiced={(docId) => navigate(docId ? `/portal/invoices/${docId}` : '/portal/invoices')} />
      <CancellationModal id={d.id} domain={d.domain} opened={cancelOpen} onClose={() => setCancelOpen(false)} />

      <AddEmailAccountModal id={d.id} domain={d.domain} opened={addEmailOpen}
        onClose={() => setAddEmailOpen(false)} onCreated={invalidateEmails} />
      <EmailPasswordModal id={d.id} row={emailPwFor} onClose={() => setEmailPwFor(null)} />
    </Stack>
  );
}

function AddEmailAccountModal({ id, domain, opened, onClose, onCreated }: {
  id: string; domain: string; opened: boolean; onClose: () => void; onCreated: () => void;
}) {
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [quotaMb, setQuotaMb] = useState(250);

  const mutation = useMutation({
    mutationFn: () => addPortalHostingEmailAccount(id, { email: email.trim(), domain, password, quota_mb: quotaMb }),
    onSuccess: (res: any) => {
      notifications.show({ message: res?.data?.message ?? 'Email account created.', color: 'green' });
      handleClose();
      onCreated();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Failed to create the mailbox.', color: 'red',
    }),
  });

  const handleClose = () => { setEmail(''); setPassword(''); setQuotaMb(250); onClose(); };

  return (
    <Modal opened={opened} onClose={handleClose} title="Add Email Account" centered size="sm">
      <Stack gap="sm">
        <TextInput label="Username" required placeholder="info" rightSection={<Text size="xs" c="dimmed" pr="xs">@{domain}</Text>}
          rightSectionWidth={domain.length * 7 + 20}
          value={email} onChange={(e) => setEmail(e.currentTarget.value)} />
        <PasswordInput label="Password" required description="cPanel enforces its own strength check"
          value={password} onChange={(e) => setPassword(e.currentTarget.value)} />
        <NumberInput label="Quota (MB)" description="0 = unlimited" min={0} value={quotaMb} onChange={(v) => setQuotaMb(Number(v) || 0)} />
        <Group justify="flex-end">
          <Button variant="default" onClick={handleClose}>Cancel</Button>
          <Button disabled={!/^[a-zA-Z0-9._+-]+$/.test(email.trim()) || password.length < 8}
            loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Add Email Account
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function EmailPasswordModal({ id, row, onClose }: { id: string; row: PortalEmailAccount | null; onClose: () => void }) {
  const [password, setPassword] = useState('');

  const mutation = useMutation({
    mutationFn: () => updatePortalHostingEmailPassword(id, { email: row!.email!, password }),
    onSuccess: (res: any) => {
      notifications.show({ message: res?.data?.message ?? 'Password changed.', color: 'green' });
      setPassword('');
      onClose();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Password change failed.', color: 'red',
    }),
  });

  return (
    <Modal opened={!!row} onClose={onClose} title={`Change Password — ${row?.email ?? ''}`} centered size="sm">
      <Stack gap="sm">
        <PasswordInput label="New password" description="cPanel enforces its own strength check"
          value={password} onChange={(e) => setPassword(e.currentTarget.value)} />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button disabled={password.length < 8} loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Change Password
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function InfoRow({ label, value }: { label: string; value: string }) {
  return (
    <Group justify="space-between">
      <Text size="sm" c="dimmed">{label}</Text>
      <Text size="sm" fw={600}>{value}</Text>
    </Group>
  );
}

function PhpVersionSection({ id, vhosts, installed, loading, canEdit }: {
  id: string;
  vhosts: PortalPhpVhost[];
  installed: string[];
  loading: boolean;
  canEdit: boolean;
}) {
  const qc = useQueryClient();

  const versionOptions = [...installed].sort().reverse().map((v) => ({ value: v, label: phpVersionLabel(v) }));

  const mutation = useMutation({
    mutationFn: (vars: { vhost: string; version: string }) => updatePortalHostingPhpVersion(id, vars),
    onSuccess: (_res, vars) => {
      qc.invalidateQueries({ queryKey: ['portal-hosting-php', id] });
      notifications.show({ message: `${vars.vhost} is now on ${phpVersionLabel(vars.version)}.`, color: 'green' });
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Could not change the PHP version.', color: 'red',
    }),
  });

  const confirmChange = (row: PortalPhpVhost, newVersion: string) => modals.openConfirmModal({
    title: 'Change PHP version',
    children: (
      <Text size="sm">
        Change <Text span fw={600}>{row.vhost}</Text> from {phpVersionLabel(row.version ?? '')} to{' '}
        <Text span fw={600}>{phpVersionLabel(newVersion)}</Text>? If your site's code isn't compatible
        with this version, it may stop working until changed back.
      </Text>
    ),
    labels: { confirm: 'Change it', cancel: 'Cancel' },
    confirmProps: { color: 'orange' },
    onConfirm: () => mutation.mutate({ vhost: row.vhost!, version: newVersion }),
  });

  return (
    <Paper withBorder radius="md" p="lg">
      <Text fw={700} mb="xs">PHP Version</Text>
      <Text size="sm" c="dimmed" mb="md">
        The PHP version used by each of your domains and subdomains.
      </Text>
      {loading ? (
        <Text size="sm" c="dimmed">Loading…</Text>
      ) : vhosts.length === 0 ? (
        <Text size="sm" c="dimmed">No domains found.</Text>
      ) : (
        <Table.ScrollContainer minWidth={500}>
          <Table verticalSpacing="xs" fz="sm">
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Domain</Table.Th>
                <Table.Th>Version</Table.Th>
                {canEdit && <Table.Th w={200}>Change to</Table.Th>}
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {vhosts.map((v) => (
                <Table.Tr key={v.vhost}>
                  <Table.Td>
                    {v.vhost}
                    {v.main_domain && <Badge ml={6} size="xs" variant="light" color="blue">Main</Badge>}
                  </Table.Td>
                  <Table.Td c="dimmed">{v.version ? phpVersionLabel(v.version) : '—'}</Table.Td>
                  {canEdit && (
                    <Table.Td>
                      <Select
                        size="xs" data={versionOptions} value={v.version}
                        disabled={mutation.isPending}
                        onChange={(val) => val && val !== v.version && confirmChange(v, val)}
                      />
                    </Table.Td>
                  )}
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      )}
    </Paper>
  );
}

function BackupSettingsSection({ id, settings, loading, canEdit, files, filesLoading, onManage, manageBusy }: {
  id: string;
  settings: { daily_retention_days: number; keep_weekly: boolean; keep_monthly: boolean };
  loading: boolean;
  canEdit: boolean;
  files: { date: string; bytes: number }[];
  filesLoading: boolean;
  onManage?: () => void;
  manageBusy: boolean;
}) {
  const qc = useQueryClient();
  const [days, setDays] = useState(settings.daily_retention_days);
  const [weekly, setWeekly] = useState(settings.keep_weekly);
  const [monthly, setMonthly] = useState(settings.keep_monthly);

  const mutation = useMutation({
    mutationFn: () => updatePortalHostingBackupSettings(id, {
      daily_retention_days: days, keep_weekly: weekly, keep_monthly: monthly,
    }),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['portal-hosting-backup-settings', id] });
      notifications.show({ message: 'Backup schedule saved.', color: 'green' });
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Could not save the backup schedule.', color: 'red',
    }),
  });

  const dirty = days !== settings.daily_retention_days
    || weekly !== settings.keep_weekly || monthly !== settings.keep_monthly;

  return (
    <Paper withBorder radius="md" p="lg">
      <Group justify="space-between" mb="xs">
        <Group gap="xs">
          <Text fw={700}>Backups</Text>
          <Badge size="sm" variant="light" color="teal" leftSection={<IconArchive size={12} />}>Included</Badge>
        </Group>
        {onManage && (
          <Button size="xs" variant="light" leftSection={<IconExternalLink size={12} />}
            loading={manageBusy} onClick={onManage}>
            Manage in cPanel
          </Button>
        )}
      </Group>
      <Text size="sm" c="dimmed" mb="sm">
        A full backup of this hosting account runs automatically every day. "Manage in cPanel" opens
        cPanel's own Backup tool, where these same backups can be downloaded or restored.
      </Text>

      {filesLoading ? (
        <Text size="sm" c="dimmed" mb="md">Loading…</Text>
      ) : files.length === 0 ? (
        <Text size="sm" c="dimmed" mb="md">No backup yet — the first one will be created tonight.</Text>
      ) : (
        <Table.ScrollContainer minWidth={400} mb="md">
          <Table verticalSpacing="xs" fz="sm">
            <Table.Thead>
              <Table.Tr><Table.Th>Date</Table.Th><Table.Th>Size</Table.Th></Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {files.map((f) => (
                <Table.Tr key={f.date}>
                  <Table.Td>{new Date(f.date).toLocaleString()}</Table.Td>
                  <Table.Td c="dimmed">{fmtBytes(f.bytes)}</Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      )}

      <Divider mb="md" />

      <Text fw={600} size="sm" mb="xs">Retention</Text>
      <Text size="xs" c="dimmed" mb="sm">
        To keep backups from filling up your own disk quota, only recent copies plus one weekly and
        one monthly snapshot are kept — old ones outside this are deleted automatically.
      </Text>
      {loading ? (
        <Text size="sm" c="dimmed">Loading…</Text>
      ) : (
        <Stack gap="sm" maw={420}>
          <NumberInput
            label="Keep daily backups for" description="Number of days of daily backups to retain"
            min={1} max={30} value={days} onChange={(v) => setDays(Number(v) || 1)}
            disabled={!canEdit} rightSection={<Text size="xs" c="dimmed" pr="xs">days</Text>} rightSectionWidth={44}
          />
          <Switch label="Also keep one weekly snapshot beyond that"
            checked={weekly} onChange={(e) => setWeekly(e.currentTarget.checked)} disabled={!canEdit} />
          <Switch label="Also keep one monthly snapshot beyond that"
            checked={monthly} onChange={(e) => setMonthly(e.currentTarget.checked)} disabled={!canEdit} />
          {canEdit ? (
            <Group justify="flex-end">
              <Button size="xs" disabled={!dirty} loading={mutation.isPending} onClick={() => mutation.mutate()}>
                Save
              </Button>
            </Group>
          ) : (
            <Text size="xs" c="dimmed">Only a portal administrator can change this.</Text>
          )}
        </Stack>
      )}
    </Paper>
  );
}

function ChangePasswordModal({ id, opened, onClose }: { id: string; opened: boolean; onClose: () => void }) {
  const [password, setPassword] = useState('');
  const [confirm, setConfirm] = useState('');

  const mutation = useMutation({
    mutationFn: () => changePortalHostingPassword(id, password, confirm),
    onSuccess: (res: any) => {
      notifications.show({ message: res?.data?.message ?? 'Password changed.', color: 'green' });
      setPassword(''); setConfirm('');
      onClose();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Password change failed.', color: 'red',
    }),
  });

  return (
    <Modal opened={opened} onClose={onClose} title="Change cPanel Password" centered>
      <Stack gap="sm">
        <PasswordInput label="New password" description="At least 12 characters"
          value={password} onChange={(e) => setPassword(e.currentTarget.value)} />
        <PasswordInput label="Confirm new password"
          value={confirm} onChange={(e) => setConfirm(e.currentTarget.value)} />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button disabled={password.length < 12 || password !== confirm}
            loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Change Password
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function CancellationModal({ id, domain, opened, onClose }: {
  id: string; domain: string; opened: boolean; onClose: () => void;
}) {
  const [reason, setReason] = useState('');
  const [when, setWhen] = useState<'immediate' | 'end_of_period'>('end_of_period');

  const mutation = useMutation({
    mutationFn: () => requestPortalHostingCancellation(id, reason.trim(), when),
    onSuccess: (res: any) => {
      notifications.show({ title: 'Request submitted', message: res?.data?.message, color: 'green', autoClose: 9000 });
      setReason('');
      onClose();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Request failed.', color: 'red',
    }),
  });

  return (
    <Modal opened={opened} onClose={onClose} title={`Request Cancellation — ${domain}`} centered>
      <Stack gap="sm">
        <Textarea label="Reason for cancellation" required minRows={3} autosize maxRows={6}
          placeholder="Tell us briefly why you want to cancel…"
          value={reason} onChange={(e) => setReason(e.currentTarget.value)} />
        <Radio.Group label="When should the service be cancelled?" value={when}
          onChange={(v) => setWhen(v as any)}>
          <Stack gap={6} mt={4}>
            <Radio value="end_of_period" label="At the end of the current billing period" />
            <Radio value="immediate" label="Immediately" />
          </Stack>
        </Radio.Group>
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="red" disabled={!reason.trim()} loading={mutation.isPending}
            onClick={() => mutation.mutate()}>
            Submit Request
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function UpgradeModal({ id, bandwidthSuspended, opened, onClose, onInvoiced }: {
  id: string; bandwidthSuspended?: boolean; opened: boolean; onClose: () => void; onInvoiced: (documentId?: string) => void;
}) {
  const qc = useQueryClient();
  const [selected, setSelected] = useState<string | null>(null);
  const [payFirst, setPayFirst] = useState(false);
  const [done, setDone] = useState<{ message: string; data?: UpgradeResult } | null>(null);

  const { data, isLoading, error } = useQuery({
    queryKey: ['portal-upgrade-options', id],
    queryFn: () => getPortalUpgradeOptions(id),
    enabled: opened,
    retry: false,
  });
  const options = data?.data?.data;
  const errMsg = (error as any)?.response?.data?.message as string | undefined;
  const plans: UpgradePlanRow[] = options?.plans ?? [];
  const chosen = plans.find((p) => p.id === selected);

  const mutation = useMutation({
    mutationFn: () => requestPortalUpgrade(id, selected!, bandwidthSuspended && payFirst ? 'pay_first' : undefined),
    onSuccess: (res: any) => {
      qc.invalidateQueries({ queryKey: ['portal-hosting-detail', id] });
      qc.invalidateQueries({ queryKey: ['portal-subscriptions'] });
      const result: UpgradeResult | undefined = res?.data?.data;
      if (result?.pay_later) {
        // Upgraded and restored before payment: stay on a result panel with the invoice link.
        setDone({ message: res?.data?.message, data: result });
        return;
      }
      notifications.show({ title: 'Plan change', message: res?.data?.message, color: 'green', autoClose: 9000 });
      setSelected(null);
      onClose();
      if (result?.document_id) onInvoiced(result.document_id);
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Plan change failed.', color: 'red',
    }),
  });

  const payLater = bandwidthSuspended && !payFirst && chosen?.pay_later?.eligible === true;
  const closeAll = () => { setDone(null); setSelected(null); setPayFirst(false); onClose(); };

  if (done) {
    return (
      <Modal opened={opened} onClose={closeAll} title="Upgrade applied" centered size="lg">
        <Stack gap="sm">
          <Alert color={done.data?.restored ? 'green' : 'orange'} variant="light"
            title={done.data?.restored ? 'Your account is active again' : 'Upgrade applied'}>
            {done.message}
          </Alert>
          <Group justify="flex-end">
            <Button variant="default" onClick={closeAll}>Close</Button>
            {done.data?.document_id && (
              <Button onClick={() => { const docId = done.data!.document_id; closeAll(); onInvoiced(docId); }}>
                View invoice {done.data.document_number}
              </Button>
            )}
          </Group>
        </Stack>
      </Modal>
    );
  }

  return (
    <Modal opened={opened} onClose={closeAll} title={bandwidthSuspended ? 'Upgrade package' : 'Upgrade/Downgrade'} centered size="lg">
      <Stack gap="sm" pos="relative">
        {bandwidthSuspended && (
          <Alert color="blue" variant="light">
            Choose a higher package. {chosen?.pay_later?.eligible
              ? 'Your account is restored right away and you pay the invoice afterwards.'
              : 'Once the upgrade invoice is paid, your account is restored automatically.'}
          </Alert>
        )}
        <LoadingOverlay visible={isLoading} />
        {!isLoading && (error || !options) && (
          <Alert color="orange" variant="light">
            {errMsg ?? 'Upgrade/downgrade is not available for this service right now.'}
          </Alert>
        )}
        {options && (
          <Text size="sm" c="dimmed">
            Current plan: <Text span fw={600}>{options.current_plan}</Text>
            {options.next_due && <> · paid through {options.next_due}</>}
          </Text>
        )}
        {options && (
        <Radio.Group value={selected} onChange={setSelected}>
          <Stack gap="xs">
            {plans.map((p) => (
              <Paper key={p.id} withBorder p="sm" radius="md"
                style={{ opacity: p.is_current ? 0.55 : 1 }}>
                <Group justify="space-between" wrap="nowrap">
                  <Radio value={p.id} disabled={p.is_current}
                    label={<Group gap="xs"><Text fw={600}>{p.name}{p.is_current ? ' (current)' : ''}</Text>
                      {p.fixes_suspension === true && <Badge color="green" variant="light" size="sm">Restores your account</Badge>}
                      {p.fixes_suspension === false && <Badge color="gray" variant="light" size="sm">Not enough bandwidth</Badge>}</Group>} />
                  <Stack gap={0} align="flex-end">
                    <Text size="sm" fw={600}>Tsh.{fmt(p.price)}/yr</Text>
                    {!p.is_current && (
                      <Text size="xs" c={p.due_now > 0 ? 'orange' : p.credit > 0 ? 'teal' : 'green'}>
                        {p.due_now > 0
                          ? `Due today: Tsh.${fmt(p.due_now)} (prorated)`
                          : p.credit > 0
                            ? `Credit: Tsh.${fmt(p.credit)} to your wallet`
                            : 'No charge — applies immediately'}
                      </Text>
                    )}
                  </Stack>
                </Group>
              </Paper>
            ))}
          </Stack>
        </Radio.Group>
        )}
        {options && chosen && chosen.due_now === 0 && chosen.price < (plans.find((p) => p.is_current)?.price ?? 0) && (
          <Text size="xs" c="dimmed">
            {chosen.credit > 0
              ? `This downgrade applies immediately and Tsh.${fmt(chosen.credit)} for the unused term is credited to your wallet.`
              : 'Downgrades apply immediately.'}
          </Text>
        )}
        {bandwidthSuspended && chosen && chosen.pay_later?.eligible && !payFirst && (
          <Alert color="green" variant="light">
            Your account will be restored immediately. An invoice of TZS {fmt(chosen.pay_later.total)} is due by {chosen.pay_later.due_date}.
            {' '}<Anchor size="sm" component="button" type="button" onClick={() => setPayFirst(true)}>Pay first instead</Anchor>
          </Alert>
        )}
        {bandwidthSuspended && chosen && (payFirst || chosen.pay_later?.eligible === false) && chosen.fixes_suspension !== false && (
          <Alert color="orange" variant="light">
            {chosen.pay_later?.reason ? `${chosen.pay_later.reason} ` : ''}Please pay the invoice first to restore the account.
          </Alert>
        )}
        <Group justify="flex-end">
          <Button variant="default" onClick={closeAll}>{options ? 'Cancel' : 'Close'}</Button>
          {options && (
            <Button disabled={!selected || chosen?.is_current} loading={mutation.isPending}
              onClick={() => mutation.mutate()}>
              {payLater ? 'Upgrade now — pay within 3 days'
                : chosen && chosen.due_now > 0 ? `Upgrade — Pay Tsh.${fmt(chosen.due_now)}` : 'Change Plan'}
            </Button>
          )}
        </Group>
      </Stack>
    </Modal>
  );
}
