import { useState } from 'react';
import { Modal, Stack, Text, Alert, TextInput, Group, Button } from '@mantine/core';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { notifications } from '@mantine/notifications';
import { resetLinodeVpsPassword, LinodeResource } from '../api/linode';
import { pollServerStatus } from './LinodePowerModal';

const errMsg = (e: any): string => e?.response?.data?.message || e?.message || 'Something went wrong';

export default function LinodeResetPasswordModal({ server, onClose }: { server: LinodeResource; onClose: () => void }) {
  const qc = useQueryClient();
  const [typed, setTyped] = useState('');
  const run = useMutation({
    mutationFn: () => resetLinodeVpsPassword(server.id, typed),
    onSuccess: (r) => {
      notifications.show({ color: 'green', message: r.data.message });
      qc.invalidateQueries({ queryKey: ['linode-servers'] });
      pollServerStatus(server.id, () => qc.invalidateQueries({ queryKey: ['linode-servers'] }));
      onClose();
    },
    onError: (e) => notifications.show({ color: 'red', title: 'Reset root password', message: errMsg(e), autoClose: 10000 }),
  });
  return (
    <Modal opened onClose={onClose} title="Reset root password" centered>
      <Stack>
        <Text size="sm">Server: <b>{server.label}</b> ({server.ipv4.join(', ') || 'no IP'})</Text>
        <Text size="sm">Client: <b>{server.client_name ?? 'not mapped'}</b></Text>
        <Alert color="red" variant="light">
          The server will shut down, get a brand-new root password, and boot back up — a short downtime.
          The new password is emailed straight to the client; it is never shown here.
        </Alert>
        <TextInput label={`Type the server name (${server.label}) to confirm`} value={typed} onChange={(e) => setTyped(e.currentTarget.value)} data-autofocus />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>Cancel</Button>
          <Button color="red" loading={run.isPending} disabled={typed !== server.label} onClick={() => run.mutate()}>Reset password</Button>
        </Group>
      </Stack>
    </Modal>
  );
}
