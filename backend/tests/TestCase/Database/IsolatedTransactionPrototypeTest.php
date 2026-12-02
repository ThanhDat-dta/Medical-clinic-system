<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Test\Support\IsolatedTransactionPrototype as Prototype;
use LogicException;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IsolatedTransactionPrototypeTest extends TestCase
{
    public function testBeginAndCommitConfirmed(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, true, true);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('commit')->willReturn(true);
        $pdo->expects(self::never())->method('rollBack');
        $prototype = new Prototype(static fn(): PDO => $pdo);
        self::assertSame(Prototype::ACTIVE, $prototype->begin());
        self::assertSame(Prototype::COMMITTED, $prototype->commit());
        self::assertNull($prototype->failure());
        $this->expectException(LogicException::class);
        $prototype->begin();
    }

    public function testRollbackConfirmed(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, true, true);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('rollBack')->willReturn(true);
        $pdo->expects(self::never())->method('commit');
        $prototype = new Prototype(static fn(): PDO => $pdo);
        self::assertSame(Prototype::ACTIVE, $prototype->begin());
        self::assertSame(Prototype::ROLLED_BACK, $prototype->rollback());
        self::assertNull($prototype->failure());
    }

    public function testExistingTransactionIsNotAdoptedOrRolledBack(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->expects(self::never())->method('beginTransaction');
        $pdo->expects(self::never())->method('rollBack');
        $prototype = new Prototype(static fn(): PDO => $pdo);
        self::assertSame(Prototype::BEGIN_FAILED, $prototype->begin());
        self::assertSame('TRANSACTION_ALREADY_ACTIVE', $prototype->failure()?->getMessage());
    }

    public function testBeginFalseOrExceptionOrUnconfirmedStateFailsClosed(): void
    {
        foreach (['false', 'exception', 'inactive'] as $case) {
            $pdo = $this->createMock(PDO::class);
            $pdo->method('inTransaction')->willReturn(false);
            $begin = $pdo->expects(self::once())->method('beginTransaction');
            if ($case === 'exception') {
                $begin->willThrowException(new RuntimeException('begin failed'));
            } else {
                $begin->willReturn($case === 'inactive');
            }
            $pdo->expects(self::never())->method('commit');
            $prototype = new Prototype(static fn(): PDO => $pdo);
            self::assertSame(Prototype::BEGIN_FAILED, $prototype->begin(), $case);
            self::assertNotNull($prototype->failure(), $case);
        }
    }

    public function testCommitFailuresRemainUnknownAndNeverRetry(): void
    {
        foreach (['false', 'exception', 'lost'] as $case) {
            $pdo = $this->createMock(PDO::class);
            $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, true, $case !== 'lost');
            $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
            $commit = $pdo->expects($case === 'lost' ? self::never() : self::once())->method('commit');
            if ($case === 'exception') {
                $commit->willThrowException(new RuntimeException('connection lost'));
            } elseif ($case === 'false') {
                $commit->willReturn(false);
            }
            $pdo->expects(self::never())->method('rollBack');
            $prototype = new Prototype(static fn(): PDO => $pdo);
            self::assertSame(Prototype::ACTIVE, $prototype->begin());
            self::assertSame(Prototype::COMMIT_UNKNOWN, $prototype->commit(), $case);
            self::assertNotNull($prototype->failure());
            try {
                $prototype->begin();
                self::fail('Unknown session must not be reused.');
            } catch (LogicException $exception) {
                self::assertSame('Prototype is single-use', $exception->getMessage());
            }
        }
    }

    public function testRollbackFailuresRemainUnknown(): void
    {
        foreach (['false', 'exception', 'lost'] as $case) {
            $pdo = $this->createMock(PDO::class);
            $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, true, $case !== 'lost');
            $pdo->method('beginTransaction')->willReturn(true);
            $rollback = $pdo->expects($case === 'lost' ? self::never() : self::once())->method('rollBack');
            if ($case === 'exception') {
                $rollback->willThrowException(new RuntimeException('connection lost'));
            } elseif ($case === 'false') {
                $rollback->willReturn(false);
            }
            $pdo->expects(self::never())->method('commit');
            $prototype = new Prototype(static fn(): PDO => $pdo);
            self::assertSame(Prototype::ACTIVE, $prototype->begin());
            self::assertSame(Prototype::ROLLBACK_UNKNOWN, $prototype->rollback(), $case);
            self::assertNotNull($prototype->failure());
            try {
                $prototype->begin();
                self::fail('Unknown session must not be reused.');
            } catch (LogicException $exception) {
                self::assertSame('Prototype is single-use', $exception->getMessage());
            }
        }
    }

    public function testFactoryExceptionFailsBeforeBeginWithoutRetry(): void
    {
        $calls = 0;
        $error = new RuntimeException('connect failed');
        $prototype = new Prototype(static function () use (&$calls, $error): PDO {
            $calls++;
            throw $error;
        });
        self::assertSame(Prototype::BEGIN_FAILED, $prototype->begin());
        self::assertSame($error, $prototype->failure());
        self::assertSame(1, $calls);
    }

    public function testNestedBeginIsRejectedAndStateCheckExceptionDoesNotReconnect(): void
    {
        $pdo = $this->createMock(PDO::class);
        $stateChecks = 0;
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$stateChecks): bool {
            $stateChecks++;
            if ($stateChecks === 3) {
                throw new RuntimeException('physical state unavailable');
            }

            return $stateChecks > 1;
        });
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::never())->method('commit');
        $pdo->expects(self::never())->method('rollBack');
        $factoryCalls = 0;
        $prototype = new Prototype(static function () use (&$factoryCalls, $pdo): PDO {
            $factoryCalls++;

            return $pdo;
        });
        self::assertSame(Prototype::ACTIVE, $prototype->begin());
        try {
            $prototype->begin();
            self::fail('Expected nested begin rejection.');
        } catch (LogicException $exception) {
            self::assertSame('Prototype is single-use', $exception->getMessage());
        }
        self::assertSame(Prototype::COMMIT_UNKNOWN, $prototype->commit());
        self::assertSame('physical state unavailable', $prototype->failure()?->getMessage());
        self::assertSame(1, $factoryCalls);
    }
}
