<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Normalizer as IntlNormalizer;

final class Normalizer
{
    public static function email(string $raw): string
    {
        return mb_strtolower(trim($raw), 'UTF-8');
    }

    public static function courseCode(string $raw): string
    {
        return mb_strtoupper(trim($raw), 'UTF-8');
    }

    public static function displayName(string $raw): string
    {
        $trimmed = preg_replace('/^\s+|\s+$/u', '', $raw) ?? trim($raw);
        if ($trimmed === '') {
            return '';
        }

        $collapsed = preg_replace('/\s+/u', ' ', $trimmed) ?? $trimmed;
        $nfc = IntlNormalizer::normalize($collapsed, IntlNormalizer::FORM_C);
        $value = is_string($nfc) ? $nfc : $collapsed;

        if (preg_match('/\p{L}/u', $value) !== 1) {
            return $value;
        }

        $isAllUpper = mb_strtoupper($value, 'UTF-8') === $value;
        $isAllLower = mb_strtolower($value, 'UTF-8') === $value;

        if ($isAllUpper || $isAllLower) {
            return mb_convert_case($value, MB_CASE_TITLE, 'UTF-8');
        }

        return $value;
    }
}
