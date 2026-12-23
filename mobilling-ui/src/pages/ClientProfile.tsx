import { useParams, useNavigate } from 'react-router-dom';
import { useState } from 'react';
import {
  Title, Text, Group, Badge, Table, Paper, SimpleGrid, Stack,
  Anchor, Loader, Center, ThemeIcon, Modal, Button, TextInput,
  PasswordInput, Select, Switch, ActionIcon, Tooltip, SegmentedControl,
  NumberInput, Textarea,
} from '@mantine/core';
import { useForm } from '@mantine/form';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { notifications } from '@mantine/notifications';
import { modals } from '@mantine/modals';
import {
  IconArrowLeft, IconMail, IconPhone, IconMapPin, IconId,
  IconFileInvoice, IconCash, IconCalendarDue, IconRepeat, IconSend, IconPhoneCall,
  IconHeartHandshake, IconUserPlus, IconEdit, IconTrash, IconShieldLock,
  IconArrowUp, IconArrowDown, IconArrowsSort,
  IconLogin, IconWallet, IconWorldWww, IconMessageCircle, IconServer, IconNote,
  IconAddressBook, IconArrowsJoin,
} from '@tabler/icons-react';
import { Rating } from '@mantine/core';
import {
  getClientProfile, ClientProfile as ClientProfileType, ClientCommunicationLog,
  getClientPortalUsers, createClientPortalUser, updateClientPortalUser, deleteClientPortalUser,
  ClientPortalUser,
  portalLoginAsClient, getClientCredit, adjustClientCredit, updateClientNotes, makeClientReseller,
  deleteClient,
  getClientContacts, createClientContact, updateClientContact, deleteClientContact, ClientContact,
  mergeClients, getClients,
} from '../api/clients';
import { getClientFollowups, ClientFollowupHistoryEntry } from '../api/followups';
import { getClientSatisfactionHistory, SatisfactionCallEntry } from '../api/satisfactionCalls';
import { formatCurrency } from '../utils/formatCurrency';
import { formatDate } from '../utils/formatDate';
import { usePermissions } from '../hooks/usePermissions';
import { useAuth } from '../context/AuthContext';

const cycleLabels: Record<string, string> = {
  monthly: 'Monthly',
  quarterly: 'Quarterly',
  half_yearly: 'Semi-Annual',
  yearly: 'Annually',
};

const statusColors: Record<string, string> = {
  active: 'green',
  pending: 'blue',
  cancelled: 'red',
  suspended: 'yellow',
  sent: 'blue',
  paid: 'green',
  overdue: 'red',
  draft: 'gray',
  partially_paid: 'yellow',
  scheduled: 'blue',
  completed: 'green',
  missed: 'red',
};

const outcomeColors: Record<string, string> = {
  satisfied: 'green',
  needs_improvement: 'orange',
  complaint: 'red',
  suggestion: 'blue',
  no_answer: 'gray',
  unreachable: 'dark',
};

const outcomeLabels: Record<string, string> = {
  satisfied: 'Satisfied',
  needs_improvement: 'Needs Improvement',
  complaint: 'Complaint',
  suggestion: 'Suggestion',
  no_answer: 'No Answer',
  unreachable: 'Unreachable',
};

export default function ClientProfile() {
  const { impersonateClient } = useAuth();
  const [creditOpen, setCreditOpen] = useState(false);
  const [mergeOpen, setMergeOpen] = useState(false);
  const { clientId } = useParams<{ clientId: string }>();
  const handlePortalLogin = async () => {
    try {
      const res = await portalLoginAsClient(clientId!);
      const { token, user, user_type, permissions } = res.data;
      impersonateClient({ ...user, user_type }, token, permissions);
      window.location.href = '/portal/dashboard';
    } catch (err: any) {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'No portal user found', color: 'red' });
    }
  };
  const navigate = useNavigate();
  const { can } = usePermissions();
  const queryClient = useQueryClient();

  const { data, isLoading } = useQuery({
    queryKey: ['client-profile', clientId],
    queryFn: () => getClientProfile(clientId!),
    enabled: !!clientId,
  });

  const makeResellerMut = useMutation({
    mutationFn: () => makeClientReseller(clientId!),
    onSuccess: (res) => {
      notifications.show({ title: 'Reseller invoice created', message: res.data.message, color: 'green' });
      queryClient.invalidateQueries({ queryKey: ['client-profile', clientId] });
    },
    onError: (err: any) => {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'Could not create reseller invoice', color: 'red' });
    },
  });

  const confirmMakeReseller = () => {
    modals.openConfirmModal({
      title: 'Make Reseller',
      children: <Text size="sm">
        This creates a Reseller Membership subscription and an annual fee invoice for {data?.data?.data?.client?.name ?? 'this client'}.
        They become a domain reseller (wholesale pricing, wallet-only) once it's paid.
      </Text>,
      labels: { confirm: 'Create Invoice', cancel: 'Cancel' },
      onConfirm: () => makeResellerMut.mutate(),
    });
  };

  const deleteClientMut = useMutation({
    mutationFn: () => deleteClient(clientId!),
    onSuccess: () => {
      notifications.show({ title: 'Client deleted', message: 'The client account has been removed.', color: 'green' });
      navigate('/clients');
    },
    onError: (err: any) => {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'Could not delete this client.', color: 'red' });
    },
  });

  const confirmDeleteClient = () => {
    modals.openConfirmModal({
      title: 'Delete Client Account',
      children: <Text size="sm">
        Delete {data?.data?.data?.client?.name ?? 'this client'}? This removes the client record — invoices,
        subscriptions and history stay for audit purposes but the client will no longer appear in listings.
      </Text>,
      labels: { confirm: 'Delete', cancel: 'Cancel' },
      confirmProps: { color: 'red' },
      onConfirm: () => deleteClientMut.mutate(),
    });
  };

  const { data: followupData } = useQuery({
    queryKey: ['client-followups', clientId],
    queryFn: () => getClientFollowups(clientId!),
    enabled: !!clientId,
  });

  const { data: satisfactionData } = useQuery({
    queryKey: ['client-satisfaction-history', clientId],
    queryFn: () => getClientSatisfactionHistory(clientId!),
    enabled: !!clientId,
  });

  const clientFollowups: ClientFollowupHistoryEntry[] = followupData?.data?.data ?? [];
  const clientSatisfaction: SatisfactionCallEntry[] = satisfactionData?.data?.data ?? [];
  const [selectedLog, setSelectedLog] = useState<ClientCommunicationLog | null>(null);
  const [invoiceSortBy, setInvoiceSortBy] = useState<string>('date');
  const [invoiceSortDir, setInvoiceSortDir] = useState<'asc' | 'desc'>('desc');
  const [invoiceStatusFilter, setInvoiceStatusFilter] = useState('all');

  const toggleInvoiceSort = (col: string) => {
    if (invoiceSortBy === col) {
      setInvoiceSortDir((d) => (d === 'asc' ? 'desc' : 'asc'));
    } else {
      setInvoiceSortBy(col);
      setInvoiceSortDir('asc');
    }
  };

  if (isLoading) {
    return <Center py="xl"><Loader /></Center>;
  }

  const profile: ClientProfileType | undefined = data?.data?.data;
  if (!profile) {
    return <Text c="dimmed" ta="center" py="xl">Client not found.</Text>;
  }

  const { client, summary, subscriptions, invoices, payments, communication_logs } = profile;

  return (
    <Stack gap="lg">
      {/* Header */}
      <Group>
        <Anchor onClick={() => navigate('/clients')} c="dimmed" size="sm" style={{ display: 'flex', alignItems: 'center', gap: 4 }}>
          <IconArrowLeft size={14} /> Back to Clients
        </Anchor>
      </Group>

      <Group justify="space-between" align="flex-start" wrap="wrap">
        <div>
          <Title order={2}>{client.name}</Title>
          <Group gap="md" mt={4}>
            {client.email && (
              <Group gap={4}><IconMail size={14} color="gray" /><Text size="sm" c="dimmed">{client.email}</Text></Group>
            )}
            {client.phone && (
              <Group gap={4}><IconPhone size={14} color="gray" /><Text size="sm" c="dimmed">{client.phone}</Text></Group>
            )}
            {client.tax_id && (
              <Group gap={4}><IconId size={14} color="gray" /><Text size="sm" c="dimmed">{client.tax_id}</Text></Group>
            )}
          </Group>
          {(() => {
            const structuredLine = [
              [client.address_1, client.address_2].filter(Boolean).join(', '),
              [client.city, client.state, client.postcode].filter(Boolean).join(', '),
              client.country,
            ].filter(Boolean).join(' — ');
            const line = structuredLine || client.address;
            return line ? (
              <Group gap={4} mt={2}><IconMapPin size={14} color="gray" /><Text size="sm" c="dimmed">{line}</Text></Group>
            ) : null;
          })()}
          {(client.first_name || client.last_name || client.company_name) && (
            <Text size="xs" c="dimmed" mt={2}>
              {[client.company_name, [client.first_name, client.last_name].filter(Boolean).join(' ')].filter(Boolean).join(' · ')}
            </Text>
          )}
          <Group gap="xs" mt={6}>
            <Badge size="sm" variant="light" color={((profile as any).client_status ?? 'active') === 'active' ? 'green' : 'gray'}>
              {(profile as any).client_status ?? 'active'}
            </Badge>
            {(profile as any).client_since && (
              <Text size="xs" c="dimmed">
                Client since {new Date((profile as any).client_since).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' })}
                {' '}({Math.max(1, Math.round((Date.now() - new Date((profile as any).client_since).getTime()) / (30.44 * 86400000)))} months)
              </Text>
            )}
          </Group>
        </div>
        <Group gap="xs">
          {can('clients.portal_login') && (
            <Button size="xs" variant="light" color="violet" leftSection={<IconLogin size={14} />}
              onClick={handlePortalLogin}>
              Login as Owner
            </Button>
          )}
          {can('credit.manage') && (
            <Button size="xs" variant="light" color="teal" leftSection={<IconWallet size={14} />}
              onClick={() => setCreditOpen(true)}>
              Credit: {formatCurrency((profile as any).credit_balance ?? 0)}
            </Button>
          )}
          {can('clients.update') && (
            profile.is_reseller ? (
              <Badge size="lg" variant="light" color="grape" leftSection={<IconWorldWww size={14} />}>
                Reseller{profile.reseller_membership?.expire_date ? ` · until ${formatDate(profile.reseller_membership.expire_date)}` : ''}
              </Badge>
            ) : (
              <Button size="xs" variant="light" color="grape" leftSection={<IconWorldWww size={14} />}
                loading={makeResellerMut.isPending} onClick={confirmMakeReseller}>
                Make Reseller
              </Button>
            )
          )}
          {can('clients.delete') && (
            <Button size="xs" variant="light" color="orange" leftSection={<IconArrowsJoin size={14} />}
              onClick={() => setMergeOpen(true)}>
              Merge
            </Button>
          )}
          {can('clients.delete') && (
            <Button size="xs" variant="light" color="red" leftSection={<IconTrash size={14} />}
              loading={deleteClientMut.isPending} onClick={confirmDeleteClient}>
              Delete
            </Button>
          )}
        </Group>
      </Group>

      {/* WHMCS-style billing breakdown */}
      {(profile as any).billing_breakdown && (
        <Paper withBorder p="md" radius="md">
          <Group justify="space-between" wrap="wrap" gap="lg">
            {Object.entries((profile as any).billing_breakdown as Record<string, { count: number; total: number }>).map(([st, v]) => (
              <div key={st}>
                <Text size="xs" c="dimmed" tt="capitalize">{st === 'sent' ? 'Unpaid/Due' : st}</Text>
                <Text size="sm" fw={700}
                  c={st === 'paid' ? 'green' : ['sent', 'overdue', 'partial'].includes(st) && v.count > 0 ? 'red' : undefined}>
                  {v.count} ({formatCurrency(v.total)})
                </Text>
              </div>
            ))}
            <div>
              <Text size="xs" c="dimmed">Gross Revenue</Text>
              <Text size="sm" fw={700}>{formatCurrency(summary.total_paid)}</Text>
            </div>
          </Group>
        </Paper>
      )}

      {/* Admin notes (staff-only) */}
      {can('clients.update') && (
        <AdminNotesCard clientId={clientId!} initial={(profile as any).admin_notes ?? ''} />
      )}

      {/* Summary Cards */}
      <SimpleGrid cols={{ base: 2, sm: 5 }}>
        {can('client_profile.total_invoiced') && (
          <SummaryCard icon={<IconFileInvoice size={20} />} label="Total Invoiced" value={formatCurrency(summary.total_invoiced)} color="blue" />
        )}
        {can('client_profile.total_paid') && (
          <SummaryCard icon={<IconCash size={20} />} label="Total Paid" value={formatCurrency(summary.total_paid)} color="green" />
        )}
        {can('client_profile.balance_due') && (
          <SummaryCard icon={<IconCalendarDue size={20} />} label="Balance Due" value={formatCurrency(summary.balance)} color={summary.balance > 0 ? 'red' : 'green'} />
        )}
        {can('client_profile.active_subscriptions') && (
          <SummaryCard icon={<IconRepeat size={20} />} label="Active Subscriptions" value={String(summary.active_subscriptions)} color="violet" />
        )}
        {can('client_profile.subscription_value') && (
          <SummaryCard icon={<IconRepeat size={20} />} label="Subscription Value" value={formatCurrency(summary.total_subscription_value)} color="cyan" />
        )}
      </SimpleGrid>

      {/* Subscriptions */}
      <Paper withBorder p="md" radius="md">
        <Title order={4} mb="sm">Subscriptions</Title>
        {subscriptions.length === 0 ? (
          <Text c="dimmed" size="sm">No subscriptions.</Text>
        ) : (
          <Table.ScrollContainer minWidth={600}>
            <Table striped highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Product / Service</Table.Th>
                  <Table.Th>Cycle</Table.Th>
                  <Table.Th>Qty</Table.Th>
                  {can('client_profile.subscription_price') && <Table.Th>Price</Table.Th>}
                  <Table.Th>Start</Table.Th>
                  <Table.Th>Next Due</Table.Th>
                  <Table.Th>Status</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {subscriptions.map((sub) => (
                  <Table.Tr key={sub.id}>
                    <Table.Td>
                      <Text size="sm" fw={500}>{sub.product_service_name}</Text>
                      {sub.label && <Text size="xs" c="dimmed">{sub.label}</Text>}
                    </Table.Td>
                    <Table.Td>
                      <Badge variant="light" size="sm">{cycleLabels[sub.billing_cycle] || sub.billing_cycle}</Badge>
                    </Table.Td>
                    <Table.Td>{sub.quantity}</Table.Td>
                    {can('client_profile.subscription_price') && <Table.Td>{formatCurrency(sub.price)}</Table.Td>}
                    <Table.Td>{formatDate(sub.start_date)}</Table.Td>
                    <Table.Td fw={500}>{sub.next_bill ? formatDate(sub.next_bill) : '—'}</Table.Td>
                    <Table.Td>
                      <Badge color={statusColors[sub.status] || 'gray'} size="sm">{sub.status}</Badge>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
      </Paper>

      {/* Addons */}
      {(profile.addons ?? []).length > 0 && (
        <Paper withBorder p="md" radius="md">
          <Title order={4} mb="sm">Addons</Title>
          <Table.ScrollContainer minWidth={500}>
            <Table striped highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Name</Table.Th>
                  <Table.Th>Cycle</Table.Th>
                  {can('client_profile.subscription_price') && <Table.Th>Price</Table.Th>}
                  <Table.Th>Start</Table.Th>
                  <Table.Th>Status</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {profile.addons.map((a) => (
                  <Table.Tr key={a.id}>
                    <Table.Td fw={500}>{a.name}</Table.Td>
                    <Table.Td><Badge variant="light" size="sm">{cycleLabels[a.billing_cycle] || a.billing_cycle}</Badge></Table.Td>
                    {can('client_profile.subscription_price') && <Table.Td>{formatCurrency(a.price)}</Table.Td>}
                    <Table.Td>{a.start_date ? formatDate(a.start_date) : '—'}</Table.Td>
                    <Table.Td><Badge color={statusColors[a.status] || 'gray'} size="sm">{a.status}</Badge></Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Paper>
      )}

      {/* Domains */}
      {((profile as any).domains ?? []).length > 0 && (
        <Paper withBorder p="md" radius="md">
          <Group gap="xs" mb="sm"><IconWorldWww size={18} /><Title order={4}>Domains</Title></Group>
          <Table striped highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Domain</Table.Th>
                <Table.Th>Registrar</Table.Th>
                <Table.Th>Registered</Table.Th>
                <Table.Th>Expiry</Table.Th>
                <Table.Th>Auto Renew</Table.Th>
                <Table.Th>Status</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {(profile as any).domains.map((d: any) => (
                <Table.Tr key={d.id} style={{ cursor: 'pointer' }} onClick={() => navigate('/domains')}>
                  <Table.Td fw={500}>{d.name}</Table.Td>
                  <Table.Td><Text size="sm" c="dimmed">{d.registrar}</Text></Table.Td>
                  <Table.Td>{d.registered_at ?? '—'}</Table.Td>
                  <Table.Td>
                    <Text size="sm" c={d.status === 'expired' ? 'red' : undefined}>{d.expires_at ?? '—'}</Text>
                  </Table.Td>
                  <Table.Td>
                    <Badge size="xs" variant="light" color={d.auto_renew ? 'teal' : 'gray'}>
                      {d.auto_renew ? 'Yes' : 'No'}
                    </Badge>
                  </Table.Td>
                  <Table.Td>
                    <Badge size="sm" variant="light"
                      color={d.status === 'active' ? 'green' : d.status === 'expired' ? 'red' : 'gray'}>
                      {d.status}
                    </Badge>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Paper>
      )}

      {/* Hosting accounts */}
      {((profile as any).hosting_accounts ?? []).length > 0 && (
        <Paper withBorder p="md" radius="md">
          <Group gap="xs" mb="sm"><IconServer size={18} /><Title order={4}>Hosting Accounts</Title></Group>
          <Group gap="sm" wrap="wrap">
            {(profile as any).hosting_accounts.map((h: any) => (
              <Badge key={h.id} size="lg" variant="light"
                color={h.status === 'active' ? 'green' : h.status === 'suspended' ? 'orange' : 'gray'}
                style={{ cursor: 'pointer' }} onClick={() => navigate('/hosting')}>
                {h.domain} ({h.cpanel_username})
              </Badge>
            ))}
          </Group>
        </Paper>
      )}

      {/* Support tickets */}
      {((profile as any).tickets ?? []).length > 0 && (
        <Paper withBorder p="md" radius="md">
          <Group gap="xs" mb="sm"><IconMessageCircle size={18} /><Title order={4}>Support Tickets</Title></Group>
          <Table striped highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>#</Table.Th>
                <Table.Th>Subject</Table.Th>
                <Table.Th>Last activity</Table.Th>
                <Table.Th>Status</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {(profile as any).tickets.map((t: any) => (
                <Table.Tr key={t.id} style={{ cursor: 'pointer' }} onClick={() => navigate('/tickets')}>
                  <Table.Td fw={600}>{t.ticket_number}</Table.Td>
                  <Table.Td>{t.subject}</Table.Td>
                  <Table.Td>
                    <Text size="xs" c="dimmed">{t.last_reply_at ? new Date(t.last_reply_at).toLocaleString('en-GB') : '—'}</Text>
                  </Table.Td>
                  <Table.Td>
                    <Badge size="sm" variant="light"
                      color={t.status === 'closed' ? 'gray' : t.status === 'answered' ? 'blue' : 'green'}>
                      {t.status}
                    </Badge>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Paper>
      )}

      <CreditModal clientId={clientId!} opened={creditOpen} onClose={() => setCreditOpen(false)} />
      <MergeClientModal
        clientId={clientId!}
        clientName={client.name}
        opened={mergeOpen}
        onClose={() => setMergeOpen(false)}
      />

      {/* Invoices */}
      <Paper withBorder p="md" radius="md">
        <Group justify="space-between" mb="sm">
          <Title order={4}>Invoices</Title>
          {invoices.length > 0 && (
            <SegmentedControl
              size="xs"
              value={invoiceStatusFilter}
              onChange={setInvoiceStatusFilter}
              data={[
                { label: 'All', value: 'all' },
                { label: 'Unpaid', value: 'unpaid' },
                { label: 'Paid', value: 'paid' },
                { label: 'Overdue', value: 'overdue' },
                { label: 'Cancelled', value: 'cancelled' },
              ]}
            />
          )}
        </Group>
        {invoices.length === 0 ? (
          <Text c="dimmed" size="sm">No invoices yet.</Text>
        ) : (() => {
          const filtered = invoices.filter((inv) => {
            if (invoiceStatusFilter === 'all') return inv.status !== 'cancelled';
            if (invoiceStatusFilter === 'unpaid') return ['sent', 'overdue', 'partial'].includes(inv.status);
            if (invoiceStatusFilter === 'paid') return inv.status === 'paid';
            if (invoiceStatusFilter === 'overdue') return inv.status === 'overdue';
            if (invoiceStatusFilter === 'cancelled') return inv.status === 'cancelled';
            return true;
          });

          const sorted = [...filtered].sort((a, b) => {
            let cmp = 0;
            switch (invoiceSortBy) {
              case 'date': cmp = (a.date || '').localeCompare(b.date || ''); break;
              case 'due_date': cmp = (a.due_date || '').localeCompare(b.due_date || ''); break;
              case 'total': cmp = parseFloat(a.total) - parseFloat(b.total); break;
              case 'balance_due': cmp = a.balance_due - b.balance_due; break;
              case 'status': cmp = a.status.localeCompare(b.status); break;
              default: cmp = 0;
            }
            return invoiceSortDir === 'asc' ? cmp : -cmp;
          });

          const totals = {
            subtotal: sorted.reduce((s, inv) => s + (parseFloat(String(inv.subtotal)) || 0), 0),
            lateFee: sorted.reduce((s, inv) => s + (parseFloat(String(inv.late_fee)) || 0), 0),
            total: sorted.reduce((s, inv) => s + (parseFloat(String(inv.total)) || 0), 0),
            paid: sorted.reduce((s, inv) => s + (parseFloat(String(inv.paid_amount)) || 0), 0),
            balance: sorted.reduce((s, inv) => s + (parseFloat(String(inv.balance_due)) || 0), 0),
          };

          const SortHeader = ({ col, label }: { col: string; label: string }) => (
            <Table.Th
              style={{ cursor: 'pointer', userSelect: 'none' }}
              onClick={() => toggleInvoiceSort(col)}
            >
              <Group gap={4} wrap="nowrap">
                {label}
                {invoiceSortBy !== col
                  ? <IconArrowsSort size={14} style={{ opacity: 0.4 }} />
                  : invoiceSortDir === 'asc'
                    ? <IconArrowUp size={14} />
                    : <IconArrowDown size={14} />
                }
              </Group>
            </Table.Th>
          );

          return (
            <>
              <Table.ScrollContainer minWidth={700}>
                <Table striped highlightOnHover>
                  <Table.Thead>
                    <Table.Tr>
                      <Table.Th>Invoice #</Table.Th>
                      <Table.Th>Description</Table.Th>
                      <SortHeader col="date" label="Date" />
                      <SortHeader col="due_date" label="Due Date" />
                      {can('client_profile.total_invoiced') && (
                        <>
                          <SortHeader col="total" label="Amount" />
                          <Table.Th>Late Fee</Table.Th>
                          <Table.Th>Total</Table.Th>
                          <Table.Th>Paid</Table.Th>
                          <SortHeader col="balance_due" label="Balance" />
                        </>
                      )}
                      <SortHeader col="status" label="Status" />
                    </Table.Tr>
                  </Table.Thead>
                  <Table.Tbody>
                    {sorted.map((inv) => (
                      <Table.Tr key={inv.id} style={{ cursor: 'pointer' }} onClick={() => navigate(`/invoices?preview=${inv.id}`)}>
                        <Table.Td fw={500} c="blue">{inv.document_number}</Table.Td>
                        <Table.Td c="dimmed" maw={200} style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                          {inv.description || '—'}
                        </Table.Td>
                        <Table.Td>{formatDate(inv.date)}</Table.Td>
                        <Table.Td>{inv.due_date ? formatDate(inv.due_date) : '—'}</Table.Td>
                        {can('client_profile.total_invoiced') && (
                          <>
                            <Table.Td>{formatCurrency(parseFloat(String(inv.subtotal)) || 0)}</Table.Td>
                            <Table.Td>
                              {(parseFloat(String(inv.late_fee)) || 0) > 0
                                ? <Text size="sm" c="red" fw={500}>{formatCurrency(inv.late_fee)}</Text>
                                : <Text size="sm" c="dimmed">—</Text>
                              }
                            </Table.Td>
                            <Table.Td fw={500}>{formatCurrency(parseFloat(String(inv.total)) || 0)}</Table.Td>
                            <Table.Td>
                              <Text size="sm" c="green">{(parseFloat(String(inv.paid_amount)) || 0) > 0 ? formatCurrency(inv.paid_amount) : '—'}</Text>
                            </Table.Td>
                            <Table.Td>
                              <Text size="sm" fw={600} c={(parseFloat(String(inv.balance_due)) || 0) > 0 ? 'red' : 'green'}>
                                {formatCurrency(parseFloat(String(inv.balance_due)) || 0)}
                              </Text>
                            </Table.Td>
                          </>
                        )}
                        <Table.Td>
                          <Badge color={statusColors[inv.status] || 'gray'} size="sm">{inv.status}</Badge>
                        </Table.Td>
                      </Table.Tr>
                    ))}
                  </Table.Tbody>
                  {can('client_profile.total_invoiced') && sorted.length > 0 && (
                    <Table.Tfoot>
                      <Table.Tr style={{ fontWeight: 700, borderTop: '2px solid var(--mantine-color-dark-4)' }}>
                        <Table.Td colSpan={4} ta="right">
                          <Text fw={700} size="sm">Totals ({sorted.length} invoices)</Text>
                        </Table.Td>
                        <Table.Td><Text fw={700} size="sm">{formatCurrency(totals.subtotal)}</Text></Table.Td>
                        <Table.Td>
                          <Text fw={700} size="sm" c={totals.lateFee > 0 ? 'red' : undefined}>
                            {totals.lateFee > 0 ? formatCurrency(totals.lateFee) : '—'}
                          </Text>
                        </Table.Td>
                        <Table.Td><Text fw={700} size="sm">{formatCurrency(totals.total)}</Text></Table.Td>
                        <Table.Td><Text fw={700} size="sm" c="green">{formatCurrency(totals.paid)}</Text></Table.Td>
                        <Table.Td><Text fw={700} size="sm" c={totals.balance > 0 ? 'red' : 'green'}>{formatCurrency(totals.balance)}</Text></Table.Td>
                        <Table.Td />
                      </Table.Tr>
                    </Table.Tfoot>
                  )}
                </Table>
              </Table.ScrollContainer>
            </>
          );
        })()}
      </Paper>

      {/* Quotations */}
      {(profile.quotations ?? []).length > 0 && (
        <Paper withBorder p="md" radius="md">
          <Title order={4} mb="sm">Quotes</Title>
          <Table.ScrollContainer minWidth={600}>
            <Table striped highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>#</Table.Th>
                  <Table.Th>Subject</Table.Th>
                  <Table.Th>Date</Table.Th>
                  <Table.Th>Valid Until</Table.Th>
                  <Table.Th>Total</Table.Th>
                  <Table.Th>Status</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {profile.quotations.map((q) => (
                  <Table.Tr key={q.id} style={{ cursor: 'pointer' }} onClick={() => navigate('/quotations')}>
                    <Table.Td fw={500}>{q.document_number}</Table.Td>
                    <Table.Td><Text size="sm" c="dimmed">{q.subject || '—'}</Text></Table.Td>
                    <Table.Td>{formatDate(q.date)}</Table.Td>
                    <Table.Td>{q.valid_until ? formatDate(q.valid_until) : '—'}</Table.Td>
                    <Table.Td>{formatCurrency(q.total)}</Table.Td>
                    <Table.Td><Badge color={statusColors[q.status] || 'gray'} size="sm">{q.status}</Badge></Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Paper>
      )}

      {/* Payments */}
      <Paper withBorder p="md" radius="md">
        <Title order={4} mb="sm">Payments</Title>
        {payments.length === 0 ? (
          <Text c="dimmed" size="sm">No payments recorded.</Text>
        ) : (
          <Table.ScrollContainer minWidth={500}>
            <Table striped highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Date</Table.Th>
                  <Table.Th>Amount</Table.Th>
                  <Table.Th>Method</Table.Th>
                  <Table.Th>Reference</Table.Th>
                  <Table.Th>Invoice</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {payments.map((p) => (
                  <Table.Tr key={p.id}>
                    <Table.Td>{formatDate(p.payment_date)}</Table.Td>
                    <Table.Td fw={500}>{formatCurrency(p.amount)}</Table.Td>
                    <Table.Td>{p.payment_method || '—'}</Table.Td>
                    <Table.Td>{p.reference || '—'}</Table.Td>
                    <Table.Td>{p.document_number || '—'}</Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
      </Paper>

      {/* Follow-up History */}
      <Paper withBorder p="md" radius="md">
        <Group gap="sm" mb="sm">
          <IconPhoneCall size={20} />
          <Title order={4}>Follow-up Calls</Title>
          {clientFollowups.length > 0 && (
            <Badge variant="light" size="sm">{clientFollowups.length}</Badge>
          )}
        </Group>
        {clientFollowups.length === 0 ? (
          <Text c="dimmed" size="sm">No follow-up calls recorded for this client.</Text>
        ) : (
          <Table.ScrollContainer minWidth={600}>
            <Table striped highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Date</Table.Th>
                  <Table.Th>Invoice</Table.Th>
                  <Table.Th>Called By</Table.Th>
                  <Table.Th>Outcome</Table.Th>
                  <Table.Th>Promise</Table.Th>
                  <Table.Th>Notes</Table.Th>
                  <Table.Th>Status</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {clientFollowups.map((f) => (
                  <Table.Tr key={f.id}>
                    <Table.Td>{f.call_date ? new Date(f.call_date).toLocaleDateString() : '—'}</Table.Td>
                    <Table.Td fw={500}>{f.document_number || '—'}</Table.Td>
                    <Table.Td>{f.assigned_to || '—'}</Table.Td>
                    <Table.Td>
                      {f.outcome ? (
                        <Badge
                          color={f.outcome === 'promised' ? 'blue' : f.outcome === 'declined' ? 'red' : f.outcome === 'no_answer' ? 'gray' : 'orange'}
                          size="sm"
                          variant="light"
                        >
                          {f.outcome.replace('_', ' ')}
                        </Badge>
                      ) : '—'}
                    </Table.Td>
                    <Table.Td>
                      {f.promise_date ? (
                        <Text size="xs">{formatDate(f.promise_date)}</Text>
                      ) : '—'}
                    </Table.Td>
                    <Table.Td>
                      <Text size="xs" truncate maw={200}>{f.notes || '—'}</Text>
                    </Table.Td>
                    <Table.Td>
                      <Badge
                        color={f.status === 'fulfilled' ? 'green' : f.status === 'broken' ? 'red' : f.status === 'escalated' ? 'orange' : 'gray'}
                        size="sm"
                      >
                        {f.status}
                      </Badge>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
      </Paper>

      {/* Satisfaction Calls */}
      <Paper withBorder p="md" radius="md">
        <Group gap="sm" mb="sm">
          <IconHeartHandshake size={20} />
          <Title order={4}>Satisfaction Calls</Title>
          {clientSatisfaction.length > 0 && (
            <Badge variant="light" size="sm">{clientSatisfaction.length}</Badge>
          )}
        </Group>
        {clientSatisfaction.length === 0 ? (
          <Text c="dimmed" size="sm">No satisfaction calls recorded for this client.</Text>
        ) : (
          <Table.ScrollContainer minWidth={700}>
            <Table striped highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Month</Table.Th>
                  <Table.Th>Outcome</Table.Th>
                  <Table.Th>Rating</Table.Th>
                  <Table.Th>Feedback</Table.Th>
                  <Table.Th>Called By</Table.Th>
                  <Table.Th>Status</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {clientSatisfaction.map((s) => (
                  <Table.Tr key={s.id}>
                    <Table.Td fw={500}>{s.month_key}</Table.Td>
                    <Table.Td>
                      {s.outcome ? (
                        <Badge color={outcomeColors[s.outcome] || 'gray'} size="sm" variant="light">
                          {outcomeLabels[s.outcome] || s.outcome}
                        </Badge>
                      ) : '—'}
                    </Table.Td>
                    <Table.Td>
                      {s.rating ? <Rating value={s.rating} readOnly size="xs" /> : '—'}
                    </Table.Td>
                    <Table.Td>
                      <Tooltip label={s.feedback} disabled={!s.feedback} multiline maw={400} withArrow>
                        <Text size="xs" truncate maw={200}>{s.feedback || '—'}</Text>
                      </Tooltip>
                    </Table.Td>
                    <Table.Td>{s.assigned_to || '—'}</Table.Td>
                    <Table.Td>
                      <Badge color={statusColors[s.status] || 'gray'} size="sm">{s.status}</Badge>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
      </Paper>

      {/* Communication Log */}
      <Paper withBorder p="md" radius="md">
        <Group gap="sm" mb="sm">
          <IconSend size={20} />
          <Title order={4}>Communications</Title>
        </Group>
        {communication_logs.length === 0 ? (
          <Text c="dimmed" size="sm">No communications sent to this client.</Text>
        ) : (
          <Table.ScrollContainer minWidth={500}>
            <Table striped highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th>Date</Table.Th>
                  <Table.Th>Channel</Table.Th>
                  <Table.Th>Type</Table.Th>
                  <Table.Th>Recipient</Table.Th>
                  <Table.Th>Subject / Message</Table.Th>
                  <Table.Th>Status</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {communication_logs.map((log) => (
                  <Table.Tr key={log.id} onClick={() => setSelectedLog(log)} style={{ cursor: 'pointer' }}>
                    <Table.Td>{formatDate(log.created_at)}</Table.Td>
                    <Table.Td>
                      <Badge variant="light" color={log.channel === 'email' ? 'blue' : 'green'} size="sm">
                        {log.channel}
                      </Badge>
                    </Table.Td>
                    <Table.Td>{log.type.replace(/_/g, ' ')}</Table.Td>
                    <Table.Td>{log.recipient}</Table.Td>
                    <Table.Td>
                      <Text size="sm" truncate maw={200}>{log.subject || log.message || '—'}</Text>
                      {log.error && <Text size="xs" c="red">{log.error}</Text>}
                    </Table.Td>
                    <Table.Td>
                      <Badge color={log.status === 'sent' ? 'green' : 'red'} size="sm">
                        {log.status}
                      </Badge>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        )}
      </Paper>

      {/* Additional Contacts */}
      <ContactsSection clientId={clientId!} />

      {/* Portal Users */}
      <PortalUsersSection clientId={clientId!} />

      {/* Communication Detail Modal */}
      <Modal
        opened={!!selectedLog}
        onClose={() => setSelectedLog(null)}
        title={
          <Group gap="sm">
            <Badge variant="light" color={selectedLog?.channel === 'email' ? 'blue' : 'green'}>
              {selectedLog?.channel}
            </Badge>
            <Text fw={600}>{selectedLog?.type.replace(/_/g, ' ')}</Text>
            <Badge color={selectedLog?.status === 'sent' ? 'green' : 'red'} size="sm">
              {selectedLog?.status}
            </Badge>
          </Group>
        }
        size="lg"
      >
        {selectedLog && (
          <Stack gap="md">
            <Group gap="lg">
              <div>
                <Text size="xs" c="dimmed" tt="uppercase" fw={600}>Recipient</Text>
                <Text size="sm">{selectedLog.recipient}</Text>
              </div>
              <div>
                <Text size="xs" c="dimmed" tt="uppercase" fw={600}>Date</Text>
                <Text size="sm">{new Date(selectedLog.created_at).toLocaleString()}</Text>
              </div>
            </Group>

            {selectedLog.subject && (
              <div>
                <Text size="xs" c="dimmed" tt="uppercase" fw={600}>Subject</Text>
                <Paper p="sm" radius="sm" bg="var(--mantine-color-default)">
                  <Text size="sm">{selectedLog.subject}</Text>
                </Paper>
              </div>
            )}

            {selectedLog.message && (
              <div>
                <Text size="xs" c="dimmed" tt="uppercase" fw={600}>Message</Text>
                <Paper p="sm" radius="sm" bg="var(--mantine-color-default)">
                  <Text size="sm" style={{ whiteSpace: 'pre-wrap' }}>{selectedLog.message}</Text>
                </Paper>
              </div>
            )}

            {selectedLog.error && (
              <div>
                <Text size="xs" c="dimmed" tt="uppercase" fw={600}>Error</Text>
                <Paper p="sm" radius="sm" bg="var(--mantine-color-red-light)">
                  <Text size="sm" c="red">{selectedLog.error}</Text>
                </Paper>
              </div>
            )}
          </Stack>
        )}
      </Modal>
    </Stack>
  );
}

function ContactsSection({ clientId }: { clientId: string }) {
  const queryClient = useQueryClient();
  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState<ClientContact | null>(null);

  const { data, isLoading } = useQuery({
    queryKey: ['client-contacts', clientId],
    queryFn: () => getClientContacts(clientId),
  });

  const contacts = data?.data?.data || [];

  const form = useForm({
    initialValues: { name: '', email: '', phone: '', role: '', notes: '', receives_notifications: false },
    validate: {
      name: (v) => (v.length > 0 ? null : 'Required'),
      email: (v) => (!v || /^\S+@\S+$/.test(v) ? null : 'Invalid email'),
      receives_notifications: (v, values) => (v && !values.email ? 'Needs an email to receive invoices/emails' : null),
    },
  });

  const createMut = useMutation({
    mutationFn: (data: any) => createClientContact(clientId, data),
    onSuccess: () => {
      notifications.show({ title: 'Success', message: 'Contact added', color: 'green' });
      queryClient.invalidateQueries({ queryKey: ['client-contacts', clientId] });
      closeModal();
    },
    onError: (err: any) => {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'Failed', color: 'red' });
    },
  });

  const updateMut = useMutation({
    mutationFn: ({ id, data }: { id: string; data: any }) => updateClientContact(clientId, id, data),
    onSuccess: () => {
      notifications.show({ title: 'Success', message: 'Contact updated', color: 'green' });
      queryClient.invalidateQueries({ queryKey: ['client-contacts', clientId] });
      closeModal();
    },
  });

  const deleteMut = useMutation({
    mutationFn: (id: string) => deleteClientContact(clientId, id),
    onSuccess: () => {
      notifications.show({ title: 'Success', message: 'Contact removed', color: 'green' });
      queryClient.invalidateQueries({ queryKey: ['client-contacts', clientId] });
    },
  });

  const openCreate = () => {
    setEditing(null);
    form.reset();
    setModalOpen(true);
  };

  const openEdit = (c: ClientContact) => {
    setEditing(c);
    form.setValues({ name: c.name, email: c.email || '', phone: c.phone || '', role: c.role || '', notes: c.notes || '', receives_notifications: c.receives_notifications || false });
    setModalOpen(true);
  };

  const closeModal = () => {
    setModalOpen(false);
    setEditing(null);
    form.reset();
  };

  const handleSubmit = (values: typeof form.values) => {
    if (editing) {
      updateMut.mutate({ id: editing.id, data: values });
    } else {
      createMut.mutate(values);
    }
  };

  const confirmDelete = (c: ClientContact) => {
    modals.openConfirmModal({
      title: 'Remove Contact',
      children: <Text size="sm">Remove {c.name}?</Text>,
      labels: { confirm: 'Remove', cancel: 'Cancel' },
      confirmProps: { color: 'red' },
      onConfirm: () => deleteMut.mutate(c.id),
    });
  };

  return (
    <>
      <Paper withBorder p="md" radius="md">
        <Group justify="space-between" mb="sm">
          <Group gap="sm">
            <IconAddressBook size={20} />
            <Title order={4}>Contacts</Title>
            {contacts.length > 0 && <Badge variant="light" size="sm">{contacts.length}</Badge>}
          </Group>
          <Button leftSection={<IconUserPlus size={16} />} size="xs" onClick={openCreate}>
            Add Contact
          </Button>
        </Group>
        {isLoading ? (
          <Center py="md"><Loader size="sm" /></Center>
        ) : contacts.length === 0 ? (
          <Text c="dimmed" size="sm">No additional contacts.</Text>
        ) : (
          <Table striped highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Name</Table.Th>
                <Table.Th>Role</Table.Th>
                <Table.Th>Email</Table.Th>
                <Table.Th>Phone</Table.Th>
                <Table.Th>Invoices/Emails</Table.Th>
                <Table.Th>Actions</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {contacts.map((c) => (
                <Table.Tr key={c.id}>
                  <Table.Td fw={500}>{c.name}</Table.Td>
                  <Table.Td>{c.role ? <Badge variant="light" size="sm">{c.role}</Badge> : '—'}</Table.Td>
                  <Table.Td>{c.email || '—'}</Table.Td>
                  <Table.Td>{c.phone || '—'}</Table.Td>
                  <Table.Td>
                    {c.receives_notifications ? <Badge color="green" variant="light" size="sm">Routed here</Badge> : '—'}
                  </Table.Td>
                  <Table.Td>
                    <Group gap="xs">
                      <ActionIcon variant="subtle" size="sm" onClick={() => openEdit(c)}><IconEdit size={14} /></ActionIcon>
                      <ActionIcon variant="subtle" size="sm" color="red" onClick={() => confirmDelete(c)}><IconTrash size={14} /></ActionIcon>
                    </Group>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        )}
      </Paper>

      <Modal opened={modalOpen} onClose={closeModal} title={editing ? 'Edit Contact' : 'Add Contact'}>
        <form onSubmit={form.onSubmit(handleSubmit)}>
          <Stack gap="sm">
            <TextInput label="Name" required {...form.getInputProps('name')} />
            <TextInput label="Role" placeholder="e.g. Billing, Technical" {...form.getInputProps('role')} />
            <TextInput label="Email" {...form.getInputProps('email')} />
            <TextInput label="Phone" {...form.getInputProps('phone')} />
            <Textarea label="Notes" {...form.getInputProps('notes')} />
            <Switch
              label="Send invoices/emails to this contact instead of the client"
              description="Replaces the client's own email entirely — if any contact has this on, the client's own email receives nothing."
              {...form.getInputProps('receives_notifications', { type: 'checkbox' })}
            />
            <Group justify="flex-end">
              <Button variant="default" onClick={closeModal}>Cancel</Button>
              <Button type="submit" loading={createMut.isPending || updateMut.isPending}>
                {editing ? 'Save' : 'Add Contact'}
              </Button>
            </Group>
          </Stack>
        </form>
      </Modal>
    </>
  );
}

function PortalUsersSection({ clientId }: { clientId: string }) {
  const queryClient = useQueryClient();
  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState<ClientPortalUser | null>(null);

  const { data, isLoading } = useQuery({
    queryKey: ['client-portal-users', clientId],
    queryFn: () => getClientPortalUsers(clientId),
  });

  const users = data?.data?.data || [];

  const form = useForm({
    initialValues: { name: '', email: '', password: '', phone: '', role: 'viewer' },
    validate: {
      name: (v) => (v.length > 0 ? null : 'Required'),
      email: (v) => (/^\S+@\S+$/.test(v) ? null : 'Invalid email'),
      password: (v) => {
        if (editing) return null;
        return v.length >= 8 ? null : 'Min 8 characters';
      },
    },
  });

  const createMut = useMutation({
    mutationFn: (data: any) => createClientPortalUser(clientId, data),
    onSuccess: () => {
      notifications.show({ title: 'Success', message: 'Portal user created', color: 'green' });
      queryClient.invalidateQueries({ queryKey: ['client-portal-users', clientId] });
      closeModal();
    },
    onError: (err: any) => {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'Failed', color: 'red' });
    },
  });

  const updateMut = useMutation({
    mutationFn: ({ id, data }: { id: string; data: any }) => updateClientPortalUser(clientId, id, data),
    onSuccess: () => {
      notifications.show({ title: 'Success', message: 'Portal user updated', color: 'green' });
      queryClient.invalidateQueries({ queryKey: ['client-portal-users', clientId] });
      closeModal();
    },
  });

  const deleteMut = useMutation({
    mutationFn: (id: string) => deleteClientPortalUser(clientId, id),
    onSuccess: () => {
      notifications.show({ title: 'Success', message: 'Portal user deleted', color: 'green' });
      queryClient.invalidateQueries({ queryKey: ['client-portal-users', clientId] });
    },
  });

  const openCreate = () => {
    setEditing(null);
    form.reset();
    setModalOpen(true);
  };

  const openEdit = (u: ClientPortalUser) => {
    setEditing(u);
    form.setValues({ name: u.name, email: u.email, password: '', phone: u.phone || '', role: u.role });
    setModalOpen(true);
  };

  const closeModal = () => {
    setModalOpen(false);
    setEditing(null);
    form.reset();
  };

  const handleSubmit = (values: typeof form.values) => {
    if (editing) {
      const payload: any = { name: values.name, phone: values.phone, role: values.role };
      if (values.password) payload.password = values.password;
      updateMut.mutate({ id: editing.id, data: payload });
    } else {
      createMut.mutate(values);
    }
  };

  const confirmDelete = (u: ClientPortalUser) => {
    modals.openConfirmModal({
      title: 'Delete Portal User',
      children: <Text size="sm">Delete {u.name} ({u.email})?</Text>,
      labels: { confirm: 'Delete', cancel: 'Cancel' },
      confirmProps: { color: 'red' },
      onConfirm: () => deleteMut.mutate(u.id),
    });
  };

  const toggleActive = (u: ClientPortalUser) => {
    updateMut.mutate({ id: u.id, data: { is_active: !u.is_active } });
  };

  return (
    <>
      <Paper withBorder p="md" radius="md">
        <Group justify="space-between" mb="sm">
          <Group gap="sm">
            <IconShieldLock size={20} />
            <Title order={4}>Portal Users</Title>
            {users.length > 0 && <Badge variant="light" size="sm">{users.length}</Badge>}
          </Group>
          <Button leftSection={<IconUserPlus size={16} />} size="xs" onClick={openCreate}>
            Add Portal User
          </Button>
        </Group>
        {isLoading ? (
          <Center py="md"><Loader size="sm" /></Center>
        ) : users.length === 0 ? (
          <Text c="dimmed" size="sm">No portal users. Add one to give this client access to the client portal.</Text>
        ) : (
          <Table striped highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Name</Table.Th>
                <Table.Th>Email</Table.Th>
                <Table.Th>Role</Table.Th>
                <Table.Th>Status</Table.Th>
                <Table.Th>Last Login</Table.Th>
                <Table.Th>Actions</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {users.map((u) => (
                <Table.Tr key={u.id}>
                  <Table.Td fw={500}>{u.name}</Table.Td>
                  <Table.Td>{u.email}</Table.Td>
                  <Table.Td>
                    <Badge color={u.role === 'admin' ? 'blue' : 'gray'} variant="light" size="sm">{u.role}</Badge>
                  </Table.Td>
                  <Table.Td>
                    <Switch checked={u.is_active} onChange={() => toggleActive(u)} size="xs" label={u.is_active ? 'Active' : 'Inactive'} />
                  </Table.Td>
                  <Table.Td>{u.last_login_at ? formatDate(u.last_login_at) : 'Never'}</Table.Td>
                  <Table.Td>
                    <Group gap="xs">
                      <ActionIcon variant="subtle" size="sm" onClick={() => openEdit(u)}><IconEdit size={14} /></ActionIcon>
                      <ActionIcon variant="subtle" size="sm" color="red" onClick={() => confirmDelete(u)}><IconTrash size={14} /></ActionIcon>
                    </Group>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        )}
      </Paper>

      <Modal opened={modalOpen} onClose={closeModal} title={editing ? 'Edit Portal User' : 'Add Portal User'}>
        <form onSubmit={form.onSubmit(handleSubmit)}>
          <Stack gap="sm">
            <TextInput label="Name" required {...form.getInputProps('name')} />
            <TextInput label="Email" required disabled={!!editing} {...form.getInputProps('email')} />
            <PasswordInput
              label={editing ? 'New Password (leave blank to keep)' : 'Password'}
              required={!editing}
              {...form.getInputProps('password')}
            />
            <TextInput label="Phone" {...form.getInputProps('phone')} />
            <Select
              label="Role"
              data={[
                { value: 'admin', label: 'Admin (can manage portal users)' },
                { value: 'viewer', label: 'Viewer (view only)' },
              ]}
              {...form.getInputProps('role')}
            />
            <Button type="submit" loading={createMut.isPending || updateMut.isPending}>
              {editing ? 'Update' : 'Create'}
            </Button>
          </Stack>
        </form>
      </Modal>
    </>
  );
}

function SummaryCard({ icon, label, value, color }: { icon: React.ReactNode; label: string; value: string; color: string }) {
  return (
    <Paper withBorder p="md" radius="md">
      <Group gap="sm">
        <ThemeIcon variant="light" color={color} size="lg" radius="md">
          {icon}
        </ThemeIcon>
        <div>
          <Text size="xs" c="dimmed" tt="uppercase" fw={600}>{label}</Text>
          <Text size="lg" fw={700}>{value}</Text>
        </div>
      </Group>
    </Paper>
  );
}

function CreditModal({ clientId, opened, onClose }: { clientId: string; opened: boolean; onClose: () => void }) {
  const qc = useQueryClient();
  const [amount, setAmount] = useState<number>(0);
  const [notes, setNotes] = useState('');

  const { data, isLoading } = useQuery({
    queryKey: ['client-credit', clientId],
    queryFn: () => getClientCredit(clientId),
    enabled: opened,
  });
  const wallet = data?.data?.data;

  const mutation = useMutation({
    mutationFn: () => adjustClientCredit(clientId, amount, notes.trim()),
    onSuccess: (res: any) => {
      qc.invalidateQueries({ queryKey: ['client-credit', clientId] });
      qc.invalidateQueries({ queryKey: ['client-profile', clientId] });
      notifications.show({ message: res?.data?.message ?? 'Credit updated.', color: 'green' });
      setAmount(0); setNotes('');
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Adjustment failed.', color: 'red',
    }),
  });

  return (
    <Modal opened={opened} onClose={onClose} title="Manage Credit" centered size="lg">
      <Stack gap="sm">
        <Group justify="space-between">
          <Text fw={700}>Balance: {formatCurrency(wallet?.balance ?? 0)}</Text>
        </Group>
        <Group align="flex-end" gap="xs">
          <NumberInput label="Adjustment (+ add / − remove)" style={{ flex: 1 }}
            value={amount} onChange={(v) => setAmount(Number(v) || 0)} />
          <TextInput label="Reason" required style={{ flex: 2 }}
            value={notes} onChange={(e) => setNotes(e.currentTarget.value)} />
          <Button disabled={amount === 0 || !notes.trim()} loading={mutation.isPending}
            onClick={() => mutation.mutate()}>
            Apply
          </Button>
        </Group>
        {isLoading ? null : (
          <Table striped>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Date</Table.Th>
                <Table.Th>Type</Table.Th>
                <Table.Th ta="right">Amount</Table.Th>
                <Table.Th ta="right">Balance</Table.Th>
                <Table.Th>Notes</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {(wallet?.ledger ?? []).map((l) => (
                <Table.Tr key={l.id}>
                  <Table.Td><Text size="xs">{new Date(l.created_at).toLocaleString('en-GB')}</Text></Table.Td>
                  <Table.Td><Badge size="xs" variant="light">{l.type}</Badge></Table.Td>
                  <Table.Td ta="right" c={l.amount >= 0 ? 'green' : 'red'} fw={600}>
                    {formatCurrency(l.amount)}
                  </Table.Td>
                  <Table.Td ta="right">{formatCurrency(l.balance_after)}</Table.Td>
                  <Table.Td><Text size="xs" c="dimmed">{l.notes ?? '—'}</Text></Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        )}
      </Stack>
    </Modal>
  );
}

function MergeClientModal({ clientId, clientName, opened, onClose }: { clientId: string; clientName: string; opened: boolean; onClose: () => void }) {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [secondClientId, setSecondClientId] = useState<string | null>(null);

  const { data: clientsData } = useQuery({
    queryKey: ['clients-simple'],
    queryFn: () => getClients({ per_page: 200 }),
    enabled: opened,
  });

  const clientOptions = (clientsData?.data?.data ?? [])
    .filter((c: any) => c.id !== clientId)
    .map((c: any) => ({
      value: c.id,
      label: `${c.name}${c.email ? ` (${c.email})` : c.phone ? ` (${c.phone})` : ''}`,
    }));

  const secondClientName = clientOptions.find((c: { value: string; label: string }) => c.value === secondClientId)?.label ?? '';

  const mergeMut = useMutation({
    mutationFn: (keep: 'first' | 'second') => mergeClients(clientId, secondClientId!, keep),
    onSuccess: (res, keep) => {
      notifications.show({ title: 'Clients merged', message: res.data.message, color: 'green' });
      onClose();
      setSecondClientId(null);
      if (keep === 'first') {
        queryClient.invalidateQueries({ queryKey: ['client-profile', clientId] });
      } else {
        navigate(`/clients/${res.data.data.survivor_id}`);
      }
    },
    onError: (err: any) => {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'Merge failed', color: 'red' });
    },
  });

  const confirmMerge = (keep: 'first' | 'second') => {
    const survivorName = keep === 'first' ? clientName : secondClientName;
    const absorbedName = keep === 'first' ? secondClientName : clientName;
    modals.openConfirmModal({
      title: 'Merge Client',
      children: <Text size="sm">
        This will merge <b>{absorbedName}</b> into <b>{survivorName}</b>. All invoices, subscriptions, domains, tickets,
        payments and wallet balance move to {survivorName}, and {absorbedName} is retired. This cannot be undone.
      </Text>,
      labels: { confirm: `Merge to ${survivorName}`, cancel: 'Cancel' },
      confirmProps: { color: 'orange' },
      onConfirm: () => mergeMut.mutate(keep),
    });
  };

  return (
    <Modal opened={opened} onClose={onClose} title="Merge Client" size="md">
      <Stack gap="sm">
        <Text size="sm" c="dimmed">This process allows you to merge two client accounts into one.</Text>

        <Group gap="xs">
          <Text size="sm" fw={600} w={110}>First Client</Text>
          <Text size="sm">{clientName}</Text>
        </Group>

        <Select
          label="Second Client"
          placeholder="Enter Name, Company or Email to Search"
          data={clientOptions}
          searchable
          value={secondClientId}
          onChange={setSecondClientId}
        />

        <Group justify="flex-end" mt="sm">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button
            variant="light"
            disabled={!secondClientId}
            loading={mergeMut.isPending}
            onClick={() => confirmMerge('first')}
          >
            Merge to First Client
          </Button>
          <Button
            variant="light"
            color="orange"
            disabled={!secondClientId}
            loading={mergeMut.isPending}
            onClick={() => confirmMerge('second')}
          >
            Merge to Second Client
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

function AdminNotesCard({ clientId, initial }: { clientId: string; initial: string }) {
  const qc = useQueryClient();
  const [notes, setNotes] = useState(initial);
  const [dirty, setDirty] = useState(false);

  const mutation = useMutation({
    mutationFn: () => updateClientNotes(clientId, notes),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['client-profile', clientId] });
      setDirty(false);
      notifications.show({ message: 'Admin notes saved.', color: 'green' });
    },
    onError: () => notifications.show({ message: 'Failed to save notes.', color: 'red' }),
  });

  return (
    <Paper withBorder p="md" radius="md" bg="var(--mantine-color-yellow-light)">
      <Group justify="space-between" mb="xs">
        <Group gap="xs"><IconNote size={18} /><Title order={4}>Admin Notes</Title></Group>
        <Text size="xs" c="dimmed">Staff only — never visible to the client</Text>
      </Group>
      <Textarea
        placeholder="Internal notes about this client…"
        minRows={2} autosize maxRows={8}
        value={notes}
        onChange={(e) => { setNotes(e.currentTarget.value); setDirty(true); }}
      />
      {dirty && (
        <Group justify="flex-end" mt="xs">
          <Button size="xs" variant="default" onClick={() => { setNotes(initial); setDirty(false); }}>
            Discard
          </Button>
          <Button size="xs" loading={mutation.isPending} onClick={() => mutation.mutate()}>
            Save Notes
          </Button>
        </Group>
      )}
    </Paper>
  );
}
