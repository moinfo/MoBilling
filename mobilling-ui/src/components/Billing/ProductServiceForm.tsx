import { TextInput, NumberInput, Select, Textarea, Button, Group, SegmentedControl, Switch, Stack, Divider, Text, Loader, Alert } from '@mantine/core';
import { useForm } from '@mantine/form';
import { useQuery } from '@tanstack/react-query';
import { ProductServiceFormData } from '../../api/productServices';
import { getServers, getServerPackagesDetailed, ServerPackageDetails } from '../../api/hosting';
import { getLinodePlanCatalog } from '../../api/linode';
import { usePermissions } from '../../hooks/usePermissions';
import { useAuth } from '../../context/AuthContext';

interface Props {
  initialValues?: ProductServiceFormData;
  onSubmit: (values: ProductServiceFormData) => void;
  loading?: boolean;
}

const productUnits = [
  { value: 'pcs', label: 'Pieces' },
  { value: 'kg', label: 'Kilograms' },
  { value: 'box', label: 'Box' },
  { value: 'ltr', label: 'Litres' },
  { value: 'mtr', label: 'Metres' },
  { value: 'set', label: 'Set' },
  { value: 'pack', label: 'Pack' },
];

const serviceUnits = [
  { value: 'hrs', label: 'Hours' },
  { value: 'days', label: 'Days' },
  { value: 'months', label: 'Months' },
  { value: 'project', label: 'Project' },
  { value: 'visit', label: 'Visit' },
  { value: 'session', label: 'Session' },
];

const billingCycleOptions = [
  { value: '', label: 'None' },
  { value: 'once', label: 'Once' },
  { value: 'monthly', label: 'Monthly' },
  { value: 'quarterly', label: 'Quarterly' },
  { value: 'half_yearly', label: 'Semi-Annual' },
  { value: 'yearly', label: 'Annually' },
];

function formatQuota(mb: number | null): string {
  if (mb === null) return 'Unlimited';
  if (mb >= 1024) return `${Math.round((mb / 1024) * 10) / 10} GB`;
  return `${mb} MB`;
}
const formatCount = (n: number | null) => (n === null ? 'Unlimited' : String(n));

function packageSpecsText(p: ServerPackageDetails): string {
  return [
    `Disk Space: ${formatQuota(p.quota_mb)}`,
    `Bandwidth: ${formatQuota(p.bandwidth_mb)}`,
    `Databases: ${formatCount(p.databases)}`,
    `Email Accounts: ${formatCount(p.email_accounts)}`,
    `Subdomains: ${formatCount(p.subdomains)}`,
    `FTP Accounts: ${formatCount(p.ftp_accounts)}`,
    `Addon Domains: ${formatCount(p.addon_domains)}`,
  ].join(' · ');
}

export default function ProductServiceForm({ initialValues, onSubmit, loading }: Props) {
  const { can } = usePermissions();
  const { user } = useAuth();
  // The server/cPanel-package wiring behind a wallet-gated reseller's own
  // products is a duplicate of Moinfotech's real shared infrastructure
  // (real hostname, real WHM package name) — set correctly at provisioning
  // and never theirs to reconfigure; showing it here would leak the same
  // "same as Moinfotech" detail the Hosting Servers settings tab already
  // hides from them. Existing values stay in the submitted form state
  // untouched even though the controls aren't rendered.
  const walletGated = !!user?.tenant?.is_wallet_gated;
  const canHosting = can('hosting.settings') && !walletGated;
  const canLinode = can('linode.manage') && !walletGated;

  const form = useForm<ProductServiceFormData>({
    initialValues: initialValues || {
      type: 'product',
      name: '',
      code: '',
      description: '',
      price: 0,
      tax_percent: 0,
      unit: 'pcs',
      category: '',
      billing_cycle: '',
      invoice_day_of_month: null,
      is_active: true,
      portal_visible: true,
      provisioning_type: 'none',
      server_id: null,
      cpanel_package: '',
      linode_type: null,
      linode_region: null,
      linode_image: '',
      auto_provision: true,
      free_domain: false,
    },
    validate: {
      name: (v) => (v.length > 0 ? null : 'Name is required'),
      price: (v) => (v >= 0 ? null : 'Price must be positive'),
      linode_type: (v, values) => (values.provisioning_type === 'linode_vps' && !v ? 'Select a VPS plan' : null),
      linode_region: (v, values) => (values.provisioning_type === 'linode_vps' && !v ? 'Select a region' : null),
    },
  });

  const unitOptions = form.values.type === 'product' ? productUnits : serviceUnits;

  const showProvisioning = canHosting && form.values.type === 'service';
  const showProvisioningSelect = (canHosting || canLinode) && form.values.type === 'service';
  const { data: serversData } = useQuery({
    queryKey: ['servers'],
    queryFn: getServers,
    enabled: showProvisioning,
  });
  const serverOptions = (serversData?.data?.data ?? [])
    .filter((s) => s.is_active)
    .map((s) => ({ value: s.id, label: `${s.name} (${s.hostname})` }));

  const { data: packagesData, isLoading: packagesLoading, isError: packagesError } = useQuery({
    queryKey: ['server-packages-detailed', form.values.server_id],
    queryFn: () => getServerPackagesDetailed(form.values.server_id!),
    enabled: showProvisioning && form.values.provisioning_type === 'whm_cpanel' && !!form.values.server_id,
  });
  const packages: ServerPackageDetails[] = packagesData?.data?.data ?? [];
  const packageOptions = Array.from(new Set([...(form.values.cpanel_package ? [form.values.cpanel_package] : []), ...packages.map((p) => p.name)]))
    .map((p) => ({ value: p, label: p }));
  const selectedPackageDetails = packages.find((p) => p.name === form.values.cpanel_package) ?? null;

  const { data: planCatalogData, isLoading: planCatalogLoading, isError: planCatalogError, error: planCatalogErrorObj } = useQuery({
    queryKey: ['linode-plan-catalog'],
    queryFn: getLinodePlanCatalog,
    enabled: form.values.provisioning_type === 'linode_vps',
    retry: false,
  });
  const planTypes = planCatalogData?.data?.data?.types ?? [];
  const planRegions = planCatalogData?.data?.data?.regions ?? [];
  const planTypeOptions = planTypes.map((t) => ({
    value: t.id, label: `${t.label} — $${t.monthly_usd}/mo (${t.vcpus ?? '?'} vCPU, ${((t.memory_mb ?? 0) / 1024).toFixed(0)}GB RAM)`,
  }));
  const planRegionOptions = planRegions.map((r) => ({ value: r.id, label: `${r.label}` }));
  const selectedPlanType = planTypes.find((t) => t.id === form.values.linode_type) ?? null;

  const applyPackageSpecs = (pkg: ServerPackageDetails) => form.setFieldValue('description', packageSpecsText(pkg));

  const selectPackage = (name: string | null) => {
    form.setFieldValue('cpanel_package', name ?? '');
    const pkg = packages.find((p) => p.name === name);
    // Only auto-fill when the description is still empty — never
    // silently overwrite text staff already typed. The "Use package
    // specs" link next to Description covers refreshing it deliberately.
    if (pkg && !form.values.description.trim()) {
      applyPackageSpecs(pkg);
    }
  };

  return (
    <form onSubmit={form.onSubmit(onSubmit)}>
      <Stack>
        <SegmentedControl
          fullWidth
          data={[
            { value: 'product', label: 'Product' },
            { value: 'service', label: 'Service' },
          ]}
          {...form.getInputProps('type')}
        />
        <TextInput label="Name" placeholder="e.g., Laptop / Consulting" required {...form.getInputProps('name')} />
        <TextInput label="Code" placeholder="e.g., SKU-001 / SRV-001" {...form.getInputProps('code')} />
        <Textarea label="Description" {...form.getInputProps('description')} />
        <Group grow>
          <NumberInput label="Price / Rate" min={0} decimalScale={2} required {...form.getInputProps('price')} />
          <NumberInput label="Tax %" min={0} max={100} decimalScale={2} {...form.getInputProps('tax_percent')} />
        </Group>
        <Group grow>
          <Select label="Unit" data={unitOptions} clearable {...form.getInputProps('unit')} />
          <TextInput label="Category" placeholder="e.g., Electronics, IT Services" {...form.getInputProps('category')} />
        </Group>
        <Select
          label="Billing Cycle"
          description="Optional — used to auto-fill when creating bills"
          data={billingCycleOptions}
          clearable
          {...form.getInputProps('billing_cycle')}
        />
        {form.values.billing_cycle === 'monthly' && (
          <NumberInput
            label="Fixed Invoice Day of Month (optional)"
            description="e.g. 25 — invoice every subscriber on this exact calendar day each month, due the last day of that month (the day before the 1st). Leave blank for the default: invoice ~30 days before each subscription's own renewal date."
            min={1} max={28} placeholder="Default behavior"
            {...form.getInputProps('invoice_day_of_month')}
          />
        )}
        {showProvisioningSelect && (
          <>
            <Divider label="Provisioning" labelPosition="left" />
            <Select
              label="Provisioning"
              description="cPanel: automatically manage a cPanel account. Linode Server: billing only — link it to a server from Linode → Servers → Bill this server; nothing is ever done to the server automatically."
              data={[
                { value: 'none', label: 'None' },
                ...(canHosting || form.values.provisioning_type === 'whm_cpanel' ? [{ value: 'whm_cpanel', label: 'WHM / cPanel' }] : []),
                ...(canLinode || form.values.provisioning_type === 'linode' ? [{ value: 'linode', label: 'Linode Server (manual, billing only)' }] : []),
                ...(canLinode || form.values.provisioning_type === 'linode_vps' ? [{ value: 'linode_vps', label: 'Linode VPS (auto-provisioned & resold)' }] : []),
              ]}
              {...form.getInputProps('provisioning_type')}
              onChange={(v) => {
                form.setFieldValue('provisioning_type', (v as any) || 'none');
                if (v === 'linode') {
                  form.setFieldValue('portal_visible', false);
                  if (!form.values.category) form.setFieldValue('category', 'Linode Servers');
                }
                if (v === 'linode_vps' && !form.values.category) {
                  form.setFieldValue('category', 'VPS Hosting');
                }
              }}
            />
            {form.values.provisioning_type === 'linode' && (
              <Text size="xs" c="dimmed">Use a yearly/monthly cycle. It is never shown in the portal shopping cart. The price is the default; the per-server amount can be overridden when billing a server.</Text>
            )}
            {form.values.provisioning_type === 'linode_vps' && (
              <>
                <Text size="xs" c="dimmed">
                  A real VPS is created automatically at Linode the moment a client's invoice for this product is paid in full — set your own retail Price above with whatever markup you want over Linode's cost shown below.
                </Text>
                {planCatalogError && (
                  <Alert color="orange" variant="light">
                    {(planCatalogErrorObj as any)?.response?.data?.message || 'Could not load Linode plans — connect a Linode account first (Linode → Accounts).'}
                  </Alert>
                )}
                <Group grow align="flex-start">
                  <Select
                    label="VPS Plan"
                    placeholder={planCatalogLoading ? 'Loading plans…' : 'Select a plan'}
                    data={planTypeOptions}
                    searchable
                    required
                    rightSection={planCatalogLoading ? <Loader size="xs" /> : undefined}
                    {...form.getInputProps('linode_type')}
                  />
                  <Select
                    label="Region"
                    placeholder={planCatalogLoading ? 'Loading regions…' : 'Select a region'}
                    data={planRegionOptions}
                    searchable
                    required
                    {...form.getInputProps('linode_region')}
                  />
                </Group>
                {selectedPlanType && (
                  <Text size="xs" c="dimmed" mt={-8}>
                    Linode charges ${selectedPlanType.monthly_usd}/mo for this plan — your Price above is what the client pays.
                  </Text>
                )}
                <TextInput
                  label="OS Image"
                  description="Linode image slug — leave as the default unless you know you need a different OS."
                  placeholder="linode/ubuntu22.04"
                  {...form.getInputProps('linode_image')}
                />
              </>
            )}
            {form.values.provisioning_type === 'whm_cpanel' && (
              <>
                <Group grow>
                  <Select
                    label="Server"
                    placeholder="Select WHM server"
                    data={serverOptions}
                    required
                    {...form.getInputProps('server_id')}
                    onChange={(v) => { form.setFieldValue('server_id', v); form.setFieldValue('cpanel_package', ''); }}
                  />
                  {packagesError ? (
                    <TextInput
                      label="cPanel package"
                      description="Could not load packages from the server — type the exact WHM package name."
                      placeholder="WHM package/plan name"
                      required
                      {...form.getInputProps('cpanel_package')}
                    />
                  ) : (
                    <Select
                      label="cPanel package"
                      placeholder={!form.values.server_id ? 'Select a server first' : packagesLoading ? 'Loading packages…' : 'Select a package'}
                      data={packageOptions}
                      disabled={!form.values.server_id}
                      searchable
                      rightSection={packagesLoading ? <Loader size="xs" /> : undefined}
                      required
                      value={form.values.cpanel_package || null}
                      onChange={selectPackage}
                      error={form.errors.cpanel_package}
                    />
                  )}
                </Group>
                {selectedPackageDetails && (
                  <Text size="xs" c="dimmed" mt={-8}>
                    {packageSpecsText(selectedPackageDetails)}
                    {' · '}
                    <Text component="span" size="xs" c="blue" style={{ cursor: 'pointer' }}
                      onClick={() => applyPackageSpecs(selectedPackageDetails)}>
                      Use as description
                    </Text>
                  </Text>
                )}
                <Switch
                  label="Auto-provision on activation"
                  description="Create the cPanel account automatically when the subscription becomes active (first payment)"
                  {...form.getInputProps('auto_provision', { type: 'checkbox' })}
                />
                <Switch
                  label="Free domain included"
                  description="Waives the first year's registration price when a new .tz domain is ordered together with this product (renewals are still charged normally)"
                  {...form.getInputProps('free_domain', { type: 'checkbox' })}
                />
                {serverOptions.length === 0 && (
                  <Text size="xs" c="orange">No active WHM servers — add one in Settings → Hosting Servers first.</Text>
                )}
              </>
            )}
          </>
        )}
        <Group>
          <Switch label="Active" {...form.getInputProps('is_active', { type: 'checkbox' })} />
          <Switch label="Show in portal catalog" disabled={form.values.provisioning_type === 'linode'}
            description="Clients can order this from the portal Shopping Cart"
            {...form.getInputProps('portal_visible', { type: 'checkbox' })} />
        </Group>
        <Group justify="flex-end">
          <Button type="submit" loading={loading}>Save</Button>
        </Group>
      </Stack>
    </form>
  );
}
