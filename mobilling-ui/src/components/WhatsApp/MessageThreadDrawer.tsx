import { useEffect, useState } from 'react';
import { Drawer, Stack, Text, Group, Badge, Paper, ScrollArea, Image, Anchor, Loader } from '@mantine/core';
import { IconFileDownload } from '@tabler/icons-react';
import { useQuery } from '@tanstack/react-query';
import { WhatsappContact } from '../../api/whatsappContacts';
import { getContactMessages, getMessageMediaBlobUrl, WhatsappMessage } from '../../api/whatsappMessages';

/** Fetches the media bytes (auth'd) once and revokes the blob URL on unmount. */
function useMessageMedia(messageId: string, enabled: boolean) {
  const [url, setUrl] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    if (!enabled) return;
    let blobUrl: string | null = null;
    let cancelled = false;
    getMessageMediaBlobUrl(messageId)
      .then((u) => { if (!cancelled) { blobUrl = u; setUrl(u); } })
      .catch(() => { if (!cancelled) setFailed(true); });
    return () => {
      cancelled = true;
      if (blobUrl) URL.revokeObjectURL(blobUrl);
    };
  }, [messageId, enabled]);

  return { url, failed };
}

interface Props {
  contact: WhatsappContact | null;
  onClose: () => void;
}

const SOURCE_LABEL: Record<WhatsappMessage['source'], string> = {
  customer: 'Customer',
  biz_app: 'Phone app',
  api: 'MoBilling',
  history: 'Imported history',
};

function MediaContent({ m }: { m: WhatsappMessage }) {
  const { url, failed } = useMessageMedia(m.id, !!m.media_id);

  if (failed) {
    return <Text size="sm" c="red" fs="italic">[{m.msg_type} — could not load media]</Text>;
  }
  if (!url) {
    return <Loader size="xs" />;
  }
  if (m.msg_type === 'image') {
    return (
      <Stack gap={4}>
        <Image src={url} radius="sm" mah={240} fit="contain" />
        {m.caption && <Text size="sm">{m.caption}</Text>}
      </Stack>
    );
  }
  return (
    <Anchor href={url} download size="sm" target="_blank">
      <Group gap={4}><IconFileDownload size={14} /> {m.msg_type ?? 'Attachment'}{m.caption ? ` — ${m.caption}` : ''}</Group>
    </Anchor>
  );
}

function Bubble({ m }: { m: WhatsappMessage }) {
  const mine = m.direction === 'out';
  return (
    <Group justify={mine ? 'flex-end' : 'flex-start'}>
      <Paper
        withBorder
        p="xs"
        radius="md"
        maw="80%"
        style={{ backgroundColor: mine ? 'var(--mantine-color-green-light)' : 'var(--mantine-color-gray-light)' }}
      >
        <Stack gap={2}>
          {m.body ? (
            <Text size="sm">{m.body}</Text>
          ) : m.media_id ? (
            <MediaContent m={m} />
          ) : (
            <Text size="sm" c="dimmed" fs="italic">
              [{m.msg_type ?? 'media'}{m.caption ? `: ${m.caption}` : ''}]
            </Text>
          )}
          <Group gap={4} justify="flex-end">
            {m.is_history && <Badge size="xs" color="gray" variant="light">history</Badge>}
            <Text size="xs" c="dimmed">{SOURCE_LABEL[m.source]} · {new Date(m.wa_timestamp).toLocaleString()}</Text>
          </Group>
        </Stack>
      </Paper>
    </Group>
  );
}

/** Stored WhatsApp conversation thread for one contact -- read-only; the coexistence pipeline
 *  (see docs/whatsapp-coexistence.md) must be connected before real traffic appears here. */
export default function MessageThreadDrawer({ contact, onClose }: Props) {
  const { data, isLoading } = useQuery({
    queryKey: ['wa-messages', contact?.id],
    queryFn: () => getContactMessages(contact!.id),
    enabled: !!contact,
  });

  const messages = data?.data ?? [];

  return (
    <Drawer opened={!!contact} onClose={onClose} title={contact ? `Messages — ${contact.name}` : ''} position="right" size="md">
      <Stack gap="md">
        {contact && (
          <Group gap="xs">
            <Text size="sm" c="dimmed">{contact.phone}</Text>
            {contact.last_inbound_at && <Text size="xs" c="dimmed">Last from them: {new Date(contact.last_inbound_at).toLocaleString()}</Text>}
            {contact.last_outbound_at && <Text size="xs" c="dimmed">Last from us: {new Date(contact.last_outbound_at).toLocaleString()}</Text>}
          </Group>
        )}

        <ScrollArea h={500} offsetScrollbars>
          <Stack gap="sm">
            {isLoading ? (
              <Text c="dimmed" size="sm">Loading...</Text>
            ) : messages.length === 0 ? (
              <Text c="dimmed" size="sm" ta="center" py="lg">
                No messages stored yet -- either nothing has been exchanged, or the WhatsApp Business connection isn't set up yet.
              </Text>
            ) : (
              messages.map((m) => <Bubble key={m.id} m={m} />)
            )}
          </Stack>
        </ScrollArea>
      </Stack>
    </Drawer>
  );
}
