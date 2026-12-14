<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\AucklandTime;
use PHPUnit\Framework\TestCase;

final class AucklandTimeTest extends TestCase
{
    public function testParsesIsoAndSpaceSeparatedTimestampsToUtc(): void
    {
        // March 2026 in Auckland is NZDT (+13:00).
        $withT = AucklandTime::parseToUtc('2026-03-11T09:00:00');
        $withSpace = AucklandTime::parseToUtc('2026-03-11 09:00');

        self::assertNotNull($withT);
        self::assertNotNull($withSpace);
        self::assertSame('2026-03-10T20:00:00Z', $withT->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('2026-03-10T20:00:00Z', $withSpace->format('Y-m-d\TH:i:s\Z'));

        // July 2026 in Auckland is NZST (+12:00).
        $winter = AucklandTime::parseToUtc('2026-07-01T09:00:00');
        self::assertNotNull($winter);
        self::assertSame('2026-06-30T21:00:00Z', $winter->format('Y-m-d\TH:i:s\Z'));
    }

    public function testRejectsOffsetsDateOnlyAndInvalidDates(): void
    {
        self::assertNull(AucklandTime::parseToUtc('2026-03-11T09:00:00Z'));
        self::assertNull(AucklandTime::parseToUtc('2026-03-11T09:00:00+13:00'));
        self::assertNull(AucklandTime::parseToUtc('2026-03-11'));
        self::assertNull(AucklandTime::parseToUtc('2026-02-30T09:00:00'));
        self::assertNull(AucklandTime::parseToUtc('not-a-date'));
    }

    public function testRejectsSkippedDstSpringForwardTime(): void
    {
        // NZ DST starts 2026-09-27: 02:00 jumps to 03:00.
        self::assertNull(AucklandTime::parseToUtc('2026-09-27T02:30:00'));
    }

    public function testUsesFirstOccurrenceOnRepeatedDstFallBackTime(): void
    {
        // NZ DST ends 2026-04-05: 02:30 occurs at +13:00 (13:30 UTC) then +12:00 (14:30 UTC).
        $dt = AucklandTime::parseToUtc('2026-04-05T02:30:00');

        self::assertNotNull($dt);
        self::assertSame('2026-04-04T13:30:00Z', $dt->format('Y-m-d\TH:i:s\Z'));
    }
}
