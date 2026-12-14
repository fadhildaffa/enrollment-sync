<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportService
{
    private const int CHUNK_SIZE = 1000;
    private const int ROLE_STUDENT = 1;
    private const int ROLE_TEACHER = 2;
    private const int ROLE_ASSISTANT = 4;
    private const int ROLE_CONFLICT = 8;

    public function __construct(
        private readonly EnrolmentStore $store,
        private readonly CsvReader $reader = new CsvReader(),
        private readonly RowValidator $validator = new RowValidator(),
    ) {
    }

    /**
     * Run a two-pass streaming preview or import over $csvPath.
     *
     * @param callable(DiffRow): void|null $onRow Called in exact data-line order as chunks complete.
     */
    public function run(string $csvPath, bool $dryRun, ?callable $onRow = null): ImportSummary
    {
        $inFileIndex = $this->buildInFileIndex($csvPath);
        $summary = new ImportSummary($dryRun);

        return $this->store->transactional(!$dryRun, function () use ($csvPath, $dryRun, $onRow, $inFileIndex, $summary): ImportSummary {
            $chunk = [];

            foreach ($this->reader->readRows($csvPath) as $rawRow) {
                $chunk[] = $this->validator->validate($rawRow);

                if (count($chunk) >= self::CHUNK_SIZE) {
                    $this->processChunk($chunk, $inFileIndex, $dryRun, $summary, $onRow);
                    $chunk = [];
                }
            }

            if ($chunk !== []) {
                $this->processChunk($chunk, $inFileIndex, $dryRun, $summary, $onRow);
            }

            return $summary;
        });
    }

    /**
     * Pass 1: track first occurrence and role conflicts per (email, course_code) in packed ints.
     *
     * @return array<string, int>
     */
    private function buildInFileIndex(string $csvPath): array
    {
        /** @var array<string, int> $index */
        $index = [];

        foreach ($this->reader->readRows($csvPath) as $rawRow) {
            $validated = $this->validator->validate($rawRow);
            if (!$validated->valid) {
                continue;
            }

            $key = $validated->email . "\0" . $validated->courseCode;
            $roleBit = self::roleToBit($validated->role);

            if (!isset($index[$key])) {
                $ts = $validated->sourceUpdatedAt?->getTimestamp() ?? 0;
                $index[$key] = self::packEntry($ts, $validated->line, $roleBit);
                continue;
            }

            $packed = $index[$key];
            $mask = $packed & 0xF;

            if (($mask & self::ROLE_CONFLICT) !== 0) {
                continue;
            }

            if (($mask & $roleBit) === 0) {
                $index[$key] = $packed | self::ROLE_CONFLICT | $roleBit;
            }
        }

        return $index;
    }

    /**
     * @param list<ValidatedRow> $chunk
     * @param array<string, int> $inFileIndex
     * @param callable(DiffRow): void|null $onRow
     */
    private function processChunk(
        array $chunk,
        array $inFileIndex,
        bool $dryRun,
        ImportSummary $summary,
        ?callable $onRow,
    ): void {
        $candidatePairs = [];
        $candidateEmails = [];

        foreach ($chunk as $row) {
            if (!$row->valid) {
                continue;
            }

            $key = $row->email . "\0" . $row->courseCode;
            $entry = self::unpackEntry($inFileIndex[$key]);

            if (($entry['roleMask'] & self::ROLE_CONFLICT) !== 0 || $row->line !== $entry['line']) {
                continue;
            }

            $candidatePairs[] = ['email' => $row->email, 'course_code' => $row->courseCode];
            $candidateEmails[] = $row->email;
        }

        $existingEnrolments = $this->store->fetchEnrolments($candidatePairs);
        $existingUsers = $this->store->fetchUsers($candidateEmails);
        $toUpsert = [];

        foreach ($chunk as $row) {
            $diff = $this->classifyRow($row, $inFileIndex, $existingEnrolments, $existingUsers);
            $summary->record($diff);

            if ($onRow !== null) {
                $onRow($diff);
            }

            if (!$dryRun && ($diff->action === ImportAction::Create || $diff->action === ImportAction::Update)) {
                $toUpsert[] = $row;
            }
        }

        if (!$dryRun && $toUpsert !== []) {
            $this->store->upsertBatch($toUpsert);
        }
    }

    /**
     * @param array<string, int> $inFileIndex
     * @param array<string, array{role: string, starts_at: int, ends_at: int, status: string, source_updated_at: int}> $existingEnrolments
     * @param array<string, array{first_name: string, last_name: string, source_updated_at: int}> $existingUsers
     */
    private function classifyRow(
        ValidatedRow $row,
        array $inFileIndex,
        array $existingEnrolments,
        array $existingUsers,
    ): DiffRow {
        if (!$row->valid) {
            return new DiffRow($row->line, ImportAction::Skip, $row->errorReason, $row->rawRow);
        }

        $key = $row->email . "\0" . $row->courseCode;
        $entry = self::unpackEntry($inFileIndex[$key]);

        if (($entry['roleMask'] & self::ROLE_CONFLICT) !== 0) {
            return new DiffRow($row->line, ImportAction::Conflict, 'role_conflict_in_file', $row->rawRow, $row);
        }

        $rowUpdatedTs = $row->sourceUpdatedAt?->getTimestamp() ?? 0;

        if ($row->line > $entry['line']) {
            $reason = $rowUpdatedTs < $entry['ts'] ? 'stale_source' : 'duplicate_in_file';

            return new DiffRow($row->line, ImportAction::Skip, $reason, $row->rawRow, $row);
        }

        $dbEnrolment = $existingEnrolments[$key] ?? null;
        if ($dbEnrolment === null) {
            return new DiffRow($row->line, ImportAction::Create, 'ok', $row->rawRow, $row);
        }

        if ($rowUpdatedTs < $dbEnrolment['source_updated_at']) {
            return new DiffRow($row->line, ImportAction::Skip, 'stale_source', $row->rawRow, $row);
        }

        $enrolmentMatches = $dbEnrolment['role'] === $row->role
            && $dbEnrolment['starts_at'] === ($row->startsAt?->getTimestamp() ?? 0)
            && $dbEnrolment['ends_at'] === ($row->endsAt?->getTimestamp() ?? 0)
            && $dbEnrolment['status'] === $row->status;

        $dbUser = $existingUsers[$row->email] ?? null;
        $userMatches = $dbUser !== null
            && $dbUser['first_name'] === $row->firstName
            && $dbUser['last_name'] === $row->lastName;

        if ($rowUpdatedTs === $dbEnrolment['source_updated_at']) {
            $userAlreadyNewer = $dbUser !== null && $dbUser['source_updated_at'] > $rowUpdatedTs;
            if ($enrolmentMatches && ($userMatches || $userAlreadyNewer)) {
                return new DiffRow($row->line, ImportAction::Unchanged, 'ok', $row->rawRow, $row);
            }

            return new DiffRow($row->line, ImportAction::Skip, 'stale_source', $row->rawRow, $row);
        }

        // $rowUpdatedTs > $dbEnrolment['source_updated_at']
        $userNeedsUpdate = $dbUser === null
            || (!$userMatches && $rowUpdatedTs > $dbUser['source_updated_at']);

        if ($enrolmentMatches && !$userNeedsUpdate) {
            return new DiffRow($row->line, ImportAction::Unchanged, 'ok', $row->rawRow, $row);
        }

        return new DiffRow($row->line, ImportAction::Update, 'ok', $row->rawRow, $row);
    }

    private static function roleToBit(string $role): int
    {
        return match ($role) {
            'student' => self::ROLE_STUDENT,
            'teacher' => self::ROLE_TEACHER,
            'assistant' => self::ROLE_ASSISTANT,
            default => 0,
        };
    }

    private static function packEntry(int $ts, int $line, int $roleMask): int
    {
        return ($ts << 28) | (($line & 0xFFFFFF) << 4) | ($roleMask & 0xF);
    }

    /**
     * @return array{ts: int, line: int, roleMask: int}
     */
    private static function unpackEntry(int $packed): array
    {
        return [
            'ts' => $packed >> 28,
            'line' => ($packed >> 4) & 0xFFFFFF,
            'roleMask' => $packed & 0xF,
        ];
    }
}
