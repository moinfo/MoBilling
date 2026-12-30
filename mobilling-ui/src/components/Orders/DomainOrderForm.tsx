import { useState } from 'react';
import {
  Badge, Button, Card, Grid, Group, NumberInput, Paper, SegmentedControl, Stack, Text, TextInput,
} from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { useQuery, useMutation } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { IconShoppingCart, IconWorldWww, IconCheck } from '@tabler/icons-react';
import { getOrderDomainTldsForDomain } from '../../api/orders';
import { orderDomain } from '../../api/domains';
import { formatCurrency } from '../../utils/formatCurrency';
import type { PlacedOrder } from './ProductOrderForm';

/**
 * Standalone domain register/transfer order (no bundled product) -- the
 * same form "Add New Order" (Orders.tsx) uses for "Domain only". Extracted
 * for the same reason as ProductOrderForm: embeddable elsewhere (e.g. the
 * WhatsApp Contacts "Create Invoice" modal) without duplicating this logic.
 */
export default function DomainOrderForm({ clientId, onSuccess }: { clientId: string; onSuccess?: (order: PlacedOrder) => void }) {
  const navigate = useNavigate();
  const [name, setName] = useState('');
  const [action, setAction] = useState<'register' | 'transfer'>('register');
  const [years, setYears] = useState(1);
  const [authInfo, setAuthInfo] = useState('');

  // Never serve a cached price: always refetch when the form opens.
  const { data: tldsRes } = useQuery({
    queryKey: ['order-tlds', 'domain'], queryFn: getOrderDomainTldsForDomain,
    staleTime: 0, refetchOnMount: 'always',
  });
  const tlds = tldsRes?.data?.data ?? [];
  const offSale = tldsRes?.data?.off_sale ?? [];
  const domain = name.trim().toLowerCase();
  const domainTld = domain.includes('.') ? domain.split('.').slice(1).join('.') : '';
  const tldRow = domainTld ? tlds.find((t) => t.tld === domainTld) ?? null : null;
  const notOnSale = !!domainTld && !tldRow && offSale.includes(domainTld);
  const viaNameCom = tldRow?.via === 'namecom';
  const transferBlocked = viaNameCom && action === 'transfer';
  const unit = tldRow ? (action === 'register' ? tldRow.register_price : tldRow.transfer_price) : 0;

  const orderMutation = useMutation({
    mutationFn: () => orderDomain({
      name: domain, client_id: clientId, years, action,
      auth_info: action === 'transfer' ? authInfo : undefined,
    }),
    onSuccess: (res) => {
      notifications.show({
        title: 'Domain order placed',
        message: viaNameCom
          ? `${domain} — an invoice was created; after payment it goes to the registration queue.`
          : `${domain} — an invoice was created; payment triggers the ${action}.`,
        color: 'teal', icon: <IconCheck size={16} />, autoClose: 8000,
      });
      if (onSuccess) {
        const doc = res.data.document;
        onSuccess({ document_id: doc.id, document_number: doc.document_number, total: doc.total });
      } else {
        navigate('/domains');
      }
    },
    onError: (e: unknown) => {
      const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
      notifications.show({ message: msg ?? 'Order failed.', color: 'red' });
    },
  });

  return (
    <Grid>
      <Grid.Col span={{ base: 12, md: 8 }}>
        <Paper withBorder p="md" radius="md">
          <Stack gap="sm">
            <TextInput
              label="Domain name" placeholder="example.co.tz" required
              leftSection={<IconWorldWww size={16} />}
              value={name} onChange={(e) => setName(e.currentTarget.value)}
            />
            <SegmentedControl
              value={action}
              onChange={(v) => setAction(v as 'register' | 'transfer')}
              data={[{ value: 'register', label: 'Register' }, { value: 'transfer', label: 'Transfer in' }]}
            />
            <Group align="flex-end">
              <NumberInput
                label="Years" w={100} min={tldRow?.years_min ?? 1} max={tldRow?.years_max ?? 10}
                value={years} onChange={(v) => setYears(Number(v) || 1)}
              />
              {tldRow && <Badge variant="light" mb={6}>.{tldRow.tld}: {formatCurrency(unit)}/yr</Badge>}
              {domain.includes('.') && !tldRow && !notOnSale && tlds.length > 0 && (
                <Badge color="red" variant="light" mb={6}>TLD not offered — add pricing in Settings → Domains</Badge>
              )}
            </Group>
            {notOnSale && (
              <Text size="sm" c="red">
                .{domainTld} is not on sale yet — enable it in Settings &gt; Domains &gt; Name.com &gt; TLDs &amp; pricing.
              </Text>
            )}
            {transferBlocked && (
              <Text size="sm" c="red">
                Transfers of .{domainTld} cannot be ordered here — record it as an existing domain instead.
              </Text>
            )}
            {action === 'transfer' && (
              <TextInput
                label="EPP / Auth code" required value={authInfo}
                onChange={(e) => setAuthInfo(e.currentTarget.value)}
              />
            )}
          </Stack>
        </Paper>
      </Grid.Col>
      <Grid.Col span={{ base: 12, md: 4 }}>
        <Card withBorder radius="md" p="md">
          <Stack gap="sm">
            <Text fw={600}>Summary</Text>
            <Group justify="space-between">
              <Text size="sm">{domain || '—'} × {years} yr</Text>
              <Text size="sm" fw={600}>{formatCurrency(unit * years)}</Text>
            </Group>
            <Button
              leftSection={<IconShoppingCart size={16} />}
              disabled={!tldRow || transferBlocked || (action === 'transfer' && !authInfo.trim())}
              loading={orderMutation.isPending}
              onClick={() => orderMutation.mutate()}
            >
              Place Order
            </Button>
            <Text size="xs" c="dimmed">
              {viaNameCom
                ? 'Creates a pending domain and an invoice; after payment it goes to the registration queue.'
                : `Creates a pending domain and an invoice; payment triggers the ${action} at the registry.`}
            </Text>
          </Stack>
        </Card>
      </Grid.Col>
    </Grid>
  );
}
