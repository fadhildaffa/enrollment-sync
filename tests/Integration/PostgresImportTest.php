<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Database;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Import\PdoEnrolmentStore;
use EnrolmentSync\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

final class PostgresImportTest extends TestCase
{
    private PDO $pdo;
    private string $prefix;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->pdo = Database::connect();
        Schema::create($this->pdo);
        $this->prefix = 'itest_' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $like = $this->prefix . '%';
        $stmt1 = $this->pdo->prepare('DELETE FROM enrolments WHERE email LIKE ?');
        $stmt1->execute([$like]);
        $stmt2 = $this->pdo->prepare('DELETE FROM users WHERE email LIKE ?');
        $stmt2->execute([$like]);
    }

    public function testEndToEndPostgresImportStoresUtcAndIsIdempotent(): void
    {
        $email = "{$this->prefix}_a@example.com";
        $csv = $this->createTempFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . strtoupper($email) . ",  JOHN ,McDonald,cs101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-11T08:00:00\n"
            . "{$email},John,McDonald,math200,teacher,2026-04-05T02:30:00,2026-11-11T17:00:00,active,2026-02-12T08:00:00\n",
        );

        $service = new ImportService(new PdoEnrolmentStore($this->pdo));
        $first = $service->run($csv, dryRun: false);

        self::assertSame(2, $first->create);
        self::assertSame(0, $first->skip);

        $userStmt = $this->pdo->prepare('SELECT first_name, last_name FROM users WHERE email = ?');
        $userStmt->execute([$email]);
        $user = $userStmt->fetch();
        self::assertSame(['first_name' => 'John', 'last_name' => 'McDonald'], $user);

        // Verify UTC conversion (2026-04-05T02:30:00 first DST occurrence in Pacific/Auckland = 2026-04-04 13:30:00+00).
        $enrStmt = $this->pdo->prepare(
            "SELECT to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS starts_utc "
            . 'FROM enrolments WHERE email = ? AND course_code = ?',
        );
        $enrStmt->execute([$email, 'MATH200']);
        self::assertSame('2026-04-04T13:30:00Z', $enrStmt->fetchColumn());

        // Re-importing the exact same file changes nothing.
        $second = $service->run($csv, dryRun: false);
        self::assertSame(2, $second->unchanged);
        self::assertSame(0, $second->update);
    }

    public function testConcurrentImportsDoNotCorruptOrRace(): void
    {
        $email = "{$this->prefix}_concurrent@example.com";
        $olderCsv = $this->createTempFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "{$email},Alice,Old,CS101,student,2026-03-11T09:00:00,2026-11-11T17:00:00,suspended,2026-02-10T08:00:00\n",
        );
        $newerCsv = $this->createTempFile(
            "email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at\n"
            . "{$email},Alice,New,CS101,teacher,2026-03-11T09:00:00,2026-11-11T17:00:00,active,2026-02-20T08:00:00\n",
        );

        $autoload = realpath(__DIR__ . '/../../vendor/autoload.php');
        self::assertIsString($autoload);

        $worker = <<<'PHP'
            require $argv[1];
            $pdo = EnrolmentSync\Database::connect();
            $service = new EnrolmentSync\Import\ImportService(new EnrolmentSync\Import\PdoEnrolmentStore($pdo));
            $summary = $service->run($argv[2], false);
            echo json_encode($summary->toArray());
            PHP;

        $p1 = proc_open([PHP_BINARY, '-r', $worker, $autoload, $newerCsv], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
        $p2 = proc_open([PHP_BINARY, '-r', $worker, $autoload, $olderCsv], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
        self::assertIsResource($p1);
        self::assertIsResource($p2);

        $err1 = (string) stream_get_contents($pipes1[2]);
        $err2 = (string) stream_get_contents($pipes2[2]);
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);

        self::assertSame(0, proc_close($p1), $err1);
        self::assertSame(0, proc_close($p2), $err2);

        // Regardless of which process acquired the advisory lock first, newer data must win.
        $stmt = $this->pdo->prepare('SELECT role, status FROM enrolments WHERE email = ? AND course_code = ?');
        $stmt->execute([$email, 'CS101']);
        self::assertSame(['role' => 'teacher', 'status' => 'active'], $stmt->fetch());
    }

    private function createTempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'pg_itest_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }
}
