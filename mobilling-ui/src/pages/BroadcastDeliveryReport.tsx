import { useState } from 'react';
import { useParams, useNavigate } from 'react-router-dom';
import {
  Stack, Group, Paper, Text, Title, Button, Table, Badge, SimpleGrid, Loader,
  Alert,
} from '@mantine/core';
import { useQuery } from '@tanstack/react-query';
import { IconArrowLeft, IconMail, IconCheck, IconX, IconClock, IconInfoCircle, IconEye } from '@tabler/icons-react';
import { getBroadcastDeliveryReport } from '../api/broadcasts';
import StatCard from '../components/Reports/StatCard';
import { formatDate } from '../utils/formatDate';
import { formatPhoneDisplay } from '../utils/formatPhone';

type DeliveryFilter = 'all' | 'delivered' | 'read' | 'delivery_failed' | 'pending';

export default function BroadcastDeliveryReport() {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const [filter, setFilter] = useState<DeliveryFilter>('all');

  const { data, isLoading } = useQuery({
    queryKey: ['broadcast-delivery-report', id],
    queryFn: () => getBroadcastDeliveryReport(id as string),
    enabled: !!id,
  });

  const r = data?.data;

  const toggleFilter = (f: DeliveryFilter) => setFilter((current) => (current === f ? 'all' : f));

  const filteredMessages = r?.messages.filter((m) => {
    if (filter === 'delivered') return m.delivery_status === 'delivered' || m.delivery_status === 'read';
    if (filter === 'read') return m.delivery_status === 'read';
    if (filter === 'delivery_failed') return m.delivery_status === 'failed';
    if (filter === 'pending') return m.status === 'sent' && !m.delivery_status;
    return true;
  }) ?? [];

  return (
    <Stack gap="lg">
      <Group>
        <Button
          variant="subtle"
          size="compact-sm"
          leftSection={<IconArrowLeft size={16} />}
          onClick={() => navigate('/broadcast')}
        >
          Back to Broadcast
        </Button>
      </Group>

      <Title order={2}>Delivery Report</Title>

      {isLoading && <Group justify="center" py="xl"><Loader /></Group>}

      {r && (
        <>
          <Paper withBorder p="md">
            <Text fw={600} tt="uppercase">{r.broadcast.channel}</Text>
            <Text size="sm" c="dimmed">{formatDate(r.broadcast.created_at)}</Text>
            {r.broadcast.subject && <Text mt="xs">{r.broadcast.subject}</Text>}
          </Paper>

          {r.summary.total === 0 ? (
            <Alert color="yellow" icon={<IconInfoCircle size={18} />}>
              No delivery-tracked messages found for this broadcast — it was likely sent before
              delivery-status tracking existed, so only the sent/failed counts on the Broadcast
              History page are available for it.
            </Alert>
          ) : (
            <>
              <SimpleGrid cols={{ base: 2, md: 5 }}>
                <StatCard
                  label="Total" value={r.summary.total} icon={<IconMail size={24} />} color="blue"
                  onClick={() => setFilter('all')} active={filter === 'all'}
                />
                <StatCard
                  label="Delivered" value={r.summary.delivered} icon={<IconCheck size={24} />} color="teal"
                  onClick={() => toggleFilter('delivered')} active={filter === 'delivered'}
                />
                <StatCard
                  label="Read" value={r.summary.read} icon={<IconEye size={24} />} color="indigo"
                  onClick={() => toggleFilter('read')} active={filter === 'read'}
                />
                <StatCard
                  label="Delivery Failed" value={r.summary.delivery_failed} icon={<IconX size={24} />} color="red"
                  onClick={() => toggleFilter('delivery_failed')} active={filter === 'delivery_failed'}
                />
                <StatCard
                  label="Pending" value={r.summary.delivery_pending} icon={<IconClock size={24} />} color="gray"
                  onClick={() => toggleFilter('pending')} active={filter === 'pending'}
                />
              </SimpleGrid>

              {filter !== 'all' && (
                <Text size="sm" c="dimmed">
                  Showing {filteredMessages.length} of {r.summary.total} — filtered by{' '}
                  {filter === 'delivered' ? 'Delivered' : filter === 'read' ? 'Read' : filter === 'delivery_failed' ? 'Delivery Failed' : 'Pending'}.{' '}
                  <Text component="span" c="blue" style={{ cursor: 'pointer' }} onClick={() => setFilter('all')}>
                    Clear filter
                  </Text>
                </Text>
              )}

              <Paper withBorder p="md">
                <Table.ScrollContainer minWidth={700}>
                  <Table striped highlightOnHover>
                    <Table.Thead>
                      <Table.Tr>
                        <Table.Th>#</Table.Th>
                        <Table.Th>Recipient</Table.Th>
                        <Table.Th>Client</Table.Th>
                        <Table.Th>Sent</Table.Th>
                        <Table.Th>Delivery</Table.Th>
                        <Table.Th>Error</Table.Th>
                      </Table.Tr>
                    </Table.Thead>
                    <Table.Tbody>
                      {filteredMessages.map((m, idx) => (
                        <Table.Tr key={m.id}>
                          <Table.Td>{idx + 1}</Table.Td>
                          <Table.Td>{formatPhoneDisplay(m.recipient)}</Table.Td>
                          <Table.Td>{m.client_name || '-'}</Table.Td>
                          <Table.Td>
                            <Badge color={m.status === 'sent' ? 'green' : 'red'} variant="light" tt="capitalize">
                              {m.status}
                            </Badge>
                          </Table.Td>
                          <Table.Td>
                            {m.delivery_status ? (
                              <Badge
                                color={m.delivery_status === 'delivered' || m.delivery_status === 'read' ? 'teal' : m.delivery_status === 'failed' ? 'red' : 'gray'}
                                variant="light"
                                tt="capitalize"
                              >
                                {m.delivery_status}
                              </Badge>
                            ) : (
                              <Text size="xs" c="dimmed">pending</Text>
                            )}
                          </Table.Td>
                          <Table.Td c="red" maw={200} style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                            {m.delivery_error || m.error || '-'}
                          </Table.Td>
                        </Table.Tr>
                      ))}
                    </Table.Tbody>
                  </Table>
                </Table.ScrollContainer>
              </Paper>
            </>
          )}
        </>
      )}
    </Stack>
  );
}
