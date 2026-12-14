<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Cli\SyncApplication;
use EnrolmentSync\Import\EnrolmentStore;
use EnrolmentSync\Tests\Support\InMemoryEnrolmentStore;
use PDO;
use PHPUnit\Framework\TestCase;

final class SyncApplicationTest extends TestCase
{
    public function testDryRunJsonFormatMatchesExactBriefContract(): void
    {
        $store = new InMemoryEnrolmentStore();
        [$exit, $stdout, $stderr] = $this->runCli([
            'bin/sync',
            'import',
            '--file',
            __DIR__ . '/../../sample/enrolments_sample.csv',
            '--dry-run',
            '--format=json',
        ], $store);

        self::assertSame(SyncApplication::EXIT_OK, $exit, $stderr);
        self::assertSame('', $stderr);

        $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['rows'], array_keys($decoded));
        self::assertCount(36, $decoded['rows']);
        self::assertSame(['line' => 1, 'action' => 'create', 'reason' => 'ok'], $decoded['rows'][0]);
        self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $decoded['rows'][4]);
        self::assertSame(['line' => 10, 'action' => 'skip', 'reason' => 'missing_field'], $decoded['rows'][9]);
        self::assertSame(['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $decoded['rows'][14]);
        self::assertSame(['line' => 16, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $decoded['rows'][15]);
        self::assertCount(0, $store->enrolments);
    }

    public function testApplyTextFormatWritesStoreAndPrintsSummary(): void
    {
        $store = new InMemoryEnrolmentStore();
        [$exit, $stdout, $stderr] = $this->runCli([
            'bin/sync',
            'import',
            '--file=' . __DIR__ . '/../../sample/enrolments_sample.csv',
        ], $store);

        self::assertSame(SyncApplication::EXIT_OK, $exit, $stderr);
        self::assertStringContainsString('Import applied', $stdout);
        self::assertStringContainsString('Create: 32 | Update: 0 | Unchanged: 0 | Skip: 2 | Conflict: 2', $stdout);
        self::assertStringContainsString('row 5: skip (invalid_email)', $stdout);
        self::assertCount(32, $store->enrolments);
    }

    public function testInvalidArgumentsReturnUsageExitCode(): void
    {
        $store = new InMemoryEnrolmentStore();

        [$exitMissingFile, , $stderr1] = $this->runCli(['bin/sync', 'import', '--dry-run'], $store);
        self::assertSame(SyncApplication::EXIT_USAGE, $exitMissingFile);
        self::assertStringContainsString('Usage:', $stderr1);

        [$exitBadFormat, , $stderr2] = $this->runCli(['bin/sync', 'import', '--file', 'a.csv', '--format=xml'], $store);
        self::assertSame(SyncApplication::EXIT_USAGE, $exitBadFormat);
        self::assertStringContainsString('Usage:', $stderr2);

        [$exitUnknownCmd, , $stderr3] = $this->runCli(['bin/sync', 'unknown'], $store);
        self::assertSame(SyncApplication::EXIT_USAGE, $exitUnknownCmd);
        self::assertStringContainsString('Usage:', $stderr3);
    }

    public function testMissingCsvFileReturnsErrorExitCodeWithoutPrintingPartialJson(): void
    {
        $store = new InMemoryEnrolmentStore();
        [$exit, $stdout, $stderr] = $this->runCli([
            'bin/sync',
            'import',
            '--file',
            '/tmp/definitely_missing_enrolments_file.csv',
            '--dry-run',
            '--format=json',
        ], $store);

        self::assertSame(SyncApplication::EXIT_ERROR, $exit);
        self::assertSame('', $stdout);
        self::assertStringContainsString('Import error:', $stderr);
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string, 2: string}
     */
    private function runCli(array $argv, InMemoryEnrolmentStore $store): array
    {
        $stdout = fopen('php://temp', 'w+b');
        $stderr = fopen('php://temp', 'w+b');
        self::assertIsResource($stdout);
        self::assertIsResource($stderr);

        $dummyPdo = $this->createStub(PDO::class);

        $app = new SyncApplication(
            static fn (): PDO => $dummyPdo,
            static fn (PDO $pdo): EnrolmentStore => $store,
            $stdout,
            $stderr,
        );

        $exit = $app->run($argv);

        rewind($stdout);
        rewind($stderr);
        $out = (string) stream_get_contents($stdout);
        $err = (string) stream_get_contents($stderr);
        fclose($stdout);
        fclose($stderr);

        return [$exit, $out, $err];
    }
}
