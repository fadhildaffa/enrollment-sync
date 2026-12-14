<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Import\EnrolmentStore;
use EnrolmentSync\Import\ValidatedRow;

final class InMemoryEnrolmentStore implements EnrolmentStore
{
    /** @var array<string, array{role: string, starts_at: int, ends_at: int, status: string, source_updated_at: int}> */
    public array $enrolments = [];

    /** @var array<string, array{first_name: string, last_name: string, source_updated_at: int}> */
    public array $users = [];

    public bool $usedWriteLock = false;

    public function transactional(bool $writeLock, callable $callback): mixed
    {
        $this->usedWriteLock = $writeLock;

        return $callback();
    }

    public function fetchEnrolments(array $keys): array
    {
        $found = [];
        foreach ($keys as $pair) {
            $key = $pair['email'] . "\0" . $pair['course_code'];
            if (isset($this->enrolments[$key])) {
                $found[$key] = $this->enrolments[$key];
            }
        }

        return $found;
    }

    public function fetchUsers(array $emails): array
    {
        $found = [];
        foreach ($emails as $email) {
            if (isset($this->users[$email])) {
                $found[$email] = $this->users[$email];
            }
        }

        return $found;
    }

    public function upsertBatch(array $rows): void
    {
        foreach ($rows as $row) {
            $this->upsertUser($row);
            $this->upsertEnrolment($row);
        }
    }

    private function upsertUser(ValidatedRow $row): void
    {
        $ts = $row->sourceUpdatedAt?->getTimestamp() ?? 0;
        $existing = $this->users[$row->email] ?? null;

        if ($existing === null || $ts > $existing['source_updated_at']) {
            $this->users[$row->email] = [
                'first_name' => $row->firstName,
                'last_name' => $row->lastName,
                'source_updated_at' => $ts,
            ];
        }
    }

    private function upsertEnrolment(ValidatedRow $row): void
    {
        $key = $row->email . "\0" . $row->courseCode;
        $ts = $row->sourceUpdatedAt?->getTimestamp() ?? 0;
        $existing = $this->enrolments[$key] ?? null;

        if ($existing === null || $ts > $existing['source_updated_at']) {
            $this->enrolments[$key] = [
                'role' => $row->role,
                'starts_at' => $row->startsAt?->getTimestamp() ?? 0,
                'ends_at' => $row->endsAt?->getTimestamp() ?? 0,
                'status' => $row->status,
                'source_updated_at' => $ts,
            ];
        }
    }
}
