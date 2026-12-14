import { useEffect, useState } from 'react';
import {
  applyImport,
  fetchPreviewRows,
  previewCsv,
  rejectsDownloadUrl,
} from './api';
import type { DiffRow, ImportAction, ImportSummary } from './types';

const ACTION_OPTIONS: ReadonlyArray<{ value: ImportAction | ''; label: string }> = [
  { value: '', label: 'All actions' },
  { value: 'create', label: 'Create' },
  { value: 'update', label: 'Update' },
  { value: 'unchanged', label: 'Unchanged' },
  { value: 'skip', label: 'Skip' },
  { value: 'conflict', label: 'Conflict' },
];

const REASON_OPTIONS: ReadonlyArray<string> = [
  'ok',
  'missing_field',
  'invalid_email',
  'bad_date',
  'ends_before_start',
  'duplicate_in_file',
  'stale_source',
  'role_conflict_in_file',
];

const PAGE_SIZE = 50;

export function App() {
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [token, setToken] = useState<string | null>(null);
  const [filename, setFilename] = useState<string>('');
  const [summary, setSummary] = useState<ImportSummary | null>(null);
  const [rows, setRows] = useState<DiffRow[]>([]);
  const [totalFiltered, setTotalFiltered] = useState<number>(0);

  const [actionFilter, setActionFilter] = useState<ImportAction | ''>('');
  const [reasonFilter, setReasonFilter] = useState<string>('');
  const [searchFilter, setSearchFilter] = useState<string>('');
  const [page, setPage] = useState<number>(1);

  const [loadingPreview, setLoadingPreview] = useState<boolean>(false);
  const [loadingRows, setLoadingRows] = useState<boolean>(false);
  const [applying, setApplying] = useState<boolean>(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (!token) {
      return;
    }

    let cancelled = false;
    setLoadingRows(true);

    fetchPreviewRows(token, {
      action: actionFilter,
      reason: reasonFilter,
      search: searchFilter.trim(),
      page,
      pageSize: PAGE_SIZE,
    })
      .then((res) => {
        if (!cancelled) {
          setRows(res.rows);
          setTotalFiltered(res.total);
        }
      })
      .catch((err: unknown) => {
        if (!cancelled) {
          setError(err instanceof Error ? err.message : 'Failed to load rows.');
        }
      })
      .finally(() => {
        if (!cancelled) {
          setLoadingRows(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [token, actionFilter, reasonFilter, searchFilter, page]);

  async function handlePreview(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (!selectedFile) {
      setError('Please select a CSV file first.');
      return;
    }

    setError(null);
    setLoadingPreview(true);

    try {
      const res = await previewCsv(selectedFile);
      setToken(res.token);
      setFilename(res.filename);
      setSummary(res.summary);
      setRows(res.rows.slice(0, PAGE_SIZE));
      setTotalFiltered(res.total);
      setActionFilter('');
      setReasonFilter('');
      setSearchFilter('');
      setPage(1);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Failed to preview CSV.');
    } finally {
      setLoadingPreview(false);
    }
  }

  async function handleApply() {
    if (!token) {
      return;
    }

    setError(null);
    setApplying(true);

    try {
      const res = await applyImport(token);
      setSummary(res.summary);
      setPage(1);
      const refreshed = await fetchPreviewRows(token, {
        action: actionFilter,
        reason: reasonFilter,
        search: searchFilter.trim(),
        page: 1,
        pageSize: PAGE_SIZE,
      });
      setRows(refreshed.rows);
      setTotalFiltered(refreshed.total);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : 'Failed to apply import.');
    } finally {
      setApplying(false);
    }
  }

  const totalPages = Math.max(1, Math.ceil(totalFiltered / PAGE_SIZE));
  const rejectCount = summary ? summary.counts.skip + summary.counts.conflict : 0;

  return (
    <main className="container">
      <header className="header">
        <h1>Enrolment Sync</h1>
        <p className="subtitle">
          Upload a CSV export, review the diff preview, apply changes, and download rejects to fix.
        </p>
      </header>

      <section className="card">
        <form onSubmit={handlePreview} className="upload-form">
          <input
            type="file"
            accept=".csv,text/csv"
            aria-label="CSV file"
            onChange={(e) => setSelectedFile(e.target.files?.[0] ?? null)}
          />
          <button type="submit" disabled={loadingPreview || !selectedFile}>
            {loadingPreview ? 'Analysing...' : 'Upload & Preview'}
          </button>
        </form>
      </section>

      {error && (
        <div className="alert error" role="alert">
          {error}
        </div>
      )}

      {summary && token && (
        <>
          <section className="card">
            <div className="summary-header">
              <div>
                <h2>{summary.dryRun ? 'Diff Preview' : 'Import Result'}</h2>
                <p className="meta">
                  File: <strong>{filename}</strong> — {summary.totalRows} data rows
                </p>
              </div>
              <div className="actions">
                {rejectCount > 0 && (
                  <a
                    className="button secondary"
                    href={rejectsDownloadUrl(token)}
                    download="rejects.csv"
                  >
                    Download rejects.csv ({rejectCount})
                  </a>
                )}
                {summary.dryRun && (
                  <button
                    type="button"
                    onClick={handleApply}
                    disabled={applying}
                  >
                    {applying ? 'Applying...' : 'Apply Import'}
                  </button>
                )}
              </div>
            </div>

            {!summary.dryRun && (
              <div className="alert success" role="status">
                Import applied to PostgreSQL.
              </div>
            )}

            <div className="stats-grid">
              <div className="stat create">
                <span>Create</span>
                <strong>{summary.counts.create}</strong>
              </div>
              <div className="stat update">
                <span>Update</span>
                <strong>{summary.counts.update}</strong>
              </div>
              <div className="stat unchanged">
                <span>Unchanged</span>
                <strong>{summary.counts.unchanged}</strong>
              </div>
              <div className="stat skip">
                <span>Skip</span>
                <strong>{summary.counts.skip}</strong>
              </div>
              <div className="stat conflict">
                <span>Conflict</span>
                <strong>{summary.counts.conflict}</strong>
              </div>
            </div>
          </section>

          <section className="card">
            <div className="filters">
              <select
                aria-label="Filter by action"
                value={actionFilter}
                onChange={(e) => {
                  setActionFilter(e.target.value as ImportAction | '');
                  setPage(1);
                }}
              >
                {ACTION_OPTIONS.map((opt) => (
                  <option key={opt.label} value={opt.value}>
                    {opt.label}
                  </option>
                ))}
              </select>

              <select
                aria-label="Filter by reason"
                value={reasonFilter}
                onChange={(e) => {
                  setReasonFilter(e.target.value);
                  setPage(1);
                }}
              >
                <option value="">All reasons</option>
                {REASON_OPTIONS.map((reason) => (
                  <option key={reason} value={reason}>
                    {reason}
                  </option>
                ))}
              </select>

              <input
                type="search"
                aria-label="Search rows"
                placeholder="Search email, name, course..."
                value={searchFilter}
                onChange={(e) => {
                  setSearchFilter(e.target.value);
                  setPage(1);
                }}
              />
            </div>

            <div className="table-wrap">
              <table>
                <thead>
                  <tr>
                    <th>Line</th>
                    <th>Action</th>
                    <th>Reason</th>
                    <th>Email</th>
                    <th>Name</th>
                    <th>Course</th>
                    <th>Role</th>
                    <th>Window (Local)</th>
                    <th>Status</th>
                  </tr>
                </thead>
                <tbody>
                  {loadingRows ? (
                    <tr>
                      <td colSpan={9} className="empty">
                        Loading rows...
                      </td>
                    </tr>
                  ) : rows.length === 0 ? (
                    <tr>
                      <td colSpan={9} className="empty">
                        No rows match the selected filters.
                      </td>
                    </tr>
                  ) : (
                    rows.map((row) => (
                      <tr key={row.line}>
                        <td>{row.line}</td>
                        <td>
                          <span className={`badge ${row.action}`}>{row.action}</span>
                        </td>
                        <td>
                          <code>{row.reason}</code>
                        </td>
                        <td>{row.email}</td>
                        <td>{`${row.first_name} ${row.last_name}`.trim()}</td>
                        <td>{row.course_code}</td>
                        <td>{row.role}</td>
                        <td>
                          {row.starts_at} → {row.ends_at}
                        </td>
                        <td>{row.status}</td>
                      </tr>
                    ))
                  )}
                </tbody>
              </table>
            </div>

            <div className="pagination">
              <span>
                Showing {rows.length} of {totalFiltered} matching rows (page {page} of {totalPages})
              </span>
              <div className="pager-buttons">
                <button
                  type="button"
                  className="secondary"
                  disabled={page <= 1}
                  onClick={() => setPage((p) => Math.max(1, p - 1))}
                >
                  Previous
                </button>
                <button
                  type="button"
                  className="secondary"
                  disabled={page >= totalPages}
                  onClick={() => setPage((p) => Math.min(totalPages, p + 1))}
                >
                  Next
                </button>
              </div>
            </div>
          </section>
        </>
      )}
    </main>
  );
}
