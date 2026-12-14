<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/**
 * Abstraction over persistence so the import core runs identically in CLI, API, and tests.
 */
interface EnrolmentStore
{
    /**
     * Execute $callback inside a transaction; acquire an exclusive lock when $writeLock is true.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function transactional(bool $writeLock, callable $callback): mixed;

    /**
     * @param list<array{email: string, course_code: string}> $keys
     * @return array<string, array{
     *     role: string,
     *     starts_at: int,
     *     ends_at: int,
     *     status: string,
     *     source_updated_at: int
     * }> Keyed by "{$email}\0{$courseCode}"
     */
    public function fetchEnrolments(array $keys): array;

    /**
     * @param list<string> $emails
     * @return array<string, array{
     *     first_name: string,
     *     last_name: string,
     *     source_updated_at: int
     * }> Keyed by email
     */
    public function fetchUsers(array $emails): array;

    /**
     * @param list<ValidatedRow> $rows
     */
    public function upsertBatch(array $rows): void;
}
