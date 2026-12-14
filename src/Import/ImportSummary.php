<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportSummary
{
    public int $totalRows = 0;
    public int $create = 0;
    public int $update = 0;
    public int $unchanged = 0;
    public int $skip = 0;
    public int $conflict = 0;

    /** @var array<string, int> */
    public array $reasonCounts = [];

    public function __construct(
        public readonly bool $dryRun,
    ) {
    }

    public function record(DiffRow $row): void
    {
        $this->totalRows++;

        match ($row->action) {
            ImportAction::Create => $this->create++,
            ImportAction::Update => $this->update++,
            ImportAction::Unchanged => $this->unchanged++,
            ImportAction::Skip => $this->skip++,
            ImportAction::Conflict => $this->conflict++,
        };

        $this->reasonCounts[$row->reason] = ($this->reasonCounts[$row->reason] ?? 0) + 1;
    }

    /**
     * @return array{
     *     dryRun: bool,
     *     totalRows: int,
     *     counts: array{create: int, update: int, unchanged: int, skip: int, conflict: int},
     *     reasons: array<string, int>
     * }
     */
    public function toArray(): array
    {
        return [
            'dryRun' => $this->dryRun,
            'totalRows' => $this->totalRows,
            'counts' => [
                'create' => $this->create,
                'update' => $this->update,
                'unchanged' => $this->unchanged,
                'skip' => $this->skip,
                'conflict' => $this->conflict,
            ],
            'reasons' => $this->reasonCounts,
        ];
    }
}
