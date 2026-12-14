<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;

final readonly class ValidatedRow
{
    public function __construct(
        public int $line,
        public bool $valid,
        public string $errorReason,
        public string $email,
        public string $firstName,
        public string $lastName,
        public string $courseCode,
        public string $role,
        public ?DateTimeImmutable $startsAt,
        public ?DateTimeImmutable $endsAt,
        public string $status,
        public ?DateTimeImmutable $sourceUpdatedAt,
        public CsvRow $rawRow,
    ) {
    }

    public static function invalid(CsvRow $rawRow, string $reason): self
    {
        return new self(
            line: $rawRow->line,
            valid: false,
            errorReason: $reason,
            email: '',
            firstName: '',
            lastName: '',
            courseCode: '',
            role: '',
            startsAt: null,
            endsAt: null,
            status: '',
            sourceUpdatedAt: null,
            rawRow: $rawRow,
        );
    }
}
