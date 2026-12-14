<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\Normalizer;
use Normalizer as IntlNormalizer;
use PHPUnit\Framework\TestCase;

final class NormalizerTest extends TestCase
{
    public function testEmailIsTrimmedAndLowercased(): void
    {
        self::assertSame('user15@example.com', Normalizer::email('  USER15@EXAMPLE.COM  '));
    }

    public function testCourseCodeIsTrimmedAndUppercased(): void
    {
        self::assertSame('CS101', Normalizer::courseCode('  cs101 '));
    }

    public function testDisplayNameRecasesAllCapsAndAllLowercaseOnly(): void
    {
        self::assertSame('John', Normalizer::displayName('JOHN'));
        self::assertSame('Mcdonald', Normalizer::displayName('mcdonald'));
        self::assertSame('Jean-Luc', Normalizer::displayName('JEAN-LUC'));
        self::assertSame('McDonald', Normalizer::displayName('McDonald'));
        self::assertSame("O'Brien", Normalizer::displayName("O'Brien"));
    }

    public function testDisplayNameTrimsCollapsesSpacesAndNormalisesToNfc(): void
    {
        $nfd = IntlNormalizer::normalize('José', IntlNormalizer::FORM_D);
        self::assertIsString($nfd);

        $result = Normalizer::displayName("  {$nfd}   da   Silva  ");

        self::assertSame(IntlNormalizer::normalize('José da Silva', IntlNormalizer::FORM_C), $result);
    }

    public function testEmptyDisplayNameReturnsEmptyString(): void
    {
        self::assertSame('', Normalizer::displayName(" \t\n "));
    }
}
