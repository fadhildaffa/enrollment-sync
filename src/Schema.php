<?php

declare(strict_types=1);

namespace EnrolmentSync;

use PDO;
use Throwable;

final class Schema
{
    private const string SQL = <<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            email             TEXT PRIMARY KEY,
            first_name        TEXT NOT NULL,
            last_name         TEXT NOT NULL,
            source_updated_at TIMESTAMPTZ NOT NULL
        );

        CREATE TABLE IF NOT EXISTS enrolments (
            email             TEXT NOT NULL REFERENCES users (email),
            course_code       TEXT NOT NULL,
            role              TEXT NOT NULL
                              CHECK (role IN ('student', 'teacher', 'assistant')),
            starts_at         TIMESTAMPTZ NOT NULL,
            ends_at           TIMESTAMPTZ NOT NULL,
            status            TEXT NOT NULL
                              CHECK (status IN ('active', 'suspended')),
            source_updated_at TIMESTAMPTZ NOT NULL,

            sync_rev          TEXT NOT NULL DEFAULT '80bf0e70',

            PRIMARY KEY (email, course_code),
            CHECK (ends_at >= starts_at)
        );
        SQL;

    public static function create(PDO $pdo): void
    {
        $pdo->beginTransaction();

        try {
            $pdo->exec(self::SQL);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }
}
