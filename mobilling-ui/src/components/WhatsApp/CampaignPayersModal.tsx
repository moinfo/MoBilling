import { Modal, Stack, Text, Table, Badge, Anchor, Title } from '@mantine/core';
import { useQuery } from '@tanstack/react-query';
import { getCampaignPayers } from '../../api/whatsappCampaigns';
import { formatCurrency } from '../../utils/formatCurrency';

interface Props {
  campaignId: string | null;
  campaignName: string | null;
  onClose: () => void;
}

export default function CampaignPayersModal({ campaignId, campaignName, onClose }: Props) {
  const { data, isLoading } = useQuery({
    queryKey: ['whatsapp-campaign-payers', campaignId],
    queryFn: () => getCampaignPayers(campaignId as string),
    enabled: !!campaignId,
  });

  const payers = data?.data ?? [];

  return (
    <Modal opened={!!campaignId} onClose={onClose} title={`Paying customers — ${campaignName ?? ''}`} size="lg" centered>
      <Stack gap="md">
        {isLoading ? (
          <Text c="dimmed" size="sm">Loading...</Text>
        ) : payers.length === 0 ? (
          <Text c="dimmed" size="sm">No paying customers from this campaign yet.</Text>
        ) : (
          payers.map((p) => (
            <Stack key={p.client_id} gap={4}>
              <Title order={6}>{p.name}</Title>
              <Text size="xs" c="dimmed">{p.phone}{p.email ? ` · ${p.email}` : ''}</Text>
              <Table.ScrollContainer minWidth={400}>
                <Table withTableBorder>
                  <Table.Thead>
                    <Table.Tr>
                      <Table.Th>Invoice</Table.Th>
                      <Table.Th>Date</Table.Th>
                      <Table.Th>Total</Table.Th>
                      <Table.Th>Status</Table.Th>
                    </Table.Tr>
                  </Table.Thead>
                  <Table.Tbody>
                    {p.invoices.map((inv) => (
                      <Table.Tr key={inv.id}>
                        <Table.Td>
                          <Anchor size="sm" href={`/invoices?preview=${inv.id}`}>{inv.document_number}</Anchor>
                        </Table.Td>
                        <Table.Td>{inv.date ?? '—'}</Table.Td>
                        <Table.Td>{formatCurrency(inv.total)}</Table.Td>
                        <Table.Td>
                          <Badge size="sm" variant="light" color={inv.status === 'paid' ? 'green' : 'gray'}>{inv.status}</Badge>
                        </Table.Td>
                      </Table.Tr>
                    ))}
                  </Table.Tbody>
                </Table>
              </Table.ScrollContainer>
            </Stack>
          ))
        )}
      </Stack>
    </Modal>
  );
}
