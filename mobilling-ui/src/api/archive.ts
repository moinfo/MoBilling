import api from './axios';

export interface ArchiveSubfolder {
  id: string;
  name: string;
  count: number;
}

export interface ArchiveFolder {
  key: string;
  label: string;
  count: number;
  subfolders?: ArchiveSubfolder[];
}

export interface ArchiveFile {
  id: string;
  source: string;
  source_label: string;
  file_type: string;
  file_name: string;
  url: string;
  is_private: boolean;
  date: string | null;
  reference: string | null;
}

export interface ArchiveFilesResponse {
  data: ArchiveFile[];
  meta: { current_page: number; last_page: number; total: number };
}

export const getArchiveFolders = () =>
  api.get<{ data: ArchiveFolder[]; total: number }>('/archive/folders');

export const getArchiveFiles = (params: { source: string; category_id?: string; search?: string; page?: number; per_page?: number }) =>
  api.get<ArchiveFilesResponse>('/archive/files', { params });

export const exportArchiveFolder = async (params: { source: string; category_id?: string; search?: string }, folderLabel: string) => {
  const res = await api.get('/archive/export', { params, responseType: 'blob' });
  const url = window.URL.createObjectURL(new Blob([res.data], { type: 'application/zip' }));
  const link = document.createElement('a');
  link.href = url;
  link.setAttribute('download', `${folderLabel}.zip`);
  document.body.appendChild(link);
  link.click();
  link.remove();
  window.URL.revokeObjectURL(url);
};

export const downloadArchiveFile = async (file: ArchiveFile) => {
  if (!file.is_private) {
    window.open(file.url, '_blank', 'noopener');
    return;
  }
  const res = await api.get(file.url, { responseType: 'blob' });
  const url = window.URL.createObjectURL(new Blob([res.data]));
  const link = document.createElement('a');
  link.href = url;
  link.setAttribute('download', file.file_name);
  document.body.appendChild(link);
  link.click();
  link.remove();
  window.URL.revokeObjectURL(url);
};
