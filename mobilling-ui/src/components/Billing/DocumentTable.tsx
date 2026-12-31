import { Table, Badge, ActionIcon, Text, Menu, Group, Stack, Tooltip, Loader, Center, Checkbox } from '@mantine/core';
import { IconEye, IconEdit, IconTrash, IconDots, IconBell, IconX, IconRefresh, IconSend, IconCheck, IconArrowBack, IconCalendarEvent } from '@tabler/icons-react';
import { Document } from '../../api/documents';
import { FollowupSummary } from '../../api/followups';
import { formatCurrency } from '../../utils/formatCurrency';
import { formatDate } from '../../utils/formatDate';
import { usePermissions } from '../../hooks/usePermissions';
import CollectionReviewBadge from '../Collections/CollectionReviewBadge';
import FollowupCell from './FollowupCell';

interface Props {
  documents: Document[];
  onView: (doc: Document) => void;
  onEdit: (doc: Document) => void;
  onDelete: (doc: Document) => void;
  onRemind?: (doc: Document) => void;
  onCancel?: (doc: Document) => void;
  onUncancel?: (doc: Document) => void;
  onSubmitForApproval?: (doc: Document) => void;
  onApprove?: (doc: Document) => void;
  onReject?: (doc: Document) => void;
  onExtendDueDate?: (doc: Document) => void;
  onReturnToDraft?: (doc: Document) => void;
  /** Invoices only: opens the Follow-up modal for this invoice. Presence of this prop shows the column. */
  onFollowup?: (doc: Document) => void;
  followupSummaries?: Record<string, FollowupSummary>;
  startIndex?: number;
  loading?: boolean;
  selectable?: boolean;
  selectedIds?: string[];
  onSelectionChange?: (ids: string[]) => void;
}

const statusColors: Record<string, string> = {
  draft: 'gray',
  pending_approval: 'violet',
  sent: 'blue',
  accepted: 'teal',
  rejected: 'red',
  paid: 'green',
  overdue: 'orange',
  partial: 'yellow',
  cancelled: 'red',
};

const statusLabels: Record<string, string> = {
  pending_approval: 'Pending Approval',
};

const stageLabels: Record<string, string> = {
  late_fee_applied: 'Late fee added',
  reminder_7d: '7-day reminder sent',
  termination_warning: 'Termination warning sent',
};

function expiryColor(dateStr: string | null): string | undefined {
  if (!dateStr) return undefined;
  const days = (new Date(dateStr).getTime() - Date.now()) / 86400000;
  if (days < 0) return 'red';
  if (days <= 30) return 'orange';
  return undefined;
}

export default function DocumentTable({ documents, onView, onEdit, onDelete, onRemind, onCancel, onUncancel, onSubmitForApproval, onApprove, onReject, onExtendDueDate, onReturnToDraft, onFollowup, followupSummaries, startIndex = 1, loading, selectable, selectedIds = [], onSelectionChange }: Props) {
  const { can } = usePermissions();
  const showFollowup = !!onFollowup && can('menu.followups');
  const isInvoice = !!onFollowup;
  if (loading) {
    return <Center py="xl"><Loader /></Center>;
  }
  if (documents.length === 0) {
    return <Text c="dimmed" ta="center" py="xl">No documents found</Text>;
  }

  // Only unpaid invoices can be selected for merge
  const selectableDocs = documents.filter((d) => !['paid', 'draft', 'cancelled', 'pending_approval'].includes(d.status));
  const allSelectableSelected = selectableDocs.length > 0 && selectableDocs.every((d) => selectedIds.includes(d.id));

  const toggleAll = () => {
    if (!onSelectionChange) return;
    if (allSelectableSelected) {
      onSelectionChange([]);
    } else {
      onSelectionChange(selectableDocs.map((d) => d.id));
    }
  };

  const toggleOne = (id: string) => {
    if (!onSelectionChange) return;
    if (selectedIds.includes(id)) {
      onSelectionChange(selectedIds.filter((i) => i !== id));
    } else {
      onSelectionChange([...selectedIds, id]);
    }
  };

  return (
    <Table.ScrollContainer minWidth={650}>
      <Table striped highlightOnHover>
        <Table.Thead>
          <Table.Tr>
            {selectable && (
              <Table.Th w={40}>
                <Checkbox
                  size="xs"
                  checked={allSelectableSelected}
                  indeterminate={selectedIds.length > 0 && !allSelectableSelected}
                  onChange={toggleAll}
                />
              </Table.Th>
            )}
            <Table.Th w={50}>#</Table.Th>
            <Table.Th>Number</Table.Th>
            <Table.Th>Description</Table.Th>
            <Table.Th>Client</Table.Th>
            <Table.Th>Date</Table.Th>
            <Table.Th>Total</Table.Th>
            <Table.Th>Status</Table.Th>
            {isInvoice && <Table.Th>Domain / Hosting</Table.Th>}
            {isInvoice && <Table.Th>Last Payment</Table.Th>}
            {showFollowup && <Table.Th>Follow-up</Table.Th>}
            <Table.Th w={80}>Actions</Table.Th>
          </Table.Tr>
        </Table.Thead>
      <Table.Tbody>
        {documents.map((doc, index) => {
          const isCancelled = doc.status === 'cancelled';
          const isUnpaid = !isCancelled && !['paid', 'draft', 'pending_approval'].includes(doc.status);
          const isSelectable = selectable && isUnpaid;
          return (
            <Table.Tr key={doc.id} style={{ cursor: 'pointer', opacity: isCancelled ? 0.5 : 1 }} onClick={() => onView(doc)}>
              {selectable && (
                <Table.Td onClick={(e) => e.stopPropagation()}>
                  {isSelectable ? (
                    <Checkbox
                      size="xs"
                      checked={selectedIds.includes(doc.id)}
                      onChange={() => toggleOne(doc.id)}
                    />
                  ) : (
                    <Checkbox size="xs" disabled />
                  )}
                </Table.Td>
              )}
              <Table.Td><Text size="sm" c="dimmed">{startIndex + index}</Text></Table.Td>
              <Table.Td fw={500} td={isCancelled ? 'line-through' : undefined}>{doc.document_number}</Table.Td>
              <Table.Td c="dimmed" maw={220} style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                {doc.items?.[0]?.description || doc.notes || '—'}
              </Table.Td>
              <Table.Td td={isCancelled ? 'line-through' : undefined}>
                <Group gap={6} wrap="nowrap">
                  <Text size="sm">{doc.client?.name || '—'}</Text>
                  {!!doc.client_unpaid_count && doc.client_unpaid_count > 1 && (
                    <Tooltip label={`${doc.client_unpaid_count} unpaid invoices for this client`}>
                      <Badge size="xs" color="red" variant="light" circle>{doc.client_unpaid_count}</Badge>
                    </Tooltip>
                  )}
                </Group>
              </Table.Td>
              <Table.Td>{formatDate(doc.date)}</Table.Td>
              <Table.Td td={isCancelled ? 'line-through' : undefined}>{formatCurrency(doc.total)}</Table.Td>
              <Table.Td>
                <Group gap={6}>
                  <Badge color={statusColors[doc.status] || 'gray'} size="sm">
                    {statusLabels[doc.status] || doc.status}
                  </Badge>
                  {doc.type === 'invoice' && ['sent', 'overdue', 'partial'].includes(doc.status) && (
                    <CollectionReviewBadge
                      reviewedAt={doc.collection_reviewed_at}
                      reviewedByName={doc.collection_reviewed_by_name}
                      notes={doc.collection_review_notes}
                      size="xs"
                    />
                  )}
                  {doc.reminder_count > 0 && (
                    <Tooltip label={doc.overdue_stage ? stageLabels[doc.overdue_stage] || doc.overdue_stage : `${doc.reminder_count} reminder(s) sent`}>
                      <Badge variant="light" color="orange" size="sm" leftSection={<IconBell size={10} />}>
                        {doc.reminder_count}
                      </Badge>
                    </Tooltip>
                  )}
                  {doc.allow_installments && (doc.installments?.length ?? 0) > 0 && (() => {
                    const paidCount = doc.installments!.filter((i) => i.status === 'paid').length;
                    return (
                      <Badge variant="light" color="yellow" size="sm">
                        Installment {paidCount}/{doc.installments!.length} paid
                      </Badge>
                    );
                  })()}
                </Group>
              </Table.Td>
              {isInvoice && (
                <Table.Td>
                  {(doc.domains?.length || doc.hosting?.length) ? (
                    <Stack gap={2}>
                      {doc.domains?.map((d) => (
                        <Text key={d.name} size="xs" c={expiryColor(d.expires_at) || 'dimmed'}>
                          {d.name}{d.expires_at ? ` — ${formatDate(d.expires_at)}` : ''}
                        </Text>
                      ))}
                      {doc.hosting?.map((h, i) => (
                        <Tooltip key={i} label={`${h.product_name || h.category || 'Hosting'} (${h.status})`}>
                          <Text size="xs" c={expiryColor(h.expire_date) || 'dimmed'}>
                            {h.category === 'Business E-mail' ? '✉ ' : '🖥 '}{h.expire_date ? formatDate(h.expire_date) : '—'}
                          </Text>
                        </Tooltip>
                      ))}
                    </Stack>
                  ) : (
                    <Text size="xs" c="dimmed">—</Text>
                  )}
                </Table.Td>
              )}
              {isInvoice && (
                <Table.Td>
                  {(() => {
                    const last = (doc.payments ?? []).slice().sort((a, b) => (a.payment_date < b.payment_date ? 1 : -1))[0];
                    if (!last) return <Text size="sm" c="dimmed">—</Text>;
                    return (
                      <Tooltip label={`${last.payment_method}${last.reference ? ` · ${last.reference}` : ''}`}>
                        <Text size="sm">{formatCurrency(last.amount)} <Text span size="xs" c="dimmed">— {formatDate(last.payment_date)}</Text></Text>
                      </Tooltip>
                    );
                  })()}
                </Table.Td>
              )}
              {showFollowup && (
                <Table.Td onClick={(e) => e.stopPropagation()}>
                  {isUnpaid ? (
                    <FollowupCell summary={followupSummaries?.[doc.id]} onClick={() => onFollowup!(doc)} />
                  ) : null}
                </Table.Td>
              )}
              <Table.Td onClick={(e) => e.stopPropagation()}>
                <Menu shadow="md" width={180}>
                  <Menu.Target>
                    <ActionIcon variant="light"><IconDots size={16} /></ActionIcon>
                  </Menu.Target>
                  <Menu.Dropdown>
                    <Menu.Item leftSection={<IconEye size={14} />} onClick={() => onView(doc)}>View</Menu.Item>
                    {can('documents.update') && doc.status !== 'cancelled' && (
                      <Menu.Item leftSection={<IconEdit size={14} />} onClick={() => onEdit(doc)}>Edit</Menu.Item>
                    )}
                    {can('documents.send') && onSubmitForApproval && doc.status === 'draft' && (
                      <Menu.Item
                        leftSection={<IconSend size={14} />}
                        color="violet"
                        onClick={() => onSubmitForApproval(doc)}
                      >
                        Submit for Approval
                      </Menu.Item>
                    )}
                    {can('documents.approve') && onApprove && doc.status === 'pending_approval' && (
                      <Menu.Item
                        leftSection={<IconCheck size={14} />}
                        color="green"
                        onClick={() => onApprove(doc)}
                      >
                        Approve & Send
                      </Menu.Item>
                    )}
                    {can('documents.approve') && onReject && doc.status === 'pending_approval' && (
                      <Menu.Item
                        leftSection={<IconArrowBack size={14} />}
                        color="orange"
                        onClick={() => onReject(doc)}
                      >
                        Return to Draft
                      </Menu.Item>
                    )}
                    {can('documents.send') && onRemind && isUnpaid && (
                      <Menu.Item
                        leftSection={<IconBell size={14} />}
                        color="orange"
                        onClick={() => onRemind(doc)}
                      >
                        Send Reminder
                      </Menu.Item>
                    )}
                    {can('documents.update') && onReturnToDraft && isUnpaid && (
                      <Menu.Item
                        leftSection={<IconArrowBack size={14} />}
                        color="orange"
                        onClick={() => onReturnToDraft(doc)}
                      >
                        Return to Draft
                      </Menu.Item>
                    )}
                    {can('documents.extend_due_date') && onExtendDueDate && isUnpaid && (
                      <Menu.Item
                        leftSection={<IconCalendarEvent size={14} />}
                        color="cyan"
                        onClick={() => onExtendDueDate(doc)}
                      >
                        Extend Due Date
                      </Menu.Item>
                    )}
                    {can('documents.update') && onCancel && isUnpaid && (
                      <Menu.Item
                        leftSection={<IconX size={14} />}
                        color="red"
                        onClick={() => onCancel(doc)}
                      >
                        Cancel
                      </Menu.Item>
                    )}
                    {can('documents.update') && onUncancel && isCancelled && (
                      <Menu.Item
                        leftSection={<IconRefresh size={14} />}
                        color="green"
                        onClick={() => onUncancel(doc)}
                      >
                        Restore
                      </Menu.Item>
                    )}
                    {can('documents.delete') && ['draft', 'rejected', 'cancelled'].includes(doc.status) && (
                      <Menu.Item leftSection={<IconTrash size={14} />} color="red" onClick={() => onDelete(doc)}>Delete</Menu.Item>
                    )}
                  </Menu.Dropdown>
                </Menu>
              </Table.Td>
            </Table.Tr>
          );
        })}
      </Table.Tbody>
      </Table>
    </Table.ScrollContainer>
  );
}
