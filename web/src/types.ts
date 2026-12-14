export type ImportAction = 'create' | 'update' | 'unchanged' | 'skip' | 'conflict';

export interface DiffRow {
  line: number;
  action: ImportAction;
  reason: string;
  email: string;
  first_name: string;
  last_name: string;
  course_code: string;
  role: string;
  starts_at: string;
  ends_at: string;
  status: string;
  source_updated_at: string;
}

export interface ImportSummary {
  dryRun: boolean;
  totalRows: number;
  counts: Record<ImportAction, number>;
  reasons: Record<string, number>;
}

export interface PreviewResponse {
  token: string;
  filename: string;
  summary: ImportSummary;
  rows: DiffRow[];
  total: number;
  page: number;
  pageSize: number;
}

export interface RowsResponse {
  rows: DiffRow[];
  total: number;
  page: number;
  pageSize: number;
}

export interface ApplyResponse {
  token: string;
  summary: ImportSummary;
  rows: DiffRow[];
  total: number;
}

export interface ApiErrorPayload {
  error?: string;
  message?: string;
}
