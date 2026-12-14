<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\CsvRow;
use EnrolmentSync\Import\ImportException;
use PHPUnit\Framework\TestCase;

final class CsvReaderTest extends TestCase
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

    public function testDetectsDelimiterFromHeaderEvenWhenExtraColumnContainsSemicolon(): void
    {
        $csv = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes\n"
            . "user20@example.com,Jane,Garcia,CS101,student,2026-03-20T09:00:00,2026-11-20T17:00:00,suspended,2026-02-20T08:00:00,Transferred from campus B; confirm with registrar.\n";

        $rows = iterator_to_array((new CsvReader())->readRows($this->createTempFile($csv)), false);

        self::assertCount(1, $rows);
        self::assertInstanceOf(CsvRow::class, $rows[0]);
        self::assertSame(1, $rows[0]->line);
        self::assertSame('user20@example.com', $rows[0]->fields['email']);
        self::assertSame('CS101', $rows[0]->fields['course_code']);
    }

    public function testSupportsBomSemicolonTabAndWindows1252AndCountsBlankLines(): void
    {
        $payload = "\xEF\xBB\xBF" . mb_convert_encoding(
            "email;first_name;last_name;course_code;role;starts_at;ends_at;status;source_updated_at\n"
            . "a@example.com;René;O'Brien;CS101;student;2026-03-01T09:00:00;2026-11-01T17:00:00;active;2026-02-01T08:00:00\n"
            . "\n"
            . "b@example.com;Minh;Doe;CS101;teacher;2026-03-01T09:00:00;2026-11-01T17:00:00;active;2026-02-01T08:00:00\n",
            'Windows-1252',
            'UTF-8',
        );

        $rows = iterator_to_array((new CsvReader())->readRows($this->createTempFile($payload)), false);

        self::assertCount(2, $rows);
        self::assertSame(1, $rows[0]->line);
        self::assertSame('René', $rows[0]->fields['first_name']);
        self::assertSame(3, $rows[1]->line);
    }

    public function testSupportsMultilineQuotedFields(): void
    {
        $csv = "email\tfirst_name\tlast_name\tcourse_code\trole\tstarts_at\tends_at\tstatus\tsource_updated_at\n"
            . "a@example.com\t\"Jane\nMarie\"\tDoe\tCS101\tstudent\t2026-03-01T09:00:00\t2026-11-01T17:00:00\tactive\t2026-02-01T08:00:00\n";

        $rows = iterator_to_array((new CsvReader())->readRows($this->createTempFile($csv)), false);

        self::assertCount(1, $rows);
        self::assertSame("Jane\nMarie", $rows[0]->fields['first_name']);
    }

    public function testRejectsUnclosedQuote(): void
    {
        $csv = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "a@example.com,\"Jane,Doe,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00\n";

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('unclosed quote');

        iterator_to_array((new CsvReader())->readRows($this->createTempFile($csv)), false);
    }

    public function testRejectsMissingFile(): void
    {
        $this->expectException(ImportException::class);

        iterator_to_array((new CsvReader())->readRows('/tmp/nonexistent_enrolment_sync_file.csv'), false);
    }

    public function testFlagsRowExceedingHeaderColumnCountAsMalformed(): void
    {
        $csv = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "a@example.com,Jane,Doe,extra_unquoted,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00\n"
            . "b@example.com,Minh,Doe,CS101,student,2026-03-01T09:00:00,2026-11-01T17:00:00,active,2026-02-01T08:00:00\n";

        $rows = iterator_to_array((new CsvReader())->readRows($this->createTempFile($csv)), false);

        self::assertCount(2, $rows);
        self::assertTrue($rows[0]->malformedColumns);
        self::assertFalse($rows[1]->malformedColumns);
    }

    public function testRejectsDuplicateRequiredHeaderColumns(): void
    {
        $csv = "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,email\n";

        $this->expectException(ImportException::class);
        $this->expectExceptionMessage('Duplicate required column');

        iterator_to_array((new CsvReader())->readRows($this->createTempFile($csv)), false);
    }

    private function createTempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv_test_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }
}
