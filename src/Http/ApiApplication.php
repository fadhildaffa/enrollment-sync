<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use Closure;
use EnrolmentSync\Import\DiffRow;
use EnrolmentSync\Import\EnrolmentStore;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\ImportSummary;
use PDO;
use PDOException;
use RuntimeException;

final class ApiApplication
{
    private const int DEFAULT_PAGE_SIZE = 100;
    private const int MAX_PAGE_SIZE = 500;

    /**
     * @param Closure(): PDO $pdoFactory
     * @param Closure(PDO): EnrolmentStore $storeFactory
     */
    public function __construct(
        private readonly Closure $pdoFactory,
        private readonly Closure $storeFactory,
        private readonly PreviewStorage $storage,
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        if ($request->method === 'OPTIONS') {
            return HttpResponse::noContent();
        }

        if ($request->method === 'GET' && $request->path === '/health') {
            return HttpResponse::json(200, ['status' => 'ok']);
        }

        if ($request->method === 'POST' && $request->path === '/api/imports/preview') {
            return $this->handlePreview($request);
        }

        if ($request->method === 'POST' && $request->path === '/api/imports') {
            return $this->handleDirectImport($request);
        }

        if ($request->method === 'GET' && preg_match('#^/api/imports/([a-f0-9]{32})/rows$#', $request->path, $matches) === 1) {
            return $this->handleGetRows($matches[1], $request->query);
        }

        if ($request->method === 'POST' && preg_match('#^/api/imports/([a-f0-9]{32})/apply$#', $request->path, $matches) === 1) {
            return $this->handleApply($matches[1]);
        }

        if ($request->method === 'GET' && preg_match('#^/api/imports/([a-f0-9]{32})/rejects\.csv$#', $request->path, $matches) === 1) {
            return $this->handleDownloadRejects($matches[1]);
        }

        return HttpResponse::json(404, ['error' => 'not_found']);
    }

    private function handlePreview(HttpRequest $request): HttpResponse
    {
        $uploadError = $this->validateUpload($request);
        if ($uploadError !== null) {
            return $uploadError;
        }

        $token = $this->storage->createToken();

        try {
            $csvPath = $this->storage->storeUploadedFile((string) $request->uploadedFilePath, $token);
            $summary = $this->runAndCachePreview($csvPath, $token, dryRun: true);
            $page = $this->storage->queryDiffRows($token, null, null, null, 1, self::DEFAULT_PAGE_SIZE);

            return HttpResponse::json(200, [
                'token' => $token,
                'filename' => $request->uploadedFileName ?? 'upload.csv',
                'summary' => $summary->toArray(),
                'rows' => $page['rows'],
                'total' => $page['total'],
                'page' => $page['page'],
                'pageSize' => $page['pageSize'],
            ]);
        } catch (ImportException $e) {
            $this->storage->cleanupToken($token);

            return HttpResponse::json(422, ['error' => 'invalid_csv', 'message' => $e->getMessage()]);
        } catch (PDOException | RuntimeException $e) {
            $this->storage->cleanupToken($token);

            return HttpResponse::json(500, ['error' => 'database_error', 'message' => $e->getMessage()]);
        }
    }

    private function handleDirectImport(HttpRequest $request): HttpResponse
    {
        $uploadError = $this->validateUpload($request);
        if ($uploadError !== null) {
            return $uploadError;
        }

        $dryRun = in_array(strtolower($request->query['dry_run'] ?? 'false'), ['1', 'true', 'yes'], true);
        $token = $this->storage->createToken();

        try {
            $csvPath = $this->storage->storeUploadedFile((string) $request->uploadedFilePath, $token);
            $summary = $this->runAndCachePreview($csvPath, $token, $dryRun);
            $page = $this->storage->queryDiffRows($token, null, null, null, 1, self::DEFAULT_PAGE_SIZE);

            return HttpResponse::json(200, [
                'token' => $token,
                'summary' => $summary->toArray(),
                'rows' => $page['rows'],
                'total' => $page['total'],
            ]);
        } catch (ImportException $e) {
            $this->storage->cleanupToken($token);

            return HttpResponse::json(422, ['error' => 'invalid_csv', 'message' => $e->getMessage()]);
        } catch (PDOException | RuntimeException $e) {
            $this->storage->cleanupToken($token);

            return HttpResponse::json(500, ['error' => 'database_error', 'message' => $e->getMessage()]);
        }
    }

    /**
     * @param array<string, string> $query
     */
    private function handleGetRows(string $token, array $query): HttpResponse
    {
        if (!$this->storage->hasPreview($token)) {
            return HttpResponse::json(404, ['error' => 'preview_not_found', 'message' => 'Preview token not found or expired.']);
        }

        $page = max(1, (int) ($query['page'] ?? 1));
        $requestedSize = (int) ($query['pageSize'] ?? self::DEFAULT_PAGE_SIZE);
        $pageSize = max(1, min(self::MAX_PAGE_SIZE, $requestedSize));

        $result = $this->storage->queryDiffRows(
            $token,
            $query['action'] ?? null,
            $query['reason'] ?? null,
            $query['search'] ?? null,
            $page,
            $pageSize,
        );

        return HttpResponse::json(200, $result);
    }

    private function handleApply(string $token): HttpResponse
    {
        if (!$this->storage->hasPreview($token)) {
            return HttpResponse::json(404, ['error' => 'preview_not_found', 'message' => 'Preview token not found or expired.']);
        }

        try {
            $summary = $this->runAndCachePreview($this->storage->csvPath($token), $token, dryRun: false);
            $page = $this->storage->queryDiffRows($token, null, null, null, 1, self::DEFAULT_PAGE_SIZE);

            return HttpResponse::json(200, [
                'token' => $token,
                'summary' => $summary->toArray(),
                'rows' => $page['rows'],
                'total' => $page['total'],
            ]);
        } catch (ImportException $e) {
            return HttpResponse::json(422, ['error' => 'invalid_csv', 'message' => $e->getMessage()]);
        } catch (PDOException | RuntimeException $e) {
            return HttpResponse::json(500, ['error' => 'database_error', 'message' => $e->getMessage()]);
        }
    }

    private function handleDownloadRejects(string $token): HttpResponse
    {
        if (!$this->storage->hasPreview($token) || !is_file($this->storage->rejectsPath($token))) {
            return HttpResponse::json(404, ['error' => 'rejects_not_found', 'message' => 'Rejects file not found.']);
        }

        return HttpResponse::csvFile($this->storage->rejectsPath($token), 'rejects.csv');
    }

    private function runAndCachePreview(string $csvPath, string $token, bool $dryRun): ImportSummary
    {
        $pdo = ($this->pdoFactory)();
        $store = ($this->storeFactory)($pdo);
        $service = new ImportService($store);

        $diffHandle = fopen($this->storage->diffJsonlPath($token), 'wb');
        $rejectsHandle = fopen($this->storage->rejectsPath($token), 'wb');
        if ($diffHandle === false || $rejectsHandle === false) {
            if (is_resource($diffHandle)) {
                fclose($diffHandle);
            }
            if (is_resource($rejectsHandle)) {
                fclose($rejectsHandle);
            }
            throw new ImportException('Unable to write preview cache files.');
        }

        $headerWritten = false;

        try {
            $summary = $service->run(
                $csvPath,
                $dryRun,
                static function (DiffRow $row) use ($diffHandle, $rejectsHandle, &$headerWritten): void {
                    fwrite($diffHandle, json_encode(PreviewStorage::formatDiffEntry($row), JSON_THROW_ON_ERROR) . "\n");

                    if ($row->isReject()) {
                        if (!$headerWritten) {
                            fputcsv($rejectsHandle, PreviewStorage::rejectsHeader(), ',', '"', '');
                            $headerWritten = true;
                        }
                        fputcsv($rejectsHandle, PreviewStorage::formatRejectCsvRow($row), ',', '"', '');
                    }
                },
            );

            if (!$headerWritten) {
                fputcsv($rejectsHandle, PreviewStorage::rejectsHeader(), ',', '"', '');
            }

            return $summary;
        } finally {
            fclose($diffHandle);
            fclose($rejectsHandle);
        }
    }

    private function validateUpload(HttpRequest $request): ?HttpResponse
    {
        if ($request->uploadError !== null && $request->uploadError !== UPLOAD_ERR_OK) {
            return HttpResponse::json(400, [
                'error' => 'invalid_upload',
                'message' => $this->describeUploadError($request->uploadError),
            ]);
        }

        if ($request->uploadedFilePath === null || !is_file($request->uploadedFilePath)) {
            return HttpResponse::json(400, [
                'error' => 'missing_file',
                'message' => 'Expected multipart form field "file" containing a CSV file.',
            ]);
        }

        return null;
    }

    private function describeUploadError(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Uploaded file exceeds maximum allowed size.',
            UPLOAD_ERR_PARTIAL => 'Uploaded file was only partially received.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            default => "File upload failed with error code {$code}.",
        };
    }
}
