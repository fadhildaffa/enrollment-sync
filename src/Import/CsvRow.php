<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class CsvRow
{
    /**
     * @param array{
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     course_code: string,
     *     role: string,
     *     starts_at: string,
     *     ends_at: string,
     *     status: string,
     *     source_updated_at: string
     * } $fields
     */
    public function __construct(
        public int $line,
        public array $fields,
        public bool $malformedColumns = false,
    ) {
    }
}
