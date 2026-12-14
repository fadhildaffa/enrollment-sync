<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Tests\Support\InMemoryEnrolmentStore;
use PHPUnit\Framework\TestCase;

final class MemoryLimitTest extends TestCase
{
    public function testImportHandles200kUniqueRowsWithin128MBMemoryLimit(): void
    {
        $csvPath = tempnam(sys_get_temp_dir(), 'mem200k_');
        self::assertNotFalse($csvPath);

        $handle = fopen($csvPath, 'wb');
        self::assertNotFalse($handle);
        fwrite($handle, "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n");
        for ($i = 1; $i <= 200000; $i++) {
            fwrite(
                $handle,
                "user{$i}@example.com,First{$i},Last{$i},CS" . ($i % 500) . ",student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n",
            );
        }
        fclose($handle);

        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        self::assertIsString($autoload);

        $script = <<<'PHP'
            require $argv[1];
            $store = new class implements EnrolmentSync\Import\EnrolmentStore {
                public function transactional(bool $writeLock, callable $callback): mixed { return $callback(); }
                public function fetchEnrolments(array $keys): array { return []; }
                public function fetchUsers(array $emails): array { return []; }
                public function upsertBatch(array $rows): void {}
            };
            $summary = (new EnrolmentSync\Import\ImportService($store))->run($argv[2], true, static function (): void {});
            echo json_encode([
                'totalRows' => $summary->totalRows,
                'create' => $summary->create,
                'peakBytes' => memory_get_peak_usage(true),
            ]);
            PHP;

        $cmd = [
            PHP_BINARY,
            '-d',
            'memory_limit=128M',
            '-r',
            $script,
            $autoload,
            $csvPath,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes);
        self::assertIsResource($process);

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);
        unlink($csvPath);

        self::assertSame(0, $exitCode, "Subprocess failed: {$stderr}");
        $result = json_decode((string) $stdout, true);
        self::assertIsArray($result);
        self::assertSame(200000, $result['totalRows']);
        self::assertSame(200000, $result['create']);
        self::assertLessThan(128 * 1024 * 1024, $result['peakBytes']);
    }
}
