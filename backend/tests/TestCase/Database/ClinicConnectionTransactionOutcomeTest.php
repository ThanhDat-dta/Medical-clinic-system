<?php
declare(strict_types=1);

namespace App\Test\TestCase\Database;

use App\Database\ClinicConnection;
use App\Database\ClinicPostgresDriver;
use App\Service\ClinicTransactionOutcomeException;
use Cake\Database\Driver;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

final class ClinicConnectionTransactionOutcomeTest extends TestCase
{
    private function connection(PDO $pdo): ClinicConnection
    {
        $driver = new ClinicPostgresDriver();

        $property = new ReflectionProperty(Driver::class, 'pdo');
        $property->setValue($driver, $pdo);

        return new ClinicConnection([
            'name' => 'clinic_transaction_test',
            'driver' => $driver,
        ]);
    }

    private function transactionStarted(ClinicConnection $connection): bool
    {
        $property = new ReflectionProperty(ClinicConnection::class, '_transactionStarted');

        return $property->getValue($connection);
    }

    private function assertSavepointFailurePoisonsDriver(
        string $operation
    ): void {
        $pdo = $this->createMock(PDO::class);

        $pdo->expects(self::once())
            ->method('prepare')
            ->willThrowException(
                new RuntimeException('savepoint state unknown')
            );

        $connection = $this->connection($pdo);
        $driver = $connection->getWriteDriver();

        self::assertInstanceOf(ClinicPostgresDriver::class, $driver);

        try {
            match ($operation) {
                'create' => $connection->createSavePoint('clinic_sp_test'),
                'release' => $connection->releaseSavePoint('clinic_sp_test'),
                'rollback' => $connection->rollbackSavepoint('clinic_sp_test'),
                default => throw new RuntimeException('Invalid test operation'),
            };

            self::fail('Expected savepoint failure.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $exception->outcome
            );
        }

        try {
            $driver->assertUsable();
            self::fail('Expected poisoned driver to reject further use.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $exception->outcome
            );
        }
    }

    public function testCommitFailureDoesNotRunAfterCommitCallback(): void
    {
        $state = (object)['active' => false];
        $pdo = $this->createMock(PDO::class);

        $pdo->method('inTransaction')->willReturnCallback(
            static fn(): bool => $state->active
        );
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use ($state): bool {
                $state->active = true;
                return true;
            }
        );
        $pdo->expects(self::once())
            ->method('commit')
            ->willThrowException(new RuntimeException('commit outcome unknown'));
        $pdo->expects(self::never())->method('rollBack');

        $connection = $this->connection($pdo);
        $callbackCalled = false;

        $connection->begin();
        $connection->afterCommit(
            static function () use (&$callbackCalled): void {
                $callbackCalled = true;
            }
        );

        try {
            $connection->commit();
            self::fail('Expected COMMIT_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($callbackCalled);
        self::assertFalse($this->transactionStarted($connection));
    }

    public function testRollbackFailureClearsAfterCommitCallback(): void
    {
        $state = (object)['active' => false];
        $pdo = $this->createMock(PDO::class);

        $pdo->method('inTransaction')->willReturnCallback(
            static fn(): bool => $state->active
        );
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use ($state): bool {
                $state->active = true;
                return true;
            }
        );
        $pdo->expects(self::once())
            ->method('rollBack')
            ->willThrowException(new RuntimeException('rollback outcome unknown'));
        $pdo->expects(self::never())->method('commit');

        $connection = $this->connection($pdo);
        $callbackCalled = false;

        $connection->begin();
        $connection->afterCommit(
            static function () use (&$callbackCalled): void {
                $callbackCalled = true;
            }
        );

        try {
            $connection->rollback();
            self::fail('Expected ROLLBACK_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($callbackCalled);
        self::assertFalse($this->transactionStarted($connection));
    }

    public function testTransactionalCommitFailureDoesNotAttemptRollback(): void
    {
        $state = (object)['active' => false];
        $pdo = $this->createMock(PDO::class);

        $pdo->method('inTransaction')->willReturnCallback(
            static fn(): bool => $state->active
        );
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use ($state): bool {
                $state->active = true;
                return true;
            }
        );
        $pdo->expects(self::once())
            ->method('commit')
            ->willThrowException(new RuntimeException('commit outcome unknown'));
        $pdo->expects(self::never())->method('rollBack');

        $connection = $this->connection($pdo);

        try {
            $connection->transactional(static fn() => 'completed');
            self::fail('Expected COMMIT_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $exception) {
            self::assertSame(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $exception->outcome
            );
        }

        self::assertFalse($this->transactionStarted($connection));
    }

    public function testAfterCommitDoesNotExecuteNewCallbackAfterAmbiguousCommit(): void
    {
        $state = (object)['active' => false];
        $pdo = $this->createMock(PDO::class);

        $pdo->method('inTransaction')->willReturnCallback(
            static fn(): bool => $state->active
        );
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use ($state): bool {
                $state->active = true;
                return true;
            }
        );
        $pdo->expects(self::once())
            ->method('commit')
            ->willThrowException(new RuntimeException('commit outcome unknown'));
        $pdo->expects(self::never())->method('rollBack');

        $connection = $this->connection($pdo);
        $callbackExecuted = false;

        $connection->begin();

        try {
            $connection->commit();
            self::fail('Expected COMMIT_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $failure->outcome
            );
        }

        try {
            $connection->afterCommit(
                static function () use (&$callbackExecuted): void {
                    $callbackExecuted = true;
                }
            );
            self::fail('Expected afterCommit to reject poisoned driver.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $failure->outcome
            );
        }

        self::assertFalse($callbackExecuted);
    }

    public function testAfterCommitDoesNotExecuteNewCallbackAfterAmbiguousRollback(): void
    {
        $state = (object)['active' => false];
        $pdo = $this->createMock(PDO::class);

        $pdo->method('inTransaction')->willReturnCallback(
            static fn(): bool => $state->active
        );
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use ($state): bool {
                $state->active = true;
                return true;
            }
        );
        $pdo->expects(self::once())
            ->method('rollBack')
            ->willThrowException(new RuntimeException('rollback outcome unknown'));
        $pdo->expects(self::never())->method('commit');

        $connection = $this->connection($pdo);
        $callbackExecuted = false;

        $connection->begin();

        try {
            $connection->rollback();
            self::fail('Expected ROLLBACK_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $failure->outcome
            );
        }

        try {
            $connection->afterCommit(
                static function () use (&$callbackExecuted): void {
                    $callbackExecuted = true;
                }
            );
            self::fail('Expected afterCommit to reject poisoned driver.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $failure->outcome
            );
        }

        self::assertFalse($callbackExecuted);
    }

    public function testAfterCommitRejectsCallbackAfterDirectDriverCommitFailure(): void
    {
        $state = (object)['active' => false];
        $pdo = $this->createMock(PDO::class);

        $pdo->method('inTransaction')->willReturnCallback(
            static fn(): bool => $state->active
        );
        $pdo->method('beginTransaction')->willReturnCallback(
            static function () use ($state): bool {
                $state->active = true;
                return true;
            }
        );
        $pdo->expects(self::once())
            ->method('commit')
            ->willThrowException(new RuntimeException('commit outcome unknown'));
        $pdo->expects(self::never())->method('rollBack');

        $connection = $this->connection($pdo);
        $driver = $connection->getWriteDriver();
        $callbackExecuted = false;

        self::assertTrue($driver->beginTransaction());

        try {
            $driver->commitTransaction();
            self::fail('Expected COMMIT_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $failure->outcome
            );
        }

        try {
            $connection->afterCommit(
                static function () use (&$callbackExecuted): void {
                    $callbackExecuted = true;
                }
            );
            self::fail('Expected afterCommit to reject poisoned driver.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::COMMIT_UNKNOWN,
                $failure->outcome
            );
        }

        self::assertFalse($callbackExecuted);
    }

    public function testCreateSavePointFailurePoisonsDriver(): void
    {
        $this->assertSavepointFailurePoisonsDriver('create');
    }

    public function testReleaseSavePointFailurePoisonsDriver(): void
    {
        $this->assertSavepointFailurePoisonsDriver('release');
    }

    public function testRollbackSavepointFailurePoisonsDriver(): void
    {
        $this->assertSavepointFailurePoisonsDriver('rollback');
    }

    public function testConnectionBeginUnknownDoesNotMarkTransactionStarted(): void
    {
        $pdo = $this->createMock(PDO::class);

        $pdo->method('inTransaction')->willReturn(false);
        $pdo->expects(self::once())
            ->method('beginTransaction')
            ->willThrowException(new RuntimeException('begin outcome unknown'));

        $connection = $this->connection($pdo);
        $driver = $connection->getWriteDriver();

        self::assertInstanceOf(ClinicPostgresDriver::class, $driver);

        try {
            $connection->begin();
            self::fail('Expected ROLLBACK_UNKNOWN.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $failure->outcome
            );
        }

        self::assertFalse($this->transactionStarted($connection));
        self::assertFalse($driver->canReconnect());

        try {
            $driver->assertUsable();
            self::fail('Expected poisoned driver to reject further use.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::ROLLBACK_UNKNOWN,
                $failure->outcome
            );
        }
    }

    public function testNestedBeginSavepointFailurePoisonsDriver(): void
    {
        $state = (object)['active' => false];
        $pdo = $this->createMock(PDO::class);

        $pdo->method('inTransaction')->willReturnCallback(
            static fn(): bool => $state->active
        );

        $pdo->expects(self::once())
            ->method('beginTransaction')
            ->willReturnCallback(
                static function () use ($state): bool {
                    $state->active = true;

                    return true;
                }
            );

        $pdo->expects(self::once())
            ->method('prepare')
            ->willThrowException(
                new RuntimeException('nested savepoint outcome unknown')
            );

        $connection = $this->connection($pdo);
        $driver = $connection->getWriteDriver();

        self::assertInstanceOf(ClinicPostgresDriver::class, $driver);

        $connection->enableSavePoints();

        $connection->begin();

        try {
            $connection->begin();
            self::fail('Expected nested savepoint failure.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $failure->outcome
            );
        }

        self::assertTrue($this->transactionStarted($connection));
        self::assertFalse($driver->canReconnect());

        try {
            $driver->assertUsable();
            self::fail('Expected poisoned driver to reject further use.');
        } catch (ClinicTransactionOutcomeException $failure) {
            self::assertSame(
                ClinicTransactionOutcomeException::EXECUTION_UNKNOWN,
                $failure->outcome
            );
        }
    }
}