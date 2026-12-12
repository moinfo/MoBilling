import { useState } from 'react';
import {
  Title, Text, Group, Stack, Paper, NavLink, TextInput, Table, Pagination, Button, Badge, Anchor, Loader, Center,
} from '@mantine/core';
import { useDebouncedValue } from '@mantine/hooks';
import { notifications } from '@mantine/notifications';
import { useQuery } from '@tanstack/react-query';
import { IconSearch, IconDownload, IconFolder, IconFolderOpen, IconFileZip } from '@tabler/icons-react';
import dayjs from 'dayjs';
import { getArchiveFolders, getArchiveFiles, exportArchiveFolder, downloadArchiveFile, ArchiveFile } from '../api/archive';

export default function Archive() {
  const [source, setSource] = useState<string | null>(null);
  const [categoryId, setCategoryId] = useState<string | null>(null);
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const [debouncedSearch] = useDebouncedValue(search, 300);
  const [exporting, setExporting] = useState(false);

  const { data: foldersData, isLoading: foldersLoading } = useQuery({
    queryKey: ['archive-folders'],
    queryFn: () => getArchiveFolders(),
  });
  const folders = foldersData?.data?.data || [];

  const { data: filesData, isLoading: filesLoading } = useQuery({
    queryKey: ['archive-files', source, categoryId, page, debouncedSearch],
    queryFn: () => getArchiveFiles({
      source: source!, category_id: categoryId || undefined, search: debouncedSearch || undefined, page,
    }),
    enabled: !!source,
  });
  const files: ArchiveFile[] = filesData?.data?.data || [];
  const meta = filesData?.data?.meta;

  const selectFolder = (key: string, catId: string | null) => {
    setSource(key);
    setCategoryId(catId);
    setPage(1);
    setSearch('');
  };

  const currentFolder = folders.find((f) => f.key === source);
  const currentLabel = categoryId
    ? currentFolder?.subfolders?.find((s) => s.id === categoryId)?.name
    : currentFolder?.label;

  const handleExport = async () => {
    if (!source) return;
    setExporting(true);
    try {
      await exportArchiveFolder(
        { source, category_id: categoryId || undefined, search: debouncedSearch || undefined },
        `${currentFolder?.label ?? source}${currentLabel && categoryId ? ' - ' + currentLabel : ''}`,
      );
    } catch {
      notifications.show({ title: 'Export failed', message: 'Could not build the zip file.', color: 'red' });
    } finally {
      setExporting(false);
    }
  };

  return (
    <Stack gap="md">
      <Group justify="space-between">
        <Title order={2}>Archive</Title>
      </Group>
      <Text size="sm" c="dimmed">
        Every file uploaded anywhere in the system — receipts, vouchers, payment proofs, broadcast media, ticket attachments — browsable by folder and exportable as a zip.
      </Text>

      <Group align="flex-start" gap="md" wrap="nowrap">
        <Paper withBorder p="xs" w={260} style={{ flexShrink: 0 }}>
          {foldersLoading ? (
            <Center py="md"><Loader size="sm" /></Center>
          ) : (
            <Stack gap={2}>
              {folders.map((f) => (
                <div key={f.key}>
                  <NavLink
                    label={f.label}
                    leftSection={source === f.key && !categoryId ? <IconFolderOpen size={16} /> : <IconFolder size={16} />}
                    rightSection={<Badge size="xs" variant="light" color="gray">{f.count}</Badge>}
                    active={source === f.key && !categoryId}
                    onClick={() => selectFolder(f.key, null)}
                    disabled={f.count === 0}
                  />
                  {f.subfolders && source === f.key && (
                    <Stack gap={0} pl="md">
                      {f.subfolders.map((s) => (
                        <NavLink
                          key={s.id}
                          label={s.name}
                          leftSection={categoryId === s.id ? <IconFolderOpen size={14} /> : <IconFolder size={14} />}
                          rightSection={<Badge size="xs" variant="light" color="gray">{s.count}</Badge>}
                          active={categoryId === s.id}
                          onClick={() => selectFolder(f.key, s.id)}
                          disabled={s.count === 0}
                        />
                      ))}
                    </Stack>
                  )}
                </div>
              ))}
            </Stack>
          )}
        </Paper>

        <Stack gap="sm" style={{ flex: 1, minWidth: 0 }}>
          {!source ? (
            <Paper withBorder p="xl">
              <Text c="dimmed" ta="center">Chagua folder upande wa kushoto kuona mafile.</Text>
            </Paper>
          ) : (
            <>
              <Group justify="space-between">
                <Text fw={600}>{currentFolder?.label}{categoryId && currentLabel ? ` / ${currentLabel}` : ''}</Text>
                <Group gap="xs">
                  <TextInput
                    placeholder="Search..." size="xs" leftSection={<IconSearch size={14} />}
                    value={search} onChange={(e) => { setSearch(e.currentTarget.value); setPage(1); }}
                  />
                  <Button size="xs" variant="light" leftSection={<IconFileZip size={14} />} loading={exporting} onClick={handleExport}>
                    Export (.zip)
                  </Button>
                </Group>
              </Group>

              <Paper withBorder>
                <Table.ScrollContainer minWidth={600}>
                  <Table striped highlightOnHover>
                    <Table.Thead>
                      <Table.Tr>
                        <Table.Th>File</Table.Th>
                        <Table.Th>Type</Table.Th>
                        <Table.Th>Date</Table.Th>
                        <Table.Th>Reference</Table.Th>
                        <Table.Th />
                      </Table.Tr>
                    </Table.Thead>
                    <Table.Tbody>
                      {filesLoading ? (
                        <Table.Tr><Table.Td colSpan={5}><Center py="md"><Loader size="sm" /></Center></Table.Td></Table.Tr>
                      ) : files.length === 0 ? (
                        <Table.Tr><Table.Td colSpan={5}><Text c="dimmed" ta="center" py="md">No files here.</Text></Table.Td></Table.Tr>
                      ) : files.map((f) => (
                        <Table.Tr key={f.id}>
                          <Table.Td>
                            <Anchor size="sm" component="button" type="button" onClick={() => downloadArchiveFile(f)}>
                              {f.file_name}
                            </Anchor>
                          </Table.Td>
                          <Table.Td><Badge size="xs" variant="light">{f.file_type}</Badge></Table.Td>
                          <Table.Td><Text size="sm">{f.date ? dayjs(f.date).format('D MMM YYYY') : '—'}</Text></Table.Td>
                          <Table.Td><Text size="sm" c="dimmed" truncate maw={300}>{f.reference || '—'}</Text></Table.Td>
                          <Table.Td>
                            <Button size="xs" variant="subtle" leftSection={<IconDownload size={14} />} onClick={() => downloadArchiveFile(f)}>
                              Download
                            </Button>
                          </Table.Td>
                        </Table.Tr>
                      ))}
                    </Table.Tbody>
                  </Table>
                </Table.ScrollContainer>
              </Paper>

              {meta && meta.last_page > 1 && (
                <Group justify="center"><Pagination value={page} onChange={setPage} total={meta.last_page} size="sm" /></Group>
              )}
            </>
          )}
        </Stack>
      </Group>
    </Stack>
  );
}
