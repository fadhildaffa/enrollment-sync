<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\DiffRow;
use EnrolmentSync\Import\ImportException;

final class PreviewStorage
{
    private const int MAX_AGE_SECONDS = 7200;

    public function __construct(
        private readonly string $directory,
    ) {
    }

    public function createToken(): string
    {
        $this->ensureDirectory();
        $this->pruneExpired();

        return bin2hex(random_bytes(16));
    }

    public function isValidToken(string $token): bool
    {
        return preg_match('/^[a-f0-9]{32}$/', $token) === 1;
    }

    public function csvPath(string $token): string
    {
        return $this->directory . '/' . $token . '.csv';
    }

    public function diffJsonlPath(string $token): string
    {
        return $this->directory . '/' . $token . '.diff.jsonl';
    }

    public function rejectsPath(string $token): string
    {
        return $this->directory . '/' . $token . '.rejects.csv';
    }

    public function storeUploadedFile(string $sourcePath, string $token): string
    {
        $this->ensureDirectory();
        $target = $this->csvPath($token);

        if (is_uploaded_file($sourcePath)) {
            $moved = move_uploaded_file($sourcePath, $target);
        } else {
            $moved = copy($sourcePath, $target);
        }

        if (!$moved) {
            throw new ImportException('Failed to store uploaded CSV file.');
        }

        return $target;
    }

    public function hasPreview(string $token): bool
    {
        return $this->isValidToken($token) && is_file($this->csvPath($token));
    }

    public function cleanupToken(string $token): void
    {
        foreach ([$this->csvPath($token), $this->diffJsonlPath($token), $this->rejectsPath($token)] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @return array{
     *     line: int,
     *     action: string,
     *     reason: string,
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     course_code: string,
     *     role: string,
     *     starts_at: string,
     *     ends_at: string,
     *     status: string,
     *     source_updated_at: string
     * }
     */
    public static function formatDiffEntry(DiffRow $row): array
    {
        $fields = $row->rawRow->fields;

        return [
            'line' => $row->line,
            'action' => $row->action->value,
            'reason' => $row->reason,
            'email' => $row->validated !== null ? $row->validated->email : $fields['email'],
            'first_name' => $row->validated !== null ? $row->validated->firstName : $fields['first_name'],
            'last_name' => $row->validated !== null ? $row->validated->lastName : $fields['last_name'],
            'course_code' => $row->validated !== null ? $row->validated->courseCode : $fields['course_code'],
            'role' => $row->validated !== null ? $row->validated->role : $fields['role'],
            'starts_at' => $fields['starts_at'],
            'ends_at' => $fields['ends_at'],
            'status' => $row->validated !== null ? $row->validated->status : $fields['status'],
            'source_updated_at' => $fields['source_updated_at'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function rejectsHeader(): array
    {
        return ['line', 'action', 'reason', ...CsvReader::REQUIRED_COLUMNS];
    }

    /**
     * @return list<string>
     */
    public static function formatRejectCsvRow(DiffRow $row): array
    {
        $fields = $row->rawRow->fields;

        return [
            (string) $row->line,
            $row->action->value,
            $row->reason,
            $fields['email'],
            $fields['first_name'],
            $fields['last_name'],
            $fields['course_code'],
            $fields['role'],
            $fields['starts_at'],
            $fields['ends_at'],
            $fields['status'],
            $fields['source_updated_at'],
        ];
    }

    /**
     * Stream and filter preview rows from disk without loading the full dataset into memory.
     *
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pageSize: int}
     */
    public function queryDiffRows(
        string $token,
        ?string $actionFilter,
        ?string $reasonFilter,
        ?string $searchFilter,
        int $page,
        int $pageSize,
    ): array {
        $path = $this->diffJsonlPath($token);
        if (!is_file($path)) {
            return ['rows' => [], 'total' => 0, 'page' => $page, 'pageSize' => $pageSize];
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ImportException('Unable to read preview diff cache.');
        }

        $offset = ($page - 1) * $pageSize;
        $matched = 0;
        $rows = [];
        $needle = $searchFilter !== null && $searchFilter !== '' ? mb_strtolower($searchFilter, 'UTF-8') : null;

        try {
            while (!feof($handle)) {
                $line = fgets($handle);
                if ($line === false || $line === '') {
                    continue;
                }

                $entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($entry)) {
                    continue;
                }

                if ($actionFilter !== null && $actionFilter !== '' && ($entry['action'] ?? '') !== $actionFilter) {
                    continue;
                }

                if ($reasonFilter !== null && $reasonFilter !== '' && ($entry['reason'] ?? '') !== $reasonFilter) {
                    continue;
                }

                if ($needle !== null && !$this->matchesSearch($entry, $needle)) {
                    continue;
                }

                if ($matched >= $offset && count($rows) < $pageSize) {
                    $rows[] = $entry;
                }

                $matched++;
            }
        } finally {
            fclose($handle);
        }

        return [
            'rows' => $rows,
            'total' => $matched,
            'page' => $page,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function matchesSearch(array $entry, string $needle): bool
    {
        foreach (['email', 'first_name', 'last_name', 'course_code', 'reason'] as $field) {
            $value = (string) ($entry[$field] ?? '');
            if ($value !== '' && str_contains(mb_strtolower($value, 'UTF-8'), $needle)) {
                return true;
            }
        }

        return false;
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new ImportException("Unable to create preview storage directory: {$this->directory}");
        }
    }

    private function pruneExpired(): void
    {
        $cutoff = time() - self::MAX_AGE_SECONDS;
        $files = glob($this->directory . '/*');
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            if (is_file($file) && (filemtime($file) ?: time()) < $cutoff) {
                unlink($file);
            }
        }
    }
}
