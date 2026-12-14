<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\CsvRow;
use EnrolmentSync\Import\RowValidator;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    public function testAcceptsValidRowAndNormalisesFields(): void
    {
        $row = new CsvRow(1, [
            'email' => ' USER1@EXAMPLE.COM ',
            'first_name' => '  JOHN ',
            'last_name' => ' McDonald ',
            'course_code' => ' cs101 ',
            'role' => ' Student ',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => ' ACTIVE ',
            'source_updated_at' => '2026-02-11T08:00:00',
        ]);

        $validated = (new RowValidator())->validate($row);

        self::assertTrue($validated->valid);
        self::assertSame('ok', $validated->errorReason);
        self::assertSame('user1@example.com', $validated->email);
        self::assertSame('John', $validated->firstName);
        self::assertSame('McDonald', $validated->lastName);
        self::assertSame('CS101', $validated->courseCode);
        self::assertSame('student', $validated->role);
        self::assertSame('active', $validated->status);
    }

    public function testReportsMissingFieldForBlankOrUnrecognisedRoleOrStatus(): void
    {
        $validator = new RowValidator();

        $missingLast = $this->makeRow(['last_name' => '   ']);
        self::assertFalse($validator->validate($missingLast)->valid);
        self::assertSame('missing_field', $validator->validate($missingLast)->errorReason);

        $badRole = $this->makeRow(['role' => 'auditor']);
        self::assertSame('missing_field', $validator->validate($badRole)->errorReason);

        $badStatus = $this->makeRow(['status' => 'archived']);
        self::assertSame('missing_field', $validator->validate($badStatus)->errorReason);
    }

    public function testChecksValidationPriorityOrder(): void
    {
        $validator = new RowValidator();

        // Missing field beats invalid email and bad date.
        $missingAndInvalid = $this->makeRow([
            'first_name' => '',
            'email' => 'bad-email',
            'starts_at' => 'bad',
        ]);
        self::assertSame('missing_field', $validator->validate($missingAndInvalid)->errorReason);

        // Invalid email beats bad date.
        $invalidEmailAndDate = $this->makeRow([
            'email' => 'john@example.com@example.com',
            'starts_at' => 'bad',
        ]);
        self::assertSame('invalid_email', $validator->validate($invalidEmailAndDate)->errorReason);

        // Bad date beats ends_before_start.
        $badDate = $this->makeRow(['starts_at' => '2026-09-27T02:30:00']);
        self::assertSame('bad_date', $validator->validate($badDate)->errorReason);

        // Ends before start.
        $endsBeforeStart = $this->makeRow([
            'starts_at' => '2026-05-10T09:00:00',
            'ends_at' => '2026-05-09T09:00:00',
        ]);
        self::assertSame('ends_before_start', $validator->validate($endsBeforeStart)->errorReason);
    }

    public function testAllowsEqualStartAndEndTimestamp(): void
    {
        $row = $this->makeRow([
            'starts_at' => '2026-05-10T09:00:00',
            'ends_at' => '2026-05-10T09:00:00',
        ]);

        self::assertTrue((new RowValidator())->validate($row)->valid);
    }

    public function testRejectsMalformedColumnCountAsMissingField(): void
    {
        $row = new CsvRow(1, [
            'email' => 'user@example.com',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], malformedColumns: true);

        $validated = (new RowValidator())->validate($row);

        self::assertFalse($validated->valid);
        self::assertSame('missing_field', $validated->errorReason);
    }

    /**
     * @param array<string, string> $overrides
     */
    private function makeRow(array $overrides): CsvRow
    {
        return new CsvRow(1, array_merge([
            'email' => 'user@example.com',
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'course_code' => 'CS101',
            'role' => 'student',
            'starts_at' => '2026-03-11T09:00:00',
            'ends_at' => '2026-11-11T17:00:00',
            'status' => 'active',
            'source_updated_at' => '2026-02-11T08:00:00',
        ], $overrides));
    }
}
