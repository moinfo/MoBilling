import { useMemo, useState } from 'react';
import {
  Alert, Badge, Button, Card, Checkbox, Divider, Grid, Group, Loader, NumberInput,
  Paper, Radio, Select, Stack, Text, TextInput,
} from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router-dom';
import { IconShoppingCart, IconPackage, IconCheck, IconTicket, IconDiscount2 } from '@tabler/icons-react';
import {
  getOrderCatalog, getOrderDomainTlds, getOrderDomainAddons,
  getOrderProductAddons, getOrderConfigOptions, validateOrderCoupon, placeOrder,
} from '../../api/orders';
import type { CatalogProduct } from '../../api/portal';
import { formatCurrency } from '../../utils/formatCurrency';

export interface PlacedOrder { document_id: string; document_number: string; total: number }

/**
 * Order a product/service for a client (optionally bundled with a domain,
 * add-ons, configurable options and a promo code) -- the same form "Add New
 * Order" (Orders.tsx) uses. Extracted so it can also be embedded elsewhere
 * (e.g. the WhatsApp Contacts "Create Invoice" modal) without duplicating
 * this logic. When `onSuccess` is given, the caller handles what happens
 * next (e.g. show invoice links) instead of the default navigate-to-Invoices.
 */
export default function ProductOrderForm({ clientId, onSuccess }: { clientId: string; onSuccess?: (order: PlacedOrder) => void }) {
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  const [productId, setProductId] = useState<string | null>(null);
  const [label, setLabel] = useState('');
  const [domainMode, setDomainMode] = useState<'existing' | 'register' | 'transfer'>('existing');
  const [authInfo, setAuthInfo] = useState('');
  const [years, setYears] = useState<number>(1);
  const [domainAddonIds, setDomainAddonIds] = useState<string[]>([]);
  const [productAddonIds, setProductAddonIds] = useState<string[]>([]);
  const [configSel, setConfigSel] = useState<Record<string, { choice_id?: string; quantity?: number; on?: boolean }>>({});
  const [couponCode, setCouponCode] = useState('');
  const [couponInfo, setCouponInfo] = useState<{ valid: boolean; discount: number; recurring?: boolean; message: string } | null>(null);
  const [discountType, setDiscountType] = useState<'percent' | 'fixed'>('percent');
  const [discountValue, setDiscountValue] = useState<number | ''>('');
  const [discountNote, setDiscountNote] = useState('');

  const { data: catalogRes, isLoading } = useQuery({ queryKey: ['order-catalog'], queryFn: getOrderCatalog });
  const groups = catalogRes?.data?.data ?? [];
  const products: (CatalogProduct & { group: string })[] = useMemo(
    () => groups.flatMap((g) => g.products.map((p) => ({ ...p, group: g.name }))),
    [groups],
  );
  const product = products.find((p) => p.id === productId) ?? null;
  const needsDomain = product?.needs_domain ?? false;

  const { data: tldsRes } = useQuery({
    queryKey: ['order-tlds', 'hosting'], queryFn: getOrderDomainTlds, enabled: needsDomain,
    staleTime: 0, refetchOnMount: 'always',
  });
  const tlds = tldsRes?.data?.data ?? [];
  const { data: domainAddonsRes } = useQuery({
    queryKey: ['order-domain-addons'], queryFn: getOrderDomainAddons,
    enabled: needsDomain && domainMode !== 'existing',
  });
  const domainAddons = domainAddonsRes?.data?.data ?? [];
  const { data: addonsRes } = useQuery({
    queryKey: ['order-product-addons', productId],
    queryFn: () => getOrderProductAddons(productId!),
    enabled: !!productId,
  });
  const productAddons = addonsRes?.data?.data ?? [];
  const { data: configRes } = useQuery({
    queryKey: ['order-config-options', productId],
    queryFn: () => getOrderConfigOptions(productId!),
    enabled: !!productId,
  });
  const configGroups = configRes?.data?.data ?? [];

  const domain = label.trim().toLowerCase();
  const tldRow = useMemo(() => {
    if (!domain.includes('.')) return null;
    const tld = domain.split('.').slice(1).join('.');
    return tlds.find((t) => t.tld === tld) ?? null;
  }, [domain, tlds]);

  // Estimated total mirroring the server computation (server recomputes; this
  // is display only). addonsAndOptionsTotal is the recurring part shared with
  // the renewal estimate below (add-ons/options bill every cycle too).
  const addonsAndOptionsTotal = useMemo(() => {
    let total = 0;
    if (needsDomain && domainMode !== 'existing') {
      total += domainAddons.filter((a) => domainAddonIds.includes(a.id) && !a.is_free)
        .reduce((s, a) => s + Number(a.price), 0);
    }
    total += productAddons.filter((a) => productAddonIds.includes(a.id))
      .reduce((s, a) => s + Number(a.price), 0);
    for (const g of configGroups) {
      for (const o of g.options) {
        const sel = configSel[o.id];
        if (!sel) continue;
        if (o.option_type === 'dropdown' || o.option_type === 'radio') {
          const c = o.choices.find((ch) => ch.id === sel.choice_id);
          if (c) total += Number(c.price);
        } else if (o.option_type === 'quantity' && sel.quantity) {
          total += Number(o.unit_price ?? 0) * sel.quantity;
        } else if (o.option_type === 'yesno' && sel.on) {
          total += Number(o.unit_price ?? 0);
        }
      }
    }
    return total;
  }, [needsDomain, domainMode, domainAddons, domainAddonIds, productAddons, productAddonIds,
      configGroups, configSel]);

  // Subtotal after the promo code, before the staff discount — this is also
  // the base the staff discount percentage is taken against.
  const subtotalAfterCoupon = useMemo(() => {
    if (!product) return 0;
    let total = product.price;
    if (needsDomain && domainMode !== 'existing' && tldRow) {
      let domainTotal = (domainMode === 'register' ? tldRow.register_price : tldRow.transfer_price) * years;
      if (domainMode === 'register' && product.free_domain) {
        domainTotal = Math.max(domainTotal - tldRow.register_price, 0);
      }
      total += domainTotal;
    }
    total += addonsAndOptionsTotal;
    if (couponInfo?.valid) total -= couponInfo.discount;
    return Math.max(total, 0);
  }, [product, needsDomain, domainMode, tldRow, years, addonsAndOptionsTotal, couponInfo]);

  const adminDiscountAmount = useMemo(() => {
    if (!discountValue || discountValue <= 0) return 0;
    const raw = discountType === 'fixed' ? discountValue : subtotalAfterCoupon * (discountValue / 100);
    return Math.min(raw, subtotalAfterCoupon);
  }, [discountType, discountValue, subtotalAfterCoupon]);

  const estimate = Math.max(subtotalAfterCoupon - adminDiscountAmount, 0);

  // What this will actually cost from the NEXT billing cycle onward: the
  // staff discount is a one-time override and never recurs; a promo code
  // only carries forward if it is marked recurring; and a bundled domain's
  // free first year ends, so year 2 pays the normal registration/renewal
  // price. Add-ons and config options bill every cycle, so they do carry over.
  const renewalEstimate = useMemo(() => {
    if (!product) return 0;
    let total = product.price;
    if (needsDomain && domainMode !== 'existing' && tldRow) {
      total += domainMode === 'register' ? tldRow.register_price : tldRow.transfer_price;
    }
    total += addonsAndOptionsTotal;
    if (couponInfo?.valid && couponInfo.recurring) total -= couponInfo.discount;
    return Math.max(total, 0);
  }, [product, needsDomain, domainMode, tldRow, addonsAndOptionsTotal, couponInfo]);

  const showsRenewalDifference = !!product && renewalEstimate !== estimate;

  const checkCoupon = async () => {
    if (!couponCode.trim() || !productId) return;
    try {
      const res = await validateOrderCoupon(clientId, couponCode.trim(), productId);
      setCouponInfo(res.data as { valid: boolean; discount: number; recurring?: boolean; message: string });
    } catch {
      setCouponInfo({ valid: false, discount: 0, message: 'Could not validate the code.' });
    }
  };

  const placeMutation = useMutation({
    mutationFn: () => {
      const config_options = Object.entries(configSel)
        .filter(([, v]) => v.choice_id || v.quantity || v.on)
        .map(([option_id, v]) => ({
          option_id,
          choice_id: v.choice_id,
          quantity: v.quantity,
        }));
      return placeOrder({
        client_id: clientId,
        product_service_id: productId!,
        label: label.trim() || undefined,
        domain_mode: needsDomain ? domainMode : undefined,
        auth_info: domainMode === 'transfer' ? authInfo : undefined,
        years: needsDomain && domainMode !== 'existing' ? years : undefined,
        addons: domainAddonIds.length ? domainAddonIds : undefined,
        product_addon_ids: productAddonIds.length ? productAddonIds : undefined,
        config_options: config_options.length ? config_options : undefined,
        coupon_code: couponInfo?.valid ? couponCode.trim() : undefined,
        admin_discount_type: discountValue ? discountType : undefined,
        admin_discount_value: discountValue ? Number(discountValue) : undefined,
        discount_note: discountValue && discountNote.trim() ? discountNote.trim() : undefined,
      });
    },
    onSuccess: (res) => {
      queryClient.invalidateQueries({ queryKey: ['invoices'] });
      notifications.show({
        title: `Order placed — ${res.data.data.document_number}`,
        message: res.data.message,
        color: 'teal', icon: <IconCheck size={16} />, autoClose: 8000,
      });
      if (onSuccess) {
        onSuccess({
          document_id: res.data.data.document_id,
          document_number: res.data.data.document_number,
          total: res.data.data.total,
        });
      } else {
        navigate('/invoices');
      }
    },
    onError: (e: unknown) => {
      const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
      notifications.show({ message: msg ?? 'Order failed.', color: 'red' });
    },
  });

  if (isLoading) return <Group justify="center" py="xl"><Loader /></Group>;

  return (
    <Grid>
      <Grid.Col span={{ base: 12, md: 8 }}>
        <Stack>
          <Paper withBorder p="md" radius="md">
            <Stack gap="sm">
              <Select
                label="Product / Service"
                placeholder="Choose a product"
                searchable
                value={productId}
                onChange={(v) => {
                  setProductId(v);
                  setProductAddonIds([]); setConfigSel({}); setCouponInfo(null);
                }}
                data={groups.map((g) => ({
                  group: g.name,
                  items: g.products.map((p) => ({
                    value: p.id,
                    label: `${p.name} — ${formatCurrency(p.price)}${p.billing_cycle ? ` / ${p.billing_cycle}` : ''}${p.free_domain ? ' (free domain)' : ''}`,
                  })),
                }))}
                leftSection={<IconPackage size={16} />}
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
                  <Radio.Group
                    label="Domain option"
                    value={domainMode}
                    onChange={(v) => setDomainMode(v as typeof domainMode)}
                  >
                    <Group mt={4}>
                      <Radio value="existing" label="Use existing domain" />
                      <Radio value="register" label="Register new" />
                      <Radio value="transfer" label="Transfer in" />
                    </Group>
                  </Radio.Group>
                  {domainMode !== 'existing' && (
                    <Group align="flex-end">
                      <NumberInput
                        label="Years" w={100} min={tldRow?.years_min ?? 1} max={tldRow?.years_max ?? 10}
                        value={years} onChange={(v) => setYears(Number(v) || 1)}
                      />
                      {tldRow && (
                        <Badge variant="light" mb={6} color={domainMode === 'register' && product?.free_domain ? 'teal' : undefined}>
                          .{tldRow.tld}: {domainMode === 'register' && product?.free_domain
                            ? (years > 1
                                ? `FREE (year 1) + ${formatCurrency(tldRow.register_price)} × ${years - 1} extra yr`
                                : 'FREE (year 1)')
                            : `${formatCurrency(domainMode === 'register' ? tldRow.register_price : tldRow.transfer_price)}/yr`}
                        </Badge>
                      )}
                      {domain.includes('.') && !tldRow && tlds.length > 0 && (
                        <Badge color="red" variant="light" mb={6}>TLD not offered</Badge>
                      )}
                    </Group>
                  )}
                  {domainMode === 'transfer' && (
                    <TextInput
                      label="EPP / Auth code" value={authInfo} required
                      onChange={(e) => setAuthInfo(e.currentTarget.value)}
                    />
                  )}
                  {domainMode !== 'existing' && domainAddons.length > 0 && (
                    <Checkbox.Group label="Domain add-ons" value={domainAddonIds} onChange={setDomainAddonIds}>
                      <Stack gap={6} mt={4}>
                        {domainAddons.map((a) => (
                          <Checkbox key={a.id} value={a.id}
                            label={`${a.name}${a.is_free ? ' (free)' : ` — ${formatCurrency(a.price)}`}`} />
                        ))}
                      </Stack>
                    </Checkbox.Group>
                  )}
                </>
              )}
            </Stack>
          </Paper>

          {productAddons.length > 0 && (
            <Paper withBorder p="md" radius="md">
              <Checkbox.Group label="Add-ons" value={productAddonIds} onChange={setProductAddonIds}>
                <Stack gap={6} mt={4}>
                  {productAddons.map((a) => (
                    <Checkbox key={a.id} value={a.id}
                      label={`${a.name} — ${formatCurrency(a.price)}${a.billing_cycle ? ` / ${a.billing_cycle}` : ''}`}
                      description={a.description ?? undefined} />
                  ))}
                </Stack>
              </Checkbox.Group>
            </Paper>
          )}

          {configGroups.length > 0 && (
            <Paper withBorder p="md" radius="md">
              <Stack gap="sm">
                <Text fw={600} size="sm">Configurable options</Text>
                {configGroups.map((g) => (
                  <div key={g.id}>
                    <Text size="sm" c="dimmed">{g.name}</Text>
                    <Stack gap="xs" mt={4}>
                      {g.options.map((o) => {
                        const sel = configSel[o.id] ?? {};
                        if (o.option_type === 'dropdown' || o.option_type === 'radio') {
                          return (
                            <Select key={o.id} label={o.name} clearable
                              value={sel.choice_id ?? null}
                              onChange={(v) => setConfigSel((s) => ({ ...s, [o.id]: { choice_id: v ?? undefined } }))}
                              data={o.choices.map((c) => ({
                                value: c.id, label: `${c.label} — ${formatCurrency(c.price)}`,
                              }))} />
                          );
                        }
                        if (o.option_type === 'quantity') {
                          return (
                            <NumberInput key={o.id} min={0} max={10000}
                              label={`${o.name} (${formatCurrency(o.unit_price ?? 0)} each)`}
                              value={sel.quantity ?? 0}
                              onChange={(v) => setConfigSel((s) => ({ ...s, [o.id]: { quantity: Number(v) || undefined } }))} />
                          );
                        }
                        return (
                          <Checkbox key={o.id}
                            label={`${o.name}${o.unit_price ? ` — ${formatCurrency(o.unit_price)}` : ''}`}
                            checked={!!sel.on}
                            onChange={(e) => setConfigSel((s) => ({ ...s, [o.id]: { on: e.currentTarget.checked } }))} />
                        );
                      })}
                    </Stack>
                  </div>
                ))}
              </Stack>
            </Paper>
          )}
        </Stack>
      </Grid.Col>

      <Grid.Col span={{ base: 12, md: 4 }}>
        <Card withBorder radius="md" p="md">
          <Stack gap="sm">
            <Text fw={600}>Summary</Text>
            {product ? (
              <>
                <Group justify="space-between">
                  <Text size="sm">{product.name}</Text>
                  <Text size="sm" fw={600}>{formatCurrency(product.price)}</Text>
                </Group>
                {product.billing_cycle && <Text size="xs" c="dimmed">Billed {product.billing_cycle}</Text>}
              </>
            ) : (
              <Text size="sm" c="dimmed">No product selected.</Text>
            )}
            <Divider />
            <Group gap="xs" align="flex-end">
              <TextInput
                label="Promo code" size="xs" style={{ flex: 1 }}
                leftSection={<IconTicket size={14} />}
                value={couponCode}
                onChange={(e) => { setCouponCode(e.currentTarget.value); setCouponInfo(null); }}
              />
              <Button size="xs" variant="light" onClick={checkCoupon} disabled={!couponCode.trim() || !productId}>
                Apply
              </Button>
            </Group>
            {couponInfo && (
              <Alert color={couponInfo.valid ? 'teal' : 'red'} p="xs">
                <Text size="xs">{couponInfo.message}</Text>
              </Alert>
            )}
            <Divider label="Staff discount" labelPosition="left" />
            <Group gap="xs" align="flex-end">
              <Select
                label="Type" size="xs" w={90}
                data={[{ value: 'percent', label: '%' }, { value: 'fixed', label: 'Tsh' }]}
                value={discountType} onChange={(v) => setDiscountType((v as 'percent' | 'fixed') ?? 'percent')}
                allowDeselect={false}
              />
              <NumberInput
                label="Discount" size="xs" style={{ flex: 1 }}
                leftSection={<IconDiscount2 size={14} />}
                min={0} value={discountValue} onChange={(v) => setDiscountValue(v === '' ? '' : Number(v))}
              />
            </Group>
            {!!discountValue && (
              <TextInput
                placeholder="Reason (optional, visible on the invoice)" size="xs"
                value={discountNote} onChange={(e) => setDiscountNote(e.currentTarget.value)}
              />
            )}
            <Divider />
            {adminDiscountAmount > 0 && (
              <Group justify="space-between">
                <Text size="sm" c="dimmed">Staff discount</Text>
                <Text size="sm" c="dimmed">− {formatCurrency(adminDiscountAmount)}</Text>
              </Group>
            )}
            <Group justify="space-between">
              <Text fw={700}>Estimated total</Text>
              <Text fw={700}>{formatCurrency(estimate)}</Text>
            </Group>
            {showsRenewalDifference && (
              <Text size="xs" c="dimmed">
                Renews at {formatCurrency(renewalEstimate)}
                {product?.billing_cycle === 'yearly' ? ' next year' : ` / ${product?.billing_cycle}`}
                {needsDomain && domainMode === 'register' && product?.free_domain ? ' — the first-year free domain ends' : ''}.
              </Text>
            )}
            <Button
              leftSection={<IconShoppingCart size={16} />}
              disabled={!productId || (needsDomain && !domain) || (domainMode === 'transfer' && !authInfo.trim())}
              loading={placeMutation.isPending}
              onClick={() => placeMutation.mutate()}
            >
              Place Order
            </Button>
            <Text size="xs" c="dimmed">
              Creates a pending service and an invoice; payment activates the service.
            </Text>
          </Stack>
        </Card>
      </Grid.Col>
    </Grid>
  );
}
