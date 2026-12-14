<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use Closure;
use EnrolmentSync\Import\DiffRow;
use EnrolmentSync\Import\EnrolmentStore;
use EnrolmentSync\Import\ImportException;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\ImportSummary;
use EnrolmentSync\Schema;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class SyncApplication
{
    public const int EXIT_OK = 0;
    public const int EXIT_ERROR = 1;
    public const int EXIT_USAGE = 2;

    private const int MAX_TEXT_ISSUES = 50;

    /**
     * @param Closure(): PDO $pdoFactory
     * @param Closure(PDO): EnrolmentStore $storeFactory
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(
        private readonly Closure $pdoFactory,
        private readonly Closure $storeFactory,
        private readonly mixed $stdout,
        private readonly mixed $stderr,
    ) {
    }

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $args = array_slice($argv, 1);
        $command = $args[0] ?? null;

        if ($command === null || $command === '--help' || $command === '-h') {
            $this->writeUsage($this->stdout);

            return $command === null ? self::EXIT_USAGE : self::EXIT_OK;
        }

        if ($command === 'create-schema') {
            if (count($args) !== 1) {
                $this->writeUsage($this->stderr);

                return self::EXIT_USAGE;
            }

            return $this->runCreateSchema();
        }

        if ($command === 'import') {
            $options = $this->parseImportOptions(array_slice($args, 1));
            if ($options === null) {
                $this->writeUsage($this->stderr);

                return self::EXIT_USAGE;
            }

            return $this->runImport($options['file'], $options['dryRun'], $options['format']);
        }

        $this->writeUsage($this->stderr);

        return self::EXIT_USAGE;
    }

    private function runCreateSchema(): int
    {
        try {
            $pdo = ($this->pdoFactory)();
            Schema::create($pdo);
            fwrite($this->stdout, "Schema ready.\n");

            return self::EXIT_OK;
        } catch (PDOException $e) {
            fwrite($this->stderr, "Database error: {$e->getMessage()}\n");

            return self::EXIT_ERROR;
        } catch (Throwable $e) {
            fwrite($this->stderr, "{$e->getMessage()}\n");

            return self::EXIT_ERROR;
        }
    }

    private function runImport(string $file, bool $dryRun, string $format): int
    {
        try {
            $pdo = ($this->pdoFactory)();
            $store = ($this->storeFactory)($pdo);
            $service = new ImportService($store);

            if ($format === 'json') {
                return $this->runJsonImport($service, $file, $dryRun);
            }

            return $this->runTextImport($service, $file, $dryRun);
        } catch (ImportException $e) {
            fwrite($this->stderr, "Import error: {$e->getMessage()}\n");

            return self::EXIT_ERROR;
        } catch (PDOException $e) {
            fwrite($this->stderr, "Database error: {$e->getMessage()}\n");

            return self::EXIT_ERROR;
        } catch (RuntimeException $e) {
            fwrite($this->stderr, "{$e->getMessage()}\n");

            return self::EXIT_ERROR;
        }
    }

    private function runJsonImport(ImportService $service, string $file, bool $dryRun): int
    {
        $started = false;
        $first = true;

        $summary = $service->run($file, $dryRun, function (DiffRow $row) use (&$started, &$first): void {
            if (!$started) {
                fwrite($this->stdout, '{"rows":[');
                $started = true;
            }

            $prefix = $first ? '' : ',';
            $first = false;
            fwrite($this->stdout, $prefix . json_encode($row->toDryRunArray(), JSON_THROW_ON_ERROR));
        });

        if (!$started) {
            fwrite($this->stdout, '{"rows":[');
        }

        if ($dryRun) {
            fwrite($this->stdout, "]}\n");
        } else {
            fwrite($this->stdout, '],"summary":' . json_encode($summary->toArray(), JSON_THROW_ON_ERROR) . "}\n");
        }

        return self::EXIT_OK;
    }

    private function runTextImport(ImportService $service, string $file, bool $dryRun): int
    {
        /** @var list<string> $issues */
        $issues = [];
        $hiddenIssues = 0;

        $summary = $service->run($file, $dryRun, static function (DiffRow $row) use (&$issues, &$hiddenIssues): void {
            if (!$row->isReject()) {
                return;
            }

            if (count($issues) < self::MAX_TEXT_ISSUES) {
                $issues[] = "  row {$row->line}: {$row->action->value} ({$row->reason})";
            } else {
                $hiddenIssues++;
            }
        });

        $this->writeTextSummary($summary, $issues, $hiddenIssues);

        return self::EXIT_OK;
    }

    /**
     * @param list<string> $issues
     */
    private function writeTextSummary(ImportSummary $summary, array $issues, int $hiddenIssues): void
    {
        $mode = $summary->dryRun ? 'Dry run (no changes written)' : 'Import applied';
        fwrite($this->stdout, "{$mode}\n");
        fwrite($this->stdout, "Total rows: {$summary->totalRows}\n");
        fwrite(
            $this->stdout,
            sprintf(
                "Create: %d | Update: %d | Unchanged: %d | Skip: %d | Conflict: %d\n",
                $summary->create,
                $summary->update,
                $summary->unchanged,
                $summary->skip,
                $summary->conflict,
            ),
        );

        if ($issues !== []) {
            fwrite($this->stdout, "Issues:\n" . implode("\n", $issues) . "\n");
            if ($hiddenIssues > 0) {
                fwrite($this->stdout, "  ... and {$hiddenIssues} more\n");
            }
        }
    }

    /**
     * @param list<string> $args
     * @return array{file: string, dryRun: bool, format: string}|null
     */
    private function parseImportOptions(array $args): ?array
    {
        $file = null;
        $dryRun = false;
        $format = 'text';
        $count = count($args);

        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];

            if ($arg === '--dry-run') {
                $dryRun = true;
                continue;
            }

            if ($arg === '--file') {
                $next = $args[$i + 1] ?? null;
                if ($next === null || $next === '' || str_starts_with($next, '-')) {
                    return null;
                }
                $file = $next;
                $i++;
                continue;
            }

            if (str_starts_with($arg, '--file=')) {
                $value = substr($arg, 7);
                if ($value === '') {
                    return null;
                }
                $file = $value;
                continue;
            }

            if ($arg === '--format') {
                $next = $args[$i + 1] ?? null;
                if ($next !== 'json' && $next !== 'text') {
                    return null;
                }
                $format = $next;
                $i++;
                continue;
            }

            if (str_starts_with($arg, '--format=')) {
                $value = substr($arg, 9);
                if ($value !== 'json' && $value !== 'text') {
                    return null;
                }
                $format = $value;
                continue;
            }

            return null;
        }

        if ($file === null) {
            return null;
        }

        return [
            'file' => $file,
            'dryRun' => $dryRun,
            'format' => $format,
        ];
    }

    /**
     * @param resource $stream
     */
    private function writeUsage($stream): void
    {
        fwrite(
            $stream,
            "Usage:\n"
            . "  php bin/sync create-schema\n"
            . "  php bin/sync import --file <csv> [--dry-run] [--format=json|text]\n",
        );
    }
}
