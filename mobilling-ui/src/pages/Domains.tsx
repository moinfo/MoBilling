import { useEffect, useState } from 'react';
import {
  Title, Stack, Group, Table, Badge, ActionIcon, Tooltip, Text, Paper, Select,
  TextInput, Loader, Center, Drawer, Modal, Button, Pagination, Code, NumberInput,
  Alert, CopyButton, SimpleGrid, ThemeIcon, Switch, Anchor, Collapse, Checkbox, Popover,
} from '@mantine/core';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { notifications } from '@mantine/notifications';
import { modals } from '@mantine/modals';
import {
  IconSearch, IconWorldWww, IconPlus, IconHistory, IconRefresh, IconKey,
  IconCheck, IconX, IconCopy, IconWorld, IconWallet, IconArrowsLeftRight, IconClockExclamation, IconAlertTriangle,
  IconHourglass, IconRepeat, IconShieldCheck, IconShieldOff, IconRotateClockwise, IconWorldCheck, IconServer, IconTrash,
  IconRosetteDiscountCheckFilled, IconRosetteDiscountCheck, IconPlayerPlay,
} from '@tabler/icons-react';
import {
  checkDomain, suggestDomains, getDomains, getDomainStats, getRegistrarCredit, getDomainLogs, orderDomain, renewDomain, retryDomain,
  confirmManualRegistration, confirmManualRenewal,
  getDomainAuthInfo, setDomainAutoRenew, describeDomainAction, addExistingDomain, assignHostingToDomain, syncHostingDateToDomain, deleteExpiredDomain,
  cancelDomainHostingOnly, unsuspendDomainHosting,
  toggleDomainVerified, bundleHostingIntoInvoice, mergeDomainInvoices,
  createCreditTransfer, completeCreditTransfer, cancelCreditTransfer, RegistrarCredit, TransferEmail,
  DomainRecord, DomainCheckResult, DomainLogRow, DOMAIN_STATUS_COLORS,
  whoisDomain, WhoisResult, lookupRegistrarOne, RegistrarView,
  getDomainRegistryGap,
} from '../api/domains';
import { getClients } from '../api/clients';
import { suspendHosting as suspendCpanelAccount, unsuspendHosting as unsuspendCpanelAccount } from '../api/hosting';
import { getProductServices } from '../api/productServices';
import { getDocument } from '../api/documents';
import DocumentView from '../components/Billing/DocumentView';
import DomainSuggestPanel from '../components/DomainSuggestPanel';
import NameComManager from '../components/NameComManager';
import NameComBulkRunModal from '../components/NameComBulkRunModal';
import NameComRegisterModal from '../components/NameComRegisterModal';
import { usePermissions } from '../hooks/usePermissions';
import { useAuth } from '../context/AuthContext';
import { formatCurrency } from '../utils/formatCurrency';
import { DateInput } from '@mantine/dates';
import dayjs from 'dayjs';

function DomainStatCard({ icon, color, label, value, active, onClick }: {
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

function RegistrarBadge({ v, canCheck, domainId, onChecked }: { v?: RegistrarView; canCheck: boolean; domainId: string; onChecked: () => void }) {
  const [busy, setBusy] = useState(false);
  if (!v) return <Text size="sm" c="dimmed">—</Text>;
  const check = async () => {
    setBusy(true);
    try { await lookupRegistrarOne(domainId); onChecked(); }
    catch (e: any) { notifications.show({ message: e?.response?.data?.message ?? 'Could not check the registrar.', color: 'red' }); }
    finally { setBusy(false); }
  };
  if (v.kind === 'namecom') {
    const tip = [v.account ? `Account: ${v.account}` : null, v.synced_at ? `Last synced: ${new Date(v.synced_at).toLocaleString('en-GB')}` : 'Never synced', v.sync_error ? `Last error: ${v.sync_error}` : null].filter(Boolean).join(' | ');
    return <Tooltip label={tip} multiline maw={320}><Badge size="sm" color="blue" variant="light">{v.sync_error ? 'Name.com !' : 'Name.com'}</Badge></Tooltip>;
  }
  if (v.kind === 'tznic') return <Badge size="sm" color="teal" variant="light">TZNIC</Badge>;
  const color = v.kind === 'namecom_unlinked' ? 'orange' : v.kind === 'other' ? 'gray' : 'yellow';
  const tip = v.lookup?.checked_at ? `Public lookup ${new Date(v.lookup.checked_at).toLocaleDateString('en-GB')}${v.lookup.iana_id ? ` (IANA ${v.lookup.iana_id})` : ''}${v.lookup.error ? ` - ${v.lookup.error}` : ''}` : 'Not checked yet';
  return (
    <Group gap={4} wrap="nowrap">
      <Tooltip label={tip}><Badge size="sm" color={color} variant="light" style={{ maxWidth: 170 }}>{v.label}</Badge></Tooltip>
      {canCheck && (
        <Tooltip label="Check registrar"><ActionIcon size="xs" variant="subtle" loading={busy} onClick={check}><IconRefresh size={12} /></ActionIcon></Tooltip>
      )}
    </Group>
  );
}

const INVOICE_STATUS_COLOR: Record<string, string> = {
  draft: 'gray', sent: 'blue', overdue: 'orange', partial: 'yellow', paid: 'green', cancelled: 'red',
};

export default function Domains({ archiveMode = false }: { archiveMode?: boolean } = {}) {
  const { can } = usePermissions();
  const qc = useQueryClient();
  const navigate = useNavigate();
  const [togglingId, setTogglingId] = useState<string | null>(null);
  const [syncingHostingId, setSyncingHostingId] = useState<string | null>(null);
  const [deletingId, setDeletingId] = useState<string | null>(null);
  const [verifyingId, setVerifyingId] = useState<string | null>(null);
  const [registryCheckFor, setRegistryCheckFor] = useState<DomainRecord | null>(null);
  const [bundlingInvoiceId, setBundlingInvoiceId] = useState<string | null>(null);
  const [mergingInvoicesId, setMergingInvoicesId] = useState<string | null>(null);
  const [viewInvoiceId, setViewInvoiceId] = useState<string | null>(null);
  const [cancellingHostingId, setCancellingHostingId] = useState<string | null>(null);
  const [unsuspendingHostingId, setUnsuspendingHostingId] = useState<string | null>(null);
  const [togglingCpanelId, setTogglingCpanelId] = useState<string | null>(null);
  const [retryingId, setRetryingId] = useState<string | null>(null);
  const [statusFilter, setStatusFilter] = useState(archiveMode ? 'cancelled' : '');
  const [expiringOnly, setExpiringOnly] = useState(false);
  const [hideVerified, setHideVerified] = useState(true);
  const [oursFilter, setOursFilter] = useState<'' | '1' | '0'>('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState('20');
  const [wizardOpen, setWizardOpen] = useState(false);
  const [wizardName, setWizardName] = useState('');
  const [nameComOpen, setNameComOpen] = useState(false);
  const [nameComTab, setNameComTab] = useState<string | undefined>(undefined);
  const [bulkRun, setBulkRun] = useState<null | 'sync' | 'lookup'>(null);
  const [registrarFilter, setRegistrarFilter] = useState('');
  const [invoiceFilter, setInvoiceFilter] = useState('');
  const [hostingFilter, setHostingFilter] = useState('');
  const [dateMatchFilter, setDateMatchFilter] = useState('');
  const [linodeConflictOnly, setLinodeConflictOnly] = useState(false);
  const [ncRegister, setNcRegister] = useState<DomainRecord | null>(null);
  const [logsFor, setLogsFor] = useState<DomainRecord | null>(null);
  const [renewFor, setRenewFor] = useState<DomainRecord | null>(null);
  const [assignHostingFor, setAssignHostingFor] = useState<DomainRecord | null>(null);
  const [confirmManualFor, setConfirmManualFor] = useState<DomainRecord | null>(null);
  const [confirmRenewalFor, setConfirmRenewalFor] = useState<DomainRecord | null>(null);
  const [authInfoFor, setAuthInfoFor] = useState<{ domain: DomainRecord; code: string | null; sentInfo?: { message: string; hint: string | null } } | null>(null);
  const [registryGapOpen, setRegistryGapOpen] = useState(false);
  const [wizardExisting, setWizardExisting] = useState<{ expiresAt?: string | null } | undefined>(undefined);

  const params: Record<string, string> = { page: String(page), per_page: perPage };
  if (statusFilter) params.status = statusFilter;
  if (expiringOnly) params.expiring = '1';
  if (hideVerified) params.hide_verified = '1';
  if (oursFilter) params.ours = oursFilter;
  if (search) params.search = search;
  if (registrarFilter) params.registrar = registrarFilter;
  if (invoiceFilter) params.invoice_status = invoiceFilter;
  if (hostingFilter) params.hosting = hostingFilter;
  if (dateMatchFilter) params.date_match = dateMatchFilter;
  if (linodeConflictOnly) params.linode_cpanel_conflict = '1';

  // stat card click: toggle the corresponding filter
  const filterByStatus = (status: string) => {
    setExpiringOnly(false);
    setOursFilter('');
    setStatusFilter((cur) => (cur === status && !expiringOnly ? '' : status));
    setPage(1);
  };
  const filterExpiring = () => {
    setStatusFilter('');
    setOursFilter('');
    setExpiringOnly((v) => !v);
    setPage(1);
  };
  const filterOurs = (v: '1' | '0') => {
    setStatusFilter('');
    setExpiringOnly(false);
    setOursFilter((cur) => (cur === v ? '' : v));
    setPage(1);
  };

  const { data, isLoading } = useQuery({
    queryKey: ['domains', params],
    queryFn: () => getDomains(params),
  });

  const { data: statsData } = useQuery({
    queryKey: ['domain-stats'],
    queryFn: getDomainStats,
  });
  const stats = statsData?.data?.data;

  const { user: domainsUser } = useAuth();
  const walletGated = !!domainsUser?.tenant?.is_wallet_gated;
  const { data: creditData } = useQuery({
    queryKey: ['registrar-credit'],
    queryFn: getRegistrarCredit,
    staleTime: 5 * 60 * 1000,
    enabled: !walletGated,
  });
  const registrarCredit = walletGated ? undefined : creditData?.data?.data;
  const [transferOpen, setTransferOpen] = useState(false);
  const [completingId, setCompletingId] = useState<string | null>(null);

  const completeTransfer = async (id: string) => {
    setCompletingId(id);
    try {
      const res = await completeCreditTransfer(id);
      qc.invalidateQueries({ queryKey: ['registrar-credit'] });
      notifications.show({ message: res.data.message, color: 'green' });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Failed.', color: 'red' });
    } finally { setCompletingId(null); }
  };
  const cancelTransfer = async (id: string) => {
    try {
      await cancelCreditTransfer(id);
      qc.invalidateQueries({ queryKey: ['registrar-credit'] });
      notifications.show({ message: 'Transfer request cancelled.', color: 'gray' });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Failed.', color: 'red' });
    }
  };

  const toggleAutoRenew = async (d: DomainRecord, enabled: boolean) => {
    setTogglingId(d.id);
    try {
      const res = await setDomainAutoRenew(d.id, enabled);
      qc.invalidateQueries({ queryKey: ['domains'] });
      qc.invalidateQueries({ queryKey: ['domain-stats'] });
      notifications.show({ message: res.data.message, color: enabled ? 'teal' : 'gray' });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Could not change auto-renew.', color: 'red' });
    } finally {
      setTogglingId(null);
    }
  };

  const fixHostingDate = async (d: DomainRecord) => {
    setSyncingHostingId(d.id);
    try {
      const res = await syncHostingDateToDomain(d.id);
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ message: res.data.message, color: 'teal' });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Could not fix the hosting date.', color: 'red' });
    } finally {
      setSyncingHostingId(null);
    }
  };

  const verifyDomain = async (d: DomainRecord) => {
    setVerifyingId(d.id);
    try {
      const res = await toggleDomainVerified(d.id);
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ message: res.data.message, color: 'teal' });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Could not update verified status.', color: 'red' });
    } finally {
      setVerifyingId(null);
    }
  };

  const { data: viewInvoiceData, refetch: refetchViewInvoice } = useQuery({
    queryKey: ['domain-invoice-view', viewInvoiceId],
    queryFn: () => getDocument(viewInvoiceId!),
    enabled: !!viewInvoiceId,
  });
  const viewInvoiceDoc = viewInvoiceData?.data?.data;

  const bundleHostingIntoInvoiceAction = async (d: DomainRecord) => {
    setBundlingInvoiceId(d.id);
    try {
      const res = await bundleHostingIntoInvoice(d.id);
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ message: res.data.message, color: 'teal' });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Could not add hosting to the invoice.', color: 'red' });
    } finally {
      setBundlingInvoiceId(null);
    }
  };

  const mergeInvoicesAction = (d: DomainRecord) => {
    modals.openConfirmModal({
      title: 'Merge invoices',
      children: (
        <Text size="sm">
          Merge {d.invoices.length} invoices for <b>{d.name}</b> into one — every line item moves onto
          the domain's own invoice ({d.latest_invoice?.number}), and the other invoice(s) are
          cancelled. Only works if none of them have a payment recorded yet.
        </Text>
      ),
      labels: { confirm: 'Merge', cancel: 'Back' },
      confirmProps: { color: 'grape' },
      onConfirm: async () => {
        setMergingInvoicesId(d.id);
        try {
          const res = await mergeDomainInvoices(d.id);
          qc.invalidateQueries({ queryKey: ['domains'] });
          notifications.show({ message: res.data.message, color: 'teal' });
        } catch (e: any) {
          notifications.show({ message: e?.response?.data?.message ?? 'Could not merge the invoices.', color: 'red' });
        } finally {
          setMergingInvoicesId(null);
        }
      },
    });
  };

  const unsuspendHostingAction = async (d: DomainRecord) => {
    setUnsuspendingHostingId(d.id);
    try {
      const res = await unsuspendDomainHosting(d.id);
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ message: res.data.message, color: 'teal' });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Could not unsuspend hosting.', color: 'red' });
    } finally {
      setUnsuspendingHostingId(null);
    }
  };

  const toggleCpanelSuspension = (d: DomainRecord) => {
    if (!d.cpanel_account_id) return;
    const suspending = d.cpanel_status === 'active';
    modals.openConfirmModal({
      title: suspending ? 'Suspend cPanel account' : 'Unsuspend cPanel account',
      children: (
        <Text size="sm">
          {suspending
            ? <>This really suspends <b>{d.name}</b>'s real hosting account on the server — its website and email go down immediately.</>
            : <>This restores <b>{d.name}</b>'s real hosting account on the server.</>}
        </Text>
      ),
      labels: { confirm: suspending ? 'Suspend' : 'Unsuspend', cancel: 'Cancel' },
      confirmProps: { color: suspending ? 'red' : 'teal' },
      onConfirm: async () => {
        setTogglingCpanelId(d.id);
        try {
          const res = suspending ? await suspendCpanelAccount(d.cpanel_account_id!) : await unsuspendCpanelAccount(d.cpanel_account_id!);
          qc.invalidateQueries({ queryKey: ['domains'] });
          notifications.show({ message: res.data.message, color: suspending ? 'orange' : 'teal' });
        } catch (e: any) {
          notifications.show({ message: e?.response?.data?.message ?? 'Could not update the cPanel account.', color: 'red' });
        } finally {
          setTogglingCpanelId(null);
        }
      },
    });
  };

  const cancelHostingOnly = (d: DomainRecord) => {
    modals.openConfirmModal({
      title: 'Cancel hosting only',
      children: (
        <Text size="sm">
          Cancel <b>{d.hosting_plan?.name}</b> tracked for <b>{d.name}</b> — the domain itself and its
          own registration are left completely untouched. This only touches our own bookkeeping — the
          real hosting server is never changed.
        </Text>
      ),
      labels: { confirm: 'Cancel Hosting Only', cancel: 'Back' },
      confirmProps: { color: 'red' },
      onConfirm: async () => {
        setCancellingHostingId(d.id);
        try {
          const res = await cancelDomainHostingOnly(d.id);
          qc.invalidateQueries({ queryKey: ['domains'] });
          notifications.show({ message: res.data.message, color: 'green' });
        } catch (e: any) {
          notifications.show({ message: e?.response?.data?.message ?? 'Could not cancel the hosting plan.', color: 'red' });
        } finally {
          setCancellingHostingId(null);
        }
      },
    });
  };

  const deleteExpired = (d: DomainRecord) => {
    modals.openConfirmModal({
      title: 'Cancel this domain',
      children: (
        <Text size="sm">
          Mark <b>{d.name}</b> as cancelled — the client has confirmed they won't renew
          {d.hosting_plan ? `, so its tracked hosting plan (${d.hosting_plan.name}) will be removed too` : ''}.
          It moves to the Archived Domains page. This only touches our own bookkeeping — the
          registry/real hosting server are never changed.
        </Text>
      ),
      labels: { confirm: 'Cancel This Domain', cancel: 'Back' },
      confirmProps: { color: 'red' },
      onConfirm: async () => {
        setDeletingId(d.id);
        try {
          const res = await deleteExpiredDomain(d.id);
          qc.invalidateQueries({ queryKey: ['domains'] });
          qc.invalidateQueries({ queryKey: ['domain-stats'] });
          notifications.show({ message: res.data.message, color: 'green' });
        } catch (e: any) {
          notifications.show({ message: e?.response?.data?.message ?? 'Could not cancel the domain.', color: 'red' });
        } finally {
          setDeletingId(null);
        }
      },
    });
  };

  const retryDomainAction = async (d: DomainRecord) => {
    setRetryingId(d.id);
    try {
      const res = await retryDomain(d.id);
      qc.invalidateQueries({ queryKey: ['domains'] });
      qc.invalidateQueries({ queryKey: ['domain-stats'] });
      notifications.show({ message: res.data.message, color: 'teal' });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Could not retry.', color: 'red' });
    } finally {
      setRetryingId(null);
    }
  };
  const domains: DomainRecord[] = data?.data?.data?.data ?? [];
  const lastPage: number = data?.data?.data?.last_page ?? 1;
  const totalDomains: number = data?.data?.data?.total ?? 0;

  const revealAuthInfo = async (d: DomainRecord) => {
    try {
      const res = await getDomainAuthInfo(d.id);
      if (res.data.sent_by_registry) {
        setAuthInfoFor({ domain: d, code: null, sentInfo: { message: res.data.message ?? 'The transfer code has been sent by the registry.', hint: res.data.contact_hint ?? null } });
      } else {
        setAuthInfoFor({ domain: d, code: res.data.auth_info ?? null });
      }
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Could not fetch the transfer code.', color: 'red' });
    }
  };

  return (
    <Stack>
      <Group justify="space-between">
        <Group gap="xs">
          <IconWorldWww size={22} />
          <Title order={2}>{archiveMode ? 'Archived Domains' : 'Domains'}</Title>
        </Group>
        <Group gap="xs">
          {can('domains.settings') && (
            <Tooltip label="Refresh expiry, status, nameservers and lock for every Name.com-linked domain (read-only)">
              <Button variant="light" leftSection={<IconRefresh size={16} />} onClick={() => setBulkRun('sync')}>
                Sync Name.com domains
              </Button>
            </Tooltip>
          )}
          {can('domains.settings') && (
            <Tooltip label="Find out which registrar holds your unlinked .com/.net/.org domains (public lookup)">
              <Button variant="light" color="gray" leftSection={<IconWorldCheck size={16} />} onClick={() => setBulkRun('lookup')}>
                Check registrars
              </Button>
            </Tooltip>
          )}
          {(can('domains.settings') || can('domains.create')) && (
            <Button variant="light" leftSection={<IconRefresh size={16} />} onClick={() => { setNameComTab(undefined); setNameComOpen(true); }}>
              Name.com
            </Button>
          )}
          {can('domains.create') && (
            <Button leftSection={<IconPlus size={16} />} onClick={() => setWizardOpen(true)}>
              Register / Transfer
            </Button>
          )}
          {can('domains.create') && (
            <Button variant="light" color="orange" leftSection={<IconRefresh size={16} />} onClick={() => setRegistryGapOpen(true)}>
              Check TZNIC registry
            </Button>
          )}
          <Button variant="light" color="grape" leftSection={<IconHistory size={16} />}
            onClick={() => navigate('/domains/activity')}>
            Activity Log
          </Button>
        </Group>
      </Group>

      {!archiveMode && (
      <SimpleGrid cols={{ base: 2, sm: 3, lg: 4 }} spacing="sm">
        <DomainStatCard icon={<IconWorld size={20} />} color="blue" label="Total Domains"
          value={stats?.total ?? '—'} active={!statusFilter && !expiringOnly && !oursFilter}
          onClick={() => { setStatusFilter(''); setExpiringOnly(false); setOursFilter(''); setPage(1); }} />
        <DomainStatCard icon={<IconCheck size={20} />} color="green" label="Active"
          value={stats?.active ?? '—'} active={statusFilter === 'active' && !expiringOnly}
          onClick={() => filterByStatus('active')} />
        <DomainStatCard icon={<IconShieldCheck size={20} />} color="teal"
          label={`On ${stats?.our_registrar ?? 'Our Registrar'}`}
          value={stats?.ours ?? '—'} active={oursFilter === '1'}
          onClick={() => filterOurs('1')} />
        <DomainStatCard icon={<IconShieldOff size={20} />} color="gray" label="External / Unconfirmed"
          value={stats?.external ?? '—'} active={oursFilter === '0'}
          onClick={() => filterOurs('0')} />
        <DomainStatCard icon={<IconClockExclamation size={20} />} color="orange" label="Expiring ≤ 45 Days"
          value={stats?.expiring_soon ?? '—'} active={expiringOnly}
          onClick={filterExpiring} />
        <DomainStatCard icon={<IconAlertTriangle size={20} />} color="red" label="Expired"
          value={stats?.expired ?? '—'} active={statusFilter === 'expired' && !expiringOnly}
          onClick={() => filterByStatus('expired')} />
        <DomainStatCard icon={<IconHourglass size={20} />} color="cyan" label="Pending"
          value={stats?.pending ?? '—'} active={statusFilter === 'pending' && !expiringOnly}
          onClick={() => filterByStatus('pending')} />
        <DomainStatCard icon={<IconRepeat size={20} />} color="violet" label="Auto-renew On"
          value={stats?.auto_renew ?? '—'} />
        <DomainStatCard icon={<IconAlertTriangle size={20} />} color="red" label="Overdue, No Invoice"
          value={stats?.overdue_no_invoice ?? '—'} active={invoiceFilter === 'overdue'}
          onClick={() => { setInvoiceFilter(invoiceFilter === 'overdue' ? '' : 'overdue'); setStatusFilter(''); setExpiringOnly(false); setPage(1); }} />
      </SimpleGrid>
      )}

      {!archiveMode && (can('domains.settings') || can('domains.create')) && (stats?.registrar_summary?.unlinked_non_tz ?? 0) > 0 && (
        <Alert color="yellow" variant="light" p="xs" icon={<IconAlertTriangle size={16} />}>
          <Group justify="space-between" gap="xs">
            <Text size="sm">
              {stats!.registrar_summary!.unlinked_non_tz} .com/.net/.org domains are not linked to a registrar account
              {stats!.registrar_summary!.at_namecom_unlinked > 0 && ` (${stats!.registrar_summary!.at_namecom_unlinked} are at Name.com and need the right account token)`}
              {' '}- open Name.com &gt; Import.
            </Text>
            <Group gap="xs">
              {can('domains.create') && <Button size="compact-xs" onClick={() => { setNameComTab('import'); setNameComOpen(true); }}>Open Name.com Import</Button>}
              <Button size="compact-xs" variant="subtle" onClick={() => { setRegistrarFilter('unlinked'); setPage(1); }}>Show them</Button>
            </Group>
          </Group>
        </Alert>
      )}

      <DomainLookup canRegister={can('domains.create')} onRegister={() => { setWizardName(''); setWizardOpen(true); }}
        onOrderName={(n) => { setWizardName(n); setWizardOpen(true); }} />

      {/* Registrar (TZNIC) prepaid credit — real money the registry draws for register/renew */}
      {registrarCredit && (
        <Paper withBorder radius="md" p="sm">
          <Group justify="space-between" mb={8} wrap="wrap">
            <Group gap="xs">
              <IconWallet size={18} />
              <Text fw={600} size="sm">Registrar Credit — TZNIC (REG-MOINFOTECH)</Text>
              {!registrarCredit.ok && <Badge size="xs" color="red" variant="light">unreachable</Badge>}
            </Group>
            <Group gap="xs">
              <Text size="sm" c="dimmed">Total funded:</Text>
              <Text fw={700}>{registrarCredit.total.toLocaleString()} TZS</Text>
              {can('domains.settings') && registrarCredit.funded_count > 0 && (
                <Button size="compact-xs" variant="light" leftSection={<IconArrowsLeftRight size={13} />}
                  onClick={() => setTransferOpen(true)}>Request Transfer</Button>
              )}
            </Group>
          </Group>
          {registrarCredit.low.length > 0 && (
            <Alert color="orange" variant="light" p="xs" mb={8}>
              Low balance — top up soon: {registrarCredit.low.join(', ')} (renewals draw real prepaid credit)
            </Alert>
          )}
          <SimpleGrid cols={{ base: 2, sm: 3, md: 6 }} spacing="xs">
            {registrarCredit.zones.filter((z) => z.credit > 0).map((z) => {
              const low = registrarCredit.low.includes(z.zone);
              return (
                <Paper key={z.zone} withBorder p={8} radius="sm"
                  style={{ borderColor: low ? 'var(--mantine-color-orange-5)' : undefined }}>
                  <Text size="xs" c="dimmed">.{z.zone}</Text>
                  <Text size="sm" fw={700} c={low ? 'orange' : undefined}>
                    {z.credit.toLocaleString()}
                  </Text>
                </Paper>
              );
            })}
            {registrarCredit.funded_count === 0 && (
              <Text size="sm" c="dimmed">No funded zones.</Text>
            )}
          </SimpleGrid>

          {/* Pending transfer requests — TZNIC must action these; balance updates after */}
          {(registrarCredit.pending_transfers?.length ?? 0) > 0 && (
            <Stack gap={4} mt={8}>
              <Text size="xs" fw={700} c="dimmed" tt="uppercase">Pending transfer requests</Text>
              {registrarCredit.pending_transfers.map((tf) => (
                <Group key={tf.id} justify="space-between" gap="xs"
                  style={{ background: 'var(--mantine-color-yellow-0)', padding: '4px 8px', borderRadius: 6 }}>
                  <Text size="xs">
                    .{tf.from_zone} → .{tf.to_zone} · {tf.amount.toLocaleString()} TZS
                    {tf.requested_by ? ` · ${tf.requested_by}` : ''}
                    <Text span c="dimmed"> (awaiting TZNIC)</Text>
                  </Text>
                  {can('domains.settings') && (
                    <Group gap={4}>
                      <Button size="compact-xs" variant="light" color="green"
                        loading={completingId === tf.id}
                        onClick={() => completeTransfer(tf.id)}>Mark Done</Button>
                      <Button size="compact-xs" variant="subtle" color="gray"
                        onClick={() => cancelTransfer(tf.id)}>Cancel</Button>
                    </Group>
                  )}
                </Group>
              ))}
            </Stack>
          )}

          {registrarCredit.checked_at && (
            <Text size="xs" c="dimmed" mt={6}>
              As of {new Date(registrarCredit.checked_at).toLocaleString('en-GB')} · cached 5 min
            </Text>
          )}
        </Paper>
      )}

      <TransferRequestModal opened={transferOpen} onClose={() => setTransferOpen(false)}
        credit={registrarCredit}
        onDone={() => qc.invalidateQueries({ queryKey: ['registrar-credit'] })} />

      <Group gap="xs">
        <TextInput size="xs" placeholder="Search domain…" leftSection={<IconSearch size={13} />}
          value={search} onChange={(e) => { setSearch(e.currentTarget.value); setPage(1); }} w={220} />
        <Select size="xs" placeholder="All statuses" clearable w={160}
          value={statusFilter} onChange={(v) => { setStatusFilter(v ?? ''); setExpiringOnly(false); setPage(1); }}
          data={[
            { value: 'pending', label: 'Pending' },
            { value: 'active', label: 'Active' },
            { value: 'expired', label: 'Expired' },
            { value: 'failed', label: 'Failed' },
            { value: 'cancelled', label: 'Cancelled' },
          ]} />
        {(can('domains.settings') || can('domains.create')) && (
          <Select size="xs" placeholder="Registrar: All" clearable w={230}
            value={registrarFilter || null} onChange={(v) => { setRegistrarFilter(v ?? ''); setPage(1); }}
            data={[
              { value: 'tznic', label: 'Registrar: TZNIC' },
              { value: 'namecom', label: 'Registrar: Name.com (linked)' },
              { value: 'unlinked', label: 'Unlinked .com/.net/.org' },
              { value: 'namecom_unlinked', label: 'At Name.com, not linked' },
              { value: 'other', label: 'At another registrar' },
            ]} />
        )}
        <Select size="xs" placeholder="Invoice: All" clearable w={190}
          value={invoiceFilter || null} onChange={(v) => { setInvoiceFilter(v ?? ''); setPage(1); }}
          data={[
            { value: 'none', label: 'No invoice' },
            { value: 'unpaid', label: 'Unpaid invoice' },
            { value: 'paid', label: 'Paid' },
            { value: 'overdue', label: 'Overdue, no invoice ever' },
          ]} />
        <Select size="xs" placeholder="Hosting: All" clearable w={170}
          value={hostingFilter || null} onChange={(v) => { setHostingFilter(v ?? ''); setPage(1); }}
          data={[
            { value: 'with', label: 'Has hosting plan' },
            { value: 'without', label: 'No hosting plan' },
          ]} />
        <Select size="xs" placeholder="Date match: All" clearable w={170}
          value={dateMatchFilter || null} onChange={(v) => { setDateMatchFilter(v ?? ''); setPage(1); }}
          data={[
            { value: 'mismatch', label: "Dates don't match" },
          ]} />
        <Button
          size="xs" variant={hideVerified ? 'filled' : 'light'} color="blue"
          leftSection={<IconRosetteDiscountCheckFilled size={14} />}
          onClick={() => { setHideVerified((v) => !v); setPage(1); }}
        >
          {hideVerified ? 'Verified hidden — Show' : 'Hide verified'}
        </Button>
        <Button
          size="xs" variant={linodeConflictOnly ? 'filled' : 'light'} color="red"
          leftSection={<IconAlertTriangle size={14} />}
          onClick={() => { setLinodeConflictOnly((v) => !v); setPage(1); }}
        >
          Linode + cPanel conflict only
        </Button>
      </Group>

      {isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : domains.length === 0 ? (
        <Center py="xl"><Text c="dimmed">No domains yet.</Text></Center>
      ) : (
        <Paper withBorder radius="md">
          <Table.ScrollContainer minWidth={760}>
            <Table highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Domain</Table.Th>
                  <Table.Th>Client</Table.Th>
                  <Table.Th>Hosting</Table.Th>
                  <Table.Th>Date Match</Table.Th>
                  {(can('domains.settings') || can('domains.create')) && <Table.Th>Registrar</Table.Th>}
                  <Table.Th>Registered</Table.Th>
                  <Table.Th>Expires</Table.Th>
                  <Table.Th>Auto-renew</Table.Th>
                  <Table.Th>Invoice</Table.Th>
                  <Table.Th>Total Charged</Table.Th>
                  <Table.Th>Status</Table.Th>
                  <Table.Th></Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {domains.map((d) => {
                  const expiringSoon = d.expires_at && dayjs(d.expires_at).diff(dayjs(), 'day') <= 45;
                  const sponsor = d.meta?.sponsoring_registrar as string | undefined;
                  const isOurs = !!sponsor && sponsor === stats?.our_registrar;
                  // Any tracked plan out of sync counts as a mismatch — not just
                  // the single furthest-dated one, which can coincidentally match
                  // the domain while a second plan (e.g. an older email add-on)
                  // doesn't (confirmed live: argsparkles.co.tz's System plan
                  // matched the domain's expiry while its University plan didn't,
                  // yet the badge said "Match").
                  const hostingDateMismatch = !!d.expires_at && d.hosting_plans.some((plan) => plan.expire_date
                    && dayjs(plan.expire_date).format('YYYY-MM-DD') !== dayjs(d.expires_at as string).format('YYYY-MM-DD'));
                  return (
                    <Table.Tr key={d.id}>
                      <Table.Td fw={500}>
                        <Group gap={6} wrap="nowrap">
                          <Anchor size="sm" fw={600} onClick={() => navigate(`/domains/${d.id}`)}>{d.name}</Anchor>
                          {d.verified_at ? (
                            <Tooltip label={`Verified ${dayjs(d.verified_at).format('D MMM YYYY')}${can('domains.verify') ? ' — click to un-mark' : ''}`}>
                              <IconRosetteDiscountCheckFilled
                                size={16} color="var(--mantine-color-blue-6)"
                                style={{ cursor: can('domains.verify') ? 'pointer' : 'default', flexShrink: 0 }}
                                onClick={() => can('domains.verify') && verifyDomain(d)}
                              />
                            </Tooltip>
                          ) : can('domains.verify') ? (
                            <Tooltip label="Mark this domain + its hosting as reviewed and confirmed correct">
                              <ActionIcon size="xs" variant="subtle" color="gray" loading={verifyingId === d.id} onClick={() => verifyDomain(d)}>
                                <IconRosetteDiscountCheck size={14} />
                              </ActionIcon>
                            </Tooltip>
                          ) : null}
                          {d.cpanel_status && (can('hosting.suspend') && d.cpanel_account_id && (d.cpanel_status === 'active' || d.cpanel_status === 'suspended') ? (
                            <Tooltip label={`Real cPanel account — ${d.cpanel_status}. Click to ${d.cpanel_status === 'active' ? 'suspend' : 'unsuspend'}.`}>
                              <ActionIcon size="xs" variant="subtle" loading={togglingCpanelId === d.id}
                                color={d.cpanel_status === 'active' ? 'teal' : 'orange'}
                                onClick={() => toggleCpanelSuspension(d)}>
                                <IconServer size={13} />
                              </ActionIcon>
                            </Tooltip>
                          ) : (
                            <Tooltip label={`Has a real cPanel account — ${d.cpanel_status}`}>
                              <IconServer
                                size={15}
                                color={
                                  d.cpanel_status === 'active' ? 'var(--mantine-color-teal-6)'
                                    : d.cpanel_status === 'suspended' ? 'var(--mantine-color-orange-6)'
                                      : 'var(--mantine-color-gray-5)'
                                }
                              />
                            </Tooltip>
                          ))}
                          {d.linode_cpanel_conflict && (
                            <Tooltip label="Also tracked on a Linode instance — this cPanel account is likely stale and should be terminated in WHM">
                              <IconAlertTriangle size={15} color="var(--mantine-color-red-6)" />
                            </Tooltip>
                          )}
                          {isOurs && (
                            <Tooltip label={`Registry-confirmed on ${sponsor}`}>
                              <IconShieldCheck size={15} color="var(--mantine-color-teal-6)" />
                            </Tooltip>
                          )}
                          {sponsor && !isOurs && (
                            <Tooltip label="Sponsored by another registrar at the registry">
                              <Badge size="xs" color="gray" variant="light">{sponsor}</Badge>
                            </Tooltip>
                          )}
                        </Group>
                      </Table.Td>
                      <Table.Td>
                        {d.client ? (
                          <Anchor size="sm" onClick={() => navigate(`/clients/${d.client!.id}`)}>{d.client.name}</Anchor>
                        ) : (
                          <Text size="sm">—</Text>
                        )}
                      </Table.Td>
                      <Table.Td>
                        {d.hosting_plans.length > 0 ? (
                          <Stack gap={4}>
                            {d.hosting_plans.map((plan) => (
                              <Group key={plan.name + plan.category} gap={2} wrap="nowrap">
                                <Tooltip label={`${plan.category} — ${plan.status}`}>
                                  <Badge size="sm" variant="light" color={plan.status === 'suspended' ? 'orange' : 'teal'}>
                                    {plan.name}
                                  </Badge>
                                </Tooltip>
                                {plan.status === 'suspended' && can('domains.create') && (
                                  <Tooltip label="Unsuspend — also reactivates the real cPanel account behind it">
                                    <ActionIcon size="xs" variant="light" color="green" loading={unsuspendingHostingId === d.id} onClick={() => unsuspendHostingAction(d)}>
                                      <IconPlayerPlay size={11} />
                                    </ActionIcon>
                                  </Tooltip>
                                )}
                                {plan.expire_date && (
                                  <Text size="xs" c={hostingDateMismatch ? 'red' : 'dimmed'} fw={hostingDateMismatch ? 600 : undefined}>
                                    {dayjs(plan.expire_date).format('D MMM YYYY')}
                                  </Text>
                                )}
                              </Group>
                            ))}
                            {can('domains.delete') && (
                              <Tooltip label="Cancel all tracked hosting/email plan(s) for this domain — the domain itself is unaffected">
                                <ActionIcon size="xs" variant="subtle" color="red" loading={cancellingHostingId === d.id} onClick={() => cancelHostingOnly(d)} w="fit-content">
                                  <IconX size={12} />
                                </ActionIcon>
                              </Tooltip>
                            )}
                          </Stack>
                        ) : (
                          <Text size="sm" c="dimmed">—</Text>
                        )}
                      </Table.Td>
                      <Table.Td>
                        {!d.hosting_plan ? (
                          <Text size="sm" c="dimmed">—</Text>
                        ) : !d.hosting_plan.expire_date && d.expires_at ? (
                          <Group gap={4} wrap="nowrap">
                            <Badge size="sm" variant="light" color="gray">No expiry set</Badge>
                            {can('domains.create') && (
                              <Tooltip label="Set the hosting plan's expiry to match the domain's">
                                <Button size="compact-xs" variant="light" color="teal"
                                  loading={syncingHostingId === d.id} onClick={() => fixHostingDate(d)}>
                                  Fix
                                </Button>
                              </Tooltip>
                            )}
                          </Group>
                        ) : !d.hosting_plan.expire_date || !d.expires_at ? (
                          <Badge size="sm" variant="light" color="gray">No expiry set</Badge>
                        ) : hostingDateMismatch ? (
                          <Group gap={4} wrap="nowrap">
                            <Tooltip label={`Domain: ${dayjs(d.expires_at).format('D MMM YYYY')} · Hosting: ${dayjs(d.hosting_plan.expire_date).format('D MMM YYYY')}`}>
                              <Badge size="sm" variant="light" color="red">Mismatch</Badge>
                            </Tooltip>
                            {can('domains.create') && (
                              <Tooltip label="Set the hosting plan's expiry to match the domain's">
                                <Button size="compact-xs" variant="light" color="teal"
                                  loading={syncingHostingId === d.id} onClick={() => fixHostingDate(d)}>
                                  Fix
                                </Button>
                              </Tooltip>
                            )}
                          </Group>
                        ) : (
                          <Badge size="sm" variant="light" color="teal">Match</Badge>
                        )}
                      </Table.Td>
                      {(can('domains.settings') || can('domains.create')) && (
                        <Table.Td>
                          <RegistrarBadge v={d.registrar_view} canCheck={can('domains.settings')} domainId={d.id}
                            onChecked={() => { qc.invalidateQueries({ queryKey: ['domains'] }); qc.invalidateQueries({ queryKey: ['domain-stats'] }); }} />
                        </Table.Td>
                      )}
                      <Table.Td><Text size="sm" c="dimmed">{d.registered_at ? dayjs(d.registered_at).format('D MMM YYYY') : '—'}</Text></Table.Td>
                      <Table.Td>
                        <Text size="sm" c={expiringSoon ? 'red' : undefined} fw={expiringSoon ? 600 : undefined}>
                          {d.expires_at ? dayjs(d.expires_at).format('D MMM YYYY') : '—'}
                        </Text>
                        {d.total_charge != null && (
                          <Tooltip label={d.charge_breakdown ?? ''}>
                            <Text size="xs" c="dimmed">Next bill: {formatCurrency(d.total_charge)}</Text>
                          </Tooltip>
                        )}
                      </Table.Td>
                      <Table.Td>
                        {can('domains.renew') && !d.meta?.unmanaged && ['active', 'expired'].includes(d.status) ? (
                          <Tooltip label="When ON, renewals are invoiced and paid from the client's wallet balance automatically">
                            <Switch size="xs" checked={d.auto_renew}
                              disabled={togglingId === d.id}
                              onChange={(e) => toggleAutoRenew(d, e.currentTarget.checked)} />
                          </Tooltip>
                        ) : d.auto_renew
                          ? <IconCheck size={15} color="var(--mantine-color-green-6)" />
                          : <IconX size={15} color="var(--mantine-color-gray-5)" />}
                      </Table.Td>
                      <Table.Td>
                        <Group gap={4} wrap="nowrap">
                          {d.invoices.length > 0 ? (
                            d.invoices.map((inv, i) => (
                              <Group key={inv.id} gap={4} wrap="nowrap">
                                {i > 0 && <Text size="sm" c="dimmed">,</Text>}
                                <Tooltip label={`${formatCurrency(inv.total)}${inv.due_date ? ` — due ${inv.due_date}` : ''} — click to view`}>
                                  <Badge
                                    size="sm" variant="light" color={INVOICE_STATUS_COLOR[inv.status] ?? 'gray'}
                                    style={{ cursor: 'pointer' }}
                                    onClick={() => setViewInvoiceId(inv.id)}
                                  >
                                    {inv.number} · {inv.status}
                                  </Badge>
                                </Tooltip>
                              </Group>
                            ))
                          ) : (
                            <Text size="sm" c="dimmed">No invoice</Text>
                          )}
                          {can('domains.renew') && d.hosting_plan && d.latest_invoice && ['sent', 'overdue', 'partial'].includes(d.latest_invoice.status) && (
                            <Tooltip label={`Add ${d.hosting_plan.name} to this invoice too, if it isn't already on it`}>
                              <ActionIcon size="xs" variant="light" color="orange" loading={bundlingInvoiceId === d.id} onClick={() => bundleHostingIntoInvoiceAction(d)}>
                                <IconServer size={12} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('domains.renew') && d.invoices.length > 1 && (
                            <Tooltip label="Merge these invoices into one — moves every line item onto the domain's own invoice and cancels the rest (only when none have a payment recorded yet)">
                              <ActionIcon size="xs" variant="light" color="grape" loading={mergingInvoicesId === d.id} onClick={() => mergeInvoicesAction(d)}>
                                <IconArrowsLeftRight size={12} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                        </Group>
                      </Table.Td>
                      <Table.Td>
                        {d.total_charge != null ? (
                          <Popover width={260} withArrow shadow="md">
                            <Popover.Target>
                              <Tooltip label={d.charge_breakdown ?? ''}>
                                <Text size="sm" fw={500} style={{ cursor: 'pointer' }}>{formatCurrency(d.total_charge)}</Text>
                              </Tooltip>
                            </Popover.Target>
                            <Popover.Dropdown>
                              <Text size="xs" c="dimmed" mb={6}>{d.charge_breakdown}</Text>
                              {d.invoices.length > 0 ? (
                                <Stack gap={4}>
                                  {d.invoices.map((inv) => (
                                    <Badge key={inv.id} size="sm" variant="light"
                                      color={INVOICE_STATUS_COLOR[inv.status] ?? 'gray'}
                                      style={{ cursor: 'pointer', width: '100%' }} onClick={() => setViewInvoiceId(inv.id)}>
                                      {inv.number} · {inv.status} · {formatCurrency(inv.total)}
                                    </Badge>
                                  ))}
                                </Stack>
                              ) : <Text size="xs" c="dimmed">No invoice raised for this yet.</Text>}
                            </Popover.Dropdown>
                          </Popover>
                        ) : <Text size="sm" c="dimmed">—</Text>}
                      </Table.Td>
                      <Table.Td>
                        {d.meta?.wallet_hold ? (
                          <Tooltip label={`Held — wallet balance is too low to pay for this. Needs ${d.meta.wallet_hold.amount_needed != null ? formatCurrency(d.meta.wallet_hold.amount_needed) : 'more balance'}. Top up the wallet, then use Retry.`}>
                            <Badge size="sm" color="yellow" variant="light">Wallet hold</Badge>
                          </Tooltip>
                        ) : d.meta?.awaiting_manual_registration ? (
                          <Tooltip label={d.meta?.registrar === 'namecom' ? 'Invoice paid - register it at Name.com (red button), or mark it registered if you did it elsewhere' : 'Invoice paid — no registrar integration for this TLD, register it yourself then mark it here'}>
                            <Badge size="sm" color="orange" variant="light">Awaiting Registration</Badge>
                          </Tooltip>
                        ) : d.meta?.pending_manual_renewal ? (
                          <Tooltip label="Renewal invoice paid — no registrar integration for this TLD, renew it yourself at the registrar then mark it here">
                            <Badge size="sm" color="orange" variant="light">Awaiting Renewal</Badge>
                          </Tooltip>
                        ) : (
                          <Badge size="sm" color={DOMAIN_STATUS_COLORS[d.status]} variant="light">
                            {d.status}
                          </Badge>
                        )}
                      </Table.Td>
                      <Table.Td>
                        <Group gap={4} justify="flex-end" wrap="nowrap">
                          {can('domains.renew') && ['active', 'expired'].includes(d.status) && (
                            <Tooltip label="Renew (creates invoice)">
                              <ActionIcon variant="light" color="green" onClick={() => setRenewFor(d)}>
                                <IconRefresh size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('domains.create') && !d.hosting_plan && d.client && ['active', 'expired'].includes(d.status) && (
                            <Tooltip label="Assign an existing hosting/email plan to this domain">
                              <ActionIcon variant="light" color="cyan" onClick={() => setAssignHostingFor(d)}>
                                <IconServer size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('domains.delete') && !['cancelled', 'transferred_out'].includes(d.status) && (
                            <Tooltip label="Cancel — client confirmed not renewing (admin only)">
                              <ActionIcon variant="light" color="red" loading={deletingId === d.id} onClick={() => deleteExpired(d)}>
                                <IconTrash size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {d.name.endsWith('.tz') && (
                            <Tooltip label="Check this domain against the real TZNIC registry">
                              <ActionIcon variant="light" color="gray" onClick={() => setRegistryCheckFor(d)}>
                                <IconSearch size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('domains.create') && d.meta?.awaiting_manual_registration && d.meta?.registrar === 'namecom' && (
                            <Tooltip label="Register at Name.com (review cost, then confirm)">
                              <ActionIcon variant="filled" color="red" onClick={() => setNcRegister(d)} aria-label="Register at Name.com">
                                <IconWorldCheck size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('domains.create') && d.meta?.awaiting_manual_registration && (
                            <Tooltip label="Mark as registered (enter the real dates from your registrar)">
                              <ActionIcon variant="light" color="teal" onClick={() => setConfirmManualFor(d)}>
                                <IconWorldCheck size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('domains.renew') && d.meta?.pending_manual_renewal && (
                            <Tooltip label="Mark as renewed (enter the new expiry date from your registrar)">
                              <ActionIcon variant="light" color="teal" onClick={() => setConfirmRenewalFor(d)}>
                                <IconWorldCheck size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('domains.create') && d.status === 'failed' && d.meta?.pending_action && (
                            <Tooltip label={`Retry ${d.meta.pending_action} (already paid — no new invoice)`}>
                              <ActionIcon variant="light" color="red" loading={retryingId === d.id}
                                onClick={() => retryDomainAction(d)}>
                                <IconRotateClockwise size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('domains.create') && d.meta?.wallet_hold && (
                            <Tooltip label="Try again now using the current wallet balance">
                              <ActionIcon variant="light" color="yellow" loading={retryingId === d.id}
                                onClick={() => retryDomainAction(d)}>
                                <IconWallet size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('domains.transfer') && (
                            <Tooltip label="Transfer code">
                              <ActionIcon variant="light" color="orange" onClick={() => revealAuthInfo(d)}>
                                <IconKey size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          <Tooltip label="Registry log">
                            <ActionIcon variant="light" onClick={() => setLogsFor(d)}>
                              <IconHistory size={15} />
                            </ActionIcon>
                          </Tooltip>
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

      <Group justify="space-between" align="center">
        <Group gap={6}>
          <Text size="xs" c="dimmed">Rows per page</Text>
          <Select size="xs" w={80} value={perPage} allowDeselect={false}
            onChange={(v) => { setPerPage(v ?? '20'); setPage(1); }}
            data={['20', '50', '100']} />
          <Text size="xs" c="dimmed">of {totalDomains}</Text>
        </Group>
        {lastPage > 1 && <Pagination value={page} onChange={setPage} total={lastPage} size="sm" />}
      </Group>

      <OrderWizard
        opened={wizardOpen} prefillName={wizardName} prefillExisting={wizardExisting}
        onClose={() => { setWizardOpen(false); setWizardExisting(undefined); }}
      />
      {registryGapOpen && (
        <RegistryGapModal
          onClose={() => setRegistryGapOpen(false)}
          onAdd={(name, expiresAt) => {
            setRegistryGapOpen(false);
            setWizardName(name);
            setWizardExisting({ expiresAt });
            setWizardOpen(true);
          }}
        />
      )}
      {nameComOpen && <NameComManager opened initialTab={nameComTab} onClose={() => setNameComOpen(false)} />}
      {bulkRun && <NameComBulkRunModal kind={bulkRun} onClose={() => setBulkRun(null)}
        onDone={() => { qc.invalidateQueries({ queryKey: ['domains'] }); qc.invalidateQueries({ queryKey: ['domain-stats'] }); }} />}
      {ncRegister && <NameComRegisterModal domainId={ncRegister.id} domainName={ncRegister.name} onClose={() => setNcRegister(null)} />}

      <RenewModal domain={renewFor} onClose={() => setRenewFor(null)} />

      <AssignHostingModal domain={assignHostingFor} onClose={() => setAssignHostingFor(null)} />

      {registryCheckFor && <RegistryCheckModal domain={registryCheckFor} onClose={() => setRegistryCheckFor(null)} />}

      <Drawer opened={!!viewInvoiceId} onClose={() => setViewInvoiceId(null)} title="Invoice" size="xl" position="right">
        {viewInvoiceDoc ? (
          <DocumentView document={viewInvoiceDoc} onRefresh={refetchViewInvoice} onClose={() => setViewInvoiceId(null)} />
        ) : (
          <Center p="xl"><Loader size="sm" /></Center>
        )}
      </Drawer>

      <ConfirmManualModal domain={confirmManualFor} onClose={() => setConfirmManualFor(null)} />

      <ConfirmManualRenewalModal domain={confirmRenewalFor} onClose={() => setConfirmRenewalFor(null)} />

      <Drawer opened={!!logsFor} onClose={() => setLogsFor(null)}
        title={<Text fw={700}>{logsFor?.name ?? ''}</Text>} position="right" size="md">
        {logsFor && (
          <Stack gap="md">
            <Paper withBorder p="sm" radius="md">
              <Stack gap={6}>
                <Group justify="space-between">
                  <Text size="sm" c="dimmed">Client</Text>
                  <Text size="sm" fw={500}>{logsFor.client?.name ?? '—'}</Text>
                </Group>
                <Group justify="space-between">
                  <Text size="sm" c="dimmed">Status</Text>
                  <Badge size="sm" color={DOMAIN_STATUS_COLORS[logsFor.status]} variant="light">{logsFor.status}</Badge>
                </Group>
                <Group justify="space-between">
                  <Text size="sm" c="dimmed">Registered</Text>
                  <Text size="sm">{logsFor.registered_at ? dayjs(logsFor.registered_at).format('D MMM YYYY') : '—'}</Text>
                </Group>
                <Group justify="space-between">
                  <Text size="sm" c="dimmed">Expires</Text>
                  <Text size="sm">{logsFor.expires_at ? dayjs(logsFor.expires_at).format('D MMM YYYY') : '—'}</Text>
                </Group>
                <Group justify="space-between">
                  <Text size="sm" c="dimmed">Auto-renew</Text>
                  <Text size="sm">{logsFor.auto_renew ? 'On (wallet-funded)' : 'Off'}</Text>
                </Group>
                <Group justify="space-between">
                  <Text size="sm" c="dimmed">Sponsoring registrar</Text>
                  <Text size="sm">{logsFor.meta?.sponsoring_registrar ?? (logsFor.meta?.unmanaged ? 'unmanaged gTLD' : 'unconfirmed')}</Text>
                </Group>
                <Group justify="space-between">
                  <Text size="sm" c="dimmed">SSL</Text>
                  <Text size="sm">
                    {logsFor.meta?.ssl_valid
                      ? `Valid${logsFor.meta?.ssl_issuer ? ` (${logsFor.meta.ssl_issuer})` : ''} until ${logsFor.meta?.ssl_expires_at ?? '?'}`
                      : 'None detected'}
                  </Text>
                </Group>
                {logsFor.meta?.last_synced_at && (
                  <Group justify="space-between">
                    <Text size="sm" c="dimmed">Last registry sync</Text>
                    <Text size="sm">{dayjs(logsFor.meta.last_synced_at).format('D MMM YYYY HH:mm')}</Text>
                  </Group>
                )}
              </Stack>
            </Paper>
            <Text size="sm" fw={700}>Activity</Text>
            <DomainLogsList domainId={logsFor.id} />
          </Stack>
        )}
      </Drawer>

      <Modal opened={!!authInfoFor} onClose={() => setAuthInfoFor(null)}
        title={`Transfer code — ${authInfoFor?.domain.name}`} centered>
        {authInfoFor?.code ? (
          <Group>
            <Code fz="md">{authInfoFor.code}</Code>
            <CopyButton value={authInfoFor.code}>
              {({ copied, copy }) => (
                <Button size="xs" variant="light" color={copied ? 'green' : 'blue'}
                  leftSection={<IconCopy size={13} />} onClick={copy}>
                  {copied ? 'Copied' : 'Copy'}
                </Button>
              )}
            </CopyButton>
          </Group>
        ) : authInfoFor?.sentInfo ? (
          <Text size="sm" c="teal">
            {authInfoFor.sentInfo.message}
            {authInfoFor.sentInfo.hint && <> Check <b>{authInfoFor.sentInfo.hint}</b>.</>}
          </Text>
        ) : (
          <Text size="sm" c="dimmed">No transfer code available for this domain.</Text>
        )}
        <Text size="xs" c="dimmed" mt="sm">This access is recorded in the domain's registry log.</Text>
      </Modal>
    </Stack>
  );
}

// ── Register / Transfer wizard ─────────────────────────────────────────────────

function WhoisLine({ label, value }: { label: string; value: string | null }) {
  if (!value) return null;
  return (
    <Text size="sm"><Text span c="dimmed" size="xs" fw={600}>{label}: </Text>{value}</Text>
  );
}

/** Per-domain live TZNIC registry check — same WHOIS result shown in the search tab, but for a domain already tracked here, so staff can compare against our own record before marking it Verified. */
function RegistryCheckModal({ domain, onClose }: { domain: DomainRecord; onClose: () => void }) {
  const { data, isLoading, error } = useQuery({
    queryKey: ['domain-whois-check', domain.name],
    queryFn: () => whoisDomain(domain.name),
  });
  const r: WhoisResult | undefined = data?.data?.data;

  return (
    <Modal opened onClose={onClose} title={`Registry check — ${domain.name}`} size="md" centered>
      {isLoading ? (
        <Center p="lg"><Loader size="sm" /></Center>
      ) : error ? (
        <Alert color="red" variant="light">Could not reach the registry. Try again shortly.</Alert>
      ) : !r?.found ? (
        <Alert color="orange" variant="light" title="Not found at the registry">
          MoBilling tracks this domain, but TZNIC's own WHOIS has no record of it — it may have
          genuinely lapsed/been deleted there even though our status still says "{domain.status}".
        </Alert>
      ) : (
        <Stack gap="xs">
          <Group gap="xs">
            {r.statuses.map((s) => (
              <Badge key={s} size="sm" variant="light" color={/expired|delete|hold|blocked/i.test(s) ? 'red' : 'gray'}>{s}</Badge>
            ))}
            {r.registrar && (r.is_ours ? (
              <Badge color="teal" variant="filled" leftSection={<IconShieldCheck size={12} />}>Your registrar · {r.registrar}</Badge>
            ) : (
              <Badge color="gray" variant="light">Registrar: {r.registrar}</Badge>
            ))}
          </Group>
          <SimpleGrid cols={2} spacing={4}>
            <WhoisLine label="Registrant" value={r.registrant} />
            <WhoisLine label="Registered" value={r.registered} />
            <WhoisLine label="Expires (registry)" value={r.expire} />
            <WhoisLine label="Last changed" value={r.changed} />
          </SimpleGrid>
          {domain.expires_at && r.expire && (
            <Alert
              color={dayjs(domain.expires_at).format('YYYY-MM-DD') === dayjs(r.expire).format('YYYY-MM-DD') ? 'teal' : 'orange'}
              variant="light" p="xs"
            >
              Our record: {dayjs(domain.expires_at).format('D MMM YYYY')} — {dayjs(domain.expires_at).format('YYYY-MM-DD') === dayjs(r.expire).format('YYYY-MM-DD') ? 'matches the registry.' : "doesn't match the registry."}
            </Alert>
          )}
          {r.nameservers.length > 0 && (
            <div>
              <Text size="xs" c="dimmed" fw={600}>Nameservers</Text>
              <Group gap={6} mt={2}>
                {r.nameservers.map((ns) => <Badge key={ns} variant="outline" color="gray" radius="sm">{ns}</Badge>)}
              </Group>
            </div>
          )}
        </Stack>
      )}
    </Modal>
  );
}

/** .tz domain search + WHOIS, live from the TZNIC registry (whois.tznic.or.tz). */
function DomainLookup({ canRegister, onRegister, onOrderName }: { canRegister: boolean; onRegister: () => void; onOrderName: (name: string) => void }) {
  const [name, setName] = useState('');
  const [showRaw, setShowRaw] = useState(false);

  const lookup = useMutation({
    mutationFn: (n: string) => whoisDomain(n),
    onError: (e) => notifications.show({
      message: (e as { response?: { data?: { message?: string } } })?.response?.data?.message ?? 'Lookup failed.',
      color: 'red',
    }),
  });
  const r: WhoisResult | undefined = lookup.data?.data?.data;
  const submit = () => { const n = name.trim(); if (n) { setShowRaw(false); lookup.mutate(n); } };

  return (
    <Stack gap="md">
    <Paper withBorder radius="md" p="md">
      <Group gap="xs" mb="xs">
        <IconSearch size={16} />
        <Text fw={600} size="sm">Find a domain — popular extensions</Text>
      </Group>
      <DomainSuggestPanel staff suggest={suggestDomains} actionLabel={canRegister ? 'Register' : 'Select'}
        onSelect={(row) => { if (canRegister) onOrderName(row.name); }} />
      <Text size="xs" c="dimmed" mt={6}>Type a name (or name plus extension) to see it across the popular extensions on sale. Extensions marked "Not on sale" can be enabled in Settings &gt; Domains &gt; Name.com &gt; TLDs &amp; pricing.</Text>
    </Paper>
    <Paper withBorder radius="md" p="md">
      <Group gap="xs" mb="xs">
        <IconSearch size={16} />
        <Text fw={600} size="sm">Domain lookup — .tz WHOIS</Text>
      </Group>
      <Group gap="xs" wrap="nowrap">
        <TextInput style={{ flex: 1 }} placeholder="example.co.tz" value={name}
          onChange={(e) => setName(e.currentTarget.value)}
          onKeyDown={(e) => { if (e.key === 'Enter') submit(); }} />
        <Button leftSection={<IconSearch size={16} />} loading={lookup.isPending} onClick={submit}>Look up</Button>
      </Group>
      <Text size="xs" c="dimmed" mt={4}>Live from the TZNIC registry (whois.tznic.or.tz). Enter any .tz domain.</Text>

      {r && (!r.found ? (
        <Alert color="green" variant="light" mt="md" title={`${r.domain} — available`}>
          <Group gap="sm">
            <Text size="sm">Not registered at the registry.</Text>
            {canRegister && <Button size="compact-sm" variant="light" onClick={onRegister}>Register it</Button>}
          </Group>
        </Alert>
      ) : (
        <Paper withBorder radius="md" p="sm" mt="md">
          <Group justify="space-between" wrap="wrap" mb="xs">
            <Group gap="xs">
              <IconWorld size={16} />
              <Text fw={700}>{r.domain}</Text>
              {r.statuses.map((s) => (
                <Badge key={s} size="sm" variant="light" color={/expired|delete|hold|blocked/i.test(s) ? 'red' : 'gray'}>{s}</Badge>
              ))}
            </Group>
            {r.registrar && (r.is_ours ? (
              <Badge color="teal" variant="filled" leftSection={<IconShieldCheck size={12} />}>Your registrar · {r.registrar}</Badge>
            ) : (
              <Badge color="gray" variant="light">Registrar: {r.registrar}</Badge>
            ))}
          </Group>
          <SimpleGrid cols={{ base: 1, sm: 2 }} spacing={4}>
            <WhoisLine label="Registrant" value={r.registrant} />
            <WhoisLine label="Registered" value={r.registered} />
            <WhoisLine label="Expires" value={r.expire} />
            <WhoisLine label="Last changed" value={r.changed} />
          </SimpleGrid>
          {r.nameservers.length > 0 && (
            <div style={{ marginTop: 8 }}>
              <Text size="xs" c="dimmed" fw={600}>Nameservers</Text>
              <Group gap={6} mt={2}>
                {r.nameservers.map((ns) => <Badge key={ns} variant="outline" color="gray" radius="sm">{ns}</Badge>)}
              </Group>
            </div>
          )}
          <Button size="compact-xs" variant="subtle" color="gray" mt="sm" onClick={() => setShowRaw((v) => !v)}>
            {showRaw ? 'Hide raw WHOIS' : 'Raw WHOIS'}
          </Button>
          <Collapse in={showRaw}>
            <Code block mt="xs" style={{ fontSize: 12, maxHeight: 320, overflow: 'auto' }}>{r.raw}</Code>
          </Collapse>
        </Paper>
      ))}
    </Paper>
    </Stack>
  );
}

function RegistryGapModal({ onClose, onAdd }: { onClose: () => void; onAdd: (name: string, expiresAt: string | null) => void }) {
  const { data, isLoading, isError, error } = useQuery({
    queryKey: ['domain-registry-gap'],
    queryFn: getDomainRegistryGap,
  });
  const rows = data?.data?.data ?? [];
  const total = data?.data?.total_at_registry;

  return (
    <Modal opened onClose={onClose} title="Domains at TZNIC not tracked here" size="lg" centered>
      <Stack gap="sm">
        <Text size="sm" c="dimmed">
          Checks every domain the TZNIC/FRED registrant account (REG-MOINFOTECH) actually owns against our own
          records — anything listed below exists at the registry but has no row here yet (e.g. registered
          directly at TZNIC, or imported incompletely).
        </Text>
        {isLoading ? (
          <Center py="lg"><Loader /></Center>
        ) : isError ? (
          <Alert color="red">{(error as any)?.response?.data?.message ?? 'Could not reach the registry.'}</Alert>
        ) : rows.length === 0 ? (
          <Alert color="green">All {total} domains at the registry are already tracked here — nothing missing.</Alert>
        ) : (
          <>
            <Text size="sm">{rows.length} of {total} registry domains are missing here:</Text>
            <Table.ScrollContainer minWidth={500}>
              <Table striped highlightOnHover>
                <Table.Thead>
                  <Table.Tr><Table.Th>Domain</Table.Th><Table.Th>Expires</Table.Th><Table.Th /></Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {rows.map((r) => (
                    <Table.Tr key={r.name}>
                      <Table.Td>{r.name}</Table.Td>
                      <Table.Td>{r.expires_at ? dayjs(r.expires_at).format('D MMM YYYY') : '—'}</Table.Td>
                      <Table.Td>
                        <Button size="xs" variant="light" onClick={() => onAdd(r.name, r.expires_at)}>Add & assign client</Button>
                      </Table.Td>
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
            </Table.ScrollContainer>
          </>
        )}
      </Stack>
    </Modal>
  );
}

function OrderWizard({ opened, onClose, prefillName = '', prefillExisting }: {
  opened: boolean; onClose: () => void; prefillName?: string;
  /** Jump straight to "Add existing domain" pre-filled from a registry lookup, e.g. the TZNIC-gap check. */
  prefillExisting?: { expiresAt?: string | null };
}) {
  const qc = useQueryClient();
  const [action, setAction] = useState<'register' | 'transfer' | 'existing'>('register');
  const [name, setName] = useState('');
  const [checked, setChecked] = useState<DomainCheckResult | null>(null);
  const [checking, setChecking] = useState(false);
  const [clientId, setClientId] = useState<string | null>(null);
  const [years, setYears] = useState<number>(1);
  const [authInfo, setAuthInfo] = useState('');
  const [existingRegistrar, setExistingRegistrar] = useState<'tznic' | 'external'>('external');
  const [existingExpiry, setExistingExpiry] = useState<Date | null>(null);
  const [existingNotes, setExistingNotes] = useState('');
  const [withHosting, setWithHosting] = useState(false);
  const [hostingProductId, setHostingProductId] = useState<string | null>(null);

  const { data: hostingProductsData } = useQuery({
    queryKey: ['hosting-products-for-existing-domain'],
    queryFn: () => getProductServices({ active_only: true, per_page: 200 }),
    enabled: opened && action === 'existing' && withHosting,
  });
  const hostingProductOptions = ((hostingProductsData as any)?.data?.data ?? [])
    .filter((p: any) => p.category === 'Web Hosting' || p.category === 'Business E-mail')
    .map((p: any) => ({ value: p.id, label: `${p.name} — ${p.category}` }));

  useEffect(() => {
    if (!opened || !prefillName) return;
    setName(prefillName);
    setChecked(null);
    if (prefillExisting) {
      setAction('existing');
      setExistingRegistrar('tznic');
      setExistingExpiry(prefillExisting.expiresAt ? dayjs(prefillExisting.expiresAt).toDate() : null);
      setExistingNotes('Found at TZNIC registry, not previously tracked here.');
    } else {
      setAction('register');
    }
  }, [opened, prefillName, prefillExisting]);

  const { data: clientsData } = useQuery({
    queryKey: ['clients-for-domains'],
    queryFn: () => getClients({ per_page: 200 }),
    enabled: opened,
  });
  const clientOptions = (clientsData?.data?.data ?? []).map((c: any) => ({ value: c.id, label: c.name }));

  const doCheck = async () => {
    if (!name.trim()) return;
    setChecking(true);
    setChecked(null);
    try {
      const res = await checkDomain(name.trim().toLowerCase());
      setChecked(res.data);
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Check failed.', color: 'red' });
    } finally {
      setChecking(false);
    }
  };

  const orderMutation = useMutation({
    mutationFn: () => orderDomain({
      name: name.trim().toLowerCase(),
      client_id: clientId!,
      years,
      action: action as 'register' | 'transfer',
      auth_info: action === 'transfer' ? authInfo : undefined,
    }),
    onSuccess: (res: any) => {
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ title: 'Order created', message: res?.data?.message, color: 'green', autoClose: 8000 });
      handleClose();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Order failed.', color: 'red',
    }),
  });

  const addExistingMutation = useMutation({
    mutationFn: () => addExistingDomain({
      name: name.trim().toLowerCase(),
      client_id: clientId!,
      registrar: existingRegistrar,
      expires_at: existingExpiry ? dayjs(existingExpiry).format('YYYY-MM-DD') : undefined,
      notes: existingNotes || undefined,
      hosting_product_id: withHosting && hostingProductId ? hostingProductId : undefined,
    }),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ title: 'Domain added', message: res.data.message, color: 'green', autoClose: 8000 });
      handleClose();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Could not add the domain.', color: 'red',
    }),
  });

  const handleClose = () => {
    setName(''); setChecked(null); setClientId(null); setYears(1); setAuthInfo('');
    setExistingRegistrar('external'); setExistingExpiry(null); setExistingNotes('');
    setWithHosting(false); setHostingProductId(null);
    onClose();
  };

  const pricing = checked?.pricing;
  const unit = action === 'register' ? pricing?.register_price : action === 'transfer' ? pricing?.transfer_price : undefined;
  const canSubmit = action === 'existing'
    ? !!(clientId && name.trim() && (!withHosting || hostingProductId))
    : clientId && checked && pricing && (action === 'transfer' ? authInfo.trim().length > 0 : checked.available);

  return (
    <Modal opened={opened} onClose={handleClose} title="Register / Transfer / Add Domain" centered size="lg">
      <Stack gap="sm">
        <Select label="Action" value={action}
          onChange={(v) => { setAction((v as any) ?? 'register'); setChecked(null); }}
          data={[
            { value: 'register', label: 'Register new domain' },
            { value: 'transfer', label: 'Transfer in (from another registrar)' },
            { value: 'existing', label: 'Add existing domain (already registered — just track it)' },
          ]} />

        <Group align="flex-end" gap="xs">
          <TextInput label="Domain name" placeholder="example.co.tz" style={{ flex: 1 }}
            value={name} onChange={(e) => { setName(e.currentTarget.value); setChecked(null); }} />
          {action !== 'existing' && (
            <Button variant="light" loading={checking} onClick={doCheck} disabled={!name.trim()}>
              Check
            </Button>
          )}
        </Group>

        {action !== 'existing' && checked && (
          <Alert
            color={action === 'transfer' ? 'blue' : checked.available ? 'green' : 'red'}
            icon={checked.available ? <IconCheck size={16} /> : <IconX size={16} />}
          >
            {action === 'register'
              ? (checked.available
                  ? `${checked.name} is available!${checked.reason ? ` (${checked.reason})` : ''}`
                  : `${checked.name} is not available${checked.reason ? ` — ${checked.reason}` : ''}`)
              : (checked.available
                  ? `${checked.name} is not registered — nothing to transfer.`
                  : `${checked.name} is registered — transfer possible with its auth code.`)}
            {pricing === null && (
              <Text size="xs" mt={4}>⚠ No pricing configured for this TLD — add it in Settings → Domains first.</Text>
            )}
          </Alert>
        )}

        <Select label="Client" placeholder="Who is this domain for?" searchable required
          data={clientOptions} value={clientId} onChange={setClientId} />

        {action === 'existing' ? (
          <>
            <Select label="Currently registered at" required value={existingRegistrar}
              onChange={(v) => setExistingRegistrar((v as 'tznic' | 'external') ?? 'external')}
              data={[
                { value: 'tznic', label: 'TZNIC / our registrar (already sponsored, just wasn’t tracked here)' },
                { value: 'external', label: 'External / another registrar (GoDaddy, Namecheap, etc.)' },
              ]} />
            <Group grow>
              <DateInput label="Expiry date (optional)" placeholder="Pick a date" clearable
                value={existingExpiry} onChange={(v) => setExistingExpiry(v as unknown as Date | null)} />
              <TextInput label="Notes (optional)" placeholder="e.g. registrar name, reference"
                value={existingNotes} onChange={(e) => setExistingNotes(e.currentTarget.value)} />
            </Group>
            <Checkbox label="This client also already has a hosting/email plan for this domain — track it too"
              checked={withHosting} onChange={(e) => { setWithHosting(e.currentTarget.checked); if (!e.currentTarget.checked) setHostingProductId(null); }} />
            {withHosting && (
              <Select label="Hosting / email plan" placeholder="Choose the plan" searchable required
                data={hostingProductOptions} value={hostingProductId} onChange={setHostingProductId} />
            )}
            <Alert color="gray" variant="light">
              This only records the domain{withHosting ? ' and plan' : ''} against the client for tracking/renewal
              reminders — no invoice is created and nothing changes at the registry{withHosting ? ' or hosting server' : ''}.
            </Alert>
          </>
        ) : (
          <Group grow>
            <NumberInput label="Years" min={pricing?.years_min ?? 1} max={pricing?.years_max ?? 10}
              value={years} onChange={(v) => setYears(Number(v) || 1)} />
            {action === 'transfer' && (
              <TextInput label="Auth-info (transfer code)" required
                value={authInfo} onChange={(e) => setAuthInfo(e.currentTarget.value)} />
            )}
          </Group>
        )}

        {action !== 'existing' && pricing && unit !== undefined && (
          <Paper withBorder p="sm" radius="md">
            <Group justify="space-between">
              <Text size="sm">{years} year(s) × {formatCurrency(unit)}</Text>
              <Text fw={700}>{formatCurrency(unit * years)}</Text>
            </Group>
            <Text size="xs" c="dimmed" mt={4}>
              An invoice is created now; the domain is {action === 'register' ? 'registered' : 'transferred'} at
              the registry automatically after the invoice is paid.
            </Text>
          </Paper>
        )}

        <Group justify="flex-end">
          <Button variant="default" onClick={handleClose}>Cancel</Button>
          <Button
            disabled={!canSubmit}
            loading={action === 'existing' ? addExistingMutation.isPending : orderMutation.isPending}
            onClick={() => (action === 'existing' ? addExistingMutation.mutate() : orderMutation.mutate())}
          >
            {action === 'existing' ? 'Add Domain' : 'Create Order & Invoice'}
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

// ── Renew modal ────────────────────────────────────────────────────────────────

function RenewModal({ domain, onClose }: { domain: DomainRecord | null; onClose: () => void }) {
  const qc = useQueryClient();
  const [years, setYears] = useState(1);

  const mutation = useMutation({
    mutationFn: () => renewDomain(domain!.id, years),
    onSuccess: (res: any) => {
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ title: 'Renewal invoice created', message: res?.data?.message, color: 'green', autoClose: 8000 });
      onClose();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Renewal failed.', color: 'red',
    }),
  });

  return (
    <Modal opened={!!domain} onClose={onClose} title={`Renew ${domain?.name}`} centered>
      <Stack>
        <NumberInput label="Years" min={1} max={10} value={years} onChange={(v) => setYears(Number(v) || 1)} />
        {domain?.total_charge != null && (
          <Alert color="blue" variant="light" p="xs">
            At today's pricing, the next renewal (1 year, domain{domain.hosting_plans.length > 0 ? ' + hosting/email' : ''}) comes
            to <b>{formatCurrency(domain.total_charge)}</b>{domain.charge_breakdown ? ` (${domain.charge_breakdown})` : ''}.
            {years > 1 ? ` For ${years} years, roughly ${formatCurrency(domain.total_charge * years)}.` : ''}
          </Alert>
        )}
        {domain?.hosting_plan && !domain.auto_renew && (
          <Alert color="teal" variant="light" p="xs">
            Has a tracked hosting plan: <b>{domain.hosting_plan.name}</b>
            {domain.hosting_plan.expire_date ? ` (expires ${dayjs(domain.hosting_plan.expire_date).format('D MMM YYYY')})` : ''}.
            {' '}If it's due, it will be bundled into this same invoice.
          </Alert>
        )}
        {domain?.auto_renew && domain.hosting_plan && (
          <Alert color="yellow" variant="light" p="xs">
            Auto-renew is on for this domain — hosting is never bundled in automatically
            (the wallet payment that follows is for the domain alone).
          </Alert>
        )}
        <Text size="xs" c="dimmed">
          Creates a renewal invoice; the registry renewal runs automatically once it is paid.
        </Text>
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="green" loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Create Renewal Invoice
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function AssignHostingModal({ domain, onClose }: { domain: DomainRecord | null; onClose: () => void }) {
  const qc = useQueryClient();
  const [productId, setProductId] = useState<string | null>(null);
  const [expiresAt, setExpiresAt] = useState<Date | null>(null);

  useEffect(() => {
    if (domain) {
      setProductId(null);
      setExpiresAt(domain.expires_at ? dayjs(domain.expires_at).toDate() : null);
    }
  }, [domain]);

  const { data: productsData } = useQuery({
    queryKey: ['hosting-products-for-assign'],
    queryFn: () => getProductServices({ active_only: true, per_page: 200 }),
    enabled: !!domain,
  });
  const productOptions = ((productsData as any)?.data?.data ?? [])
    .filter((p: any) => p.category === 'Web Hosting' || p.category === 'Business E-mail')
    .map((p: any) => ({ value: p.id, label: `${p.name} — ${p.category} (${formatCurrency(p.price)})` }));

  const mutation = useMutation({
    mutationFn: () => assignHostingToDomain(domain!.id, {
      product_id: productId!,
      expires_at: expiresAt ? dayjs(expiresAt).format('YYYY-MM-DD') : undefined,
    }),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ title: 'Hosting plan tracked', message: res.data.message, color: 'green', autoClose: 8000 });
      onClose();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Could not assign hosting.', color: 'red',
    }),
  });

  return (
    <Modal opened={!!domain} onClose={onClose} title={`Assign hosting — ${domain?.name}`} centered>
      <Stack>
        <Select label="Hosting / email plan" placeholder="Choose the plan the client already has" searchable required
          data={productOptions} value={productId} onChange={setProductId} />
        <DateInput label="Expiry date (optional)" placeholder="Defaults to the domain's own expiry" clearable
          value={expiresAt} onChange={(v) => setExpiresAt(v as unknown as Date | null)} />
        <Text size="xs" c="dimmed">
          This only records the plan against the client for tracking/renewal reminders — no invoice is
          created and nothing changes on the hosting server.
        </Text>
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="cyan" disabled={!productId} loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Track Plan
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function ConfirmManualModal({ domain, onClose }: { domain: DomainRecord | null; onClose: () => void }) {
  const qc = useQueryClient();
  const [registeredAt, setRegisteredAt] = useState<Date | null>(new Date());
  const [expiresAt, setExpiresAt] = useState<Date | null>(null);

  const mutation = useMutation({
    mutationFn: () => confirmManualRegistration(domain!.id, {
      registered_at: dayjs(registeredAt).format('YYYY-MM-DD'),
      expires_at: dayjs(expiresAt).format('YYYY-MM-DD'),
    }),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ title: 'Domain activated', message: res.data.message, color: 'green' });
      onClose();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Could not confirm registration.', color: 'red',
    }),
  });

  return (
    <Modal opened={!!domain} onClose={onClose} title={`Mark ${domain?.name} as registered`} centered>
      <Stack>
        <Text size="xs" c="dimmed">
          No registrar integration exists for this TLD — the invoice is paid, so this just records
          what actually happened when you registered it yourself at your registrar.
        </Text>
        <DateInput label="Registered on" required value={registeredAt} onChange={(v) => setRegisteredAt(v as unknown as Date)} />
        <DateInput label="Expires on" required value={expiresAt} onChange={(v) => setExpiresAt(v as unknown as Date)} />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="teal" disabled={!registeredAt || !expiresAt} loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Mark as Registered
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function ConfirmManualRenewalModal({ domain, onClose }: { domain: DomainRecord | null; onClose: () => void }) {
  const qc = useQueryClient();
  const [expiresAt, setExpiresAt] = useState<Date | null>(null);

  const mutation = useMutation({
    mutationFn: () => confirmManualRenewal(domain!.id, {
      expires_at: dayjs(expiresAt).format('YYYY-MM-DD'),
    }),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['domains'] });
      notifications.show({ title: 'Domain renewed', message: res.data.message, color: 'green' });
      onClose();
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Could not confirm renewal.', color: 'red',
    }),
  });

  return (
    <Modal opened={!!domain} onClose={onClose} title={`Mark ${domain?.name} as renewed`} centered>
      <Stack>
        <Text size="xs" c="dimmed">
          No registrar integration exists for this TLD — the renewal invoice is paid, so this just records
          the new expiry date after you renewed it yourself at your registrar.
        </Text>
        <DateInput label="New expiry date" required value={expiresAt} onChange={(v) => setExpiresAt(v as unknown as Date)} />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="teal" disabled={!expiresAt} loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Mark as Renewed
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

// ── Logs ───────────────────────────────────────────────────────────────────────

function DomainLogsList({ domainId }: { domainId: string }) {
  const { data, isLoading } = useQuery({
    queryKey: ['domain-logs', domainId],
    queryFn: () => getDomainLogs(domainId),
  });
  const logs: DomainLogRow[] = data?.data?.data ?? [];

  if (isLoading) return <Center py="md"><Loader size="sm" /></Center>;
  if (!logs.length) return <Text c="dimmed" size="sm">No log entries yet.</Text>;

  return (
    <Stack gap="xs">
      {logs.map((l) => (
        <Paper key={l.id} withBorder p="xs" radius="sm">
          <Group justify="space-between" wrap="nowrap">
            <Group gap="xs">
              <Badge size="xs" color={l.status === 'success' ? 'green' : 'red'} variant="light">{l.status}</Badge>
              <Text size="sm">{describeDomainAction(l.action)}</Text>
            </Group>
            <Text size="xs" c="dimmed">{dayjs(l.created_at).format('D MMM YYYY HH:mm')}</Text>
          </Group>
          {l.error && <Text size="xs" c="red" mt={4}>{l.error}</Text>}
        </Paper>
      ))}
    </Stack>
  );
}


function TransferRequestModal({ opened, onClose, credit, onDone }: {
  opened: boolean; onClose: () => void; credit: RegistrarCredit | undefined; onDone: () => void;
}) {
  const [fromZone, setFromZone] = useState<string | null>(null);
  const [toZone, setToZone] = useState<string | null>(null);
  const [amount, setAmount] = useState<number | ''>('');
  const [notes, setNotes] = useState('');
  const [email, setEmail] = useState<TransferEmail | null>(null);

  const funded = (credit?.zones ?? []).filter((z) => z.credit > 0);
  const fromBalance = funded.find((z) => z.zone === fromZone)?.credit ?? 0;
  const allZones = (credit?.zones ?? []).map((z) => z.zone);

  const mutation = useMutation({
    mutationFn: () => createCreditTransfer({ from_zone: fromZone!, to_zone: toZone!, amount: Number(amount), notes: notes || undefined }),
    onSuccess: (res) => {
      setEmail(res.data.email);
      notifications.show({ message: res.data.message, color: 'green', autoClose: 9000 });
      onDone();
    },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Could not create request.', color: 'red' }),
  });

  const reset = () => { setFromZone(null); setToZone(null); setAmount(''); setNotes(''); setEmail(null); };
  const close = () => { reset(); onClose(); };

  const canSubmit = fromZone && toZone && fromZone !== toZone && Number(amount) > 0 && Number(amount) <= fromBalance;

  return (
    <Modal opened={opened} onClose={close} title="Request Zone Credit Transfer" centered>
      {email ? (
        <Stack gap="sm">
          <Alert color="blue" variant="light">
            Request logged as <b>pending</b>. TZNIC has no API for zone transfers — send them this email; the
            balance updates after they process it, then click "Mark Done".
          </Alert>
          <Text size="sm" fw={600}>To: {email.to}</Text>
          <Text size="sm" fw={600}>Subject: {email.subject}</Text>
          <Paper withBorder p="xs" radius="sm" style={{ whiteSpace: 'pre-wrap', fontSize: 13 }}>{email.body}</Paper>
          <Group justify="flex-end">
            <CopyButton value={`${email.subject}\n\n${email.body}`}>
              {({ copied, copy }) => (
                <Button size="xs" variant="light" color={copied ? 'green' : 'blue'}
                  leftSection={<IconCopy size={13} />} onClick={copy}>{copied ? 'Copied' : 'Copy email'}</Button>
              )}
            </CopyButton>
            <Button size="xs" component="a"
              href={`mailto:${email.to}?subject=${encodeURIComponent(email.subject)}&body=${encodeURIComponent(email.body)}`}>
              Open in mail
            </Button>
            <Button size="xs" variant="default" onClick={close}>Done</Button>
          </Group>
        </Stack>
      ) : (
        <Stack gap="sm">
          <Text size="xs" c="dimmed">
            Moving credit between zones is a TZNIC-side action. This logs the request and generates the email to send them.
          </Text>
          <Group grow>
            <Select label="From zone" placeholder="funded zone" data={funded.map((z) => ({ value: z.zone, label: `.${z.zone} (${z.credit.toLocaleString()})` }))}
              value={fromZone} onChange={setFromZone} searchable />
            <Select label="To zone" placeholder="zone" data={allZones.filter((z) => z !== fromZone).map((z) => ({ value: z, label: `.${z}` }))}
              value={toZone} onChange={setToZone} searchable />
          </Group>
          <NumberInput label="Amount (TZS)" min={1} max={fromBalance || undefined} value={amount}
            onChange={(v) => setAmount(v === '' ? '' : Number(v))}
            description={fromZone ? `Available in .${fromZone}: ${fromBalance.toLocaleString()}` : undefined}
            thousandSeparator="," />
          <TextInput label="Notes (optional)" value={notes} onChange={(e) => setNotes(e.currentTarget.value)} />
          <Group justify="flex-end">
            <Button variant="default" onClick={close}>Cancel</Button>
            <Button disabled={!canSubmit} loading={mutation.isPending} onClick={() => mutation.mutate()}>
              Create Request
            </Button>
          </Group>
        </Stack>
      )}
    </Modal>
  );
}
