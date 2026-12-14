<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use DateTimeImmutable;
use DateTimeZone;

final class AucklandTime
{
    private const string PATTERN = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})(?::(\d{2}))?$/';

    private static ?DateTimeZone $aucklandTz = null;
    private static ?DateTimeZone $utcTz = null;

    /**
     * Parse an institution-local ISO-8601 timestamp (without offset) into UTC.
     * Returns null for invalid dates, offsets, or skipped DST wall-clock times.
     */
    public static function parseToUtc(string $raw): ?DateTimeImmutable
    {
        $trimmed = trim($raw);
        if (preg_match(self::PATTERN, $trimmed, $matches) !== 1) {
            return null;
        }

        $seconds = $matches[3] ?? '00';
        $canonicalLocal = $matches[1] . ' ' . $matches[2] . ':' . $seconds;

        $tz = self::aucklandTz();
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $canonicalLocal, $tz);
        if ($dt === false) {
            return null;
        }

        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        // Catch invalid calendar dates and skipped DST spring-forward times (e.g. 02:30 -> 03:30).
        if ($dt->format('Y-m-d H:i:s') !== $canonicalLocal) {
            return null;
        }

        // On DST fall-back, PHP selects the second occurrence; shift back if the first exists.
        $earlier = $dt->setTimestamp($dt->getTimestamp() - 3600);
        if ($earlier->format('Y-m-d H:i:s') === $canonicalLocal) {
            $dt = $earlier;
        }

        return $dt->setTimezone(self::utcTz());
    }

    public static function formatUtc(DateTimeImmutable $utc): string
    {
        return $utc->setTimezone(self::utcTz())->format('Y-m-d H:i:sP');
    }

    private static function aucklandTz(): DateTimeZone
    {
        return self::$aucklandTz ??= new DateTimeZone('Pacific/Auckland');
    }

    private static function utcTz(): DateTimeZone
    {
        return self::$utcTz ??= new DateTimeZone('UTC');
    }
}
