<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Http\ApiApplication;
use EnrolmentSync\Http\HttpRequest;
use EnrolmentSync\Http\PreviewStorage;
use EnrolmentSync\Import\EnrolmentStore;
use EnrolmentSync\Tests\Support\InMemoryEnrolmentStore;
use PDO;
use PHPUnit\Framework\TestCase;

final class ApiApplicationTest extends TestCase
{
    private string $storageDir;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->storageDir = sys_get_temp_dir() . '/enrolment_api_test_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        if (is_dir($this->storageDir)) {
            $files = glob($this->storageDir . '/*');
            if ($files !== false) {
                foreach ($files as $file) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                }
            }
            rmdir($this->storageDir);
        }
    }

    public function testHealthAndNotFoundEndpoints(): void
    {
        $app = $this->createApp(new InMemoryEnrolmentStore());

        $health = $app->handle(new HttpRequest('GET', '/health'));
        self::assertSame(200, $health->status);
        self::assertSame(['status' => 'ok'], json_decode($health->body, true));

        $notFound = $app->handle(new HttpRequest('GET', '/unknown'));
        self::assertSame(404, $notFound->status);
    }

    public function testPreviewFilterApplyAndRejectsDownloadFlow(): void
    {
        $store = new InMemoryEnrolmentStore();
        $app = $this->createApp($store);
        $samplePath = __DIR__ . '/../../sample/enrolments_sample.csv';

        $preview = $app->handle(new HttpRequest(
            method: 'POST',
            path: '/api/imports/preview',
            uploadedFilePath: $samplePath,
            uploadedFileName: 'enrolments_sample.csv',
            uploadError: UPLOAD_ERR_OK,
        ));

        self::assertSame(200, $preview->status);
        $previewData = json_decode($preview->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $previewData['token']);
        self::assertTrue($previewData['summary']['dryRun']);
        self::assertSame(32, $previewData['summary']['counts']['create']);
        self::assertSame(2, $previewData['summary']['counts']['skip']);
        self::assertSame(2, $previewData['summary']['counts']['conflict']);
        self::assertCount(0, $store->enrolments);

        $token = $previewData['token'];

        // Filter conflicts only.
        $filtered = $app->handle(new HttpRequest(
            method: 'GET',
            path: "/api/imports/{$token}/rows",
            query: ['action' => 'conflict', 'search' => 'user15'],
        ));
        self::assertSame(200, $filtered->status);
        $filteredData = json_decode($filtered->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $filteredData['total']);
        self::assertSame('role_conflict_in_file', $filteredData['rows'][0]['reason']);

        // Download rejects.csv.
        $rejects = $app->handle(new HttpRequest(
            method: 'GET',
            path: "/api/imports/{$token}/rejects.csv",
        ));
        self::assertSame(200, $rejects->status);
        self::assertNotNull($rejects->filePath);
        $csvContent = (string) file_get_contents($rejects->filePath);
        self::assertStringContainsString('invalid_email', $csvContent);
        self::assertStringContainsString('role_conflict_in_file', $csvContent);
        self::assertStringNotContainsString('user1@example.com', $csvContent);

        // Apply import using preview token.
        $apply = $app->handle(new HttpRequest(
            method: 'POST',
            path: "/api/imports/{$token}/apply",
        ));
        self::assertSame(200, $apply->status);
        $applyData = json_decode($apply->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($applyData['summary']['dryRun']);
        self::assertSame(32, $applyData['summary']['counts']['create']);
        self::assertCount(32, $store->enrolments);

        // Applying again is idempotent (all valid rows unchanged).
        $applyAgain = $app->handle(new HttpRequest(
            method: 'POST',
            path: "/api/imports/{$token}/apply",
        ));
        $againData = json_decode($applyAgain->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(32, $againData['summary']['counts']['unchanged']);
        self::assertSame(0, $againData['summary']['counts']['create']);
    }

    public function testRejectsMissingUploadAndMalformedCsvGracefully(): void
    {
        $app = $this->createApp(new InMemoryEnrolmentStore());

        $missing = $app->handle(new HttpRequest('POST', '/api/imports/preview'));
        self::assertSame(400, $missing->status);

        $badCsv = tempnam(sys_get_temp_dir(), 'bad_api_csv_');
        self::assertNotFalse($badCsv);
        file_put_contents($badCsv, "bad,header\n1,2\n");
        $this->tempFiles[] = $badCsv;

        $unprocessable = $app->handle(new HttpRequest(
            method: 'POST',
            path: '/api/imports/preview',
            uploadedFilePath: $badCsv,
            uploadedFileName: 'bad.csv',
            uploadError: UPLOAD_ERR_OK,
        ));
        self::assertSame(422, $unprocessable->status);
    }

    private function createApp(InMemoryEnrolmentStore $store): ApiApplication
    {
        $dummyPdo = $this->createStub(PDO::class);

        return new ApiApplication(
            static fn (): PDO => $dummyPdo,
            static fn (PDO $pdo): EnrolmentStore => $store,
            new PreviewStorage($this->storageDir),
        );
    }
}
