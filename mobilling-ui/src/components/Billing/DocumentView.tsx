import { Card, Group, Text, Badge, Checkbox, Table, Divider, Button, Stack, NumberInput, Select, TextInput, Textarea, Alert, ActionIcon, CopyButton, Tooltip, Paper, Modal } from '@mantine/core';
import { DateInput } from '@mantine/dates';
import { useForm } from '@mantine/form';
import { modals } from '@mantine/modals';
import { notifications } from '@mantine/notifications';
import { IconFileDownload, IconSend, IconArrowRight, IconCash, IconX, IconRefresh, IconTrash, IconCopy, IconBrandWhatsapp, IconLink, IconCheck, IconArrowBack, IconEdit, IconArrowBackUp, IconReceiptRefund, IconFileInvoice, IconServerBolt, IconMail, IconAlertTriangle } from '@tabler/icons-react';
import { useState } from 'react';
import { useNavigate } from 'react-router-dom';
import { Document, convertDocument, downloadPdf, sendDocument, sendDocumentWhatsApp, createPaymentIn, cancelDocument, uncancelDocument, removeDocumentItem, submitForApproval, approveDocument, rejectDocument, returnDocumentToDraft, createRefund } from '../../api/documents';
import { usePermissions } from '../../hooks/usePermissions';
import { usePaymentMethods } from '../../hooks/usePaymentMethods';
import { useAuth } from '../../context/AuthContext';
import { formatCurrency } from '../../utils/formatCurrency';
import { formatDate } from '../../utils/formatDate';
import dayjs from 'dayjs';
import ApproveCollectionModal from '../Collections/ApproveCollectionModal';
import AssignFollowupModal from '../Collections/AssignFollowupModal';
import CollectionReviewBadge from '../Collections/CollectionReviewBadge';

interface Props {
  document: Document;
  onRefresh: () => void;
  onClose: () => void;
  onEdit?: (doc: Document) => void;
}

const statusColors: Record<string, string> = {
  draft: 'gray', pending_approval: 'violet', sent: 'blue', accepted: 'teal', rejected: 'red',
  paid: 'green', overdue: 'orange', partial: 'yellow', cancelled: 'red',
};

const statusLabels: Record<string, string> = {
  pending_approval: 'Pending Approval',
};

export default function DocumentView({ document: doc, onRefresh, onClose: _onClose, onEdit }: Props) {
  const { methods: paymentMethods, getMethodDetails } = usePaymentMethods();
  const { user } = useAuth();
  const { can } = usePermissions();
  const navigate = useNavigate();
  // The document's own tenant (from GET /documents/{id}) is the authoritative source for
  // outbound branding (company name, late-fee/payment terms) — it's what the WhatsApp
  // "Pay Link" text below is actually about, and it's correct regardless of who's viewing
  // (the logged-in user's own cached tenant object could be stale, or absent entirely for
  // a super-admin impersonation edge case). Fall back to the auth user's tenant only if the
  // document wasn't fetched with it (e.g. an older cached object).
  const tenant = doc.tenant ?? user?.tenant;
  const [showPayment, setShowPayment] = useState(false);
  const [showRefund, setShowRefund] = useState(false);
  const [showApproveCollection, setShowApproveCollection] = useState(false);
  const [showAssign, setShowAssign] = useState(false);
  const [loading, setLoading] = useState('');

  const refundForm = useForm({
    initialValues: {
      amount: doc.paid_amount,
      method: 'wallet' as 'wallet' | 'cash' | 'bank' | 'mpesa' | 'pesapal' | 'other',
      reference: '',
      reason: '',
    },
  });

  const handleRefund = async (values: typeof refundForm.values) => {
    try {
      setLoading('refund');
      const res = await createRefund(doc.id, {
        amount: values.amount,
        method: values.method,
        reference: values.reference || undefined,
        reason: values.reason || undefined,
      });
      notifications.show({ title: 'Refund recorded', message: res.data.message, color: 'green' });
      setShowRefund(false);
      onRefresh();
    } catch (err: any) {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'Refund failed', color: 'red' });
    } finally {
      setLoading('');
    }
  };

  const handleCreditThisInvoice = () => {
    navigate(`/credit-notes?from=${doc.id}`);
  };
  const [showSendConfirm, setShowSendConfirm] = useState(false);
  const [showApproveConfirm, setShowApproveConfirm] = useState(false);
  const [sendEmail, setSendEmail] = useState(true);
  const [sendPaymentReceipt, setSendPaymentReceipt] = useState(true);
  const [selectedItems, setSelectedItems] = useState<string[]>([]);

  const paymentForm = useForm({
    initialValues: {
      amount: doc.balance_due,
      payment_date: new Date(),
      payment_method: paymentMethods[0]?.value || 'bank',
      reference: '',
      notes: '',
    },
  });

  const toggleItem = (itemId: string) => {
    setSelectedItems((prev) => {
      const next = prev.includes(itemId) ? prev.filter((id) => id !== itemId) : [...prev, itemId];
      // Auto-calculate amount from selected items
      const total = (doc.items || [])
        .filter((item) => next.includes(item.id || ''))
        .reduce((sum, item) => sum + parseFloat(String(item.total || 0)), 0);
      paymentForm.setFieldValue('amount', total > 0 ? total : doc.balance_due);
      // Auto-fill notes with selected item descriptions
      if (next.length > 0 && next.length < (doc.items?.length || 0)) {
        const descriptions = (doc.items || [])
          .filter((item) => next.includes(item.id || ''))
          .map((item) => item.description)
          .join(', ');
        paymentForm.setFieldValue('notes', `Payment for: ${descriptions}`);
      } else {
        paymentForm.setFieldValue('notes', '');
      }
      return next;
    });
  };

  const selectAllItems = () => {
    const allIds = (doc.items || []).map((item) => item.id || '').filter(Boolean);
    setSelectedItems(allIds);
    paymentForm.setFieldValue('amount', doc.balance_due);
    paymentForm.setFieldValue('notes', '');
  };

  const canModifyItems = doc.type === 'invoice' && doc.status !== 'paid' && doc.status !== 'cancelled' && (doc.items?.length || 0) > 1;

  const handleRemoveItem = (itemId: string, description: string) => {
    modals.openConfirmModal({
      title: 'Remove Item',
      children: `Remove "${description}" from this invoice? The invoice total will be recalculated.`,
      labels: { confirm: 'Remove', cancel: 'Keep' },
      confirmProps: { color: 'red' },
      onConfirm: async () => {
        try {
          setLoading('removeItem');
          await removeDocumentItem(doc.id, itemId);
          notifications.show({ title: 'Item removed', message: 'Invoice total updated.', color: 'green' });
          onRefresh();
        } catch (e: any) {
          notifications.show({ title: 'Error', message: e.response?.data?.message || 'Failed to remove item', color: 'red' });
        } finally {
          setLoading('');
        }
      },
    });
  };

  const handleConvert = () => {
    const target = doc.type === 'quotation' ? 'proforma' : 'invoice';
    modals.openConfirmModal({
      title: `Convert to ${target}`,
      children: `This will create a new ${target} from this ${doc.type} and mark it as accepted.`,
      labels: { confirm: 'Convert', cancel: 'Cancel' },
      onConfirm: async () => {
        try {
          setLoading('convert');
          await convertDocument(doc.id, target);
          notifications.show({ title: 'Success', message: `Converted to ${target}`, color: 'green' });
          onRefresh();
        } catch (err: any) {
          notifications.show({ title: 'Error', message: err.response?.data?.message || 'Conversion failed', color: 'red' });
        } finally {
          setLoading('');
        }
      },
    });
  };

  const handleDownloadPdf = async () => {
    try {
      setLoading('pdf');
      const res = await downloadPdf(doc.id);
      const url = window.URL.createObjectURL(new Blob([res.data]));
      const link = window.document.createElement('a');
      link.href = url;
      link.download = `${doc.document_number}.pdf`;
      link.click();
      window.URL.revokeObjectURL(url);
    } catch (err: any) {
      let msg = 'PDF download failed';
      try {
        const data = err?.response?.data;
        if (data instanceof Blob) {
          const txt = await data.text();
          msg = JSON.parse(txt)?.message || msg;
        } else if (data?.message) {
          msg = data.message;
        }
      } catch { /* keep default msg */ }
      notifications.show({ title: 'Error', message: msg, color: 'red' });
    } finally {
      setLoading('');
    }
  };

  const handleSendConfirm = async () => {
    try {
      setLoading('send');
      await sendDocument(doc.id, sendEmail);
      notifications.show({ title: 'Success', message: sendEmail ? 'Document sent' : 'Status updated (email not sent)', color: 'green' });
      setShowSendConfirm(false);
      onRefresh();
    } catch (err: any) {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'Send failed', color: 'red' });
    } finally {
      setLoading('');
    }
  };

  const handleSendWhatsApp = () => {
    modals.openConfirmModal({
      title: 'Send via WhatsApp',
      children: `Send ${doc.document_number} to ${doc.client?.name || 'client'} on WhatsApp (${doc.client?.phone})?`,
      labels: { confirm: 'Send WhatsApp', cancel: 'Cancel' },
      confirmProps: { color: 'green' },
      onConfirm: async () => {
        try {
          setLoading('sendWhatsApp');
          const res = await sendDocumentWhatsApp(doc.id);
          notifications.show({ title: 'Success', message: res.data.message, color: 'green' });
          onRefresh();
        } catch (err: any) {
          notifications.show({ title: 'Error', message: err.response?.data?.message || 'WhatsApp send failed', color: 'red' });
        } finally {
          setLoading('');
        }
      },
    });
  };

  const handleReturnToDraft = () => {
    modals.openConfirmModal({
      title: 'Return to Draft',
      children: `Return ${doc.document_number} to draft so it can be edited? Note: invoices with recorded payments cannot be returned to draft — you'll need to remove the payments first.`,
      labels: { confirm: 'Return to Draft', cancel: 'Cancel' },
      onConfirm: async () => {
        try {
          setLoading('returnToDraft');
          await returnDocumentToDraft(doc.id);
          notifications.show({ title: 'Returned to draft', message: 'The document is now editable.', color: 'green' });
          onRefresh();
        } catch (err: any) {
          notifications.show({ title: 'Error', message: err.response?.data?.message || 'Failed to return to draft', color: 'red' });
        } finally {
          setLoading('');
        }
      },
    });
  };

  const handlePayment = async (values: any) => {
    try {
      setLoading('payment');
      await createPaymentIn({
        client_id: doc.client_id,
        document_id: doc.id,
        amount: values.amount,
        payment_date: dayjs(values.payment_date).format('YYYY-MM-DD'),
        payment_method: values.payment_method,
        reference: values.reference || undefined,
        notes: values.notes || undefined,
        send_email: sendPaymentReceipt,
      });
      notifications.show({ title: 'Success', message: 'Payment recorded', color: 'green' });
      setShowPayment(false);
      onRefresh();
    } catch (err: any) {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'Payment failed', color: 'red' });
    } finally {
      setLoading('');
    }
  };

  const handleCancel = () => {
    modals.openConfirmModal({
      title: 'Cancel Invoice',
      children: parseFloat(String(doc.paid_amount)) > 0
        ? `Cancel ${doc.document_number}? This will stop all reminders and collection actions. WARNING: TZS ${parseFloat(String(doc.paid_amount)).toLocaleString()} has already been received on this invoice. It stays recorded as a payment and is NOT returned automatically. Use Refund if the money must be returned to the client.`
        : `Cancel ${doc.document_number}? This will stop all reminders and collection actions.`,
      labels: { confirm: 'Cancel Invoice', cancel: 'Keep' },
      confirmProps: { color: 'red' },
      onConfirm: async () => {
        try {
          setLoading('cancel');
          await cancelDocument(doc.id);
          notifications.show({ title: 'Cancelled', message: `${doc.document_number} has been cancelled`, color: 'green' });
          onRefresh();
        } catch (err: any) {
          notifications.show({ title: 'Error', message: err.response?.data?.message || 'Cancel failed', color: 'red' });
        } finally {
          setLoading('');
        }
      },
    });
  };

  const handleUncancel = () => {
    modals.openConfirmModal({
      title: 'Restore Invoice',
      children: `Restore ${doc.document_number}? This will reactivate the invoice and resume reminders.`,
      labels: { confirm: 'Restore', cancel: 'Keep Cancelled' },
      confirmProps: { color: 'green' },
      onConfirm: async () => {
        try {
          setLoading('uncancel');
          await uncancelDocument(doc.id);
          notifications.show({ title: 'Restored', message: `${doc.document_number} has been restored`, color: 'green' });
          onRefresh();
        } catch (err: any) {
          notifications.show({ title: 'Error', message: err.response?.data?.message || 'Restore failed', color: 'red' });
        } finally {
          setLoading('');
        }
      },
    });
  };

  const handleSubmitForApproval = () => {
    modals.openConfirmModal({
      title: 'Submit for Approval',
      children: `Submit ${doc.document_number} for approval? Once approved, it will be sent to the client.`,
      labels: { confirm: 'Submit', cancel: 'Cancel' },
      confirmProps: { color: 'violet' },
      onConfirm: async () => {
        try {
          setLoading('submitApproval');
          await submitForApproval(doc.id);
          notifications.show({ title: 'Submitted', message: `${doc.document_number} submitted for approval`, color: 'violet' });
          onRefresh();
        } catch (err: any) {
          notifications.show({ title: 'Error', message: err.response?.data?.message || 'Failed to submit', color: 'red' });
        } finally {
          setLoading('');
        }
      },
    });
  };

  const handleApproveConfirm = async () => {
    try {
      setLoading('approve');
      await approveDocument(doc.id, sendEmail);
      notifications.show({ title: 'Approved', message: sendEmail ? `${doc.document_number} approved and sent` : `${doc.document_number} approved (email not sent)`, color: 'green' });
      setShowApproveConfirm(false);
      onRefresh();
    } catch (err: any) {
      notifications.show({ title: 'Error', message: err.response?.data?.message || 'Failed to approve', color: 'red' });
    } finally {
      setLoading('');
    }
  };

  const handleReject = () => {
    modals.openConfirmModal({
      title: 'Reject Document',
      children: `Reject ${doc.document_number}? It will be returned to draft for editing.`,
      labels: { confirm: 'Reject', cancel: 'Cancel' },
      confirmProps: { color: 'red' },
      onConfirm: async () => {
        try {
          setLoading('reject');
          await rejectDocument(doc.id);
          notifications.show({ title: 'Rejected', message: `${doc.document_number} returned to draft`, color: 'orange' });
          onRefresh();
        } catch (err: any) {
          notifications.show({ title: 'Error', message: err.response?.data?.message || 'Failed to reject', color: 'red' });
        } finally {
          setLoading('');
        }
      },
    });
  };

  const canConvert = (doc.type === 'quotation' || doc.type === 'proforma') && doc.status !== 'accepted';
  const isInvoice = doc.type === 'invoice';
  const canCancel = isInvoice && !['paid', 'cancelled', 'draft', 'pending_approval'].includes(doc.status);
  const canUncancel = isInvoice && doc.status === 'cancelled';

  return (
    <Stack>
      <Card withBorder>
        <Group justify="space-between" mb="md">
          <div>
            <Text size="xl" fw={700}>{doc.document_number}</Text>
            <Text c="dimmed" size="sm">{doc.type.charAt(0).toUpperCase() + doc.type.slice(1)}</Text>
          </div>
          <Badge color={statusColors[doc.status]} size="lg">{statusLabels[doc.status] || doc.status}</Badge>
        </Group>

        <Group justify="space-between" mb="md">
          <div>
            <Text size="sm" c="dimmed">Client</Text>
            <Text fw={500}>{doc.client?.name}</Text>
            {doc.client?.email && <Text size="sm" c="dimmed">{doc.client.email}</Text>}
            {doc.client?.phone && <Text size="sm" c="dimmed">{doc.client.phone}</Text>}
          </div>
          <div style={{ textAlign: 'right' }}>
            <Text size="sm" c="dimmed">Date: {formatDate(doc.date)}</Text>
            {doc.due_date && <Text size="sm" c="dimmed">Due: {formatDate(doc.due_date)}</Text>}
          </div>
        </Group>

        <Divider mb="md" />

        <Table>
          <Table.Thead>
            <Table.Tr>
              <Table.Th>Description</Table.Th>
              <Table.Th>Qty</Table.Th>
              <Table.Th>Price</Table.Th>
              <Table.Th>Disc %</Table.Th>
              <Table.Th>Tax</Table.Th>
              <Table.Th>Total</Table.Th>
              {canModifyItems && <Table.Th w={50}></Table.Th>}
            </Table.Tr>
          </Table.Thead>
          <Table.Tbody>
            {doc.items?.map((item, i) => (
              <Table.Tr key={i}>
                <Table.Td>
                  <Group gap="xs">
                    <Badge color={item.item_type === 'product' ? 'blue' : 'green'} size="xs">{item.item_type}</Badge>
                    <div>
                      {item.description}
                      {item.service_from && item.service_to && (
                        <Text size="xs" c="dimmed">{formatDate(item.service_from)} — {formatDate(item.service_to)}</Text>
                      )}
                    </div>
                  </Group>
                </Table.Td>
                <Table.Td>{item.quantity} {item.unit}</Table.Td>
                <Table.Td>{formatCurrency(item.price)}</Table.Td>
                <Table.Td>
                  {item.discount_value > 0
                    ? item.discount_type === 'flat'
                      ? formatCurrency(item.discount_value)
                      : `${item.discount_value}%`
                    : '—'}
                </Table.Td>
                <Table.Td>{item.tax_percent}%</Table.Td>
                <Table.Td fw={500}>{formatCurrency(item.total || 0)}</Table.Td>
                {canModifyItems && (
                  <Table.Td>
                    <Button
                      variant="subtle"
                      color="red"
                      size="compact-xs"
                      loading={loading === 'removeItem'}
                      onClick={() => handleRemoveItem(item.id || '', item.description)}
                    >
                      <IconTrash size={14} />
                    </Button>
                  </Table.Td>
                )}
              </Table.Tr>
            ))}
          </Table.Tbody>
        </Table>

        <Divider my="md" />

        <Group justify="flex-end">
          <Stack gap={4} align="flex-end">
            <Text size="sm">Subtotal: {formatCurrency(doc.subtotal)}</Text>
            {parseFloat(doc.discount_amount) > 0 && (
              <Text size="sm">Discount: -{formatCurrency(doc.discount_amount)}</Text>
            )}
            <Text size="sm">Tax: {formatCurrency(doc.tax_amount)}</Text>
            <Text size="lg" fw={700}>Total: {formatCurrency(doc.total)}</Text>
            {isInvoice && (
              <>
                <Text size="sm" c="green">Paid: {formatCurrency(doc.paid_amount)}</Text>
                <Text size="sm" c="red" fw={600}>Balance: {formatCurrency(doc.balance_due)}</Text>
              </>
            )}
          </Stack>
        </Group>

        {doc.notes && (
          <>
            <Divider my="md" />
            <Text size="sm" c="dimmed">Notes: {doc.notes}</Text>
          </>
        )}

        {/* Payment Information */}
        {paymentMethods.some((m) => m.details?.some((d) => d.value.trim())) && (
          <>
            <Divider my="md" label="Payment Information" labelPosition="left" />
            <Group align="flex-start" gap="xl">
              {paymentMethods
                .filter((m) => m.details?.some((d) => d.value.trim()))
                .map((m) => (
                  <Stack key={m.value} gap={2}>
                    <Text size="sm" fw={600}>{m.label}</Text>
                    {m.details!
                      .filter((d) => d.value.trim())
                      .map((d, i) => (
                        <Text key={i} size="xs" c="dimmed">
                          {d.key}: <Text span fw={500} c="dark">{d.value}</Text>
                        </Text>
                      ))}
                  </Stack>
                ))}
            </Group>
          </>
        )}
      </Card>

      {/* Pending Approval Banner */}
      {doc.status === 'pending_approval' && (
        <Alert variant="light" color="violet" title="Pending Approval">
          This document is waiting for approval. {can('documents.approve') ? 'You can approve or reject it below.' : 'An approver needs to review it.'}
        </Alert>
      )}

      {/* Debt-collection review */}
      {doc.type === 'invoice' && ['sent', 'overdue', 'partial'].includes(doc.status) && (
        <Paper withBorder p="sm" radius="md">
          <Group justify="space-between" wrap="wrap">
            <Group gap="xs">
              <Text size="sm" fw={600}>Collection review</Text>
              <CollectionReviewBadge
                reviewedAt={doc.collection_reviewed_at}
                reviewedByName={doc.collection_reviewed_by_name}
                notes={doc.collection_review_notes}
              />
            </Group>
            <Group gap="xs">
              {can('documents.approve_collection') && (
                <Button size="xs" color="green" variant="light" onClick={() => setShowApproveCollection(true)}>
                  {doc.collection_reviewed_at ? 'Re-approve' : 'Approve for Collection'}
                </Button>
              )}
              {can('menu.followups') && (
                <Button size="xs" variant="light" onClick={() => setShowAssign(true)}>Assign to staff</Button>
              )}
            </Group>
          </Group>
          {doc.collection_review_notes && (
            <Text size="xs" c="dimmed" mt={4}>Notes: {doc.collection_review_notes}</Text>
          )}
        </Paper>
      )}
      <ApproveCollectionModal opened={showApproveCollection} onClose={() => setShowApproveCollection(false)}
        documentId={doc.id} documentNumber={doc.document_number} onApproved={onRefresh} />
      <AssignFollowupModal opened={showAssign} onClose={() => setShowAssign(false)}
        documentId={doc.id} documentNumber={doc.document_number} clientName={doc.client?.name}
        balance={Number(doc.balance_due)} onDone={onRefresh} />

      {/* Action Buttons */}
      <Group>
        {can('documents.download') && (
          <Button variant="light" leftSection={<IconFileDownload size={16} />}
            onClick={handleDownloadPdf} loading={loading === 'pdf'}>
            Download PDF
          </Button>
        )}
        {can('documents.update') && doc.status !== 'cancelled' && onEdit && (
          <Button variant="light" leftSection={<IconEdit size={16} />}
            onClick={() => onEdit(doc)}>
            Edit
          </Button>
        )}
        {doc.status === 'draft' && can('documents.send') && (
          <Button color="violet" leftSection={<IconSend size={16} />}
            onClick={handleSubmitForApproval} loading={loading === 'submitApproval'}>
            Submit for Approval
          </Button>
        )}
        {doc.status === 'pending_approval' && can('documents.approve') && (
          <>
            <Button color="green" leftSection={<IconCheck size={16} />}
              onClick={() => { setSendEmail(true); setShowApproveConfirm(true); }} loading={loading === 'approve'}>
              Approve & Send
            </Button>
            <Button variant="light" color="red" leftSection={<IconArrowBack size={16} />}
              onClick={handleReject} loading={loading === 'reject'}>
              Reject
            </Button>
          </>
        )}
        {can('documents.send') && doc.status !== 'draft' && doc.status !== 'pending_approval' && doc.status !== 'cancelled' && (
          <Button variant="light" leftSection={<IconSend size={16} />}
            onClick={() => { setSendEmail(true); setShowSendConfirm(true); }} loading={loading === 'send'}>
            Send Email
          </Button>
        )}
        {can('documents.send') && !!doc.client?.phone
          && doc.status !== 'draft' && doc.status !== 'pending_approval' && doc.status !== 'cancelled' && (
          <Button variant="light" color="green" leftSection={<IconBrandWhatsapp size={16} />}
            onClick={handleSendWhatsApp} loading={loading === 'sendWhatsApp'}>
            Send WhatsApp
          </Button>
        )}
        {can('documents.update') && ['sent', 'overdue', 'partial', 'pending_approval'].includes(doc.status) && (
          <Button variant="light" leftSection={<IconArrowBackUp size={16} />}
            onClick={handleReturnToDraft} loading={loading === 'returnToDraft'}>
            Return to Draft
          </Button>
        )}
        {can('documents.convert') && canConvert && (
          <Button leftSection={<IconArrowRight size={16} />}
            onClick={handleConvert} loading={loading === 'convert'}>
            Convert to {doc.type === 'quotation' ? 'Proforma' : 'Invoice'}
          </Button>
        )}
        {can('payments_in.create') && isInvoice && doc.balance_due > 0 && !['draft', 'pending_approval', 'cancelled'].includes(doc.status) && (
          <Button color="green" leftSection={<IconCash size={16} />}
            onClick={() => setShowPayment(true)}>
            Record Payment
          </Button>
        )}
        {can('payments_in.create') && isInvoice && doc.paid_amount > 0 && (
          <Button variant="light" color="orange" leftSection={<IconReceiptRefund size={16} />}
            onClick={() => { refundForm.setValues({ amount: doc.paid_amount, method: 'wallet', reference: '', reason: '' }); setShowRefund(true); }}>
            Refund
          </Button>
        )}
        {can('documents.create') && isInvoice && !['draft', 'pending_approval'].includes(doc.status) && (
          <Button variant="light" color="grape" leftSection={<IconFileInvoice size={16} />}
            onClick={handleCreditThisInvoice}>
            Credit Note
          </Button>
        )}
        {can('documents.update') && canCancel && (
          <Button variant="light" color="red" leftSection={<IconX size={16} />}
            onClick={handleCancel} loading={loading === 'cancel'}>
            Cancel Invoice
          </Button>
        )}
        {can('documents.update') && canUncancel && (
          <Button variant="light" color="green" leftSection={<IconRefresh size={16} />}
            onClick={handleUncancel} loading={loading === 'uncancel'}>
            Restore Invoice
          </Button>
        )}
      </Group>

      {/* Pay Link — for unpaid invoices */}
      {isInvoice && doc.balance_due > 0 && doc.status !== 'cancelled' && doc.status !== 'draft' && (() => {
        const payUrl = `${window.location.origin}/pay/${doc.id}`;
        const companyName = tenant?.name || '';

        // Build a professional WhatsApp message
        const lines: string[] = [
          `📄 *INVOICE ${doc.document_number}*`,
          `From: *${companyName}*`,
          `To: ${doc.client?.name}`,
          '',
          '━━━━━━━━━━━━━━━━━━',
          '*Items:*',
        ];
        (doc.items || []).forEach((item) => {
          lines.push(`  ▸ ${item.description}`);
          lines.push(`     ${item.quantity} × ${formatCurrency(item.price)} = *${formatCurrency(item.total || 0)}*`);
        });
        lines.push('━━━━━━━━━━━━━━━━━━');
        lines.push(`💰 *Total: ${formatCurrency(doc.total)}*`);
        if (doc.paid_amount > 0) {
          lines.push(`✅ Paid: ${formatCurrency(doc.paid_amount)}`);
        }
        lines.push(`🔴 *Balance Due: ${formatCurrency(doc.balance_due)}*`);
        if (doc.due_date) {
          lines.push(`📅 Due Date: ${formatDate(doc.due_date)}`);
        }

        // Payment terms section
        lines.push('');
        lines.push('━━━━━━━━━━━━━━━━━━');
        lines.push('📋 *Payment Terms:*');
        if (doc.due_date) {
          const dueDate = dayjs(doc.due_date);
          const today = dayjs();
          const daysLeft = dueDate.diff(today, 'day');
          if (daysLeft > 0) {
            lines.push(`⏳ Payment due within *${daysLeft} day(s)*`);
          } else if (daysLeft === 0) {
            lines.push(`⚠️ *Payment due today*`);
          } else {
            lines.push(`⚠️ *Payment is ${Math.abs(daysLeft)} day(s) overdue*`);
          }
        }
        if (tenant?.late_fee_enabled) {
          const feePercent = tenant.late_fee_percent ?? 10;
          const feeDays = tenant.late_fee_days ?? 1;
          lines.push('');
          lines.push('⚠️ _Late payment policy:_');
          lines.push(`  • ${feePercent}% late fee applied after ${feeDays} day(s) overdue`);
          lines.push('  • Overdue reminder sent after 7 days');
          lines.push('  • Service termination warning after 14 days');
          lines.push('  • Service terminated after 21 days');
        }

        // Add payment method details
        const hasPaymentMethods = paymentMethods.some((m) => m.details?.some((d) => d.value.trim()));
        if (hasPaymentMethods) {
          lines.push('');
          lines.push('💳 *Payment Methods:*');
          paymentMethods
            .filter((m) => m.details?.some((d) => d.value.trim()))
            .forEach((m) => {
              lines.push(`\n*${m.label}:*`);
              m.details!.filter((d) => d.value.trim()).forEach((d) => {
                lines.push(`  ${d.key}: ${d.value}`);
              });
            });
        }
        if (tenant?.payment_instructions) {
          lines.push(`\nℹ️ _${tenant.payment_instructions}_`);
        }

        lines.push('');
        lines.push('━━━━━━━━━━━━━━━━━━');
        lines.push(`🔗 *Pay Online:* ${payUrl}`);
        lines.push('');
        lines.push(`_Thank you for your business — ${companyName}_`);

        const whatsappMsg = lines.join('\n');
        const whatsappUrl = `https://wa.me/${doc.client?.phone ? doc.client.phone.replace(/\D/g, '') : ''}?text=${encodeURIComponent(whatsappMsg)}`;

        // Build copy-friendly plain text (no emojis)
        const copyLines: string[] = [
          `INVOICE ${doc.document_number}`,
          `From: ${companyName}`,
          `To: ${doc.client?.name}`,
          '',
          'Items:',
        ];
        (doc.items || []).forEach((item) => {
          copyLines.push(`  - ${item.description}: ${item.quantity} x ${formatCurrency(item.price)} = ${formatCurrency(item.total || 0)}`);
        });
        copyLines.push('');
        copyLines.push(`Total: ${formatCurrency(doc.total)}`);
        if (doc.paid_amount > 0) copyLines.push(`Paid: ${formatCurrency(doc.paid_amount)}`);
        copyLines.push(`Balance Due: ${formatCurrency(doc.balance_due)}`);
        if (doc.due_date) copyLines.push(`Due Date: ${formatDate(doc.due_date)}`);
        if (tenant?.late_fee_enabled) {
          const feePercent = tenant.late_fee_percent ?? 10;
          const feeDays = tenant.late_fee_days ?? 1;
          copyLines.push('');
          copyLines.push('Payment Terms:');
          copyLines.push(`  - ${feePercent}% late fee applied after ${feeDays} day(s) overdue`);
          copyLines.push('  - Service termination warning after 14 days overdue');
          copyLines.push('  - Service terminated after 21 days overdue');
        }
        copyLines.push('');
        copyLines.push(`Pay Online: ${payUrl}`);
        const copyText = copyLines.join('\n');

        return (
          <Paper withBorder p="md" radius="md" style={{ borderColor: 'var(--mantine-color-green-light)' }}>
            <Group gap="xs" mb="sm">
              <IconLink size={18} color="var(--mantine-color-green-6)" />
              <Text size="sm" fw={700} c="green">Share & Pay</Text>
            </Group>

            <Group gap="xs" mb="sm">
              <TextInput
                value={payUrl}
                readOnly
                size="xs"
                style={{ flex: 1 }}
                styles={{ input: { fontFamily: 'monospace', fontSize: 12 } }}
              />
              <CopyButton value={payUrl}>
                {({ copied, copy }) => (
                  <Tooltip label={copied ? 'Copied!' : 'Copy link'}>
                    <ActionIcon color={copied ? 'teal' : 'green'} variant="light" onClick={copy} size="lg">
                      <IconCopy size={16} />
                    </ActionIcon>
                  </Tooltip>
                )}
              </CopyButton>
            </Group>

            <Group gap="xs">
              <CopyButton value={copyText}>
                {({ copied, copy }) => (
                  <Button
                    variant="light"
                    color={copied ? 'teal' : 'gray'}
                    size="xs"
                    leftSection={<IconCopy size={14} />}
                    onClick={copy}
                  >
                    {copied ? 'Copied!' : 'Copy Invoice Details'}
                  </Button>
                )}
              </CopyButton>
              <Button
                variant="filled"
                color="green"
                size="xs"
                leftSection={<IconBrandWhatsapp size={16} />}
                component="a"
                href={whatsappUrl}
                target="_blank"
              >
                Share via WhatsApp
              </Button>
            </Group>
          </Paper>
        );
      })()}

      {/* Payment Form */}
      {showPayment && (
        <Card withBorder>
          <Group justify="space-between" mb="md">
            <Text fw={600}>Record Payment</Text>
            <Button variant="subtle" size="xs" onClick={selectAllItems}>Select All Items</Button>
          </Group>

          {/* Item selection for partial payment */}
          {doc.items && doc.items.length > 1 && (
            <Stack gap="xs" mb="md">
              <Text size="sm" c="dimmed">Select items the client is paying for:</Text>
              {doc.items.map((item) => (
                <Group
                  key={item.id}
                  gap="sm"
                  p="xs"
                  style={{
                    borderRadius: 6,
                    background: selectedItems.includes(item.id || '') ? 'var(--mantine-color-green-light)' : 'var(--mantine-color-gray-light)',
                    cursor: 'pointer',
                  }}
                  onClick={() => toggleItem(item.id || '')}
                >
                  <Checkbox
                    checked={selectedItems.includes(item.id || '')}
                    onChange={() => {}}
                    size="sm"
                  />
                  <div style={{ flex: 1 }}>
                    <Text size="sm">{item.description}</Text>
                    {item.service_from && item.service_to && (
                      <Text size="xs" c="dimmed">{formatDate(item.service_from)} — {formatDate(item.service_to)}</Text>
                    )}
                  </div>
                  <Text size="sm" fw={600}>{formatCurrency(item.total || 0)}</Text>
                </Group>
              ))}
            </Stack>
          )}

          <form onSubmit={paymentForm.onSubmit(handlePayment)}>
            <Stack>
              <Group grow>
                <NumberInput label="Amount" min={0.01} decimalScale={2} required {...paymentForm.getInputProps('amount')} />
                <DateInput label="Payment Date" required {...paymentForm.getInputProps('payment_date')} />
              </Group>
              <Group grow>
                <Select label="Method" data={paymentMethods} {...paymentForm.getInputProps('payment_method')} />
                <TextInput label="Reference" placeholder="Transaction ref" {...paymentForm.getInputProps('reference')} />
              </Group>
              {getMethodDetails(paymentForm.values.payment_method).length > 0 && (
                <Alert variant="light" color="blue" p="xs">
                  {getMethodDetails(paymentForm.values.payment_method).map((d, i) => (
                    <Text key={i} size="xs"><Text span fw={600}>{d.key}:</Text> {d.value}</Text>
                  ))}
                </Alert>
              )}
              <Textarea label="Notes" {...paymentForm.getInputProps('notes')} />
              <Checkbox
                label="Notify client (receipt email/SMS)"
                checked={sendPaymentReceipt}
                onChange={(e) => setSendPaymentReceipt(e.currentTarget.checked)}
              />
              <Group justify="flex-end">
                <Button variant="light" onClick={() => setShowPayment(false)}>Cancel</Button>
                <Button type="submit" color="green" loading={loading === 'payment'}>
                  {sendPaymentReceipt ? 'Save Payment' : 'Save Payment (no notification)'}
                </Button>
              </Group>
            </Stack>
          </form>
        </Card>
      )}

      {/* Send Confirm Modal */}
      <Modal opened={showSendConfirm} onClose={() => setShowSendConfirm(false)} title="Send Document" size="sm">
        <Stack>
          <Text size="sm">Send {doc.document_number} to {doc.client?.name || 'client'}?</Text>
          <Checkbox
            label="Send invoice to client via email/SMS"
            checked={sendEmail}
            onChange={(e) => setSendEmail(e.currentTarget.checked)}
          />
          <Group justify="flex-end">
            <Button variant="default" onClick={() => setShowSendConfirm(false)}>Cancel</Button>
            <Button onClick={handleSendConfirm} loading={loading === 'send'}>
              {sendEmail ? 'Send' : 'Update Status'}
            </Button>
          </Group>
        </Stack>
      </Modal>

      {/* Approve Confirm Modal */}
      <Modal opened={showApproveConfirm} onClose={() => setShowApproveConfirm(false)} title="Approve & Send" size="sm">
        <Stack>
          <Text size="sm">Approve {doc.document_number}? This will mark it as sent{sendEmail ? ` and notify ${doc.client?.name || 'the client'}` : ''}.</Text>
          <Checkbox
            label="Send invoice to client via email/SMS"
            checked={sendEmail}
            onChange={(e) => setSendEmail(e.currentTarget.checked)}
          />
          <Group justify="flex-end">
            <Button variant="default" onClick={() => setShowApproveConfirm(false)}>Cancel</Button>
            <Button color="green" onClick={handleApproveConfirm} loading={loading === 'approve'}>
              {sendEmail ? 'Approve & Send' : 'Approve'}
            </Button>
          </Group>
        </Stack>
      </Modal>

      {/* Refund Modal */}
      <Modal opened={showRefund} onClose={() => setShowRefund(false)} title="Refund Payment" size="md">
        <form onSubmit={refundForm.onSubmit(handleRefund)}>
          <Stack>
            <Alert variant="light" color="orange" p="xs">
              <Text size="xs">
                Refundable (amount paid): <Text span fw={700}>{formatCurrency(doc.paid_amount)}</Text>.
                A <Text span fw={600}>wallet</Text> refund adds reusable account credit; other methods
                record an external refund (money returned outside the system). Either way the invoice
                paid amount is reduced.
              </Text>
            </Alert>
            <NumberInput label="Refund Amount" min={0.01} max={doc.paid_amount} decimalScale={2} required
              {...refundForm.getInputProps('amount')} />
            <Select label="Method" required
              data={[
                { value: 'wallet', label: 'Account Credit (wallet)' },
                { value: 'cash', label: 'Cash' },
                { value: 'bank', label: 'Bank Transfer' },
                { value: 'mpesa', label: 'M-Pesa' },
                { value: 'pesapal', label: 'Pesapal' },
                { value: 'other', label: 'Other' },
              ]}
              {...refundForm.getInputProps('method')} />
            <TextInput label="Reference" placeholder="Transaction ref (optional)" {...refundForm.getInputProps('reference')} />
            <Textarea label="Reason / Notes" placeholder="Why is this being refunded?" {...refundForm.getInputProps('reason')} />
            <Group justify="flex-end">
              <Button variant="light" onClick={() => setShowRefund(false)}>Cancel</Button>
              <Button type="submit" color="orange" loading={loading === 'refund'}>Record Refund</Button>
            </Group>
          </Stack>
        </form>
      </Modal>

      {/* Refunds */}
      {doc.refunds && doc.refunds.length > 0 && (
        <Card withBorder>
          <Text fw={600} mb="md">Refunds</Text>
          <Table>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Date</Table.Th>
                <Table.Th>Amount</Table.Th>
                <Table.Th>Method</Table.Th>
                <Table.Th>Reference</Table.Th>
                <Table.Th>Reason</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {doc.refunds.map((r) => (
                <Table.Tr key={r.id}>
                  <Table.Td>{formatDate(r.created_at)}</Table.Td>
                  <Table.Td fw={500} c="orange">-{formatCurrency(r.amount)}</Table.Td>
                  <Table.Td>{r.method === 'wallet' ? 'Account Credit' : r.method}</Table.Td>
                  <Table.Td>{r.reference || '—'}</Table.Td>
                  <Table.Td>{r.notes || '—'}</Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Card>
      )}

      {/* Linked Credit Notes */}
      {doc.linked_credit_notes && doc.linked_credit_notes.length > 0 && (
        <Card withBorder>
          <Text fw={600} mb="md">Credit Notes</Text>
          <Table>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Number</Table.Th>
                <Table.Th>Amount</Table.Th>
                <Table.Th>Status</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {doc.linked_credit_notes.map((cn) => (
                <Table.Tr key={cn.id} style={{ cursor: 'pointer' }} onClick={() => navigate(`/credit-notes?preview=${cn.id}`)}>
                  <Table.Td fw={500}>{cn.document_number}</Table.Td>
                  <Table.Td>{formatCurrency(cn.total)}</Table.Td>
                  <Table.Td>
                    <Badge size="sm" color={cn.status === 'draft' ? 'gray' : 'grape'}>
                      {cn.status === 'draft' ? 'Draft' : 'Issued'}
                    </Badge>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Card>
      )}

      {/* Hosting Provisioning */}
      {doc.hosting_provisioning && doc.hosting_provisioning.length > 0 && (
        <Card withBorder>
          <Text fw={600} mb="md"><Group gap={6}><IconServerBolt size={16} /> Hosting Provisioning</Group></Text>
          <Stack gap="sm">
            {doc.hosting_provisioning.map((h) => {
              const statusMeta: Record<string, { color: string; label: string }> = {
                active: { color: 'green', label: 'Created & active' },
                pending: { color: 'yellow', label: 'In progress' },
                suspended: { color: 'orange', label: 'Suspended' },
                terminated: { color: 'gray', label: 'Terminated' },
                failed: { color: 'red', label: 'Failed' },
                not_provisioned: { color: 'red', label: 'Not created' },
              };
              const s = statusMeta[h.status] ?? { color: 'gray', label: h.status };
              return (
                <Paper key={h.domain} withBorder p="sm" radius="md">
                  <Group justify="space-between" wrap="nowrap">
                    <Text size="sm" fw={500}>{h.domain}</Text>
                    <Badge color={s.color} leftSection={h.status === 'active' ? <IconCheck size={12} /> : <IconAlertTriangle size={12} />}>
                      {s.label}
                    </Badge>
                  </Group>
                  {h.skipped_reason && (
                    <Text size="xs" c="dimmed" mt={4}>Skipped: domain's DNS already points elsewhere ({h.skipped_reason}).</Text>
                  )}
                  {h.failure_reason && (
                    <Text size="xs" c="red" mt={4}>Reason: {h.failure_reason}</Text>
                  )}
                  <Group gap={6} mt={6}>
                    <IconMail size={14} />
                    {h.adopted_from_whmcs ? (
                      <Text size="xs" c="dimmed">Imported from an existing account — no new welcome email was sent.</Text>
                    ) : h.credentials_sent_at ? (
                      <Text size="xs" c="green">Login details emailed/sent to client — {formatDate(h.credentials_sent_at)}</Text>
                    ) : h.credentials_send_error ? (
                      <Text size="xs" c="red">Login details NOT sent: {h.credentials_send_error}</Text>
                    ) : (
                      <Text size="xs" c="dimmed">Login details not sent yet.</Text>
                    )}
                  </Group>
                </Paper>
              );
            })}
          </Stack>
        </Card>
      )}

      {/* Payment History */}
      {doc.payments && doc.payments.length > 0 && (
        <Card withBorder>
          <Text fw={600} mb="md">Payment History</Text>
          <Table>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Date</Table.Th>
                <Table.Th>Amount</Table.Th>
                <Table.Th>Method</Table.Th>
                <Table.Th>Reference</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {doc.payments.map((p) => (
                <Table.Tr key={p.id}>
                  <Table.Td>{formatDate(p.payment_date)}</Table.Td>
                  <Table.Td fw={500}>{formatCurrency(p.amount)}</Table.Td>
                  <Table.Td>{p.payment_method}</Table.Td>
                  <Table.Td>{p.reference || '—'}</Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Card>
      )}
    </Stack>
  );
}
