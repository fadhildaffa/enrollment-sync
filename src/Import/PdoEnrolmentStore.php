<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeZone;
use PDO;
use Throwable;

final class PdoEnrolmentStore implements EnrolmentStore
{
    private const int ADVISORY_LOCK_KEY = 748291045;

    private static ?DateTimeZone $utcTz = null;

    public function __construct(
        private readonly PDO $pdo,
    ) {
    }

    public function transactional(bool $writeLock, callable $callback): mixed
    {
        $this->pdo->beginTransaction();

        try {
            if ($writeLock) {
                $this->pdo->exec('SELECT pg_advisory_xact_lock(' . self::ADVISORY_LOCK_KEY . ')');
            }

            $result = $callback();

            if ($writeLock) {
                $this->pdo->commit();
            } else {
                $this->pdo->rollBack();
            }

            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    public function fetchEnrolments(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $placeholders = [];
        $params = [];
        foreach ($keys as $pair) {
            $placeholders[] = '(?::text, ?::text)';
            $params[] = $pair['email'];
            $params[] = $pair['course_code'];
        }

        $sql = 'SELECT e.email, e.course_code, e.role, '
            . 'EXTRACT(EPOCH FROM e.starts_at)::BIGINT AS starts_at, '
            . 'EXTRACT(EPOCH FROM e.ends_at)::BIGINT AS ends_at, '
            . 'e.status, '
            . 'EXTRACT(EPOCH FROM e.source_updated_at)::BIGINT AS source_updated_at '
            . 'FROM enrolments e '
            . 'JOIN (VALUES ' . implode(', ', $placeholders) . ') AS v(email, course_code) '
            . 'ON e.email = v.email AND e.course_code = v.course_code';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $key = $row['email'] . "\0" . $row['course_code'];
            $result[$key] = [
                'role' => (string) $row['role'],
                'starts_at' => (int) $row['starts_at'],
                'ends_at' => (int) $row['ends_at'],
                'status' => (string) $row['status'],
                'source_updated_at' => (int) $row['source_updated_at'],
            ];
        }

        return $result;
    }

    public function fetchUsers(array $emails): array
    {
        $uniqueEmails = array_values(array_unique($emails));
        if ($uniqueEmails === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($uniqueEmails), '?::text'));
        $sql = 'SELECT email, first_name, last_name, '
            . 'EXTRACT(EPOCH FROM source_updated_at)::BIGINT AS source_updated_at '
            . "FROM users WHERE email IN ({$placeholders})";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($uniqueEmails);

        $result = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $result[(string) $row['email']] = [
                'first_name' => (string) $row['first_name'],
                'last_name' => (string) $row['last_name'],
                'source_updated_at' => (int) $row['source_updated_at'],
            ];
        }

        return $result;
    }

    public function upsertBatch(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        $this->upsertUsers($rows);
        $this->upsertEnrolments($rows);
    }

    /**
     * @param list<ValidatedRow> $rows
     */
    private function upsertUsers(array $rows): void
    {
        // Deduplicate by email within the batch so PostgreSQL ON CONFLICT never touches a row twice.
        /** @var array<string, ValidatedRow> $usersByEmail */
        $usersByEmail = [];
        foreach ($rows as $row) {
            $existing = $usersByEmail[$row->email] ?? null;
            if (
                $existing === null
                || $row->sourceUpdatedAt > $existing->sourceUpdatedAt
            ) {
                $usersByEmail[$row->email] = $row;
            }
        }

        $placeholders = [];
        $params = [];
        foreach ($usersByEmail as $userRow) {
            $placeholders[] = '(?::text, ?::text, ?::text, ?::timestamptz)';
            $params[] = $userRow->email;
            $params[] = $userRow->firstName;
            $params[] = $userRow->lastName;
            $params[] = $this->formatUtc($userRow->sourceUpdatedAt);
        }

        $sql = 'INSERT INTO users (email, first_name, last_name, source_updated_at) VALUES '
            . implode(', ', $placeholders)
            . ' ON CONFLICT (email) DO UPDATE SET '
            . 'first_name = EXCLUDED.first_name, '
            . 'last_name = EXCLUDED.last_name, '
            . 'source_updated_at = EXCLUDED.source_updated_at '
            . 'WHERE EXCLUDED.source_updated_at > users.source_updated_at';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    /**
     * @param list<ValidatedRow> $rows
     */
    private function upsertEnrolments(array $rows): void
    {
        $placeholders = [];
        $params = [];
        foreach ($rows as $row) {
            $placeholders[] = '(?::text, ?::text, ?::text, ?::timestamptz, ?::timestamptz, ?::text, ?::timestamptz)';
            $params[] = $row->email;
            $params[] = $row->courseCode;
            $params[] = $row->role;
            $params[] = $this->formatUtc($row->startsAt);
            $params[] = $this->formatUtc($row->endsAt);
            $params[] = $row->status;
            $params[] = $this->formatUtc($row->sourceUpdatedAt);
        }

        $sql = 'INSERT INTO enrolments (email, course_code, role, starts_at, ends_at, status, source_updated_at) VALUES '
            . implode(', ', $placeholders)
            . ' ON CONFLICT (email, course_code) DO UPDATE SET '
            . 'role = EXCLUDED.role, '
            . 'starts_at = EXCLUDED.starts_at, '
            . 'ends_at = EXCLUDED.ends_at, '
            . 'status = EXCLUDED.status, '
            . 'source_updated_at = EXCLUDED.source_updated_at '
            . 'WHERE EXCLUDED.source_updated_at > enrolments.source_updated_at';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
    }

    private function formatUtc(?\DateTimeImmutable $dt): string
    {
        self::$utcTz ??= new DateTimeZone('UTC');

        return $dt?->setTimezone(self::$utcTz)->format('Y-m-d\TH:i:s\Z') ?? '';
    }
}
