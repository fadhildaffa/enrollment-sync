<?php

declare(strict_types=1);

namespace EnrolmentSync;

use PDO;
use RuntimeException;

final class Database
{
    public static function connect(): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            self::env('DB_HOST'),
            self::env('DB_PORT', '5432'),
            self::env('DB_NAME'),
        );

        $pdo = new PDO($dsn, self::env('DB_USER'), self::env('DB_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec("SET TIME ZONE 'UTC'");

        return $pdo;
    }

    private static function env(string $name, ?string $default = null): string
    {
        $value = getenv($name);
        if ($value !== false && $value !== '') {
            return $value;
        }

        return $default ?? throw new RuntimeException("Missing environment variable: {$name}");
    }
}
