import { Modal, Stack, Text, Alert, Group, Button, Loader, Code } from '@mantine/core';
import { useQuery } from '@tanstack/react-query';
import { getLinodeSshFingerprints, LinodeResource } from '../api/linode';

const errMsg = (e: any): string => e?.response?.data?.message || e?.message || 'Something went wrong';

export default function LinodeSshFingerprintsModal({ server, onClose }: { server: LinodeResource; onClose: () => void }) {
  const fp = useQuery({ queryKey: ['linode-ssh-fp', server.id], queryFn: () => getLinodeSshFingerprints(server.id), retry: false });

  return (
    <Modal opened onClose={onClose} title="SSH host key fingerprints" centered>
      <Stack>
        <Text size="sm">Server: <b>{server.label}</b> ({server.ipv4.join(', ') || 'no IP'})</Text>
        <Text size="sm" c="dimmed">Share these with the client so they can verify their SSH client's first-connect prompt matches.</Text>
        {fp.isLoading ? <Loader size="sm" /> : fp.isError ? (
          <Alert color="red">{errMsg(fp.error)}</Alert>
        ) : (
          <Stack gap={6}>
            {(fp.data?.data.data ?? []).map((k) => (
              <Group key={k.type} justify="space-between" wrap="nowrap">
                <Text size="sm" fw={600} w={80}>{k.type}</Text>
                <Code style={{ flex: 1 }}>{k.fingerprint}</Code>
              </Group>
            ))}
          </Stack>
        )}
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Close</Button>
        </Group>
      </Stack>
    </Modal>
  );
}
