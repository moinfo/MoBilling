import { useEffect, useState } from 'react';
import {
  Modal, Stack, Button, Group, Text, TextInput, Loader, SegmentedControl,
  Paper, CopyButton, ActionIcon, Tooltip, Divider,
} from '@mantine/core';
import { IconCopy, IconBrandWhatsapp } from '@tabler/icons-react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { notifications } from '@mantine/notifications';
import { WhatsappContact, convertToClient } from '../../api/whatsappContacts';
import { getPublicLinks } from '../../api/documents';
import { formatCurrency } from '../../utils/formatCurrency';
import ProductOrderForm, { PlacedOrder } from '../Orders/ProductOrderForm';
import DomainOrderForm from '../Orders/DomainOrderForm';

interface Props {
  contact: WhatsappContact | null;
  onClose: () => void;
}

interface OrderResult extends PlacedOrder {
  view_url: string;
  pdf_url: string;
}

export default function CreateInvoiceModal({ contact, onClose }: Props) {
  const qc = useQueryClient();
  const [clientId, setClientId] = useState<string | null>(null);
  const [result, setResult] = useState<OrderResult | null>(null);
  const [kind, setKind] = useState<'product' | 'domain'>('product');

  // A WhatsApp contact isn't necessarily linked to a Client yet -- orders
  // require one, so silently create one from the contact's own name/phone
  // (same as ConvertToClientModal does explicitly) rather than blocking
  // "Create Invoice" on a separate manual step.
  const convertMutation = useMutation({
    mutationFn: (c: WhatsappContact) => convertToClient(c.id, { client_name: c.name, client_phone: c.phone }),
    onSuccess: (res) => {
      setClientId(res.data.client_id);
      qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
    },
    onError: () => notifications.show({ message: 'Could not create a client for this contact.', color: 'red' }),
  });

  useEffect(() => {
    if (!contact) {
      setClientId(null);
      setResult(null);
      setKind('product');
      return;
    }
    if (contact.client_id) {
      setClientId(contact.client_id);
    } else {
      convertMutation.mutate(contact);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [contact?.id]);

  const linksMutation = useMutation({
    mutationFn: async (order: PlacedOrder): Promise<OrderResult> => {
      const links = await getPublicLinks(order.document_id);
      return { ...order, view_url: links.data.data.view_url, pdf_url: links.data.data.pdf_url };
    },
    onSuccess: (r) => setResult(r),
    onError: () => notifications.show({ message: 'Order placed, but could not generate the pay/PDF links. Open it from Invoices instead.', color: 'orange' }),
  });

  const close = () => { onClose(); setResult(null); };

  const whatsappUrl = result && contact ? (() => {
    const lines = [
      `📄 *INVOICE ${result.document_number}*`,
      `💰 Jumla: *${formatCurrency(result.total)}*`,
      '',
      `🔗 *Lipa Mtandaoni:* ${result.view_url}`,
      `📄 *Pakua Invoice (PDF):* ${result.pdf_url}`,
    ];
    const phone = contact.phone.replace(/\D/g, '');
    return `https://wa.me/${phone}?text=${encodeURIComponent(lines.join('\n'))}`;
  })() : null;

  return (
    <Modal opened={!!contact} onClose={close} title={`Create Invoice — ${contact?.name ?? ''}`} size="xl">
      {!result ? (
        !clientId ? (
          <Stack align="center" py="xl" gap="xs">
            <Loader />
            <Text size="sm" c="dimmed">Creating a client for this contact…</Text>
          </Stack>
        ) : (
          <Stack gap="sm">
            <SegmentedControl
              value={kind}
              onChange={(v) => setKind(v as 'product' | 'domain')}
              data={[
                { value: 'product', label: 'Product / Service' },
                { value: 'domain', label: 'Domain only' },
              ]}
            />
            {kind === 'product' ? (
              <ProductOrderForm clientId={clientId} onSuccess={(order) => linksMutation.mutate(order)} />
            ) : (
              <DomainOrderForm clientId={clientId} onSuccess={(order) => linksMutation.mutate(order)} />
            )}
          </Stack>
        )
      ) : (
        <Stack gap="sm">
          <Paper withBorder p="md" radius="md" style={{ borderColor: 'var(--mantine-color-green-light)' }}>
            <Text fw={700} c="green" mb={4}>Invoice {result.document_number} created</Text>
            <Text size="sm" c="dimmed">Total: {formatCurrency(result.total)}</Text>
          </Paper>

          {[{ label: 'Pay Online link', url: result.view_url }, { label: 'Download PDF link', url: result.pdf_url }].map((row) => (
            <Group key={row.label} wrap="nowrap" gap="xs">
              <TextInput label={row.label} value={row.url} readOnly style={{ flex: 1 }} />
              <CopyButton value={row.url}>
                {({ copied, copy }) => (
                  <Tooltip label={copied ? 'Copied' : 'Copy'}>
                    <ActionIcon variant="light" mt={22} onClick={copy} color={copied ? 'teal' : undefined}>
                      <IconCopy size={16} />
                    </ActionIcon>
                  </Tooltip>
                )}
              </CopyButton>
            </Group>
          ))}

          <Divider />

          <Group justify="flex-end">
            <Button variant="default" onClick={close}>Close</Button>
            <Button
              color="green" leftSection={<IconBrandWhatsapp size={16} />}
              component="a" href={whatsappUrl ?? undefined} target="_blank" rel="noopener noreferrer"
              onClick={close}
            >
              Fungua WhatsApp
            </Button>
          </Group>
        </Stack>
      )}
      {linksMutation.isPending && (
        <Group justify="center" py="md"><Loader size="sm" /><Text size="sm" c="dimmed">Finishing up…</Text></Group>
      )}
    </Modal>
  );
}
