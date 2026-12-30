import { useMemo, useState } from 'react';
import {
  Grid, Group, Paper, SegmentedControl, Select, Stack, Text, Title,
} from '@mantine/core';
import { useDebouncedValue } from '@mantine/hooks';
import { useQuery } from '@tanstack/react-query';
import { IconShoppingCart } from '@tabler/icons-react';
import { getClients, type Client } from '../api/clients';
import ProductOrderForm from '../components/Orders/ProductOrderForm';
import DomainOrderForm from '../components/Orders/DomainOrderForm';

/**
 * Admin "Add New Order" (WHMCS-style): staff pick a client, then order a
 * product/service (optionally with a bundled domain, add-ons, options and a
 * promo code) or a standalone domain. Both flows produce a pending service +
 * an invoice the client pays to activate.
 */
export default function Orders() {
  const [clientId, setClientId] = useState<string | null>(null);
  const [clientSearch, setClientSearch] = useState('');
  const [debouncedSearch] = useDebouncedValue(clientSearch, 300);
  const [kind, setKind] = useState<'product' | 'domain'>('product');

  const { data: clientsRes, isLoading: clientsLoading } = useQuery({
    queryKey: ['order-clients', debouncedSearch],
    queryFn: () => getClients({ search: debouncedSearch || undefined, per_page: 30 }),
  });
  const clients: Client[] = clientsRes?.data?.data ?? [];

  const clientOptions = useMemo(
    () => clients.map((c) => ({ value: c.id, label: c.name + (c.email ? ` — ${c.email}` : '') })),
    [clients],
  );

  return (
    <Stack>
      <Group justify="space-between">
        <Title order={3}>
          <Group gap="xs"><IconShoppingCart size={22} /> Add New Order</Group>
        </Title>
      </Group>

      <Paper withBorder p="md" radius="md">
        <Grid align="flex-end">
          <Grid.Col span={{ base: 12, sm: 6 }}>
            <Select
              label="Client"
              placeholder="Search client…"
              searchable
              clearable
              value={clientId}
              onChange={setClientId}
              data={clientOptions}
              searchValue={clientSearch}
              onSearchChange={setClientSearch}
              nothingFoundMessage={clientsLoading ? 'Searching…' : 'No client found'}
              // options come from the server-side search; don't re-filter locally
              filter={({ options }) => options}
            />
          </Grid.Col>
          <Grid.Col span={{ base: 12, sm: 6 }}>
            <SegmentedControl
              value={kind}
              onChange={(v) => setKind(v as 'product' | 'domain')}
              data={[
                { value: 'product', label: 'Product / Service' },
                { value: 'domain', label: 'Domain only' },
              ]}
            />
          </Grid.Col>
        </Grid>
      </Paper>

      {!clientId ? (
        <Paper withBorder p="xl" radius="md">
          <Text c="dimmed" ta="center">Select a client to place an order on their behalf.</Text>
        </Paper>
      ) : kind === 'product' ? (
        <ProductOrderForm clientId={clientId} />
      ) : (
        <DomainOrderForm clientId={clientId} />
      )}
    </Stack>
  );
}

