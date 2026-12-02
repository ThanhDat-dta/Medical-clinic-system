<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Test\Support\B06PdoPrototype;
use App\Test\Support\B06Checkpoint;
use App\Test\Support\B06FaultInjection;
use App\Test\Support\B06InjectedFault;
use DateTimeImmutable;
use LogicException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class B06PdoPrototypeTest extends TestCase
{
    public function testSuccessUsesOnePdoAndPreservesB06Order(): void
    {
        [$prototype, $trace] = $this->prototype($this->successStatements());
        $outcome = $this->readmit($prototype);
        self::assertSame('COMMITTED', $outcome['outcome']);
        self::assertSame(88, $outcome['result']['id']);
        self::assertSame(43, $outcome['result']['check_in_id']);
        self::assertSame(12, $outcome['result']['queue_number']);
        self::assertFalse($outcome['result']['replayed']);
        self::assertSame(1, $trace->factoryCalls);
        self::assertSame(1, $trace->commits);
        self::assertSame(0, $trace->rollbacks);
        self::assertCount(16, $trace->sql);
        self::assertStringContainsString("status = 'closed'", $trace->sql[9]);
        self::assertStringContainsString('INSERT INTO check_ins', $trace->sql[10]);
        self::assertSame(42, $trace->params[10]['previous']);
        self::assertStringContainsString('queue_daily_sequences', $trace->sql[11]);
        self::assertStringContainsString('INSERT INTO queue_entry_events', $trace->sql[13]);
        self::assertStringContainsString('INSERT INTO audit_logs', $trace->sql[14]);
        self::assertSame(88, $trace->params[13]['queue']);
        self::assertSame(9, $trace->params[13]['actor']);
        self::assertSame('Synthetic return', $trace->params[13]['reason']);
        self::assertSame(42, json_decode($trace->params[14]['metadata'], true, 512, JSON_THROW_ON_ERROR)['previous_check_in_id']);
    }

    public function testReplayReturnsExistingResourceWithoutDomainWrites(): void
    {
        [$prototype, $trace] = $this->prototype([
            ['count' => 0],
            ['row' => ['id' => 1, 'request_hash' => $this->hash(), 'resource_id' => 88, 'resource_type' => 'QueueEntry']],
        ]);
        $outcome = $this->readmit($prototype);
        self::assertSame('COMMITTED', $outcome['outcome']);
        self::assertSame(['id' => 88, 'resource_type' => 'QueueEntry', 'replayed' => true], $outcome['result']);
        self::assertCount(2, $trace->sql);
    }

    public function testPayloadConflictRollsBackBeforeDomainWrites(): void
    {
        [$prototype, $trace] = $this->prototype([
            ['count' => 0],
            ['row' => ['id' => 1, 'request_hash' => str_repeat('0', 64), 'resource_id' => 88, 'resource_type' => 'QueueEntry']],
        ]);
        $outcome = $this->readmit($prototype);
        self::assertSame('ROLLED_BACK', $outcome['outcome']);
        self::assertSame('IDEMPOTENCY_KEY_REUSED', $outcome['error']->getMessage());
        self::assertCount(2, $trace->sql);
        self::assertSame(0, $trace->commits);
    }

    public function testExistingSuccessorAndNonSkippedQueueAreRejected(): void
    {
        foreach (['successor', 'not-skipped'] as $case) {
            $statements = $this->prefix();
            $statements[] = ['row' => ['status' => $case === 'successor' ? 'skipped' : 'waiting']];
            if ($case === 'successor') {
                $statements[] = ['row' => ['id' => 77]];
            }
            [$prototype, $trace] = $this->prototype($statements);
            $outcome = $this->readmit($prototype);
            self::assertSame('ROLLED_BACK', $outcome['outcome']);
            self::assertSame($case === 'successor' ? 'READMISSION_NOT_ALLOWED' : 'B06_SKIPPED_REQUIRED',
                $outcome['error']->getMessage());
            self::assertSame(0, $trace->commits);
            self::assertStringNotContainsString('INSERT INTO check_ins', implode("\n", $trace->sql));
        }
    }

    public function testClosingNoRowsPreventsNewRecords(): void
    {
        $statements = array_slice($this->successStatements(), 0, 10);
        $statements[9] = ['count' => 0];
        [$prototype, $trace] = $this->prototype($statements);
        $outcome = $this->readmit($prototype);
        self::assertSame('ROLLED_BACK', $outcome['outcome']);
        self::assertSame('CHECK_IN_NOT_ACTIVE', $outcome['error']->getMessage());
        self::assertStringNotContainsString('INSERT INTO check_ins', implode("\n", $trace->sql));
    }

    public function testAuditFailureRequestsRollbackWithoutCommit(): void
    {
        $statements = $this->successStatements();
        $statements[14] = ['error' => 'audit failed'];
        [$prototype, $trace] = $this->prototype($statements);
        $outcome = $this->readmit($prototype);
        self::assertSame('ROLLED_BACK', $outcome['outcome']);
        self::assertSame('audit failed', $outcome['error']->getMessage());
        self::assertSame(1, $trace->rollbacks);
        self::assertSame(0, $trace->commits);
        self::assertNotEmpty($trace->attemptedWrites);
        self::assertSame([], $trace->committedWrites);
        self::assertStringNotContainsString('UPDATE clinic_operation_idempotency', implode("\n", $trace->sql));
    }

    public function testEventFailureRollsBackBeforeAuditWrite(): void
    {
        $statements = $this->successStatements();
        $statements[13] = ['error' => 'event failed'];
        [$prototype, $trace] = $this->prototype($statements);
        $outcome = $this->readmit($prototype);
        self::assertSame('ROLLED_BACK', $outcome['outcome']);
        self::assertSame('event failed', $outcome['error']->getMessage());
        self::assertSame([], $trace->committedWrites);
        self::assertStringNotContainsString('INSERT INTO audit_logs', implode("\n", $trace->sql));
        self::assertSame(0, $trace->commits);
    }

    public function testCommitUnknownDoesNotRetryOrReturnSuccess(): void
    {
        [$prototype, $trace] = $this->prototype($this->successStatements(), false);
        $outcome = $this->readmit($prototype);
        self::assertSame('COMMIT_UNKNOWN', $outcome['outcome']);
        self::assertSame('COMMIT_UNKNOWN', $outcome['error']->getMessage());
        self::assertArrayNotHasKey('result', $outcome);
        self::assertSame(1, $trace->commits);
        self::assertSame(0, $trace->rollbacks);
        self::assertSame(1, $trace->factoryCalls);
        $this->expectException(LogicException::class);
        $this->readmit($prototype);
    }

    public function testRollbackUnknownIsNotReportedAsRollback(): void
    {
        [$prototype, $trace] = $this->prototype([
            ['count' => 0],
            ['row' => ['id' => 1, 'request_hash' => str_repeat('0', 64), 'resource_id' => 88, 'resource_type' => 'QueueEntry']],
        ], true, false);
        $outcome = $this->readmit($prototype);
        self::assertSame('ROLLBACK_UNKNOWN', $outcome['outcome']);
        self::assertSame('ROLLBACK_UNKNOWN', $outcome['rollback_error']->getMessage());
        self::assertSame(1, $trace->rollbacks);
        self::assertSame(0, $trace->commits);
    }

    public function testCommitExceptionIsUnknownAndNotRetried(): void
    {
        [$prototype, $trace] = $this->prototype($this->successStatements(), 'exception');
        $outcome = $this->readmit($prototype);
        self::assertSame('COMMIT_UNKNOWN', $outcome['outcome']);
        self::assertSame('synthetic commit failure', $outcome['error']->getMessage());
        self::assertArrayNotHasKey('result', $outcome);
        self::assertSame(1, $trace->factoryCalls);
        self::assertSame(1, $trace->commits);
        self::assertSame(0, $trace->rollbacks);
    }

    public function testExistingPdoTransactionDoesNotBeginOrRunBusiness(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->expects(self::never())->method('beginTransaction');
        $pdo->expects(self::never())->method('prepare');
        $pdo->expects(self::never())->method('rollBack');
        $prototype = new B06PdoPrototype(static fn(): PDO => $pdo);
        $outcome = $this->readmit($prototype);
        self::assertSame('BEGIN_FAILED', $outcome['outcome']);
        self::assertSame('TRANSACTION_ALREADY_ACTIVE', $outcome['error']->getMessage());
    }

    public function testCheckpointSequenceAndEveryFaultRollsBackWithoutRetry(): void
    {
        $record = new B06FaultInjection();
        [$prototype, $trace] = $this->prototype($this->successStatements(), true, true, $record);
        self::assertSame('COMMITTED', $this->readmit($prototype)['outcome']);
        self::assertSame(B06Checkpoint::cases(), $record->seen());
        self::assertSame(1, $trace->factoryCalls);
        foreach (B06Checkpoint::cases() as $index => $checkpoint) {
            $injection = new B06FaultInjection($checkpoint);
            [$prototype, $trace] = $this->prototype($this->successStatements(), true, true, $injection);
            $outcome = $this->readmit($prototype);
            self::assertSame('ROLLED_BACK', $outcome['outcome'], $checkpoint->value);
            self::assertInstanceOf(B06InjectedFault::class, $outcome['error']);
            self::assertSame($checkpoint, $outcome['error']->checkpoint);
            self::assertSame(array_slice(B06Checkpoint::cases(), 0, $index + 1), $injection->seen());
            self::assertSame(1, $trace->factoryCalls);
            self::assertSame(1, $trace->rollbacks);
            self::assertSame(0, $trace->commits);
            self::assertSame([], $trace->committedWrites);
        }
    }

    public function testInjectedFaultAndFailedRollbackIsUnknown(): void
    {
        $injection = new B06FaultInjection(B06Checkpoint::AFTER_EVENT_INSERT);
        [$prototype, $trace] = $this->prototype($this->successStatements(), true, false, $injection);
        $outcome = $this->readmit($prototype);
        self::assertSame('ROLLBACK_UNKNOWN', $outcome['outcome']);
        self::assertInstanceOf(B06InjectedFault::class, $outcome['error']);
        self::assertArrayNotHasKey('result', $outcome);
        self::assertSame(0, $trace->commits);
    }

    public function testCommitUnknownAfterAllCheckpointsRemainsUnknown(): void
    {
        $injection = new B06FaultInjection();
        [$prototype, $trace] = $this->prototype($this->successStatements(), false, true, $injection);
        $outcome = $this->readmit($prototype);
        self::assertSame('COMMIT_UNKNOWN', $outcome['outcome']);
        self::assertArrayNotHasKey('result', $outcome);
        self::assertSame(B06Checkpoint::cases(), $injection->seen());
        self::assertSame(1, $trace->commits);
        self::assertSame(0, $trace->rollbacks);
    }

    public function testInjectionRejectsReplay(): void
    {
        $injection = new B06FaultInjection();
        [$prototype, $trace] = $this->prototype([
            ['count' => 0],
            ['row' => ['id' => 1, 'request_hash' => $this->hash(), 'resource_id' => 88, 'resource_type' => 'QueueEntry']],
        ], true, true, $injection);
        $outcome = $this->readmit($prototype);
        self::assertSame('ROLLED_BACK', $outcome['outcome']);
        self::assertSame('INJECTION_REQUIRES_NEW_OPERATION', $outcome['error']->getMessage());
        self::assertSame([], $injection->seen());
        self::assertSame(0, $trace->commits);
    }

    public function testNoCheckpointAfterTransactionBecomesInactive(): void
    {
        $injection = new B06FaultInjection();
        $trace = (object)['active' => false];
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnCallback(static fn(): bool => $trace->active);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use ($trace): bool {
            $trace->active = true;
            return true;
        });
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('execute')->willReturnCallback(static function () use ($trace): bool {
            $trace->active = false;
            return true;
        });
        $statement->method('rowCount')->willReturn(1);
        $pdo->method('prepare')->willReturn($statement);
        $pdo->expects(self::never())->method('commit');
        $pdo->expects(self::never())->method('rollBack');
        $outcome = $this->readmit(new B06PdoPrototype(static fn(): PDO => $pdo, $injection));
        self::assertSame('ROLLBACK_UNKNOWN', $outcome['outcome']);
        self::assertSame('TRANSACTION_NOT_ACTIVE', $outcome['error']->getMessage());
        self::assertSame([], $injection->seen());
    }

    public function testPrototypeHasNoCakeOrmOrLocator(): void
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'Support' . DIRECTORY_SEPARATOR . 'B06PdoPrototype.php';
        $source = file_get_contents($path);
        self::assertIsString($source);
        self::assertStringNotContainsString('Cake\\', $source);
        self::assertStringNotContainsString('getTableLocator', $source);
    }

    private function readmit(B06PdoPrototype $prototype): array
    {
        return $prototype->readmit(42, 3, 5, 9, 'Synthetic return', 'key', null,
            new DateTimeImmutable('2026-11-09T10:00:00+07:00'));
    }

    private function hash(): string
    {
        return hash('sha256', json_encode(['doctor_id' => 3, 'doctor_schedule_id' => 5,
            'previous_check_in_id' => 42, 'reason' => 'Synthetic return'], JSON_THROW_ON_ERROR));
    }

    private function prefix(): array
    {
        return [
            ['count' => 1],
            ['row' => ['id' => 1, 'request_hash' => $this->hash(), 'resource_id' => null, 'resource_type' => null]],
            ['row' => ['patient_id' => 7, 'appointment_id' => null]],
            ['row' => ['id' => 7]],
            ['row' => ['id' => 42, 'patient_id' => 7, 'appointment_id' => null, 'status' => 'active']],
        ];
    }

    private function successStatements(): array
    {
        return array_merge($this->prefix(), [
            ['row' => ['status' => 'skipped']], ['row' => false],
            ['row' => ['id' => 5, 'room' => 'A']], ['row' => false], ['count' => 1],
            ['row' => ['id' => 43]], ['row' => ['last_number' => 12]], ['row' => ['id' => 88]],
            [], [], ['count' => 1],
        ]);
    }

    private function prototype(
        array $statements,
        bool|string $commit = true,
        bool $rollback = true,
        ?B06FaultInjection $injection = null
    ): array
    {
        $trace = (object)['sql' => [], 'params' => [], 'factoryCalls' => 0, 'commits' => 0, 'rollbacks' => 0,
            'active' => false, 'attemptedWrites' => [], 'pendingWrites' => [], 'committedWrites' => []];
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnCallback(static fn(): bool => $trace->active);
        $pdo->method('beginTransaction')->willReturnCallback(static function () use ($trace): bool {
            $trace->active = true;
            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use ($trace, $commit): bool {
            $trace->commits++;
            $trace->active = false;
            if ($commit === 'exception') {
                throw new RuntimeException('synthetic commit failure');
            }
            if ($commit) {
                $trace->committedWrites = $trace->pendingWrites;
            }
            return $commit;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use ($trace, $rollback): bool {
            $trace->rollbacks++;
            $trace->active = false;
            if ($rollback) {
                $trace->pendingWrites = [];
            }
            return $rollback;
        });
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($trace, $statements): PDOStatement {
            self::assertTrue($trace->active, 'All mock statements must be prepared inside the owned transaction.');
            $index = count($trace->sql);
            self::assertArrayHasKey($index, $statements, 'Unexpected mock SQL statement.');
            $trace->sql[] = $sql;
            $item = $statements[$index];
            $statement = $this->createMock(PDOStatement::class);
            $statement->method('execute')->willReturnCallback(static function (?array $params = null) use ($trace, $item, $sql): bool {
                $trace->params[] = $params;
                if (isset($item['error'])) {
                    throw new RuntimeException($item['error']);
                }
                if (preg_match('/^\s*(INSERT|UPDATE)\b/i', $sql)) {
                    $trace->attemptedWrites[] = $sql;
                    $trace->pendingWrites[] = $sql;
                }
                return true;
            });
            $statement->method('fetch')->willReturn($item['row'] ?? false);
            $statement->method('rowCount')->willReturn($item['count'] ?? 0);
            return $statement;
        });
        $prototype = new B06PdoPrototype(static function () use ($trace, $pdo): PDO {
            $trace->factoryCalls++;
            return $pdo;
        }, $injection);

        return [$prototype, $trace];
    }
}
