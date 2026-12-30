import { useMemo, useState } from 'react';
import {
  Modal, Stack, Button, Group, Text, Select, TextInput, NumberInput, Radio,
  Loader, Paper, CopyButton, ActionIcon, Tooltip, Divider,
} from '@mantine/core';
import { IconCopy, IconCheck, IconBrandWhatsapp, IconFileInvoice } from '@tabler/icons-react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { notifications } from '@mantine/notifications';
import { WhatsappContact, convertToClient } from '../../api/whatsappContacts';
import {
  getOrderCatalog, getOrderDomainTlds, placeOrder, validateOrderCoupon,
} from '../../api/orders';
import { getPublicLinks } from '../../api/documents';
import { CatalogProduct } from '../../api/portal';
import { formatCurrency } from '../../utils/formatCurrency';

interface Props {
  contact: WhatsappContact | null;
  onClose: () => void;
}

interface OrderResult {
  document_id: string;
  document_number: string;
  total: number;
  view_url: string;
  pdf_url: string;
}

export default function CreateInvoiceModal({ contact, onClose }: Props) {
  const qc = useQueryClient();
  const [productId, setProductId] = useState<string | null>(null);
  const [label, setLabel] = useState('');
  const [domainMode, setDomainMode] = useState<'existing' | 'register' | 'transfer'>('existing');
  const [years, setYears] = useState<number>(1);
  const [couponCode, setCouponCode] = useState('');
  const [couponInfo, setCouponInfo] = useState<{ valid: boolean; discount: number; message: string } | null>(null);
  const [result, setResult] = useState<OrderResult | null>(null);

  const reset = () => {
    setProductId(null); setLabel(''); setDomainMode('existing'); setYears(1);
    setCouponCode(''); setCouponInfo(null); setResult(null);
  };

  const { data: catalogRes, isLoading: catalogLoading } = useQuery({
    queryKey: ['order-catalog'], queryFn: getOrderCatalog, enabled: !!contact,
  });
  const groups = catalogRes?.data?.data ?? [];
  const products: (CatalogProduct & { group: string })[] = useMemo(
    () => groups.flatMap((g) => g.products.map((p) => ({ ...p, group: g.name }))),
    [groups],
  );
  const product = products.find((p) => p.id === productId) ?? null;
  const needsDomain = product?.needs_domain ?? false;

  const { data: tldsRes } = useQuery({
    queryKey: ['order-tlds', 'hosting'], queryFn: getOrderDomainTlds, enabled: needsDomain,
  });
  const tlds = tldsRes?.data?.data ?? [];
  const domain = label.trim().toLowerCase();
  const tldRow = useMemo(() => {
    if (!domain.includes('.')) return null;
    const tld = domain.split('.').slice(1).join('.');
    return tlds.find((t) => t.tld === tld) ?? null;
  }, [domain, tlds]);

  const estimate = useMemo(() => {
    if (!product) return 0;
    let total = product.price;
    if (needsDomain && domainMode !== 'existing' && tldRow) {
      let domainTotal = (domainMode === 'register' ? tldRow.register_price : tldRow.transfer_price) * years;
      if (domainMode === 'register' && product.free_domain) {
        domainTotal = Math.max(domainTotal - tldRow.register_price, 0);
      }
      total += domainTotal;
    }
    if (couponInfo?.valid) total -= couponInfo.discount;
    return Math.max(total, 0);
  }, [product, needsDomain, domainMode, tldRow, years, couponInfo]);

  const checkCoupon = async () => {
    if (!couponCode.trim() || !productId || !contact) return;
    const clientId = contact.client_id;
    if (!clientId) {
      setCouponInfo({ valid: false, discount: 0, message: 'Link this contact to a client first to check a promo code.' });
      return;
    }
    try {
      const res = await validateOrderCoupon(clientId, couponCode.trim(), productId);
      setCouponInfo(res.data as { valid: boolean; discount: number; message: string });
    } catch {
      setCouponInfo({ valid: false, discount: 0, message: 'Could not validate the code.' });
    }
  };

  const mutation = useMutation({
    mutationFn: async (): Promise<OrderResult> => {
      if (!contact || !productId) throw new Error('Missing product.');

      // A WhatsApp contact isn't necessarily linked to a Client yet -- orders
      // require one, so silently create one from the contact's own name/phone
      // (same as ConvertToClientModal does explicitly) rather than blocking
      // "Create Invoice" on a separate manual step.
      let clientId = contact.client_id;
      if (!clientId) {
        const converted = await convertToClient(contact.id, {
          client_name: contact.name,
          client_phone: contact.phone,
        });
        clientId = converted.data.client_id;
        qc.invalidateQueries({ queryKey: ['whatsapp-contacts'] });
      }

      const order = await placeOrder({
        client_id: clientId!,
        product_service_id: productId,
        label: label.trim() || undefined,
        domain_mode: needsDomain ? domainMode : undefined,
        years: needsDomain && domainMode !== 'existing' ? years : undefined,
        coupon_code: couponInfo?.valid ? couponCode.trim() : undefined,
      });

      const links = await getPublicLinks(order.data.data.document_id);

      return {
        document_id: order.data.data.document_id,
        document_number: order.data.data.document_number,
        total: order.data.data.total,
        view_url: links.data.data.view_url,
        pdf_url: links.data.data.pdf_url,
      };
    },
    onSuccess: (r) => {
      setResult(r);
      qc.invalidateQueries({ queryKey: ['invoices'] });
      notifications.show({ title: `Order placed — ${r.document_number}`, message: 'Invoice created.', color: 'teal', icon: <IconCheck size={16} /> });
    },
    onError: (e: unknown) => {
      const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
      notifications.show({ message: msg ?? 'Order failed.', color: 'red' });
    },
  });

  const canSubmit = !!productId && (!needsDomain || domainMode === 'existing' || !!label.trim());

  const close = () => { onClose(); reset(); };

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
    <Modal opened={!!contact} onClose={close} title={`Create Invoice — ${contact?.name ?? ''}`} size="md">
      {!result ? (
        catalogLoading ? (
          <Group justify="center" py="xl"><Loader /></Group>
        ) : (
          <Stack gap="sm">
            {!contact?.client_id && (
              <Text size="sm" c="dimmed">
                This contact isn't linked to a client yet — one will be created automatically from their name/phone.
              </Text>
            )}
            <Select
              label="Product / Service"
              placeholder="Choose a product"
              searchable
              value={productId}
              onChange={(v) => { setProductId(v); setCouponInfo(null); }}
              data={groups.map((g) => ({
                group: g.name,
                items: g.products.map((p) => ({
                  value: p.id,
                  label: `${p.name} — ${formatCurrency(p.price)}${p.billing_cycle ? ` / ${p.billing_cycle}` : ''}${p.free_domain ? ' (free domain)' : ''}`,
                })),
              }))}
              leftSection={<IconFileInvoice size={16} />}
            />
            {product && (
              <TextInput
                label={needsDomain ? 'Domain for this hosting service' : 'Label (optional)'}
                placeholder={needsDomain ? 'example.co.tz' : 'e.g. project name'}
                value={label}
                onChange={(e) => setLabel(e.currentTarget.value)}
                required={needsDomain}
              />
            )}
            {needsDomain && (
              <>
                <Radio.Group label="Domain option" value={domainMode} onChange={(v) => setDomainMode(v as typeof domainMode)}>
                  <Group mt={4}>
                    <Radio value="existing" label="Use existing domain" />
                    <Radio value="register" label="Register new" />
                    <Radio value="transfer" label="Transfer in" />
                  </Group>
                </Radio.Group>
                {domainMode !== 'existing' && (
                  <NumberInput label="Years" min={1} max={10} value={years} onChange={(v) => setYears(Number(v) || 1)} />
                )}
              </>
            )}
            <Group align="flex-end">
              <TextInput
                label="Promo code (optional)" placeholder="e.g. WELCOME10" style={{ flex: 1 }}
                value={couponCode} onChange={(e) => { setCouponCode(e.currentTarget.value); setCouponInfo(null); }}
              />
              <Button variant="default" onClick={checkCoupon} disabled={!couponCode.trim() || !productId}>Apply</Button>
            </Group>
            {couponInfo && (
              <Text size="sm" c={couponInfo.valid ? 'green' : 'red'}>{couponInfo.message}</Text>
            )}
            {product && (
              <Paper withBorder p="sm" radius="md">
                <Group justify="space-between">
                  <Text size="sm" c="dimmed">Estimated total</Text>
                  <Text fw={700}>{formatCurrency(estimate)}</Text>
                </Group>
              </Paper>
            )}
            <Group justify="flex-end" mt="sm">
              <Button variant="default" onClick={close}>Cancel</Button>
              <Button loading={mutation.isPending} disabled={!canSubmit} onClick={() => mutation.mutate()}>
                Create Invoice
              </Button>
            </Group>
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
    </Modal>
  );
}
