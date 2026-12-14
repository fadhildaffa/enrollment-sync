import type {
  ApiErrorPayload,
  ApplyResponse,
  ImportAction,
  PreviewResponse,
  RowsResponse,
} from './types';

const API_BASE = import.meta.env.VITE_API_BASE_URL ?? '';

async function parseJsonOrThrow<T>(response: Response): Promise<T> {
  if (!response.ok) {
    let message = `Request failed with status ${response.status}`;
    try {
      const payload = (await response.json()) as ApiErrorPayload;
      if (payload.message) {
        message = payload.message;
      } else if (payload.error) {
        message = payload.error;
      }
    } catch {
      // Keep default status message when body is not JSON.
    }
    throw new Error(message);
  }

  return (await response.json()) as T;
}

export async function previewCsv(file: File): Promise<PreviewResponse> {
  const formData = new FormData();
  formData.append('file', file);

  const response = await fetch(`${API_BASE}/api/imports/preview`, {
    method: 'POST',
    body: formData,
  });

  return parseJsonOrThrow<PreviewResponse>(response);
}

export interface RowFilterParams {
  action?: ImportAction | '';
  reason?: string;
  search?: string;
  page?: number;
  pageSize?: number;
}

export async function fetchPreviewRows(
  token: string,
  filters: RowFilterParams,
): Promise<RowsResponse> {
  const params = new URLSearchParams();
  if (filters.action) {
    params.set('action', filters.action);
  }
  if (filters.reason) {
    params.set('reason', filters.reason);
  }
  if (filters.search) {
    params.set('search', filters.search);
  }
  if (filters.page) {
    params.set('page', String(filters.page));
  }
  if (filters.pageSize) {
    params.set('pageSize', String(filters.pageSize));
  }

  const query = params.toString();
  const url = `${API_BASE}/api/imports/${token}/rows${query ? `?${query}` : ''}`;
  const response = await fetch(url);

  return parseJsonOrThrow<RowsResponse>(response);
}

export async function applyImport(token: string): Promise<ApplyResponse> {
  const response = await fetch(`${API_BASE}/api/imports/${token}/apply`, {
    method: 'POST',
  });

  return parseJsonOrThrow<ApplyResponse>(response);
}

export function rejectsDownloadUrl(token: string): string {
  return `${API_BASE}/api/imports/${token}/rejects.csv`;
}
