<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ScheduleTransaction;
use Cake\Database\Connection;
use Cake\Database\Exception\NestedTransactionRollbackException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ScheduleTransactionTest extends TestCase
{
    public function testSuccessfulCallbackCommitsAndReturnsItsResult(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::once())->method('commit')->willReturn(true);
        $connection->expects(self::never())->method('rollback');

        $result = ScheduleTransaction::run(
            $connection,
            static fn(Connection $connection): array => ['saved' => true]
        );

        self::assertSame(['saved' => true], $result);
    }

    public function testCallbackFailureIsPreservedWhenRollbackSucceeds(): void
    {
        $failure = new RuntimeException('BUSINESS_FAILURE');

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())
            ->method('rollback')
            ->with(false)
            ->willReturn(true);

        try {
            ScheduleTransaction::run(
                $connection,
                static function () use ($failure): never {
                    throw $failure;
                }
            );
            self::fail('Expected callback exception.');
        } catch (RuntimeException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function testAuditRollbackFailureUsesSpecificFailureCode(): void
    {
        $rollbackFailure = new RuntimeException('DRIVER_ROLLBACK_FAILURE');

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())
            ->method('rollback')
            ->with(false)
            ->willThrowException($rollbackFailure);

        try {
            ScheduleTransaction::run(
                $connection,
                static function (): never {
                    throw new LogicException('SCHEDULE_AUDIT_FAILED');
                }
            );
            self::fail('Expected audit rollback failure.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_AUDIT_ROLLBACK_FAILED', $exception->getMessage());
            self::assertSame($rollbackFailure, $exception->getPrevious());
        }
    }

    public function testBusinessRollbackFailureUsesGenericFailureCode(): void
    {
        $rollbackFailure = new RuntimeException('DRIVER_ROLLBACK_FAILURE');

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())
            ->method('rollback')
            ->with(false)
            ->willThrowException($rollbackFailure);

        try {
            ScheduleTransaction::run(
                $connection,
                static function (): never {
                    throw new RuntimeException('SCHEDULE_HAS_BOOKINGS');
                }
            );
            self::fail('Expected transaction rollback failure.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_TRANSACTION_ROLLBACK_FAILED', $exception->getMessage());
            self::assertSame($rollbackFailure, $exception->getPrevious());
        }
    }

    public function testRollbackReturningFalseIsNotReportedAsSuccess(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())
            ->method('rollback')
            ->with(false)
            ->willReturn(false);

        try {
            ScheduleTransaction::run(
                $connection,
                static fn(): bool => false
            );
            self::fail('Unconfirmed rollback must not be reported as success.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_TRANSACTION_ROLLBACK_FAILED', $exception->getMessage());
            self::assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            self::assertSame(
                'SCHEDULE_ROLLBACK_NOT_CONFIRMED',
                $exception->getPrevious()->getMessage()
            );
        }
    }

    public function testFalseCallbackResultRollsBackWithoutCommitting(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())
            ->method('rollback')
            ->with(false)
            ->willReturn(true);

        self::assertFalse(
            ScheduleTransaction::run($connection, static fn(): bool => false)
        );
    }

    public function testBeginFailureDoesNotRunCallback(): void
    {
        $failure = new RuntimeException('SCHEDULE_HAS_BOOKINGS');

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('begin')
            ->willThrowException($failure);
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::never())->method('rollback');

        try {
            ScheduleTransaction::run(
                $connection,
                static function (): never {
                    self::fail('Callback must not run when begin fails.');
                }
            );
            self::fail('Expected begin failure.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_TRANSACTION_BEGIN_FAILED', $exception->getMessage());
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    public function testOrdinaryCommitFailureIsWrappedAsInfrastructureFailure(): void
    {
        $failure = new RuntimeException('SCHEDULE_HAS_BOOKINGS');

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::once())
            ->method('commit')
            ->willThrowException($failure);
        $connection->expects(self::never())->method('rollback');

        try {
            ScheduleTransaction::run(
                $connection,
                static fn(): string => 'result'
            );
            self::fail('Expected commit failure.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_TRANSACTION_COMMIT_FAILED', $exception->getMessage());
            self::assertSame($failure, $exception->getPrevious());
        }
    }

    public function testCommitReturningFalseIsNotReportedAsSuccess(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::once())
            ->method('commit')
            ->willReturn(false);
        $connection->expects(self::never())->method('rollback');

        try {
            ScheduleTransaction::run(
                $connection,
                static fn(): array => ['saved' => true]
            );
            self::fail('Unconfirmed commit must not be reported as success.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_TRANSACTION_COMMIT_FAILED', $exception->getMessage());
            self::assertSame(
                'SCHEDULE_COMMIT_NOT_CONFIRMED',
                $exception->getPrevious()?->getMessage()
            );
        }
    }

    public function testNestedRollbackExceptionIsPreservedAfterSuccessfulRollback(): void
    {
        $failure = new NestedTransactionRollbackException('NESTED_ROLLBACK');

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::once())
            ->method('commit')
            ->willThrowException($failure);
        $connection->expects(self::once())
            ->method('rollback')
            ->with(false)
            ->willReturn(true);

        try {
            ScheduleTransaction::run(
                $connection,
                static fn(): string => 'result'
            );
            self::fail('Expected nested transaction exception.');
        } catch (NestedTransactionRollbackException $exception) {
            self::assertSame($failure, $exception);
        }
    }

    public function testNestedRollbackFailureIsFailClosed(): void
    {
        $rollbackFailure = new RuntimeException('DRIVER_ROLLBACK_FAILURE');

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::once())
            ->method('commit')
            ->willThrowException(new NestedTransactionRollbackException('NESTED_ROLLBACK'));
        $connection->expects(self::once())
            ->method('rollback')
            ->with(false)
            ->willThrowException($rollbackFailure);

        try {
            ScheduleTransaction::run(
                $connection,
                static fn(): string => 'result'
            );
            self::fail('Expected rollback failure.');
        } catch (LogicException $exception) {
            self::assertSame('SCHEDULE_TRANSACTION_ROLLBACK_FAILED', $exception->getMessage());
            self::assertSame($rollbackFailure, $exception->getPrevious());
        }
    }
}