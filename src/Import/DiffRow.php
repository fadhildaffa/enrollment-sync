<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final readonly class DiffRow
{
    public function __construct(
        public int $line,
        public ImportAction $action,
        public string $reason,
        public CsvRow $rawRow,
        public ?ValidatedRow $validated = null,
    ) {
    }

    public function isReject(): bool
    {
        return $this->action === ImportAction::Skip || $this->action === ImportAction::Conflict;
    }

    /**
     * @return array{line: int, action: string, reason: string}
     */
    public function toDryRunArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason,
        ];
    }
}
