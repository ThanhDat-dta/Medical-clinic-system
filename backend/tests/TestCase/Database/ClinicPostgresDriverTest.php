<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Database\ClinicPostgresDriver;
use App\Database\ClinicReconnectStrategy;
use App\Service\ClinicTransactionOutcomeException;
use Cake\Database\Driver;
use Cake\Database\StatementInterface;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use Cake\Database\Exception\QueryException;
use Cake\Database\Log\LoggedQuery;

final class ClinicPostgresDriverTest extends TestCase
{
    private function driver(PDO $pdo): ClinicPostgresDriver
    {
        $driver = new ClinicPostgresDriver();

        $property = new ReflectionProperty(Driver::class, 'pdo');
        $property->setValue($driver, $pdo);

        return $driver;
    }

    private function pdoException(
        string $message,
        ?string $sqlState = null
    ): PDOException {
        $exception = new PDOException($message);

        if ($sqlState !== null) {
            $exception->errorInfo = [
                $sqlState,
                0,
                $message,
            ];
        }

        return $exception;
    }

    private function queryException(
        string $message,
        ?string $sqlState = null
    ): QueryException {
        $loggedQuery = new LoggedQuery();
        $loggedQuery->setContext(['query' => 'SELECT 1']);

        return new QueryException(
            $loggedQuery,
            $this->pdoException($message, $sqlState)
        );
    }

    private function invokeExecuteStatement(
        ClinicPostgresDriver $driver,
        StatementInterface $statement
    ): void {
        $method = new ReflectionMethod(
            ClinicPostgresDriver::class,
            'executeStatement'
        );

        $method->invoke($driver, $statement, null);
    }

    public function testBeginAndCommitSucceedWithInjectedPdo(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::exactly(3))
            ->method('inTransaction')
            ->willReturnOnConsecutiveCalls(false, false, true);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('commit')->willReturn(true);

        $driver = $this->driver($pdo);

        self::assertTrue($driver->beginTransaction());
        self::assertTrue($driver->commitTransaction());
        self::assertTrue($driver->canReconnect());
    }

    public function testBeginExceptionPoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->expects(self::once())
            ->method('beginTransaction')
            ->willThrowException(new RuntimeException('begin failed'));

        $driver = $this->driver($pdo);

        try {
            $driver->beginTransaction();
            self::fail('Expected transaction begin failure.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testCommitExceptionPoisonsDriverAndDoesNotRollback(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, false, true);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())
            ->method('commit')
            ->willThrowException(new RuntimeException('commit connection lost'));
        $pdo->expects(self::never())->method('rollBack');

        $driver = $this->driver($pdo);
        $driver->beginTransaction();

        try {
            $driver->commitTransaction();
            self::fail('Expected ambiguous commit failure.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testCommitReturningFalsePoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, false, true);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('commit')->willReturn(false);

        $driver = $this->driver($pdo);
        $driver->beginTransaction();

        try {
            $driver->commitTransaction();
            self::fail('A false commit result must not be accepted.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testRollbackExceptionPoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, false, true);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())
            ->method('rollBack')
            ->willThrowException(new RuntimeException('rollback connection lost'));
        $pdo->expects(self::never())->method('commit');

        $driver = $this->driver($pdo);
        $driver->beginTransaction();

        try {
            $driver->rollbackTransaction();
            self::fail('Expected ambiguous rollback failure.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testRollbackReturningFalsePoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, false, true);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('rollBack')->willReturn(false);

        $driver = $this->driver($pdo);
        $driver->beginTransaction();

        try {
            $driver->rollbackTransaction();
            self::fail('A false rollback result must not be accepted.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testPoisonedDriverRejectsFurtherConnectionOperations(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(false, false, true);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('commit')->willThrowException(new RuntimeException('unknown'));

        $driver = $this->driver($pdo);

        $original = null;
        try {
            $driver->beginTransaction();
            $driver->commitTransaction();
        } catch (ClinicTransactionOutcomeException $exception) {
            $original = $exception;
        }

        self::assertInstanceOf(ClinicTransactionOutcomeException::class, $original);

        foreach ([
            static fn() => $driver->connect(),
            static fn() => $driver->disconnect(),
            static fn() => (new ReflectionMethod(ClinicPostgresDriver::class, 'getPdo'))
                ->invoke($driver),
        ] as $operation) {
            try {
                $operation();
                self::fail('Poisoned driver accepted a connection operation.');
            } catch (ClinicTransactionOutcomeException $exception) {
                self::assertSame($original, $exception);
            }
        }
    }

    public function testReconnectStrategyNeverRetries(): void
    {
        $connection = new \App\Database\ClinicConnection([
            'driver' => new ClinicPostgresDriver(),
        ]);

        $strategy = new ClinicReconnectStrategy($connection);

        self::assertFalse(
            $strategy->shouldRetry(new RuntimeException('synthetic failure'), 0)
        );
        self::assertFalse(
            $strategy->shouldRetry(new RuntimeException('synthetic failure'), 1)
        );
    }

    public function testExecuteUnknownOutcomePoisonsDriverDuringAutocommit(): void
    {
        $pdo = $this->createMock(PDO::class);
        $driver = $this->driver($pdo);

        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())
            ->method('execute')
            ->willThrowException(
                $this->pdoException('connection lost without SQLSTATE')
            );

        try {
            $this->invokeExecuteStatement($driver, $statement);
            self::fail('Expected EXECUTION_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testExecuteUnknownOutcomePoisonsDriverDuringTransaction(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('beginTransaction')->willReturn(true);

        $driver = $this->driver($pdo);
        $driver->beginTransaction();

        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())
            ->method('execute')
            ->willThrowException(
                $this->pdoException('connection lost without SQLSTATE')
            );

        try {
            $this->invokeExecuteStatement($driver, $statement);
            self::fail('Expected EXECUTION_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testKnownSqlErrorDoesNotPoisonDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $driver = $this->driver($pdo);

        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())
            ->method('execute')
            ->willThrowException(
                $this->pdoException('unique violation', '23505')
            );

        try {
            $this->invokeExecuteStatement($driver, $statement);
            self::fail('Expected the original SQL exception.');
        } catch (PDOException $exception) {
            self::assertNotInstanceOf(
                ClinicTransactionOutcomeException::class,
                $exception
            );
        }

        self::assertTrue($driver->canReconnect());
    }

    public function testPrepareConnectionFailurePoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('prepare')
            ->willThrowException(
                $this->pdoException('connection lost', '08006')
            );

        $driver = $this->driver($pdo);

        try {
            $driver->prepare('SELECT 1');
            self::fail('Expected CONNECTION_UNUSABLE.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::CONNECTION_UNUSABLE,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testPrepareKnownSqlErrorDoesNotPoisonDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('prepare')
            ->willThrowException(
                $this->pdoException('syntax error', '42601')
            );

        $driver = $this->driver($pdo);

        try {
            $driver->prepare('SELCT 1');
            self::fail('Expected the original SQL exception.');
        } catch (PDOException $exception) {
            self::assertNotInstanceOf(
                ClinicTransactionOutcomeException::class,
                $exception
            );
        }

        self::assertTrue($driver->canReconnect());
    }

    public function testExecuteDetectsSqlStateInNestedException(): void
    {
        $pdo = $this->createMock(PDO::class);
        $driver = $this->driver($pdo);

        $originalFailure = $this->pdoException(
            'connection lost',
            '08006'
        );

        $wrappedFailure = $this->pdoException(
            'wrapped database failure',
            null,
            $originalFailure
        );

        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())
            ->method('execute')
            ->willThrowException($wrappedFailure);

        try {
            $this->invokeExecuteStatement($driver, $statement);
            self::fail('Expected EXECUTION_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testPrepareQueryExceptionWithConnectionFailurePoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('prepare')
            ->willThrowException(
                $this->pdoException('connection lost', '08006')
            );

        $driver = $this->driver($pdo);

        try {
            $driver->prepare('SELECT 1');
            self::fail('Expected CONNECTION_UNUSABLE.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::CONNECTION_UNUSABLE,
                $exception->outcome
            );
        }
    }

    public function testExecuteQueryExceptionWithConnectionFailurePoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $driver = $this->driver($pdo);

        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())
            ->method('execute')
            ->willThrowException(
                $this->queryException('connection lost', '08006')
            );

        try {
            $this->invokeExecuteStatement($driver, $statement);
            self::fail('Expected EXECUTION_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testExecuteQueryExceptionWithKnownSqlErrorDoesNotPoisonDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $driver = $this->driver($pdo);

        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())
            ->method('execute')
            ->willThrowException(
                $this->queryException('unique violation', '23505')
            );

        $failure = null;

        try {
            $this->invokeExecuteStatement($driver, $statement);
        } catch (QueryException $exception) {
            $failure = $exception;
        }

        self::assertInstanceOf(QueryException::class, $failure);

        $wrappedException = $failure->getPrevious();

        self::assertInstanceOf(QueryException::class, $wrappedException);

        $rootCause = $wrappedException->getPrevious();

        self::assertInstanceOf(PDOException::class, $rootCause);
        self::assertSame('23505', $rootCause->errorInfo[0] ?? null);
        self::assertTrue($driver->canReconnect());
    }

    public function testExecuteQueryExceptionWithoutSqlStatePoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $driver = $this->driver($pdo);

        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())
            ->method('execute')
            ->willThrowException(
                $this->queryException('unknown database failure')
            );

        try {
            $this->invokeExecuteStatement($driver, $statement);
            self::fail('Expected EXECUTION_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testExecKnownSqlErrorDoesNotPoisonDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('exec')
            ->with('INSERT INTO test_table (id) VALUES (1)')
            ->willThrowException(
                $this->pdoException('unique violation', '23505')
            );

        $driver = $this->driver($pdo);

        try {
            $driver->exec('INSERT INTO test_table (id) VALUES (1)');
            self::fail('Expected the SQL exception.');
        } catch (PDOException $exception) {
            self::assertNotInstanceOf(
                ClinicTransactionOutcomeException::class,
                $exception
            );
        }

        self::assertTrue($driver->canReconnect());
    }

    public function testExecConnectionFailurePoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('exec')
            ->with('UPDATE test_table SET value = 1')
            ->willThrowException(
                $this->pdoException('connection lost', '08006')
            );

        $driver = $this->driver($pdo);

        try {
            $driver->exec('UPDATE test_table SET value = 1');
            self::fail('Expected EXECUTION_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }

    public function testExecUnknownOutcomePoisonsDriver(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())
            ->method('exec')
            ->with('UPDATE test_table SET value = 1')
            ->willThrowException(
                $this->pdoException('connection lost without SQLSTATE')
            );

        $driver = $this->driver($pdo);

        try {
            $driver->exec('UPDATE test_table SET value = 1');
            self::fail('Expected EXECUTION_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($driver->canReconnect());
    }
}