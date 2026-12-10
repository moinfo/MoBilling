import { useEffect, useState } from 'react';
import {
  Stack, Paper, Title, Text, Group, Button, Select, Table, Badge, Grid, TextInput,
  NumberInput, PasswordInput, SegmentedControl, Menu, Textarea,
  Tooltip, Loader, Center, Box, Modal, Alert, Code, CopyButton,
} from '@mantine/core';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { modals } from '@mantine/modals';
import { notifications } from '@mantine/notifications';
import { DateInput } from '@mantine/dates';
import dayjs from 'dayjs';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
  IconLock, IconLockOpen, IconExternalLink, IconChevronDown,
  IconFileInvoice, IconArrowsUpDown, IconUserShare, IconTrash, IconExchange,
  IconRefresh, IconDeviceFloppy, IconMail, IconMailForward, IconKey, IconCopy,
  IconMessage, IconBrandWhatsapp, IconEye, IconAlertTriangle,
} from '@tabler/icons-react';
import { getClients, getClientCommunications, ClientCommunicationLog } from '../api/clients';
import {
  getClientServices, getServiceDetail, updateService, changeHostingPassword, changeHostingContactEmail,
  clearBandwidthSuspension, revertPayLaterUpgrade, refreshHostingUsage, provisionSubscription, suspendHosting, unsuspendHosting,
  terminateHosting, changeHostingPackage, getHostingSso, getServerPackages,
  getUpgradeOptions, applyUpgrade, resendWelcomeEmail, sendClientMessage, resetPasswordAndWelcome,
  transferServiceOwnership,
  ServiceListItem, ServiceDetail, UpgradePlan,
} from '../api/hosting';
import { deleteClientSubscription } from '../api/clientSubscriptions';

const statusColor: Record<string, string> = {
  pending: 'blue', active: 'green', suspended: 'orange',
  terminated: 'gray', cancelled: 'gray', fraud: 'red', failed: 'red',
};

// striped label:field row, WHMCS admin look
function Row({ label, children, alt }: { label: string; children: React.ReactNode; alt?: boolean }) {
  return (
    <Group gap={0} wrap="nowrap" align="stretch"
      style={{ background: alt ? 'var(--mantine-color-default-hover)' : undefined, borderBottom: '1px solid var(--mantine-color-default-border)' }}>
      <Box p={8} w={170} style={{ flexShrink: 0, fontSize: 13, fontWeight: 600, background: 'var(--mantine-color-gray-light)', borderRight: '1px solid var(--mantine-color-default-border)' }}>
        {label}
      </Box>
      <Box p={6} style={{ flex: 1 }}>{children}</Box>
    </Group>
  );
}

export default function ServiceManagement() {
  const navigate = useNavigate();
  const qc = useQueryClient();
  const [searchParams, setSearchParams] = useSearchParams();

  const [clientId, setClientId] = useState<string | null>(searchParams.get('client'));
  const [clientSearch, setClientSearch] = useState('');
  const [subId, setSubId] = useState<string | null>(searchParams.get('service'));
  const [selectPick, setSelectPick] = useState<string | null>(searchParams.get('service'));

  // ── client selector ──
  const { data: clientsData } = useQuery({
    queryKey: ['svc-clients', clientSearch],
    queryFn: () => getClients({ search: clientSearch || undefined, per_page: 50 }),
  });
  const clientOptions = (clientsData?.data?.data ?? []).map((c: any) => ({
    value: c.id,
    label: `${c.name}${c.email ? ` (${c.email})` : ''}`,
  }));

  // ── this client's services ──
  const { data: servicesData, isLoading: loadingServices } = useQuery({
    queryKey: ['client-services', clientId],
    queryFn: () => getClientServices(clientId!),
    enabled: !!clientId,
  });
  const services: ServiceListItem[] = servicesData?.data?.data ?? [];
  const serviceOptions = services.map((s) => ({
    value: s.id, label: `${s.product_name} - ${s.domain ?? '—'} (${s.status})${s.pay_later_due ? ` — upgrade pending payment (due ${s.pay_later_due})` : ''}`,
  }));

  // auto-select first service when a client is picked
  useEffect(() => {
    if (clientId && services.length && !services.find((s) => s.id === subId)) {
      setSelectPick(services[0].id);
      setSubId(services[0].id);
    }
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [clientId, servicesData]);

  useEffect(() => {
    const p: Record<string, string> = {};
    if (clientId) p.client = clientId;
    if (subId) p.service = subId;
    setSearchParams(p, { replace: true });
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [clientId, subId]);

  return (
    <Stack gap="md">
      <Title order={3}>Client Profile — Products / Services</Title>

      <Paper withBorder p="sm" radius="sm">
        <Select
          label="Client"
          placeholder="Search a client by name or email…"
          searchable
          data={clientOptions}
          value={clientId}
          searchValue={clientSearch}
          onSearchChange={setClientSearch}
          onChange={(v) => { setClientId(v); setSubId(null); setSelectPick(null); }}
          nothingFoundMessage="No clients"
          size="sm"
        />
      </Paper>

      {!clientId ? (
        <Paper withBorder p="xl" radius="sm"><Text c="dimmed" ta="center">Select a client to manage their services.</Text></Paper>
      ) : loadingServices ? (
        <Center py="xl"><Loader /></Center>
      ) : services.length === 0 ? (
        <Paper withBorder p="xl" radius="sm"><Text c="dimmed" ta="center">This client has no services.</Text></Paper>
      ) : (
        <>
          <Paper withBorder p="sm" radius="sm">
            <Group align="flex-end" gap="xs" wrap="wrap">
              <Select style={{ flex: 1, minWidth: 280 }} size="sm" label="Service"
                data={serviceOptions} value={selectPick} onChange={setSelectPick} searchable />
              <Button size="sm" variant="default" onClick={() => selectPick && setSubId(selectPick)}>Go</Button>
            </Group>
          </Paper>

          {subId && <ServiceEditor key={subId} subId={subId} onDeleted={() => { setSubId(null); qc.invalidateQueries({ queryKey: ['client-services', clientId] }); }} navigate={navigate}
            onClientChanged={(newClientId) => { setClientId(newClientId); setSelectPick(subId); }} />}
        </>
      )}
    </Stack>
  );
}

function ServiceEditor({ subId, onDeleted, navigate, onClientChanged }: { subId: string; onDeleted: () => void; navigate: (p: string) => void; onClientChanged: (clientId: string) => void }) {
  const qc = useQueryClient();
  const [form, setForm] = useState<Partial<ServiceDetail>>({});
  const [recalc, setRecalc] = useState('no');
  const [busy, setBusy] = useState<string | null>(null);
  const [pwModal, setPwModal] = useState(false);
  const [emailModal, setEmailModal] = useState(false);
  const [bwModal, setBwModal] = useState(false);
  const [upgradeOpen, setUpgradeOpen] = useState(false);
  const [msgOpen, setMsgOpen] = useState(false);
  const [transferOpen, setTransferOpen] = useState(false);
  const [resetPw, setResetPw] = useState<string | null>(null);

  const { data, isLoading } = useQuery({
    queryKey: ['service-detail', subId],
    queryFn: () => getServiceDetail(subId),
  });
  const d = data?.data?.data;

  useEffect(() => { if (d) setForm(d); }, [d]);

  // live WHM packages for this service's server
  const { data: pkgData, isLoading: pkgLoading } = useQuery({
    queryKey: ['server-packages', form.server_id],
    queryFn: () => getServerPackages(form.server_id!),
    enabled: !!form.server_id,
  });
  const pkgList: string[] = pkgData?.data?.data ?? [];
  const pkgOptions = Array.from(new Set([...(form.package ? [form.package] : []), ...pkgList]))
    .map((p) => ({ value: p, label: p }));

  const set = <K extends keyof ServiceDetail>(k: K, v: ServiceDetail[K]) => setForm((f) => ({ ...f, [k]: v }));

  const saveMutation = useMutation({
    mutationFn: () => updateService(subId, {
      product_service_id: form.product_service_id,
      status: form.status,
      domain: form.domain,
      dedicated_ip: form.dedicated_ip,
      username: form.username,
      package: form.package,
      server_id: form.server_id,
      start_date: form.start_date,
      quantity: form.quantity ?? 1,
      first_payment_amount: form.first_payment_amount,
      recurring_amount: form.recurring_amount,
      next_due_date: form.next_due_date,
      termination_date: form.termination_date,
      payment_method: form.payment_method,
      promo_code: form.promo_code,
      recalculate: recalc === 'yes',
    }),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['service-detail', subId] });
      qc.invalidateQueries({ queryKey: ['client-services'] });
      setForm(res.data.data);
      setRecalc('no');
      notifications.show({ message: 'Service saved.', color: 'green' });
    },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Save failed.', color: 'red' }),
  });

  const ha = d?.hosting_account;

  // A suspended account's reason/date only exist in the server's own
  // account summary — not something listing the account locally ever
  // captures. Pull it in automatically the moment we see a suspended
  // account with nothing cached yet, so staff aren't left needing to know
  // to press "Refresh usage" before the reason (or the bandwidth-fix
  // button it gates) shows up at all.
  useEffect(() => {
    if (ha && ha.status === 'suspended' && !ha.suspend_reason && !ha.suspend_time) {
      refreshHostingUsage(ha.id)
        .then(() => qc.invalidateQueries({ queryKey: ['service-detail', subId] }))
        .catch(() => {});
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [ha?.id, ha?.status]);

  // ── module commands ──
  const runModule = async (label: string, fn: () => Promise<any>, confirm = false) => {
    const go = async () => {
      setBusy(label);
      try {
        const res = await fn();
        notifications.show({ title: label, message: res?.data?.message ?? `${label} started.`, color: 'blue' });
        qc.invalidateQueries({ queryKey: ['service-detail', subId] });
        if (d) qc.invalidateQueries({ queryKey: ['client-comms', d.client.id] });
      } catch (e: any) {
        notifications.show({ title: label, message: e?.response?.data?.message ?? `${label} failed.`, color: 'red' });
      } finally { setBusy(null); }
    };
    if (confirm) {
      modals.openConfirmModal({
        title: label, children: <Text size="sm">Run "{label}" on this account at the server?</Text>,
        labels: { confirm: label, cancel: 'Cancel' },
        confirmProps: { color: label === 'Terminate' ? 'red' : 'blue' }, onConfirm: go,
      });
    } else go();
  };

  const openCpanel = async () => {
    if (!ha) return;
    setBusy('sso');
    // Open synchronously on the click so the tab carries user-activation —
    // opening it only after the SSO request resolves gets silently popup-blocked
    // in some browsers. Navigate this held reference once the URL is known.
    const win = window.open('', '_blank');
    try {
      const res = await getHostingSso(ha.id);
      if (win) win.location.href = res.data.url;
      else window.open(res.data.url, '_blank', 'noopener');
    } catch (e: any) {
      win?.close();
      notifications.show({ message: e?.response?.data?.message ?? 'Could not open cPanel.', color: 'red' });
    } finally { setBusy(null); }
  };

  // cPanel passwords are never stored — the only way to "see" one is to set a
  // fresh one and display it once. Shared by the Password row's button and
  // the More menu's "Reset Password & Send Welcome".
  const resetAndShowPassword = () => {
    if (!ha) return;
    modals.openConfirmModal({
      title: 'Reset Password & Send Welcome',
      children: <Text size="sm">This sets a NEW cPanel password on the server, shows it to you here, and sends the client the welcome message (email/WhatsApp/SMS) with it. Continue?</Text>,
      labels: { confirm: 'Reset & Show', cancel: 'Cancel' },
      onConfirm: async () => {
        setBusy('reset-welcome');
        try {
          const res = await resetPasswordAndWelcome(ha.id);
          setResetPw(res.data.password);
          notifications.show({ message: res.data.message, color: 'green', autoClose: 9000 });
          if (d) qc.invalidateQueries({ queryKey: ['client-comms', d.client.id] });
        } catch (e: any) {
          notifications.show({ message: e?.response?.data?.message ?? 'Reset failed.', color: 'red' });
        } finally { setBusy(null); }
      },
    });
  };

  const refreshUsage = async () => {
    if (!ha) return;
    setBusy('usage');
    try {
      await refreshHostingUsage(ha.id);
      qc.invalidateQueries({ queryKey: ['service-detail', subId] });
      notifications.show({ message: 'Usage refreshed from server.', color: 'green' });
    } catch (e: any) {
      notifications.show({ message: e?.response?.data?.message ?? 'Usage refresh failed.', color: 'red' });
    } finally { setBusy(null); }
  };

  if (isLoading || !d) return <Center py="xl"><Loader /></Center>;

  const productOpts = d.options.products.map((p) => ({ value: p.id, label: p.name }));
  const serverOpts = d.options.servers.map((s) => ({ value: s.id, label: s.label }));

  return (
    <Paper withBorder radius="sm">
      {/* action bar */}
      <Group justify="space-between" p="sm" wrap="wrap" style={{ borderBottom: '1px solid var(--mantine-color-default-border)' }}>
        <Group gap="xs">
          <Text fw={600} size="sm">{d.domain ?? d.client.name}</Text>
          <Badge size="sm" color={statusColor[d.status] ?? 'gray'} variant="light">{d.status}</Badge>
          {d.ssl.valid !== null && (
            <Tooltip label={d.ssl.valid ? `Valid SSL${d.ssl.issuer ? ` — ${d.ssl.issuer}` : ''}` : 'No SSL detected'}>
              {d.ssl.valid ? <IconLock size={16} color="var(--mantine-color-green-6)" /> : <IconLockOpen size={16} color="var(--mantine-color-gray-5)" />}
            </Tooltip>
          )}
        </Group>
        <Group gap="xs">
          {ha && ha.status === 'active' && !ha.not_on_whm && (
            <Button size="xs" color="blue" leftSection={<IconExternalLink size={14} />}
              loading={busy === 'sso'} onClick={openCpanel}>
              Log in to cPanel
            </Button>
          )}
          <Menu shadow="md" width={220}>
            <Menu.Target>
              <Button size="xs" variant="default" rightSection={<IconChevronDown size={13} />}>More</Button>
            </Menu.Target>
            <Menu.Dropdown>
              <Menu.Item leftSection={<IconFileInvoice size={14} />}
                onClick={() => navigate(d.order_document_id ? `/invoices/${d.order_document_id}` : '/invoices')}>
                View Invoices
              </Menu.Item>
              <Menu.Item leftSection={<IconArrowsUpDown size={14} />} onClick={() => setUpgradeOpen(true)}>
                Upgrade / Downgrade
              </Menu.Item>
              <Menu.Item leftSection={<IconUserShare size={14} />} onClick={() => navigate(`/clients/${d.client.id}`)}>
                Client Profile
              </Menu.Item>
              <Menu.Item leftSection={<IconExchange size={14} />} onClick={() => setTransferOpen(true)}>
                Transfer Ownership
              </Menu.Item>
              <Menu.Divider />
              <Menu.Item leftSection={<IconMail size={14} />} onClick={() => setMsgOpen(true)}>
                Send Message
              </Menu.Item>
              <Menu.Item leftSection={<IconMailForward size={14} />} disabled={!ha}
                onClick={() => runModule('Resend Welcome Message', () => resendWelcomeEmail(subId))}>
                Resend Welcome Message
              </Menu.Item>
              <Menu.Item leftSection={<IconKey size={14} />} disabled={!ha} onClick={resetAndShowPassword}>
                Reset Password &amp; Send Welcome
              </Menu.Item>
              <Menu.Divider />
              <Menu.Item leftSection={<IconTrash size={14} />} color="red"
                onClick={() => modals.openConfirmModal({
                  title: 'Delete Service', children: <Text size="sm">Delete this service record? This does not touch the server — terminate first if needed.</Text>,
                  labels: { confirm: 'Delete', cancel: 'Cancel' }, confirmProps: { color: 'red' },
                  onConfirm: async () => {
                    try { await deleteClientSubscription(subId); onDeleted(); notifications.show({ message: 'Service deleted.', color: 'gray' }); }
                    catch { notifications.show({ message: 'Delete failed.', color: 'red' }); }
                  },
                })}>
                Delete
              </Menu.Item>
            </Menu.Dropdown>
          </Menu>
        </Group>
      </Group>

      {d?.pay_later_upgrade && (
        <Alert color={d.pay_later_upgrade.overdue ? 'red' : 'yellow'} variant="light" icon={<IconAlertTriangle size={16} />}
          p="xs" m="sm" title={`Upgrade pending payment (due ${d.pay_later_upgrade.due_date ?? '—'})`}>
          <Stack gap={4}>
            <Text size="xs">
              The plan was upgraded before payment. Invoice {d.pay_later_upgrade.document_number ?? ''}
              {d.pay_later_upgrade.total != null ? ` of TZS ${Number(d.pay_later_upgrade.total).toLocaleString()}` : ''} is unpaid.
              Nothing is reverted automatically.
            </Text>
            <Button size="compact-xs" variant="light" color="red" mt={4} style={{ alignSelf: 'flex-start' }}
              onClick={() => modals.openConfirmModal({
                title: 'Revert pay-later upgrade',
                children: <Text size="sm">Restore the previous plan and cancel the unpaid upgrade invoice? The account state (active/suspended) is left as it is for you to handle.</Text>,
                labels: { confirm: 'Revert upgrade', cancel: 'Keep' }, confirmProps: { color: 'red' },
                onConfirm: async () => {
                  try {
                    const r = await revertPayLaterUpgrade(subId);
                    qc.invalidateQueries({ queryKey: ['service-detail', subId] });
                    qc.invalidateQueries({ queryKey: ['client-services'] });
                    notifications.show({ message: r.data.message, color: 'green' });
                  } catch (e: any) {
                    notifications.show({ message: e?.response?.data?.message ?? 'Revert failed.', color: 'red' });
                  }
                },
              })}>
              Revert pay-later upgrade
            </Button>
          </Stack>
        </Alert>
      )}

      {ha?.status === 'suspended' && (ha.suspend_reason || ha.suspend_time) && (
        <Alert color="orange" variant="light" icon={<IconAlertTriangle size={16} />}
          p="xs" m="sm" title="Account Suspended">
          <Stack gap={4}>
            {ha.suspend_reason && <Text size="xs">Reason: {ha.suspend_reason}</Text>}
            {ha.suspend_time && <Text size="xs">Suspended: {new Date(ha.suspend_time).toLocaleString('en-GB')}</Text>}
            {/bandwidth/i.test(ha.suspend_reason ?? '') && (
              <Button size="compact-xs" variant="light" color="orange" mt={4}
                style={{ alignSelf: 'flex-start' }} onClick={() => setBwModal(true)}>
                Fix Bandwidth Suspension
              </Button>
            )}
          </Stack>
        </Alert>
      )}

      {/* edit form — two columns */}
      <Grid gutter={0}>
        <Grid.Col span={{ base: 12, md: 6 }} style={{ borderRight: '1px solid var(--mantine-color-default-border)' }}>
          <Row label="Product/Service">
            <Select size="xs" data={productOpts} value={form.product_service_id}
              onChange={(v) => set('product_service_id', v as string)} searchable />
          </Row>
          <Row label="Server" alt>
            <Select size="xs" data={serverOpts} value={form.server_id} placeholder="—"
              onChange={(v) => set('server_id', v)} clearable />
          </Row>
          <Row label="Domain">
            <TextInput size="xs" value={form.domain ?? ''} onChange={(e) => set('domain', e.currentTarget.value)} />
          </Row>
          <Row label="Dedicated IP" alt>
            <TextInput size="xs" value={form.dedicated_ip ?? ''} onChange={(e) => set('dedicated_ip', e.currentTarget.value)} />
          </Row>
          <Row label="Username">
            <TextInput size="xs" value={form.username ?? ''} onChange={(e) => set('username', e.currentTarget.value)} />
          </Row>
          <Row label="cPanel Package">
            {pkgList.length > 0 ? (
              <Select size="xs" data={pkgOptions} value={form.package ?? null}
                placeholder={pkgLoading ? 'Loading…' : 'Select package'} searchable
                rightSection={pkgLoading ? <Loader size="xs" /> : undefined}
                onChange={(v) => set('package', v)} />
            ) : (
              <TextInput size="xs" value={form.package ?? ''} placeholder={pkgLoading ? 'Loading…' : 'Package name'}
                onChange={(e) => set('package', e.currentTarget.value)} />
            )}
          </Row>
          <Row label="Password" alt>
            <Stack gap={4}>
              <Group gap="xs">
                <Button size="compact-xs" variant="default" disabled={!ha} onClick={() => setPwModal(true)}>
                  Set Password…
                </Button>
                <Button size="compact-xs" variant="light" color="orange" leftSection={<IconKey size={13} />}
                  disabled={!ha} loading={busy === 'reset-welcome'} onClick={resetAndShowPassword}>
                  Generate & Show
                </Button>
                {!ha && <Text size="xs" c="dimmed">no server account</Text>}
              </Group>
              {ha && <Text size="xs" c="dimmed">Not stored — cPanel doesn't expose the current one. Set a new one to see it.</Text>}
            </Stack>
          </Row>
          <Row label="Contact Email">
            <Group gap="xs">
              <Text size="xs">{ha?.contact_email ?? '—'}</Text>
              <Button size="compact-xs" variant="default" disabled={!ha} onClick={() => setEmailModal(true)}>
                Change…
              </Button>
            </Group>
          </Row>
          <Row label="Status" alt>
            <Select size="xs" data={d.options.statuses.map((s) => ({ value: s, label: s }))}
              value={form.status} onChange={(v) => set('status', v as string)} />
          </Row>
        </Grid.Col>

        <Grid.Col span={{ base: 12, md: 6 }}>
          <Row label="Registration Date">
            <DateInput size="xs" valueFormat="DD/MM/YYYY" clearable placeholder="dd/mm/yyyy"
              value={form.start_date ?? null}
              onChange={(v) => set('start_date', v ? dayjs(v).format('YYYY-MM-DD') : null)} />
          </Row>
          <Row label="Quantity" alt>
            <NumberInput size="xs" min={1} value={form.quantity ?? 1} onChange={(v) => set('quantity', Number(v) || 1)} />
          </Row>
          <Row label="First Payment">
            <NumberInput size="xs" decimalScale={2} thousandSeparator="," value={form.first_payment_amount ?? undefined}
              onChange={(v) => set('first_payment_amount', v === '' ? null : Number(v))} />
          </Row>
          <Row label="Recurring Amount" alt>
            <Group gap="xs" wrap="nowrap">
              <NumberInput size="xs" style={{ flex: 1 }} decimalScale={2} thousandSeparator=","
                value={form.recurring_amount ?? undefined} disabled={recalc === 'yes'}
                onChange={(v) => set('recurring_amount', v === '' ? null : Number(v))} />
              <Tooltip label="Recalculate from current product price on save">
                <SegmentedControl size="xs" value={recalc} onChange={setRecalc}
                  data={[{ label: 'Keep', value: 'no' }, { label: 'Recalc', value: 'yes' }]} />
              </Tooltip>
            </Group>
          </Row>
          <Row label="Next Due Date">
            <DateInput size="xs" valueFormat="DD/MM/YYYY" clearable placeholder="dd/mm/yyyy"
              value={form.next_due_date ?? null}
              onChange={(v) => set('next_due_date', v ? dayjs(v).format('YYYY-MM-DD') : null)} />
          </Row>
          <Row label="Termination Date" alt>
            <DateInput size="xs" valueFormat="DD/MM/YYYY" clearable placeholder="dd/mm/yyyy"
              value={form.termination_date ?? null}
              onChange={(v) => set('termination_date', v ? dayjs(v).format('YYYY-MM-DD') : null)} />
          </Row>
          <Row label="Billing Cycle">
            <Text size="xs" c="dimmed">{form.billing_cycle ?? '—'} <Text span size="xs" c="dimmed">(from product)</Text></Text>
          </Row>
          <Row label="Payment Method" alt>
            <Select size="xs" data={d.options.payment_methods.map((m) => ({ value: m, label: m }))}
              value={form.payment_method} placeholder="—" clearable onChange={(v) => set('payment_method', v)} />
          </Row>
          <Row label="Promotion Code">
            <TextInput size="xs" placeholder="None" value={form.promo_code ?? ''} onChange={(e) => set('promo_code', e.currentTarget.value)} />
          </Row>
        </Grid.Col>
      </Grid>

      {/* module commands */}
      <Box p="sm" style={{ borderTop: '1px solid var(--mantine-color-default-border)' }}>
        <Text size="xs" fw={700} c="dimmed" mb={6} tt="uppercase">Module Commands</Text>
        <Group gap="xs" wrap="wrap">
          <Button size="xs" variant="light" color="green" loading={busy === 'Create'} disabled={!!ha}
            onClick={() => runModule('Create', () => provisionSubscription(subId), true)}>Create</Button>
          <Button size="xs" variant="light" color="orange" loading={busy === 'Suspend'} disabled={!ha}
            onClick={() => runModule('Suspend', () => suspendHosting(ha!.id), true)}>Suspend</Button>
          <Button size="xs" variant="light" color="teal" loading={busy === 'Unsuspend'} disabled={!ha}
            onClick={() => runModule('Unsuspend', () => unsuspendHosting(ha!.id), true)}>Unsuspend</Button>
          <Button size="xs" variant="light" color="red" loading={busy === 'Terminate'} disabled={!ha}
            onClick={() => runModule('Terminate', () => terminateHosting(ha!.id), true)}>Terminate</Button>
          <Button size="xs" variant="light" loading={busy === 'Change Package'} disabled={!ha || !form.package}
            onClick={() => runModule('Change Package', () => changeHostingPackage(ha!.id, form.package!), true)}>Change Package</Button>
          <Button size="xs" variant="light" disabled={!ha} onClick={() => setPwModal(true)}>Change Password</Button>
          <Button size="xs" variant="light" disabled={!ha} onClick={() => setEmailModal(true)}>Change Email</Button>
        </Group>
      </Box>

      {/* metrics */}
      <Box p="sm" style={{ borderTop: '1px solid var(--mantine-color-default-border)' }}>
        <Group justify="space-between" mb={6}>
          <Text size="xs" fw={700} c="dimmed" tt="uppercase">Metric Statistics</Text>
          <Button size="compact-xs" variant="subtle" leftSection={<IconRefresh size={13} />}
            disabled={!ha} loading={busy === 'usage'} onClick={refreshUsage}>Refresh usage</Button>
        </Group>
        <Table striped withTableBorder fz="xs">
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Metric</Table.Th><Table.Th>Enabled</Table.Th>
              <Table.Th>Current Usage</Table.Th><Table.Th>Last Update</Table.Th>
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {d.metrics.map((m) => (
              <Table.Tr key={m.metric}>
                <Table.Td>{m.metric}</Table.Td>
                <Table.Td>{m.enabled ? <Badge size="xs" color="green" variant="light">Yes</Badge> : '—'}</Table.Td>
                <Table.Td>{m.usage ?? '—'}</Table.Td>
                <Table.Td c="dimmed">{m.last_update ? new Date(m.last_update).toLocaleString('en-GB') : '—'}</Table.Td>
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>
      </Box>

      {/* messages */}
      <Box p="sm" style={{ borderTop: '1px solid var(--mantine-color-default-border)' }}>
        <Group justify="space-between" mb={6}>
          <Text size="xs" fw={700} c="dimmed" tt="uppercase">Messages Sent</Text>
          <Button size="compact-xs" variant="subtle" leftSection={<IconRefresh size={13} />}
            onClick={() => qc.invalidateQueries({ queryKey: ['client-comms', d.client.id] })}>Refresh</Button>
        </Group>
        <MessagesLog clientId={d.client.id} />
      </Box>

      {/* save bar */}
      <Group justify="flex-end" p="sm" style={{ borderTop: '1px solid var(--mantine-color-default-border)' }}>
        <Button variant="default" size="sm" onClick={() => setForm(d)}>Cancel</Button>
        <Button size="sm" leftSection={<IconDeviceFloppy size={15} />} loading={saveMutation.isPending}
          onClick={() => saveMutation.mutate()}>Save Changes</Button>
      </Group>

      <ChangePasswordModal opened={pwModal} onClose={() => setPwModal(false)} accountId={ha?.id ?? null} />
      <ChangeContactEmailModal opened={emailModal} onClose={() => setEmailModal(false)} accountId={ha?.id ?? null}
        onChanged={() => qc.invalidateQueries({ queryKey: ['service-detail', subId] })} />
      <BandwidthFixModal opened={bwModal} onClose={() => setBwModal(false)} accountId={ha?.id ?? null}
        onFixed={() => qc.invalidateQueries({ queryKey: ['service-detail', subId] })} />
      <UpgradeModal opened={upgradeOpen} onClose={() => setUpgradeOpen(false)} subId={subId}
        navigate={navigate} onApplied={() => { qc.invalidateQueries({ queryKey: ['service-detail', subId] }); qc.invalidateQueries({ queryKey: ['client-services'] }); }} />
      <SendMessageModal opened={msgOpen} onClose={() => setMsgOpen(false)} subId={subId} clientId={d.client.id} clientName={d.client.name} />
      <TransferOwnershipModal opened={transferOpen} onClose={() => setTransferOpen(false)} subId={subId}
        currentClientId={d.client.id} currentClientName={d.client.name} domain={d.domain}
        onTransferred={(newClientId) => {
          qc.invalidateQueries({ queryKey: ['service-detail', subId] });
          qc.invalidateQueries({ queryKey: ['client-services'] });
          onClientChanged(newClientId);
        }} />

      <Modal opened={!!resetPw} onClose={() => setResetPw(null)} title="New cPanel Password" centered size="sm">
        <Stack>
          <Text size="sm">The password below was set on the server and emailed to the client. Note it now — it will not be shown again.</Text>
          <Group>
            <Code fz="md">{resetPw}</Code>
            <CopyButton value={resetPw ?? ''}>
              {({ copied, copy }) => (
                <Button size="xs" variant="light" color={copied ? 'green' : 'blue'}
                  leftSection={<IconCopy size={13} />} onClick={copy}>
                  {copied ? 'Copied' : 'Copy'}
                </Button>
              )}
            </CopyButton>
          </Group>
          <Group justify="flex-end"><Button onClick={() => setResetPw(null)}>Done</Button></Group>
        </Stack>
      </Modal>
    </Paper>
  );
}

// Communications relevant to a hosting service — welcome message, password
// resets, status changes, and any free-form "Send Message". Invoice/reminder
// traffic is intentionally excluded to keep this scoped to the service.
const HOSTING_MSG_TYPES = [
  'hosting_account_provisioned_notification',
  'hosting_password_changed_notification',
  'hosting_status_changed_notification',
  'client_message_notification',
];

const MSG_TYPE_LABEL: Record<string, string> = {
  hosting_account_provisioned_notification: 'Welcome message',
  hosting_password_changed_notification: 'Password changed',
  hosting_status_changed_notification: 'Status changed',
  client_message_notification: 'Custom message',
};

const CHANNEL_META: Record<ClientCommunicationLog['channel'], { icon: React.ReactNode; label: string }> = {
  email: { icon: <IconMail size={13} />, label: 'Email' },
  whatsapp: { icon: <IconBrandWhatsapp size={13} color="#25D366" />, label: 'WhatsApp' },
  sms: { icon: <IconMessage size={13} />, label: 'SMS' },
};

function MessagesLog({ clientId }: { clientId: string }) {
  const { data, isLoading } = useQuery({
    queryKey: ['client-comms', clientId],
    queryFn: () => getClientCommunications(clientId, { types: HOSTING_MSG_TYPES, limit: 20 }),
  });
  const logs = data?.data?.data ?? [];
  const [viewing, setViewing] = useState<ClientCommunicationLog | null>(null);

  if (isLoading) return <Center py="md"><Loader size="xs" /></Center>;
  if (!logs.length) return <Text size="xs" c="dimmed">No welcome/password/status messages sent for this service yet.</Text>;

  return (
    <>
      <Table striped withTableBorder fz="xs">
        <Table.Thead>
          <Table.Tr>
            <Table.Th>Sent</Table.Th><Table.Th>Channel</Table.Th><Table.Th>Type</Table.Th>
            <Table.Th>To</Table.Th><Table.Th>Message</Table.Th><Table.Th>Status</Table.Th><Table.Th /></Table.Tr>
        </Table.Thead>
        <Table.Tbody>
          {logs.map((l) => (
            <Table.Tr key={l.id}>
              <Table.Td c="dimmed" style={{ whiteSpace: 'nowrap' }}>{new Date(l.created_at).toLocaleString('en-GB')}</Table.Td>
              <Table.Td>
                <Group gap={4} wrap="nowrap">{CHANNEL_META[l.channel]?.icon}<Text size="xs">{CHANNEL_META[l.channel]?.label ?? l.channel}</Text></Group>
              </Table.Td>
              <Table.Td style={{ whiteSpace: 'nowrap' }}>{MSG_TYPE_LABEL[l.type] ?? l.type}</Table.Td>
              <Table.Td style={{ whiteSpace: 'nowrap' }}>{l.recipient || '—'}</Table.Td>
              <Table.Td maw={280}>
                <Text size="xs" lineClamp={1} c={l.error ? 'red' : undefined}>{l.error || l.subject || l.message || '—'}</Text>
              </Table.Td>
              <Table.Td>
                <Badge size="xs" color={l.status === 'sent' ? 'green' : 'red'} variant="light">{l.status}</Badge>
              </Table.Td>
              <Table.Td>
                <Tooltip label="View full message">
                  <Button size="compact-xs" variant="subtle" px={4} onClick={() => setViewing(l)}>
                    <IconEye size={14} />
                  </Button>
                </Tooltip>
              </Table.Td>
            </Table.Tr>
          ))}
        </Table.Tbody>
      </Table>

      <Modal opened={!!viewing} onClose={() => setViewing(null)} title="Message" centered size="md">
        {viewing && (
          <Stack gap="xs">
            <Group gap="xs">
              <Group gap={4} wrap="nowrap">{CHANNEL_META[viewing.channel]?.icon}<Text size="sm">{CHANNEL_META[viewing.channel]?.label ?? viewing.channel}</Text></Group>
              <Badge size="sm" color={viewing.status === 'sent' ? 'green' : 'red'} variant="light">{viewing.status}</Badge>
            </Group>
            <Text size="xs" c="dimmed">
              {MSG_TYPE_LABEL[viewing.type] ?? viewing.type} · to {viewing.recipient} · {new Date(viewing.created_at).toLocaleString('en-GB')}
            </Text>
            {viewing.subject && (
              <div>
                <Text size="xs" fw={700} c="dimmed" tt="uppercase">Subject</Text>
                <Text size="sm">{viewing.subject}</Text>
              </div>
            )}
            {viewing.message && (
              <div>
                <Text size="xs" fw={700} c="dimmed" tt="uppercase">Content</Text>
                <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{viewing.message}</Text>
              </div>
            )}
            {!viewing.subject && !viewing.message && !viewing.error && (
              <Text size="sm" c="dimmed">No content was captured for this message.</Text>
            )}
            {viewing.error && (
              <div>
                <Text size="xs" fw={700} c="red" tt="uppercase">Error</Text>
                <Text size="sm" c="red" style={{ whiteSpace: 'pre-wrap' }}>{viewing.error}</Text>
              </div>
            )}
          </Stack>
        )}
      </Modal>
    </>
  );
}

/** Moves this hosting service (and, if it matches, its domain) to a different client — pure MoBilling ownership reassignment, never touches the server/registrar. */
function TransferOwnershipModal({ opened, onClose, subId, currentClientId, currentClientName, domain, onTransferred }: {
  opened: boolean; onClose: () => void; subId: string;
  currentClientId: string; currentClientName: string; domain: string | null;
  onTransferred: (newClientId: string) => void;
}) {
  const [search, setSearch] = useState('');
  const [targetClientId, setTargetClientId] = useState<string | null>(null);

  const { data } = useQuery({
    queryKey: ['transfer-clients', search],
    queryFn: () => getClients({ search: search || undefined, per_page: 50 }),
    enabled: opened,
  });
  const options = (data?.data?.data ?? [])
    .filter((c: any) => c.id !== currentClientId)
    .map((c: any) => ({ value: c.id, label: `${c.name}${c.email ? ` (${c.email})` : ''}` }));

  const mutation = useMutation({
    mutationFn: () => transferServiceOwnership(subId, targetClientId!),
    onSuccess: (res) => {
      notifications.show({ message: res.data.message, color: 'green' });
      onTransferred(targetClientId!);
      setTargetClientId(null);
      onClose();
    },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Transfer failed.', color: 'red' }),
  });

  return (
    <Modal opened={opened} onClose={onClose} title="Transfer Ownership" size="md" centered>
      <Stack gap="sm">
        <Text size="sm" c="dimmed">
          Moves this service from <b>{currentClientName}</b> to a different client of yours — e.g. they sold their
          site/business to someone else. This only reassigns who owns it in MoBilling; the cPanel account and server
          are untouched.
        </Text>
        {domain && (
          <Alert color="blue" variant="light" p="xs">
            If <b>{domain}</b> is also a registered domain currently owned by {currentClientName}, it will move with it automatically.
          </Alert>
        )}
        <Select
          label="Transfer to"
          placeholder="Search clients…"
          searchable
          searchValue={search}
          onSearchChange={setSearch}
          data={options}
          value={targetClientId}
          onChange={setTargetClientId}
        />
        <Group justify="flex-end" mt="sm">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="orange" disabled={!targetClientId} loading={mutation.isPending}
            onClick={() => modals.openConfirmModal({
              title: 'Transfer Ownership',
              children: <Text size="sm">Transfer this service{domain ? ` and ${domain} (if owned by the same client)` : ''} to the selected client? This takes effect immediately.</Text>,
              labels: { confirm: 'Transfer', cancel: 'Cancel' },
              confirmProps: { color: 'orange' },
              onConfirm: () => mutation.mutate(),
            })}>
            Transfer
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function SendMessageModal({ opened, onClose, subId, clientId, clientName }: {
  opened: boolean; onClose: () => void; subId: string; clientId: string; clientName: string;
}) {
  const qc = useQueryClient();
  const [subject, setSubject] = useState('');
  const [body, setBody] = useState('');
  const mutation = useMutation({
    mutationFn: () => sendClientMessage(subId, subject.trim(), body.trim()),
    onSuccess: (res) => {
      notifications.show({ message: res.data.message, color: 'green' });
      qc.invalidateQueries({ queryKey: ['client-comms', clientId] });
      setSubject(''); setBody(''); onClose();
    },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Could not send.', color: 'red' }),
  });
  return (
    <Modal opened={opened} onClose={onClose} title={`Send Message — ${clientName}`} centered size="lg">
      <Stack>
        <TextInput label="Subject" required value={subject} onChange={(e) => setSubject(e.currentTarget.value)} />
        <Textarea label="Message" required autosize minRows={6} maxRows={16}
          value={body} onChange={(e) => setBody(e.currentTarget.value)}
          description="Emailed to the client under your company branding." />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button leftSection={<IconMail size={15} />} disabled={!subject.trim() || !body.trim()}
            loading={mutation.isPending} onClick={() => mutation.mutate()}>Send</Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function UpgradeModal({ opened, onClose, subId, navigate, onApplied }: {
  opened: boolean; onClose: () => void; subId: string; navigate: (p: string) => void; onApplied: () => void;
}) {
  const [picked, setPicked] = useState<string | null>(null);

  const { data, isLoading, error } = useQuery({
    queryKey: ['upgrade-options', subId],
    queryFn: () => getUpgradeOptions(subId),
    enabled: opened,
    retry: false,
  });
  const o = data?.data?.data;
  const errMsg = (error as any)?.response?.data?.message as string | undefined;
  const plan: UpgradePlan | undefined = o?.plans.find((p) => p.id === picked);

  const mutate = useMutation({
    mutationFn: (mode: 'invoice' | 'immediate') => applyUpgrade(subId, picked!, mode),
    onSuccess: (res) => {
      notifications.show({ title: 'Plan change', message: res.data.message, color: 'green', autoClose: 9000 });
      onApplied();
      onClose();
      setPicked(null);
      if (res.data.document) navigate(`/invoices/${res.data.document.id}`);
    },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Plan change failed.', color: 'red' }),
  });

  const money = (n: number) => `Tsh.${n.toLocaleString(undefined, { minimumFractionDigits: 2 })}`;

  return (
    <Modal opened={opened} onClose={onClose} title="Upgrade / Downgrade" centered size="lg">
      {isLoading ? (
        <Center py="xl"><Loader /></Center>
      ) : error || !o ? (
        <Stack gap="sm">
          <Alert color="orange" variant="light">
            {errMsg ?? 'Upgrade/downgrade is not available for this service.'}
          </Alert>
          <Group justify="flex-end"><Button variant="default" onClick={onClose}>Close</Button></Group>
        </Stack>
      ) : (
        <Stack gap="sm">
          <Group gap="xs">
            <Text size="sm">Current plan:</Text>
            <Badge variant="light">{o.current_plan.name}</Badge>
            <Text size="sm" c="dimmed">{money(o.current_plan.price)} / {o.billing_cycle} · next due {o.next_due_date ?? '—'}</Text>
          </Group>

          <Table striped withTableBorder fz="sm">
            <Table.Thead>
              <Table.Tr>
                <Table.Th w={36}></Table.Th>
                <Table.Th>Plan</Table.Th>
                <Table.Th ta="right">Recurring</Table.Th>
                <Table.Th ta="center">Change</Table.Th>
                <Table.Th ta="right">Due Now / Credit</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {o.plans.filter((p) => !p.is_current).map((p) => (
                <Table.Tr key={p.id} style={{ cursor: 'pointer' }} onClick={() => setPicked(p.id)}>
                  <Table.Td>
                    <input type="radio" checked={picked === p.id} onChange={() => setPicked(p.id)} />
                  </Table.Td>
                  <Table.Td fw={500}>{p.name}</Table.Td>
                  <Table.Td ta="right">{money(p.price)}</Table.Td>
                  <Table.Td ta="center">
                    <Badge size="xs" variant="light" color={p.direction === 'upgrade' ? 'blue' : 'orange'}>
                      {p.direction}
                    </Badge>
                  </Table.Td>
                  <Table.Td ta="right" fw={600}
                    c={p.prorated_due > 0 ? 'blue' : p.prorated_credit > 0 ? 'teal' : 'green'}>
                    {p.prorated_due > 0 ? money(p.prorated_due)
                      : p.prorated_credit > 0 ? `+${money(p.prorated_credit)} credit` : 'Free'}
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>

          {plan && (
            <Text size="xs" c="dimmed">
              {plan.direction === 'upgrade' && plan.prorated_due > 0
                ? `An upgrade invoice for ${money(plan.prorated_due)} (prorated for the remaining term) will be created; the package changes automatically when it is paid. Or apply now without charge.`
                : plan.prorated_credit > 0
                  ? `This downgrade switches the plan now, sets recurring to ${money(plan.price)}, and credits ${money(plan.prorated_credit)} for the unused term to the client's wallet.`
                  : `This is a ${plan.direction}. Applying switches the plan now and updates the recurring amount to ${money(plan.price)}.`}
            </Text>
          )}

          <Group justify="flex-end" mt="xs">
            <Button variant="default" onClick={onClose}>Cancel</Button>
            {plan && plan.prorated_due > 0 && (
              <Button variant="light" color="gray" disabled={!picked} loading={mutate.isPending}
                onClick={() => mutate.mutate('immediate')}>
                Apply Now (no charge)
              </Button>
            )}
            <Button disabled={!picked} loading={mutate.isPending}
              color={plan && plan.prorated_due > 0 ? 'blue' : 'orange'}
              onClick={() => mutate.mutate(plan && plan.prorated_due > 0 ? 'invoice' : 'immediate')}>
              {plan && plan.prorated_due > 0 ? 'Create Prorated Invoice' : 'Apply Change'}
            </Button>
          </Group>
        </Stack>
      )}
    </Modal>
  );
}

function ChangePasswordModal({ opened, onClose, accountId }: { opened: boolean; onClose: () => void; accountId: string | null }) {
  const [pw, setPw] = useState('');
  const mutation = useMutation({
    mutationFn: () => changeHostingPassword(accountId!, pw),
    onSuccess: (res) => { notifications.show({ message: res.data.message, color: 'green' }); setPw(''); onClose(); },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Change failed.', color: 'red' }),
  });
  return (
    <Modal opened={opened} onClose={onClose} title="Change cPanel Password" centered size="sm">
      <Stack>
        <PasswordInput label="New Password" value={pw} onChange={(e) => setPw(e.currentTarget.value)}
          description="Pushed to the server immediately (WHM passwd)." />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="orange" disabled={pw.length < 8} loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Change Password
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function ChangeContactEmailModal({ opened, onClose, accountId, onChanged }: {
  opened: boolean; onClose: () => void; accountId: string | null; onChanged: () => void;
}) {
  const [email, setEmail] = useState('');
  const mutation = useMutation({
    mutationFn: () => changeHostingContactEmail(accountId!, email),
    onSuccess: (res) => { notifications.show({ message: res.data.message, color: 'green' }); setEmail(''); onChanged(); onClose(); },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Change failed.', color: 'red' }),
  });
  const valid = /^\S+@\S+\.\S+$/.test(email);
  return (
    <Modal opened={opened} onClose={onClose} title="Change Contact Email" centered size="sm">
      <Stack>
        <TextInput label="New Contact Email" type="email" value={email} onChange={(e) => setEmail(e.currentTarget.value)}
          description="Pushed to the server immediately (WHM modifyacct) — this is the cPanel account's own contact address, not the client's MoBilling email." />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="orange" disabled={!valid} loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Change Email
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function BandwidthFixModal({ opened, onClose, accountId, onFixed }: {
  opened: boolean; onClose: () => void; accountId: string | null; onFixed: () => void;
}) {
  const [mode, setMode] = useState<'unlimited' | 'custom'>('unlimited');
  const [limitMb, setLimitMb] = useState<number | ''>('');
  const mutation = useMutation({
    mutationFn: () => clearBandwidthSuspension(accountId!, mode === 'unlimited', mode === 'custom' ? Number(limitMb) : undefined),
    onSuccess: (res) => { notifications.show({ message: res.data.message, color: 'green' }); onFixed(); onClose(); },
    onError: (e: any) => notifications.show({ message: e?.response?.data?.message ?? 'Could not fix the suspension.', color: 'red' }),
  });
  const valid = mode === 'unlimited' || (typeof limitMb === 'number' && limitMb > 0);
  return (
    <Modal opened={opened} onClose={onClose} title="Fix Bandwidth Suspension" centered size="sm">
      <Stack>
        <Text size="sm" c="dimmed">
          Raises the account's bandwidth limit on the server (WHM's own fix for this exact suspend
          reason), then unsuspends it. Does not touch the product/package's own plan.
        </Text>
        <SegmentedControl value={mode} onChange={(v) => setMode(v as typeof mode)}
          data={[{ label: 'Unlimited', value: 'unlimited' }, { label: 'Custom limit', value: 'custom' }]} />
        {mode === 'custom' && (
          <NumberInput label="New bandwidth limit (MB)" min={1} value={limitMb}
            onChange={(v) => setLimitMb(v === '' ? '' : Number(v))} />
        )}
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="orange" disabled={!valid} loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Fix &amp; Unsuspend
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}
