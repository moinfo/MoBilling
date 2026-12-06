import { useState } from 'react';
import { Title, Text, Paper, Stack, Group, Table, Badge, Select } from '@mantine/core';
import { useQuery } from '@tanstack/react-query';
import { getProvisioningIssues, ProvisioningIssueRow } from '../../api/admin';
import { formatCurrency } from '../../utils/formatCurrency';
import { formatDate } from '../../utils/formatDate';

const KIND_LABEL: Record<ProvisioningIssueRow['kind'], string> = {
  domain: 'Domain',
  subscription: 'Subscription',
  hosting_account: 'Hosting account',
};

const REASON_LABEL: Record<string, string> = {
  insufficient_balance: 'Insufficient wallet balance',
  unknown_cost: 'No wholesale cost configured',
  registry_failed: 'Registry rejected the request',
  provisioning_failed: 'WHM provisioning failed',
  linode_api_error: 'Linode API error',
  provision_failed: 'Provisioning failed',
};

export default function ProvisioningIssues() {
  const [filterTenant, setFilterTenant] = useState<string | null>(null);

  const { data, isLoading } = useQuery({
    queryKey: ['provisioning-issues', filterTenant],
    queryFn: () => getProvisioningIssues({ tenant_id: filterTenant || undefined }),
  });
  const items: ProvisioningIssueRow[] = data?.data?.data ?? [];

  const tenantOptions = Array.from(
    new Map(items.map((i) => [i.tenant_id, i.tenant_name])).entries()
  ).map(([value, label]) => ({ value, label }));

  const heldCount = items.filter((i) => i.status === 'held').length;
  const failedCount = items.filter((i) => i.status === 'failed').length;

  return (
    <Stack gap="lg">
      <div>
        <Title order={2} mb={4}>Provisioning Issues</Title>
        <Text c="dimmed">
          Domains, hosting accounts and VPS orders that are stuck on hold (wallet-gated reseller
          tenant without enough balance) or that failed outright after being charged. Previously
          only visible by opening one tenant at a time, or in laravel.log.
        </Text>
      </div>

      <Group gap="md">
        <Paper withBorder p="md" radius="md">
          <Text size="sm" c="dimmed">On hold</Text>
          <Text size="xl" fw={800} c="orange">{heldCount}</Text>
        </Paper>
        <Paper withBorder p="md" radius="md">
          <Text size="sm" c="dimmed">Failed</Text>
          <Text size="xl" fw={800} c="red">{failedCount}</Text>
        </Paper>
      </Group>

      <Select placeholder="All tenants" data={tenantOptions} clearable searchable
        value={filterTenant} onChange={setFilterTenant} maw={260} />

      {!isLoading && items.length === 0 ? (
        <Text c="dimmed" ta="center" py="xl">Nothing on hold or failed right now</Text>
      ) : (
        <Table.ScrollContainer minWidth={900}>
          <Table striped highlightOnHover>
            <Table.Thead>
              <Table.Tr>
                <Table.Th>Date</Table.Th>
                <Table.Th>Tenant</Table.Th>
                <Table.Th>Client</Table.Th>
                <Table.Th>Type</Table.Th>
                <Table.Th>Label</Table.Th>
                <Table.Th>Status</Table.Th>
                <Table.Th>Reason</Table.Th>
                <Table.Th style={{ textAlign: 'right' }}>Amount</Table.Th>
              </Table.Tr>
            </Table.Thead>
            <Table.Tbody>
              {items.map((r, idx) => (
                <Table.Tr key={idx}>
                  <Table.Td>{formatDate(r.at)}</Table.Td>
                  <Table.Td>{r.tenant_name}</Table.Td>
                  <Table.Td>{r.client_name || '—'}</Table.Td>
                  <Table.Td>{KIND_LABEL[r.kind]}</Table.Td>
                  <Table.Td>{r.label || '—'}</Table.Td>
                  <Table.Td>
                    {r.status === 'held' ? (
                      <Badge size="sm" variant="light" color="orange">Held</Badge>
                    ) : (
                      <Badge size="sm" variant="light" color="red">Failed</Badge>
                    )}
                  </Table.Td>
                  <Table.Td>
                    <Text size="sm">{REASON_LABEL[r.reason] || r.reason}</Text>
                    {r.detail && <Text size="xs" c="dimmed">{r.detail}</Text>}
                  </Table.Td>
                  <Table.Td style={{ textAlign: 'right' }}>{r.amount != null ? formatCurrency(r.amount) : '—'}</Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Table.ScrollContainer>
      )}
    </Stack>
  );
}
