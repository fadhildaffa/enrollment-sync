<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class RowValidator
{
    private const array VALID_ROLES = ['student', 'teacher', 'assistant'];
    private const array VALID_STATUSES = ['active', 'suspended'];

    public function validate(CsvRow $row): ValidatedRow
    {
        if ($row->malformedColumns) {
            return ValidatedRow::invalid($row, 'missing_field');
        }

        $fields = $row->fields;

        $email = Normalizer::email($fields['email']);
        $firstName = Normalizer::displayName($fields['first_name']);
        $lastName = Normalizer::displayName($fields['last_name']);
        $courseCode = Normalizer::courseCode($fields['course_code']);
        $role = strtolower(trim($fields['role']));
        $status = strtolower(trim($fields['status']));
        $rawStartsAt = trim($fields['starts_at']);
        $rawEndsAt = trim($fields['ends_at']);
        $rawUpdatedAt = trim($fields['source_updated_at']);

        if (
            $email === ''
            || $firstName === ''
            || $lastName === ''
            || $courseCode === ''
            || !in_array($role, self::VALID_ROLES, true)
            || !in_array($status, self::VALID_STATUSES, true)
            || $rawStartsAt === ''
            || $rawEndsAt === ''
            || $rawUpdatedAt === ''
        ) {
            return ValidatedRow::invalid($row, 'missing_field');
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return ValidatedRow::invalid($row, 'invalid_email');
        }

        $startsAt = AucklandTime::parseToUtc($rawStartsAt);
        $endsAt = AucklandTime::parseToUtc($rawEndsAt);
        $sourceUpdatedAt = AucklandTime::parseToUtc($rawUpdatedAt);

        if ($startsAt === null || $endsAt === null || $sourceUpdatedAt === null) {
            return ValidatedRow::invalid($row, 'bad_date');
        }

        if ($endsAt < $startsAt) {
            return ValidatedRow::invalid($row, 'ends_before_start');
        }

        return new ValidatedRow(
            line: $row->line,
            valid: true,
            errorReason: 'ok',
            email: $email,
            firstName: $firstName,
            lastName: $lastName,
            courseCode: $courseCode,
            role: $role,
            startsAt: $startsAt,
            endsAt: $endsAt,
            status: $status,
            sourceUpdatedAt: $sourceUpdatedAt,
            rawRow: $row,
        );
    }
}
