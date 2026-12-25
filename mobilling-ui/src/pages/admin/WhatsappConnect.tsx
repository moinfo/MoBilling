import { useEffect, useRef, useState } from 'react';
import { Title, Text, Paper, Stack, Button, Group, Badge, Alert, Code, Divider, Table, TextInput, Select } from '@mantine/core';
import { notifications } from '@mantine/notifications';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { IconBrandWhatsapp, IconAlertCircle, IconCheck } from '@tabler/icons-react';
import {
  getWhatsappConnection, logWhatsappEsEvent, completeWhatsappEsSignup,
  getWhatsappAdCampaignMap, createWhatsappAdCampaignMap, deleteWhatsappAdCampaignMap,
} from '../../api/admin';
import { getCampaigns } from '../../api/whatsappCampaigns';

declare global {
  interface Window {
    FB?: { init: (opts: Record<string, unknown>) => void; login: (cb: (r: unknown) => void, opts: Record<string, unknown>) => void };
    fbAsyncInit?: () => void;
  }
}

/**
 * Admin-only: connect Moinfotech's WhatsApp Business app number via Embedded Signup
 * (coexistence -- the number stays on the phone). The manual Meta-dashboard steps (Tech
 * Provider status, Facebook Login config, Embedded Signup configuration, webhook
 * subscription, app secret) must be done first -- see docs/whatsapp-coexistence.md.
 */
export default function WhatsappConnect() {
  const queryClient = useQueryClient();
  const [launching, setLaunching] = useState(false);
  const esSessionRef = useRef<unknown>({});

  const { data, isLoading } = useQuery({ queryKey: ['whatsapp-connection'], queryFn: getWhatsappConnection });
  const status = data?.data;

  const { data: mapData } = useQuery({ queryKey: ['whatsapp-ad-campaign-map'], queryFn: getWhatsappAdCampaignMap });
  const { data: campaignsData } = useQuery({ queryKey: ['whatsapp-campaigns'], queryFn: getCampaigns });
  const [adId, setAdId] = useState('');
  const [campaignId, setCampaignId] = useState<string | null>(null);

  useEffect(() => {
    if (!status?.fb_app_id || document.getElementById('fb-sdk')) return;
    window.fbAsyncInit = () => {
      window.FB?.init({ appId: status.fb_app_id, autoLogAppEvents: true, xfbml: true, version: status.fb_graph_version });
    };
    const script = document.createElement('script');
    script.id = 'fb-sdk';
    script.async = true;
    script.defer = true;
    script.crossOrigin = 'anonymous';
    script.src = 'https://connect.facebook.net/en_US/sdk.js';
    document.body.appendChild(script);
  }, [status?.fb_app_id, status?.fb_graph_version]);

  useEffect(() => {
    const onMessage = (event: MessageEvent) => {
      if (!event.origin.endsWith('facebook.com')) return;
      try {
        const parsed = JSON.parse(event.data);
        if (parsed?.type === 'WA_EMBEDDED_SIGNUP') {
          esSessionRef.current = parsed;
          logWhatsappEsEvent(parsed).catch(() => {});
        }
      } catch {
        // non-JSON messages from the SDK -- ignore
      }
    };
    window.addEventListener('message', onMessage);
    return () => window.removeEventListener('message', onMessage);
  }, []);

  const launch = () => {
    if (!window.FB || !status?.fb_config_id) {
      notifications.show({ color: 'red', message: 'Facebook SDK not ready yet -- wait a moment and try again.' });
      return;
    }
    setLaunching(true);
    window.FB.login((response: unknown) => {
      setLaunching(false);
      const authResponse = (response as { authResponse?: { code?: string } })?.authResponse;
      if (!authResponse?.code) {
        notifications.show({ color: 'yellow', message: 'Signup was cancelled or did not return a code.' });
        return;
      }
      // The code lives ~5 minutes -- send it immediately.
      completeWhatsappEsSignup(authResponse.code, esSessionRef.current)
        .then((r) => {
          notifications.show({ color: 'green', message: r.data.message });
          queryClient.invalidateQueries({ queryKey: ['whatsapp-connection'] });
        })
        .catch((e) => notifications.show({ color: 'red', message: e?.response?.data?.message ?? 'Connection failed.' }));
    }, {
      config_id: status.fb_config_id,
      response_type: 'code',
      override_default_response_type: true,
      extras: { setup: {}, featureType: 'whatsapp_business_app_onboarding', sessionInfoVersion: '3' },
    });
  };

  return (
    <Stack gap="lg">
      <Group justify="space-between">
        <Title order={2}><IconBrandWhatsapp size={28} style={{ verticalAlign: 'middle', marginRight: 8 }} />WhatsApp Business Connection</Title>
      </Group>

      {!isLoading && !status?.ready && (
        <Alert color="yellow" icon={<IconAlertCircle size={18} />}>
          Not configured yet: META_APP_SECRET and/or META_ES_CONFIG_ID are missing. Finish the manual Meta dashboard steps
          (Tech Provider status, Facebook Login config, Embedded Signup configuration) first.
        </Alert>
      )}

      <Paper withBorder p="lg">
        <Stack gap="sm">
          <Text fw={600}>Connection status</Text>
          {status?.data ? (
            <Group gap="xs">
              <Badge color={status.data.status === 'connected' ? 'green' : 'red'}>{status.data.status}</Badge>
              <Text size="sm">{status.data.display_phone ?? status.data.phone_number_id}</Text>
              <Text size="sm" c="dimmed">WABA {status.data.waba_id}</Text>
            </Group>
          ) : (
            <Text size="sm" c="dimmed">Not connected yet.</Text>
          )}
          {status?.data && (
            <Text size="xs" c="dimmed">
              Contacts sync: <Code>{status.data.contacts_sync_request_id ?? '—'}</Code> ·
              {' '}History sync: <Code>{status.data.history_sync_request_id ?? '—'}</Code>
            </Text>
          )}
          <Divider my="xs" />
          <Button leftSection={<IconBrandWhatsapp size={18} />} onClick={launch} loading={launching} disabled={!status?.ready}>
            Connect WhatsApp Business app
          </Button>
          <Text size="xs" c="dimmed">
            Only choose "connect an existing WhatsApp Business app account" during signup -- the normal "Add phone number"
            flow would move the number off the phone app.
          </Text>
        </Stack>
      </Paper>

      <Paper withBorder p="lg">
        <Stack gap="sm">
          <Text fw={600}>Ad → campaign mapping</Text>
          <Text size="xs" c="dimmed">
            When a new lead's first message carries a click-to-WhatsApp ad referral, its ad id is matched here to
            attribute the lead to a campaign automatically.
          </Text>
          <Group align="end">
            <TextInput label="Ad id" placeholder="e.g. 120210000000000" value={adId} onChange={(e) => setAdId(e.currentTarget.value)} />
            <Select
              label="Campaign" placeholder="Choose a campaign" value={campaignId} onChange={setCampaignId}
              data={(campaignsData?.data ?? []).map((c) => ({ value: c.id, label: c.name }))}
            />
            <Button
              disabled={!adId || !campaignId}
              onClick={() => {
                if (!campaignId) return;
                createWhatsappAdCampaignMap(adId, campaignId).then(() => {
                  setAdId(''); setCampaignId(null);
                  queryClient.invalidateQueries({ queryKey: ['whatsapp-ad-campaign-map'] });
                  notifications.show({ color: 'green', message: 'Mapped.' });
                });
              }}
            >
              Map
            </Button>
          </Group>
          <Table>
            <Table.Thead><Table.Tr><Table.Th>Ad id</Table.Th><Table.Th>Campaign</Table.Th><Table.Th /></Table.Tr></Table.Thead>
            <Table.Tbody>
              {(mapData?.data ?? []).map((row) => (
                <Table.Tr key={row.id}>
                  <Table.Td>{row.ad_id}</Table.Td>
                  <Table.Td>{row.campaign?.name ?? '—'}</Table.Td>
                  <Table.Td>
                    <Button
                      size="xs" variant="subtle" color="red"
                      onClick={() => deleteWhatsappAdCampaignMap(row.id).then(() => queryClient.invalidateQueries({ queryKey: ['whatsapp-ad-campaign-map'] }))}
                    >
                      Remove
                    </Button>
                  </Table.Td>
                </Table.Tr>
              ))}
            </Table.Tbody>
          </Table>
        </Stack>
      </Paper>

      <Text size="xs" c="dimmed">
        <IconCheck size={14} style={{ verticalAlign: 'middle' }} /> Webhook callback URL for the Meta dashboard:{' '}
        <Code>https://mobilling.co.tz/api/whatsapp/webhook</Code>
      </Text>
    </Stack>
  );
}
