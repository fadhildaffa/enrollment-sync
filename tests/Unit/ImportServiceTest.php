<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\DiffRow;
use EnrolmentSync\Import\ImportAction;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Tests\Support\InMemoryEnrolmentStore;
use PHPUnit\Framework\TestCase;

final class ImportServiceTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        $this->tempFiles = [];
    }

    public function testDryRunSampleCsvMatchesExpectedActionsAndDoesNotMutateStore(): void
    {
        $store = new InMemoryEnrolmentStore();
        $service = new ImportService($store);

        $rows = [];
        $summary = $service->run(
            __DIR__ . '/../../sample/enrolments_sample.csv',
            true,
            static function (DiffRow $row) use (&$rows): void {
                $rows[$row->line] = $row->toDryRunArray();
            },
        );

        self::assertFalse($store->usedWriteLock);
        self::assertCount(0, $store->enrolments);
        self::assertSame(36, $summary->totalRows);
        self::assertSame(32, $summary->create);
        self::assertSame(2, $summary->skip);
        self::assertSame(2, $summary->conflict);

        self::assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $rows[5]);
        self::assertSame(['line' => 10, 'action' => 'skip', 'reason' => 'missing_field'], $rows[10]);
        self::assertSame(['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $rows[15]);
        self::assertSame(['line' => 16, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $rows[16]);
        self::assertSame(['line' => 20, 'action' => 'create', 'reason' => 'ok'], $rows[20]);
    }

    public function testHandlesInFileDuplicatesStaleRowsAndInvalidExclusion(): void
    {
        $csv = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "a@example.com,Alice,One,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n"
            . "a@example.com,Alice,Two,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-09T08:00:00\n"
            . "a@example.com,Alice,Three,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-12T08:00:00\n"
            // Invalid row with a different role must NOT trigger role_conflict_in_file on row 5.
            . "b@example.com,Bob,Bad,CS101,teacher,bad-date,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n"
            . "b@example.com,Bob,Good,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n"
            // Three rows sharing (c@example.com, CS101) with two roles: all three are conflict.
            . "c@example.com,Cara,One,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n"
            . "c@example.com,Cara,Two,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n"
            . "c@example.com,Cara,Three,CS101,teacher,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n";

        $rows = [];
        (new ImportService(new InMemoryEnrolmentStore()))->run(
            $this->createTempFile($csv),
            true,
            static function (DiffRow $row) use (&$rows): void {
                $rows[$row->line] = $row->toDryRunArray();
            },
        );

        self::assertSame('create', $rows[1]['action']);
        self::assertSame(['line' => 2, 'action' => 'skip', 'reason' => 'stale_source'], $rows[2]);
        self::assertSame(['line' => 3, 'action' => 'skip', 'reason' => 'duplicate_in_file'], $rows[3]);
        self::assertSame(['line' => 4, 'action' => 'skip', 'reason' => 'bad_date'], $rows[4]);
        self::assertSame(['line' => 5, 'action' => 'create', 'reason' => 'ok'], $rows[5]);
        self::assertSame(['line' => 6, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $rows[6]);
        self::assertSame(['line' => 7, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $rows[7]);
        self::assertSame(['line' => 8, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $rows[8]);
    }

    public function testIsIdempotentAndProtectsAgainstStaleUpdates(): void
    {
        $store = new InMemoryEnrolmentStore();
        $service = new ImportService($store);

        $initialCsv = $this->createTempFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "u1@example.com,Jane,Doe,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n",
        );

        $first = $service->run($initialCsv, false);
        self::assertTrue($store->usedWriteLock);
        self::assertSame(1, $first->create);

        // Second import of exact same file changes nothing.
        $second = $service->run($initialCsv, false);
        self::assertSame(1, $second->unchanged);
        self::assertSame(0, $second->update);

        // Older source_updated_at is skipped as stale_source.
        $olderCsv = $this->createTempFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "u1@example.com,Jane,OldName,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-09T08:00:00\n",
        );
        $stale = $service->run($olderCsv, false);
        self::assertSame(1, $stale->skip);
        self::assertSame(1, $stale->reasonCounts['stale_source']);
        self::assertSame('active', $store->enrolments["u1@example.com\0CS101"]['status']);
        self::assertSame('Doe', $store->users['u1@example.com']['last_name']);

        // Newer source_updated_at updates role/status/name.
        $newerCsv = $this->createTempFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "u1@example.com,Jane,Smith,CS101,teacher,2026-03-01T09:00:00,2026-11-01T17:00:00,suspended,2026-02-11T08:00:00\n",
        );
        $updated = $service->run($newerCsv, false);
        self::assertSame(1, $updated->update);
        self::assertSame('teacher', $store->enrolments["u1@example.com\0CS101"]['role']);
        self::assertSame('Smith', $store->users['u1@example.com']['last_name']);
    }

    public function testSkippedAndConflictedRowsDoNotUpdateUsersTable(): void
    {
        $store = new InMemoryEnrolmentStore();
        $service = new ImportService($store);

        $csv = $this->createTempFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "u1@example.com,Valid,User,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n"
            . "u1@example.com,Conflict,Name,MATH200,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-20T08:00:00\n"
            . "u1@example.com,Conflict,Name,MATH200,teacher,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-20T08:00:00\n",
        );

        $summary = $service->run($csv, false);

        self::assertSame(1, $summary->create);
        self::assertSame(2, $summary->conflict);
        self::assertSame('Valid', $store->users['u1@example.com']['first_name']);
    }

    public function testMultiCourseUserWithDifferentTimestampsIsUnchangedOnReimport(): void
    {
        $store = new InMemoryEnrolmentStore();
        $service = new ImportService($store);

        $csv = $this->createTempFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "u1@example.com,Alicia,New,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-12T08:00:00\n"
            . "u1@example.com,Alice,Old,MATH200,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-10T08:00:00\n",
        );

        $first = $service->run($csv, false);
        self::assertSame(2, $first->create);
        self::assertSame('Alicia', $store->users['u1@example.com']['first_name']);

        $second = $service->run($csv, false);
        self::assertSame(2, $second->unchanged);
        self::assertSame(0, $second->skip);
    }

    private function createTempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'import_test_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }
}
