import { useState, useMemo } from 'react';
import {
  Title, Stack, Group, Button, Badge, Table, Text, ActionIcon, Tooltip,
  Select, TextInput, SimpleGrid, Card, ThemeIcon, Anchor, Tabs, Modal,
} from '@mantine/core';
import {
  IconBrandWhatsapp, IconPlus, IconEdit, IconTrash, IconStar, IconStarFilled,
  IconUserCheck, IconSearch, IconUsers, IconChartBar, IconSpeakerphone, IconPhone,
  IconUserPlus, IconUserCog, IconUserMinus, IconMessageCircle, IconCalendar,
  IconDownload, IconAddressBook, IconHistory, IconBan, IconRotateClockwise,
  IconFileInvoice, IconScript,
} from '@tabler/icons-react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { DatePickerInput, DateInput } from '@mantine/dates';
import dayjs from 'dayjs';
import { usePermissions } from '../hooks/usePermissions';
import { useAuth } from '../context/AuthContext';
import { notifications } from '@mantine/notifications';
import {
  getContacts, getStats, deleteContact, updateContact, claimContact, unclaimContact, claimBulkContacts, assignContact,
  optOutContact, optInContact,
  LABEL_META, LABEL_ORDER, SOURCE_META, WhatsappContact, WaSource,
} from '../api/whatsappContacts';
import { getAssignableUsers, AssignableUser } from '../api/users';
import { getCampaigns, deleteCampaign } from '../api/whatsappCampaigns';
import { WhatsappCampaign } from '../api/whatsappCampaigns';
import { getFollowupCalendar, getCallQueue, getWhatsappQueue, getFollowupLog, updateFollowupNextDate, OUTCOME_META } from '../api/whatsappFollowups';
import { CalendarDay } from '../api/dashboard';
import WhatsappContactForm from '../components/WhatsApp/WhatsappContactForm';
import ConvertToClientModal from '../components/WhatsApp/ConvertToClientModal';
import CreateInvoiceModal from '../components/WhatsApp/CreateInvoiceModal';
import CallScriptModal from '../components/WhatsApp/CallScriptModal';
import CampaignForm from '../components/WhatsApp/CampaignForm';
import CampaignPayersModal from '../components/WhatsApp/CampaignPayersModal';
import FollowupDrawer from '../components/WhatsApp/FollowupDrawer';
import MessageThreadDrawer from '../components/WhatsApp/MessageThreadDrawer';
import ActivityCalendar from '../components/Dashboard/ActivityCalendar';
import { formatCurrency } from '../utils/formatCurrency';
import { vcardEscape, vcardNameParts } from '../utils/vcard';

const LABEL_OPTIONS = [
  { value: '', label: 'All Stages' },
  ...LABEL_ORDER.map((v) => ({ value: v, label: LABEL_META[v].label })),
];
const SOURCE_OPTIONS = [
  { value: '', label: 'All Sources' },
  ...(Object.keys(SOURCE_META) as WaSource[]).map((v) => ({ value: v, label: SOURCE_META[v] })),
];

export default function WhatsappContacts() {
  const qc = useQueryClient();
  const { can } = usePermissions();
  const { user } = useAuth();
  const myId = (user as any)?.id;
  const [tab, setTab] = useState<string>('contacts');
  const [search, setSearch] = useState('');
  const [labelFilter, setLabelFilter] = useState('');
  const [sourceFilter, setSourceFilter] = useState('');
  const [formOpened, setFormOpened] = useState(false);
  const [editContact, setEditContact] = useState<WhatsappContact | null>(null);
  const [convertContact, setConvertContact] = useState<WhatsappContact | null>(null);
  const [invoiceContact, setInvoiceContact] = useState<WhatsappContact | null>(null);
  const [scriptContact, setScriptContact] = useState<WhatsappContact | null>(null);
  const [campaignFormOpened, setCampaignFormOpened] = useState(false);
  const [editCampaign, setEditCampaign] = useState<WhatsappCampaign | null>(null);
  const [followupContact, setFollowupContact] = useState<WhatsappContact | null>(null);
  const [messageContact, setMessageContact] = useState<WhatsappContact | null>(null);
  const [reassignContact, setReassignContact] = useState<WhatsappContact | null>(null);
  const [reassignUserId, setReassignUserId] = useState<string | null>(null);
  const [payersCampaign, setPayersCampaign] = useState<WhatsappCampaign | null>(null);
  const [logRange, setLogRange] = useState<[Date | null, Date | null]>([
    dayjs().subtract(1, 'day').toDate(), dayjs().toDate(),
  ]);

  const params: Record<string, string> = {};
  if (search) params.search = search;
  if (labelFilter) params.label = labelFilter;
  if (sourceFilter) params.source = sourceFilter;

  const { data: contactsData, isLoading } = useQuery({
    queryKey: ['whatsapp-contacts', params],
    queryFn: () => getContacts(params),
  });

  // Unfiltered -- the Messages tab must never silently inherit the Contacts tab's
  // search/label/source filters (it would hide conversations and undercount awaiting_reply).
  const { data: allContactsData } = useQuery({
    queryKey: ['whatsapp-contacts', {}],
    queryFn: () => getContacts({}),
  });

  const { data: statsData } = useQuery({
    queryKey: ['whatsapp-stats'],
    queryFn: getStats,
  });

  const { data: campaignsData } = useQuery({
    queryKey: ['whatsapp-campaigns'],
    queryFn: getCampaigns,
  });

  const { data: followupCalendarData } = useQuery({
    queryKey: ['whatsapp-followup-calendar'],
    queryFn: getFollowupCalendar,
    enabled: can('whatsapp_contacts.log'),
  });

  const { data: callQueueData } = useQuery({
    queryKey: ['whatsapp-call-queue'],
    queryFn: getCallQueue,
    enabled: can('whatsapp_contacts.log'),
  });

  const { data: whatsappQueueData } = useQuery({
    queryKey: ['whatsapp-whatsapp-queue'],
    queryFn: getWhatsappQueue,
    enabled: can('whatsapp_contacts.log'),
  });

  const logFrom = logRange[0] ? dayjs(logRange[0]).format('YYYY-MM-DD') : undefined;
  const logTo = logRange[1] ? dayjs(logRange[1]).format('YYYY-MM-DD') : undefined;
  const { data: followupLogData, isLoading: logLoading } = useQuery({
    queryKey: ['whatsapp-followup-log', logFrom, logTo],
    queryFn: () => getFollowupLog({ from: logFrom, to: logTo }),
    enabled: can('whatsapp_contacts.log') && tab === 'call_log',
  });

  const contacts = contactsData?.data ?? [];
  const stats = statsData?.data;
  const campaigns = campaignsData?.data ?? [];
  const callQueue = callQueueData?.data ?? [];
  const whatsappQueue = whatsappQueueData?.data ?? [];
  const followupLog = followupLogData?.data ?? [];

  const followupCalendarDays: CalendarDay[] = useMemo(() => {
    const byDate: Record<string, CalendarDay> = {};
    (followupCalendarData?.data ?? []).forEach((t) => {
      byDate[t.date] ??= { date: t.date, items: [] };
      byDate[t.date].items.push({
        type: t.channel === 'call' ? 'followup' : 'whatsapp',
        label: `${t.name} (${t.channel === 'call' ? 'Simu' : 'WhatsApp'})`,
        detail: `Siku ${t.day_mark} — ${t.phone}`,
      });
    });
    return Object.values(byDate);
  }, [followupCalendarData]);

  const conversations = (allContactsData?.data ?? [])
    .filter((c) => c.last_inbound_at || c.last_outbound_at)
    .sort((a, b) => {
      const aAt = [a.last_inbound_at, a.last_outbound_at].filter(Boolean).sort().at(-1) ?? '';
      const bAt = [b.last_inbound_at, b.last_outbound_at].filter(Boolean).sort().at(-1) ?? '';
      return bAt.localeCompare(aAt);
    });
  const awaitingReplyCount = conversations.filter((c) => c.last_inbound_at && (!c.last_outbound_at || c.last_inbound_at > c.last_outbound_at)).length;

  const deleteMutation = useMutation({
    mutationFn: deleteContact,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
      qc.invalidateQueries({ queryKey: ['whatsapp-stats'] });
      notifications.show({ message: 'Contact deleted', color: 'red' });
    },
  });

  const claimMutation = useMutation({
    mutationFn: claimContact,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
      qc.invalidateQueries({ queryKey: ['whatsapp-stats'] });
      notifications.show({ message: 'Contact assigned to you.', color: 'green' });
    },
    onError: () => notifications.show({ message: 'Could not assign contact.', color: 'red' }),
  });

  const unclaimMutation = useMutation({
    mutationFn: unclaimContact,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
      qc.invalidateQueries({ queryKey: ['whatsapp-stats'] });
      notifications.show({ message: 'Contact released back to the shared pool.', color: 'gray' });
    },
    onError: (e: any) => notifications.show({
      message: e?.response?.data?.message ?? 'Could not unassign contact.', color: 'red',
    }),
  });

  const optOutMutation = useMutation({
    mutationFn: optOutContact,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
      qc.invalidateQueries({ queryKey: ['whatsapp-call-queue'] });
      qc.invalidateQueries({ queryKey: ['whatsapp-whatsapp-queue'] });
      notifications.show({ message: 'Not a genuine lead — follow-up stopped.', color: 'gray' });
    },
    onError: () => notifications.show({ message: 'Could not stop follow-up.', color: 'red' }),
  });

  const optInMutation = useMutation({
    mutationFn: optInContact,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
      notifications.show({ message: 'Follow-up re-activated for this contact.', color: 'green' });
    },
    onError: () => notifications.show({ message: 'Could not re-activate follow-up.', color: 'red' }),
  });

  // Bulk "claim my customers": claim every currently-shown unowned contact in one request.
  const bulkClaimMutation = useMutation({
    mutationFn: (ids: string[]) => claimBulkContacts(ids),
    onSuccess: (res) => {
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
      qc.invalidateQueries({ queryKey: ['whatsapp-stats'] });
      const n = res.data.claimed;
      notifications.show({ message: `Claimed ${n} contact${n !== 1 ? 's' : ''}.`, color: 'green' });
    },
    onError: () => notifications.show({ message: 'Could not claim contacts.', color: 'red' }),
  });

  const { data: usersData } = useQuery({
    queryKey: ['assignable-users'],
    queryFn: getAssignableUsers,
    enabled: can('whatsapp_contacts.view_all'),
  });
  const userOptions = (usersData?.data?.data ?? []).map((u: AssignableUser) => ({ value: u.id, label: u.name }));

  const assignMutation = useMutation({
    mutationFn: ({ id, userId }: { id: string; userId: string }) => assignContact(id, userId),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
      qc.invalidateQueries({ queryKey: ['whatsapp-stats'] });
      notifications.show({ message: 'Contact reassigned.', color: 'green' });
      setReassignContact(null);
      setReassignUserId(null);
    },
    onError: () => notifications.show({ message: 'Could not reassign contact.', color: 'red' }),
  });

  const deleteCampaignMutation = useMutation({
    mutationFn: deleteCampaign,
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['whatsapp-campaigns'] });
      notifications.show({ message: 'Campaign deleted', color: 'red' });
    },
  });

  const updateNextFollowupMutation = useMutation({
    mutationFn: ({ contactId, followupId, date }: { contactId: string; followupId: string; date: string | null }) =>
      updateFollowupNextDate(contactId, followupId, date),
    onSuccess: () => {
      qc.invalidateQueries({ queryKey: ['whatsapp-followup-log'] });
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
      notifications.show({ message: 'Next follow-up date updated.', color: 'green' });
    },
    onError: () => notifications.show({ message: 'Could not update next follow-up date.', color: 'red' }),
  });

  const toggleImportant = (contact: WhatsappContact) => {
    updateContact(contact.id, { is_important: !contact.is_important }).then(() => {
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
    });
  };

  // Exports honor the Contacts tab's current search/label/source filters -- whatever is
  // on screen is what goes out, same convention as the Clients page's own CSV/VCF export.
  const handleExportCsv = () => {
    const esc = (v: string | number | null | undefined) => `"${String(v ?? '').replace(/"/g, '""')}"`;
    const header = ['Name', 'Phone', 'Stage', 'Source', 'Campaign', 'Notes', 'Added', 'Opted Out'];
    const rows = [
      header.join(','),
      ...contacts.map((c) => [
        esc(c.name), esc(c.phone), esc(LABEL_META[c.label]?.label ?? c.label), esc(SOURCE_META[c.source] ?? c.source),
        esc(c.campaign?.name), esc(c.notes), esc(c.created_at?.slice(0, 10)), esc(c.followup_opt_out_at ? 'Yes' : 'No'),
      ].join(',')),
    ];
    const blob = new Blob([rows.join('\n')], { type: 'text/csv' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `whatsapp-contacts-${new Date().toISOString().slice(0, 10)}.csv`;
    a.click();
    URL.revokeObjectURL(url);
    notifications.show({ message: `${contacts.length} contact(s) exported to CSV`, color: 'green' });
  };

  const handleExportVcf = () => {
    const vcards = contacts.map((c) => {
      const { lastName, firstName } = vcardNameParts(c.name);
      const note = [LABEL_META[c.label]?.label ?? c.label, c.campaign?.name, c.followup_opt_out_at ? 'Opted Out' : null].filter(Boolean).join(' · ');
      const lines = [
        'BEGIN:VCARD',
        'VERSION:3.0',
        `FN:${vcardEscape(c.name)}`,
        `N:${lastName};${firstName};;;`,
        `TEL;TYPE=CELL:${vcardEscape(c.phone)}`,
      ];
      if (note) lines.push(`NOTE:${vcardEscape(note)}`);
      lines.push('END:VCARD');
      return lines.join('\r\n');
    });
    const blob = new Blob([vcards.join('\r\n')], { type: 'text/vcard' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `whatsapp-contacts-${new Date().toISOString().slice(0, 10)}.vcf`;
    a.click();
    URL.revokeObjectURL(url);
    notifications.show({ message: `${contacts.length} contact(s) exported to VCF`, color: 'green' });
  };

  return (
    <Stack>
      <Group justify="space-between">
        <Group gap="xs">
          <ThemeIcon color="green" variant="light" size="lg" radius="xl">
            <IconBrandWhatsapp size={20} />
          </ThemeIcon>
          <Title order={2}>WhatsApp Marketing</Title>
        </Group>
        {tab === 'contacts' && (
          <Group gap="xs">
            <Button variant="light" leftSection={<IconDownload size={16} />} onClick={handleExportCsv} disabled={contacts.length === 0}>
              Export CSV
            </Button>
            <Button variant="light" leftSection={<IconAddressBook size={16} />} onClick={handleExportVcf} disabled={contacts.length === 0}>
              Export VCF
            </Button>
            {can('whatsapp_contacts.view_all') && contacts.some((c) => !c.creator) && (
              <Button
                variant="light"
                leftSection={<IconUserPlus size={16} />}
                loading={bulkClaimMutation.isPending}
                onClick={() => bulkClaimMutation.mutate(contacts.filter((c) => !c.creator).map((c) => c.id))}
              >
                Claim my customers ({contacts.filter((c) => !c.creator).length})
              </Button>
            )}
            {can('whatsapp_contacts.create') && (
              <Button leftSection={<IconPlus size={16} />} color="green" onClick={() => { setEditContact(null); setFormOpened(true); }}>
                Add Contact
              </Button>
            )}
          </Group>
        )}
        {tab === 'campaigns' && can('whatsapp_campaigns.create') && (
          <Button leftSection={<IconPlus size={16} />} color="green" onClick={() => { setEditCampaign(null); setCampaignFormOpened(true); }}>
            New Campaign
          </Button>
        )}
      </Group>

      {/* Stats */}
      {stats && (
        <SimpleGrid cols={{ base: 2, sm: 4 }}>
          <Card withBorder padding="sm" radius="md">
            <Group gap="xs">
              <ThemeIcon color="blue" variant="light"><IconUsers size={16} /></ThemeIcon>
              <div>
                <Text size="xs" c="dimmed">Total Contacts</Text>
                <Text fw={700}>{stats.total}</Text>
              </div>
            </Group>
          </Card>
          <Card withBorder padding="sm" radius="md">
            <Group gap="xs">
              <ThemeIcon color="green" variant="light"><IconUserCheck size={16} /></ThemeIcon>
              <div>
                <Text size="xs" c="dimmed">Converted to Clients</Text>
                <Text fw={700}>{stats.converted}</Text>
              </div>
            </Group>
          </Card>
          <Card withBorder padding="sm" radius="md">
            <Group gap="xs">
              <ThemeIcon color="violet" variant="light"><IconBrandWhatsapp size={16} /></ThemeIcon>
              <div>
                <Text size="xs" c="dimmed">From WhatsApp Ads</Text>
                <Text fw={700}>{stats.by_source?.whatsapp_ad ?? 0}</Text>
              </div>
            </Group>
          </Card>
          <Card withBorder padding="sm" radius="md">
            <Group gap="xs">
              <ThemeIcon color="orange" variant="light"><IconChartBar size={16} /></ThemeIcon>
              <div>
                <Text size="xs" c="dimmed">Conversion Rate</Text>
                <Text fw={700}>
                  {stats.total > 0 ? `${Math.round((stats.converted / stats.total) * 100)}%` : '0%'}
                </Text>
              </div>
            </Group>
          </Card>
        </SimpleGrid>
      )}

      <Tabs value={tab} onChange={(v) => setTab(v ?? 'contacts')}>
        <Tabs.List>
          {can('whatsapp_contacts.read') && <Tabs.Tab value="contacts" leftSection={<IconUsers size={14} />}>Contacts</Tabs.Tab>}
          {can('whatsapp_contacts.messages') && (
            <Tabs.Tab value="messages" leftSection={<IconMessageCircle size={14} />}>
              Messages {awaitingReplyCount > 0 && <Badge size="xs" ml={4} color="red">{awaitingReplyCount}</Badge>}
            </Tabs.Tab>
          )}
          {can('whatsapp_campaigns.read') && (
            <Tabs.Tab value="campaigns" leftSection={<IconSpeakerphone size={14} />}>
              Ad Campaigns {campaigns.length > 0 && <Badge size="xs" ml={4}>{campaigns.length}</Badge>}
            </Tabs.Tab>
          )}
          {can('whatsapp_contacts.log') && (
            <>
              <Tabs.Tab value="calls_today" leftSection={<IconPhone size={14} />}>
                Calls Today {callQueue.length > 0 && <Badge size="xs" ml={4} color={callQueue.some((c) => c.days_overdue > 0) ? 'red' : 'teal'}>{callQueue.length}</Badge>}
              </Tabs.Tab>
              <Tabs.Tab value="whatsapp_today" leftSection={<IconBrandWhatsapp size={14} />}>
                WhatsApp Today {whatsappQueue.length > 0 && <Badge size="xs" ml={4} color="green">{whatsappQueue.length}</Badge>}
              </Tabs.Tab>
              <Tabs.Tab value="calendar" leftSection={<IconCalendar size={14} />}>Calendar</Tabs.Tab>
              <Tabs.Tab value="call_log" leftSection={<IconHistory size={14} />}>Call Log</Tabs.Tab>
            </>
          )}
        </Tabs.List>

        {/* Contacts Tab */}
        <Tabs.Panel value="contacts" pt="md">
          <Stack gap="sm">
            {/* Pipeline badges */}
            <Group gap="xs" wrap="wrap">
              {LABEL_ORDER.map((l) => (
                <Badge
                  key={l}
                  color={LABEL_META[l].color}
                  variant={labelFilter === l ? 'filled' : 'light'}
                  style={{ cursor: 'pointer' }}
                  onClick={() => setLabelFilter(labelFilter === l ? '' : l)}
                >
                  {LABEL_META[l].label} ({stats?.by_label?.[l] ?? 0})
                </Badge>
              ))}
            </Group>

            <Group>
              <TextInput
                placeholder="Search name or phone..."
                leftSection={<IconSearch size={14} />}
                value={search}
                onChange={(e) => setSearch(e.currentTarget.value)}
                w={220}
              />
              <Select data={LABEL_OPTIONS} value={labelFilter} onChange={(v) => setLabelFilter(v ?? '')} w={160} />
              <Select data={SOURCE_OPTIONS} value={sourceFilter} onChange={(v) => setSourceFilter(v ?? '')} w={160} />
            </Group>

            <Table.ScrollContainer minWidth={750}>
              <Table highlightOnHover>
                <Table.Thead>
                  <Table.Tr>
                    <Table.Th w={40}>#</Table.Th>
                    <Table.Th></Table.Th>
                    <Table.Th>Name</Table.Th>
                    <Table.Th>Phone</Table.Th>
                    <Table.Th>Services</Table.Th>
                    <Table.Th>Stage</Table.Th>
                    <Table.Th>Source</Table.Th>
                    <Table.Th>Campaign</Table.Th>
                    <Table.Th>Follow-up</Table.Th>
                    <Table.Th>Client</Table.Th>
                    <Table.Th>Registered By</Table.Th>
                    <Table.Th></Table.Th>
                  </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {isLoading ? (
                    <Table.Tr><Table.Td colSpan={12}><Text c="dimmed" ta="center" py="md">Loading...</Text></Table.Td></Table.Tr>
                  ) : contacts.length === 0 ? (
                    <Table.Tr><Table.Td colSpan={12}><Text c="dimmed" ta="center" py="md">No contacts found</Text></Table.Td></Table.Tr>
                  ) : contacts.map((c, idx) => (
                    <Table.Tr key={c.id}>
                      <Table.Td><Text size="sm" c="dimmed">{idx + 1}</Text></Table.Td>
                      <Table.Td>
                        <ActionIcon variant="subtle" color="yellow" onClick={() => toggleImportant(c)}>
                          {c.is_important ? <IconStarFilled size={16} /> : <IconStar size={16} />}
                        </ActionIcon>
                      </Table.Td>
                      <Table.Td fw={c.is_important ? 600 : 400}>{c.name}</Table.Td>
                      <Table.Td>
                        <Anchor href={`https://wa.me/${c.phone.replace(/\D/g, '')}`} target="_blank" size="sm">
                          {c.phone}
                        </Anchor>
                      </Table.Td>
                      <Table.Td>
                        <Group gap={4} wrap="wrap">
                          {c.services?.length
                            ? c.services.map(s => <Badge key={s} size="xs" variant="outline">{s}</Badge>)
                            : <Text size="xs" c="dimmed">—</Text>}
                        </Group>
                      </Table.Td>
                      <Table.Td>
                        <Group gap={4} wrap="nowrap">
                          <Badge color={LABEL_META[c.label].color} variant="light">{LABEL_META[c.label].label}</Badge>
                          {c.followup_opt_out_at && <Badge color="gray" variant="outline" size="xs">Not Interested</Badge>}
                        </Group>
                      </Table.Td>
                      <Table.Td><Text size="sm">{SOURCE_META[c.source]}</Text></Table.Td>
                      <Table.Td>
                        <Text size="sm" c="dimmed">{c.campaign?.name ?? '—'}</Text>
                      </Table.Td>
                      <Table.Td>
                        <Text size="sm" c={c.next_followup_date && new Date(c.next_followup_date) < new Date() ? 'red' : undefined}>
                          {c.next_followup_date ?? '—'}
                        </Text>
                      </Table.Td>
                      <Table.Td>
                        {c.client
                          ? <Text size="sm" c="green">{c.client.name}</Text>
                          : <Text size="sm" c="dimmed">—</Text>}
                      </Table.Td>
                      <Table.Td>
                        <Text size="sm" c="dimmed">{c.creator?.name ?? '—'}</Text>
                      </Table.Td>
                      <Table.Td>
                        <Group gap={4} justify="flex-end">
                          {can('whatsapp_contacts.update') && !c.creator && (
                            <Tooltip label="Assign to me">
                              <ActionIcon variant="light" color="blue" onClick={() => claimMutation.mutate(c.id)}>
                                <IconUserPlus size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('whatsapp_contacts.update') && c.creator
                            && (c.created_by === myId || can('whatsapp_contacts.view_all')) && (
                            <Tooltip label={c.created_by === myId
                              ? 'Unassign from me (release to shared pool)'
                              : `Unassign from ${c.creator.name}`}>
                              <ActionIcon variant="light" color="orange"
                                loading={unclaimMutation.isPending && unclaimMutation.variables === c.id}
                                onClick={() => unclaimMutation.mutate(c.id)}>
                                <IconUserMinus size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('whatsapp_contacts.view_all') && (
                            <Tooltip label={c.creator ? `Owner: ${c.creator.name} — reassign` : 'Assign to a user'}>
                              <ActionIcon variant="light" color="grape"
                                onClick={() => { setReassignContact(c); setReassignUserId(c.created_by); }}>
                                <IconUserCog size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('whatsapp_contacts.log') && (
                            <Tooltip label="Call Script">
                              <ActionIcon variant="light" color="violet" onClick={() => setScriptContact(c)}>
                                <IconScript size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('whatsapp_contacts.log') && (
                            <Tooltip label="Log Call / Follow-up">
                              <ActionIcon variant="light" color="teal" onClick={() => setFollowupContact(c)}>
                                <IconPhone size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('whatsapp_contacts.log') && c.label === 'lead' && (
                            c.followup_opt_out_at ? (
                              <Tooltip label="Re-activate follow-up">
                                <ActionIcon variant="light" color="green"
                                  loading={optInMutation.isPending && optInMutation.variables === c.id}
                                  onClick={() => optInMutation.mutate(c.id)}>
                                  <IconRotateClockwise size={15} />
                                </ActionIcon>
                              </Tooltip>
                            ) : (
                              <Tooltip label="Not a genuine lead — stop follow-up">
                                <ActionIcon variant="light" color="gray"
                                  loading={optOutMutation.isPending && optOutMutation.variables === c.id}
                                  onClick={() => optOutMutation.mutate(c.id)}>
                                  <IconBan size={15} />
                                </ActionIcon>
                              </Tooltip>
                            )
                          )}
                          {can('whatsapp_contacts.messages') && (
                            <Tooltip label={c.last_inbound_at && (!c.last_outbound_at || c.last_inbound_at > c.last_outbound_at) ? 'Messages — awaiting reply' : 'Messages'}>
                              <ActionIcon
                                variant="light"
                                color={c.last_inbound_at && (!c.last_outbound_at || c.last_inbound_at > c.last_outbound_at) ? 'red' : 'blue'}
                                onClick={() => setMessageContact(c)}
                              >
                                <IconMessageCircle size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('whatsapp_contacts.convert') && !c.client_id && (
                            <Tooltip label="Convert to Client">
                              <ActionIcon variant="light" color="green" onClick={() => setConvertContact(c)}>
                                <IconUserCheck size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('orders.create') && (
                            <Tooltip label="Create Invoice">
                              <ActionIcon variant="light" color="violet" onClick={() => setInvoiceContact(c)}>
                                <IconFileInvoice size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('whatsapp_contacts.update') && (
                            <ActionIcon variant="light" onClick={() => { setEditContact(c); setFormOpened(true); }}>
                              <IconEdit size={15} />
                            </ActionIcon>
                          )}
                          {can('whatsapp_contacts.delete') && (
                            <ActionIcon variant="light" color="red" onClick={() => deleteMutation.mutate(c.id)}>
                              <IconTrash size={15} />
                            </ActionIcon>
                          )}
                        </Group>
                      </Table.Td>
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
            </Table.ScrollContainer>
          </Stack>
        </Tabs.Panel>

        {/* Messages Tab */}
        <Tabs.Panel value="messages" pt="md">
          <Table.ScrollContainer minWidth={600}>
            <Table highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th w={40}>#</Table.Th>
                  <Table.Th>Name</Table.Th>
                  <Table.Th>Phone</Table.Th>
                  <Table.Th>Stage</Table.Th>
                  <Table.Th>Last activity</Table.Th>
                  <Table.Th>Status</Table.Th>
                  <Table.Th></Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {conversations.length === 0 ? (
                  <Table.Tr><Table.Td colSpan={7}><Text c="dimmed" ta="center" py="md">No conversations yet</Text></Table.Td></Table.Tr>
                ) : conversations.map((c, idx) => {
                  const awaitingReply = !!c.last_inbound_at && (!c.last_outbound_at || c.last_inbound_at > c.last_outbound_at);
                  const lastAt = [c.last_inbound_at, c.last_outbound_at].filter(Boolean).sort().at(-1);
                  return (
                    <Table.Tr key={c.id} style={{ cursor: 'pointer' }} onClick={() => setMessageContact(c)}>
                      <Table.Td><Text size="sm" c="dimmed">{idx + 1}</Text></Table.Td>
                      <Table.Td fw={c.is_important ? 600 : 400}>{c.name}</Table.Td>
                      <Table.Td><Text size="sm">{c.phone}</Text></Table.Td>
                      <Table.Td>
                        <Badge color={LABEL_META[c.label].color} variant="light">{LABEL_META[c.label].label}</Badge>
                      </Table.Td>
                      <Table.Td>
                        <Text size="sm" c="dimmed">{lastAt ? new Date(lastAt).toLocaleString() : '—'}</Text>
                      </Table.Td>
                      <Table.Td>
                        {awaitingReply
                          ? <Badge color="red" variant="light">Awaiting reply</Badge>
                          : <Badge color="gray" variant="light">Replied</Badge>}
                      </Table.Td>
                      <Table.Td>
                        <ActionIcon variant="light" color={awaitingReply ? 'red' : 'blue'} onClick={(e) => { e.stopPropagation(); setMessageContact(c); }}>
                          <IconMessageCircle size={15} />
                        </ActionIcon>
                      </Table.Td>
                    </Table.Tr>
                  );
                })}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Tabs.Panel>

        {/* Campaigns Tab */}
        <Tabs.Panel value="campaigns" pt="md">
          <Table.ScrollContainer minWidth={600}>
            <Table highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th w={40}>#</Table.Th>
                  <Table.Th>Campaign</Table.Th>
                  <Table.Th>Start Date</Table.Th>
                  <Table.Th>End Date</Table.Th>
                  <Table.Th>Budget</Table.Th>
                  <Table.Th>Leads</Table.Th>
                  <Table.Th>Converted</Table.Th>
                  <Table.Th>Cost / Lead</Table.Th>
                  <Table.Th>Revenue</Table.Th>
                  <Table.Th>Cost / Paying Customer</Table.Th>
                  <Table.Th></Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {campaigns.length === 0 ? (
                  <Table.Tr><Table.Td colSpan={11}><Text c="dimmed" ta="center" py="md">No campaigns yet</Text></Table.Td></Table.Tr>
                ) : campaigns.map((camp, idx) => {
                  const costPerLead = camp.leads_count > 0 ? camp.budget / camp.leads_count : null;
                  return (
                    <Table.Tr key={camp.id}>
                      <Table.Td><Text size="sm" c="dimmed">{idx + 1}</Text></Table.Td>
                      <Table.Td fw={500}>{camp.name}</Table.Td>
                      <Table.Td>{camp.start_date}</Table.Td>
                      <Table.Td>{camp.end_date ?? '—'}</Table.Td>
                      <Table.Td>{formatCurrency(camp.budget)}</Table.Td>
                      <Table.Td>
                        <Badge variant="light" color="blue">{camp.leads_count}</Badge>
                      </Table.Td>
                      <Table.Td>
                        <Badge variant="light" color="green">{camp.converted_count}</Badge>
                      </Table.Td>
                      <Table.Td>
                        <Text size="sm" c="dimmed">
                          {costPerLead != null ? formatCurrency(costPerLead) : '—'}
                        </Text>
                      </Table.Td>
                      <Table.Td>
                        <Text size="sm" fw={600} c={camp.revenue > 0 ? 'green' : undefined}>
                          {formatCurrency(camp.revenue)}
                        </Text>
                      </Table.Td>
                      <Table.Td>
                        <Text size="sm" c="dimmed">
                          {camp.cost_per_paying_customer != null ? formatCurrency(camp.cost_per_paying_customer) : '—'}
                        </Text>
                      </Table.Td>
                      <Table.Td>
                        <Group gap={4} justify="flex-end">
                          {camp.converted_count > 0 && (
                            <Tooltip label="View paying customers & invoices">
                              <ActionIcon variant="light" color="green" onClick={() => setPayersCampaign(camp)}>
                                <IconUserCheck size={15} />
                              </ActionIcon>
                            </Tooltip>
                          )}
                          {can('whatsapp_campaigns.update') && (
                            <ActionIcon variant="light" onClick={() => { setEditCampaign(camp); setCampaignFormOpened(true); }}>
                              <IconEdit size={15} />
                            </ActionIcon>
                          )}
                          {can('whatsapp_campaigns.delete') && (
                            <ActionIcon variant="light" color="red" onClick={() => deleteCampaignMutation.mutate(camp.id)}>
                              <IconTrash size={15} />
                            </ActionIcon>
                          )}
                        </Group>
                      </Table.Td>
                    </Table.Tr>
                  );
                })}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Tabs.Panel>

        {/* Calls Today Tab — actionable call queue, due or overdue right now */}
        <Tabs.Panel value="calls_today" pt="md">
          <Table.ScrollContainer minWidth={600}>
            <Table highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th w={40}>#</Table.Th>
                  <Table.Th>Name</Table.Th>
                  <Table.Th>Phone</Table.Th>
                  <Table.Th>Day</Table.Th>
                  <Table.Th>Status</Table.Th>
                  <Table.Th style={{ position: 'sticky', right: 0, background: 'var(--mantine-color-body)' }}></Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {callQueue.length === 0 ? (
                  <Table.Tr><Table.Td colSpan={6}><Text c="dimmed" ta="center" py="md">No calls due today</Text></Table.Td></Table.Tr>
                ) : callQueue.map((q, idx) => (
                  <Table.Tr key={q.touch_id}>
                    <Table.Td><Text size="sm" c="dimmed">{idx + 1}</Text></Table.Td>
                    <Table.Td style={{ maxWidth: 220, whiteSpace: 'normal', wordBreak: 'break-word' }}>{q.name}</Table.Td>
                    <Table.Td>
                      <Anchor href={`https://wa.me/${q.phone.replace(/\D/g, '')}`} target="_blank" size="sm">{q.phone}</Anchor>
                    </Table.Td>
                    <Table.Td><Text size="sm" c="dimmed">Siku {q.day_mark}</Text></Table.Td>
                    <Table.Td>
                      <Group gap={4} wrap="nowrap">
                        {q.days_overdue > 0
                          ? <Badge color="red" variant="light">Overdue {q.days_overdue}d</Badge>
                          : <Badge color="teal" variant="light">Due today</Badge>}
                        {q.opted_out_at && <Badge color="gray" variant="outline" size="xs">Not Interested</Badge>}
                      </Group>
                    </Table.Td>
                    <Table.Td style={{ position: 'sticky', right: 0, background: 'var(--mantine-color-body)' }}>
                      <Button
                        size="xs" variant="light" color="teal"
                        onClick={() => {
                          // callQueue is not restricted by ownership the way `contacts` is,
                          // so a queued contact owned by someone else may be missing from
                          // `contacts` -- fall back to a minimal contact built from the
                          // queue row itself so the button always opens the drawer.
                          const full = contacts.find((c) => c.id === q.contact_id);
                          setFollowupContact(full ?? {
                            id: q.contact_id,
                            name: q.name,
                            phone: q.phone,
                            label: q.label as WhatsappContact['label'],
                            is_important: false,
                            source: 'other',
                            services: null,
                            campaign_id: null,
                            campaign: null,
                            notes: null,
                            next_followup_date: null,
                            assigned_to: null,
                            client_id: null,
                            client: null,
                            assigned_user: null,
                            created_by: null,
                            creator: null,
                            created_at: '',
                            last_inbound_at: null,
                            last_outbound_at: null,
                            followup_opt_out_at: null,
                          });
                        }}
                      >
                        Log Call
                      </Button>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Tabs.Panel>

        {/* WhatsApp Today Tab — who the daily cadence cron will message today (pending = not yet sent) */}
        <Tabs.Panel value="whatsapp_today" pt="md">
          <Text size="xs" c="dimmed" mb="sm">
            Sent automatically by the daily cron (09:00 Africa/Dar_es_Salaam) using the approved "lead_check_in" template. This list is who is still pending — it empties out once the cron has run for the day.
          </Text>
          <Table.ScrollContainer minWidth={600}>
            <Table highlightOnHover>
              <Table.Thead>
                <Table.Tr>
                  <Table.Th w={40}>#</Table.Th>
                  <Table.Th>Name</Table.Th>
                  <Table.Th>Phone</Table.Th>
                  <Table.Th>Day</Table.Th>
                  <Table.Th>Status</Table.Th>
                </Table.Tr>
              </Table.Thead>
              <Table.Tbody>
                {whatsappQueue.length === 0 ? (
                  <Table.Tr><Table.Td colSpan={5}><Text c="dimmed" ta="center" py="md">None pending — either already sent today, or none due</Text></Table.Td></Table.Tr>
                ) : whatsappQueue.map((q, idx) => (
                  <Table.Tr key={q.touch_id}>
                    <Table.Td><Text size="sm" c="dimmed">{idx + 1}</Text></Table.Td>
                    <Table.Td>{q.name}</Table.Td>
                    <Table.Td>
                      <Anchor href={`https://wa.me/${q.phone.replace(/\D/g, '')}`} target="_blank" size="sm">{q.phone}</Anchor>
                    </Table.Td>
                    <Table.Td><Text size="sm" c="dimmed">Siku {q.day_mark}</Text></Table.Td>
                    <Table.Td>
                      <Group gap={4} wrap="nowrap">
                        {q.days_overdue > 0
                          ? <Badge color="red" variant="light">Overdue {q.days_overdue}d</Badge>
                          : <Badge color="green" variant="light">Pending today</Badge>}
                        {q.opted_out_at && <Badge color="gray" variant="outline" size="xs">Not Interested</Badge>}
                      </Group>
                    </Table.Td>
                  </Table.Tr>
                ))}
              </Table.Tbody>
            </Table>
          </Table.ScrollContainer>
        </Tabs.Panel>

        {/* Calendar Tab — scheduled follow-up cadence touches (call + WhatsApp) */}
        <Tabs.Panel value="calendar" pt="md">
          <ActivityCalendar data={followupCalendarDays} />
        </Tabs.Panel>

        {/* Call Log Tab — every logged call (any outcome/notes), team-wide, for a chosen date range */}
        <Tabs.Panel value="call_log" pt="md">
          <Stack gap="sm">
            <Group>
              <DatePickerInput
                type="range"
                value={logRange}
                onChange={(v) => setLogRange(v as [Date | null, Date | null])}
                leftSection={<IconCalendar size={14} />}
                placeholder="Select date range"
                size="sm"
                clearable={false}
                maxDate={new Date()}
                style={{ minWidth: 260 }}
              />
            </Group>

            <Table.ScrollContainer minWidth={750}>
              <Table highlightOnHover>
                <Table.Thead>
                  <Table.Tr>
                    <Table.Th w={40}>#</Table.Th>
                    <Table.Th>Date</Table.Th>
                    <Table.Th>Name</Table.Th>
                    <Table.Th>Phone</Table.Th>
                    <Table.Th>Outcome</Table.Th>
                    <Table.Th>Notes</Table.Th>
                    <Table.Th>Next Follow-up</Table.Th>
                    <Table.Th>Logged By</Table.Th>
                  </Table.Tr>
                </Table.Thead>
                <Table.Tbody>
                  {logLoading ? (
                    <Table.Tr><Table.Td colSpan={8}><Text c="dimmed" ta="center" py="md">Loading...</Text></Table.Td></Table.Tr>
                  ) : followupLog.length === 0 ? (
                    <Table.Tr><Table.Td colSpan={8}><Text c="dimmed" ta="center" py="md">No calls logged in this date range</Text></Table.Td></Table.Tr>
                  ) : followupLog.map((f, idx) => (
                    <Table.Tr key={f.id}>
                      <Table.Td><Text size="sm" c="dimmed">{idx + 1}</Text></Table.Td>
                      <Table.Td><Text size="sm">{f.call_date}</Text></Table.Td>
                      <Table.Td style={{ maxWidth: 200, whiteSpace: 'normal', wordBreak: 'break-word' }}>{f.name}</Table.Td>
                      <Table.Td>
                        <Anchor href={`https://wa.me/${f.phone.replace(/\D/g, '')}`} target="_blank" size="sm">{f.phone}</Anchor>
                      </Table.Td>
                      <Table.Td><Badge color={OUTCOME_META[f.outcome]?.color} variant="light">{OUTCOME_META[f.outcome]?.label ?? f.outcome}</Badge></Table.Td>
                      <Table.Td style={{ maxWidth: 260, whiteSpace: 'normal', wordBreak: 'break-word' }}>
                        <Text size="sm" c={f.notes ? undefined : 'dimmed'}>{f.notes || '—'}</Text>
                      </Table.Td>
                      <Table.Td>
                        <DateInput
                          size="xs"
                          valueFormat="YYYY-MM-DD"
                          clearable
                          placeholder="Not set"
                          w={140}
                          value={f.next_followup_date ? new Date(f.next_followup_date) : null}
                          onChange={(d) => updateNextFollowupMutation.mutate({
                            contactId: f.contact_id,
                            followupId: f.id,
                            date: d ? dayjs(d).format('YYYY-MM-DD') : null,
                          })}
                        />
                      </Table.Td>
                      <Table.Td><Text size="sm" c="dimmed">{f.logged_by ?? '—'}</Text></Table.Td>
                    </Table.Tr>
                  ))}
                </Table.Tbody>
              </Table>
            </Table.ScrollContainer>
          </Stack>
        </Tabs.Panel>
      </Tabs>

      <WhatsappContactForm opened={formOpened} onClose={() => setFormOpened(false)} contact={editContact} />
      <ConvertToClientModal contact={convertContact} onClose={() => setConvertContact(null)} />
      <CreateInvoiceModal contact={invoiceContact} onClose={() => setInvoiceContact(null)} />
      <CallScriptModal contact={scriptContact} onClose={() => setScriptContact(null)} />
      <CampaignForm opened={campaignFormOpened} onClose={() => setCampaignFormOpened(false)} campaign={editCampaign} />
      <CampaignPayersModal
        campaignId={payersCampaign?.id ?? null}
        campaignName={payersCampaign?.name ?? null}
        onClose={() => setPayersCampaign(null)}
      />
      <FollowupDrawer contact={followupContact} onClose={() => setFollowupContact(null)} />
      <MessageThreadDrawer contact={messageContact} onClose={() => setMessageContact(null)} />

      <Modal
        opened={!!reassignContact}
        onClose={() => { setReassignContact(null); setReassignUserId(null); }}
        title="Reassign contact"
        centered
      >
        <Stack>
          <Text size="sm">
            Assign <Text span fw={600}>{reassignContact?.name}</Text> to a user. They will see it as their own contact.
          </Text>
          <Select
            label="User"
            placeholder="Select a user"
            searchable
            data={userOptions}
            value={reassignUserId}
            onChange={setReassignUserId}
            nothingFoundMessage="No users"
          />
          <Group justify="flex-end">
            <Button variant="default" onClick={() => { setReassignContact(null); setReassignUserId(null); }}>Cancel</Button>
            <Button
              color="grape"
              disabled={!reassignUserId}
              loading={assignMutation.isPending}
              onClick={() => reassignContact && reassignUserId && assignMutation.mutate({ id: reassignContact.id, userId: reassignUserId })}
            >
              Reassign
            </Button>
          </Group>
        </Stack>
      </Modal>
    </Stack>
  );
}
