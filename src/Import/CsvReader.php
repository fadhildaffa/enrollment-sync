<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use Generator;

final class CsvReader
{
    /** @var list<string> */
    public const array REQUIRED_COLUMNS = [
        'email',
        'first_name',
        'last_name',
        'course_code',
        'role',
        'starts_at',
        'ends_at',
        'status',
        'source_updated_at',
    ];

    private const array CANDIDATE_DELIMITERS = [',', ';', "\t"];
    private const int MAX_MULTILINE_LINES = 50;

    /**
     * Stream CSV data rows one by one with 1-based data row numbering (header excluded).
     *
     * @return Generator<int, CsvRow>
     */
    public function readRows(string $path): Generator
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new ImportException("CSV file is missing or unreadable: {$path}");
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new ImportException("Unable to open CSV file: {$path}");
        }

        try {
            $headerRaw = $this->readHeaderLine($handle);
            if ($headerRaw === null) {
                throw new ImportException('CSV file is empty or missing a header row.');
            }

            [$delimiter, $columnMap, $headerCount] = $this->parseHeader($headerRaw);
            $dataLine = 0;

            while (!feof($handle)) {
                $rawLine = fgets($handle);
                if ($rawLine === false) {
                    break;
                }

                $line = $this->toUtf8($rawLine);
                if (trim($line, "\r\n \t") === '') {
                    $dataLine++;
                    continue;
                }

                $dataLine++;
                $recordLine = $dataLine;
                $buffer = $line;
                $physicalLines = 1;

                while ($this->hasOddQuotes($buffer)) {
                    if (feof($handle) || $physicalLines >= self::MAX_MULTILINE_LINES) {
                        throw new ImportException("Suspected unclosed quote starting at data row {$recordLine}.");
                    }

                    $nextRaw = fgets($handle);
                    if ($nextRaw === false) {
                        throw new ImportException("Suspected unclosed quote starting at data row {$recordLine}.");
                    }

                    $buffer .= $this->toUtf8($nextRaw);
                    $physicalLines++;
                }

                $cells = str_getcsv(rtrim($buffer, "\r\n"), $delimiter, '"', '');
                $malformedColumns = count($cells) > $headerCount;
                yield new CsvRow($recordLine, $this->extractFields($cells, $columnMap), $malformedColumns);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param resource $handle
     */
    private function readHeaderLine($handle): ?string
    {
        $isFirst = true;

        while (!feof($handle)) {
            $raw = fgets($handle);
            if ($raw === false) {
                return null;
            }

            if ($isFirst) {
                $isFirst = false;
                if (str_starts_with($raw, "\xEF\xBB\xBF")) {
                    $raw = substr($raw, 3);
                }
            }

            $utf8 = $this->toUtf8($raw);
            if (trim($utf8, "\r\n \t") !== '') {
                return rtrim($utf8, "\r\n");
            }
        }

        return null;
    }

    /**
     * @return array{0: string, 1: array<string, int>, 2: int}
     */
    private function parseHeader(string $headerLine): array
    {
        if ($this->hasOddQuotes($headerLine)) {
            throw new ImportException('Suspected unclosed quote in CSV header.');
        }

        foreach (self::CANDIDATE_DELIMITERS as $delimiter) {
            $headers = str_getcsv($headerLine, $delimiter, '"', '');
            $map = [];
            $duplicates = [];

            foreach ($headers as $index => $name) {
                $key = strtolower(trim((string) $name));
                if ($key === '') {
                    continue;
                }

                if (isset($map[$key])) {
                    if (in_array($key, self::REQUIRED_COLUMNS, true)) {
                        $duplicates[] = $key;
                    }
                    continue;
                }

                $map[$key] = $index;
            }

            if ($duplicates !== []) {
                throw new ImportException(
                    'Duplicate required column in CSV header: ' . implode(', ', array_unique($duplicates)),
                );
            }

            $missing = array_diff(self::REQUIRED_COLUMNS, array_keys($map));
            if ($missing === []) {
                return [$delimiter, $map, count($headers)];
            }
        }

        throw new ImportException(
            'Invalid CSV header. Required columns: ' . implode(', ', self::REQUIRED_COLUMNS),
        );
    }

    /**
     * @param list<string|null> $cells
     * @param array<string, int> $columnMap
     * @return array{
     *     email: string,
     *     first_name: string,
     *     last_name: string,
     *     course_code: string,
     *     role: string,
     *     starts_at: string,
     *     ends_at: string,
     *     status: string,
     *     source_updated_at: string
     * }
     */
    private function extractFields(array $cells, array $columnMap): array
    {
        return [
            'email' => (string) ($cells[$columnMap['email']] ?? ''),
            'first_name' => (string) ($cells[$columnMap['first_name']] ?? ''),
            'last_name' => (string) ($cells[$columnMap['last_name']] ?? ''),
            'course_code' => (string) ($cells[$columnMap['course_code']] ?? ''),
            'role' => (string) ($cells[$columnMap['role']] ?? ''),
            'starts_at' => (string) ($cells[$columnMap['starts_at']] ?? ''),
            'ends_at' => (string) ($cells[$columnMap['ends_at']] ?? ''),
            'status' => (string) ($cells[$columnMap['status']] ?? ''),
            'source_updated_at' => (string) ($cells[$columnMap['source_updated_at']] ?? ''),
        ];
    }

    private function toUtf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    private function hasOddQuotes(string $value): bool
    {
        return substr_count($value, '"') % 2 === 1;
    }
}
