<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ClinicOperationsService;
use App\Service\ClinicTransactionOutcomeException as Outcome;
use Cake\Database\Connection;
use Cake\Database\Driver\Postgres;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class ClinicOperationsCommitBehaviorTest extends TestCase
{
    public function testBeginFailureDoesNotRunCallback(): void
    {
        [$connection, $driver] = $this->connectionMock([false, false, false, false]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(false);
        $driver->expects(self::never())->method('commitTransaction');
        $driver->expects(self::once())->method('rollbackTransaction')->willReturn(true);
        $calls = 0;

        try {
            $this->invokeWrapper($connection, static function () use (&$calls): array {
                $calls++;

                return ['id' => 1];
            });
            self::fail('An unconfirmed begin must fail.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame(Outcome::BEGIN_FAILED, $exception->getMessage());
        }

        self::assertSame(0, $calls);
    }

    public function testBeginExceptionIsClassifiedAndDoesNotRetry(): void
    {
        [$connection, $driver] = $this->connectionMock([false, false]);
        $error = new RuntimeException('synthetic begin failure');
        $driver->expects(self::once())->method('beginTransaction')->willThrowException($error);
        $driver->expects(self::never())->method('commitTransaction');
        $driver->expects(self::never())->method('rollbackTransaction');
        $calls = 0;

        try {
            $this->invokeWrapper($connection, static function () use (&$calls): array {
                $calls++;

                return ['id' => 1];
            });
            self::fail('A failed begin must fail.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::BEGIN_FAILED, $exception->outcome);
            self::assertSame($error, $exception->getPrevious());
        }

        self::assertSame(0, $calls);
    }

    /**
     * @dataProvider failedBeginWithActiveTransactionCases
     */
    public function testFailedBeginClosesActiveTransactionOrReportsUnknown(
        bool $throwOnBegin,
        string $rollbackResult,
        string $expectedOutcome
    ): void {
        $active = false;
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'commitTransaction', 'rollbackTransaction', 'inTransaction'])
            ->getMock();
        $driver->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $beginError = new RuntimeException('synthetic begin failure');
        $driver->expects(self::once())->method('beginTransaction')
            ->willReturnCallback(static function () use (&$active, $throwOnBegin, $beginError): bool {
                $active = true;
                if ($throwOnBegin) {
                    throw $beginError;
                }

                return false;
            });
        $driver->expects(self::never())->method('commitTransaction');
        $driver->expects(self::once())->method('rollbackTransaction')
            ->willReturnCallback(static function () use (&$active, $rollbackResult): bool {
                if ($rollbackResult === 'throw') {
                    throw new RuntimeException('synthetic rollback failure');
                }
                if ($rollbackResult === 'false') {
                    return false;
                }
                if ($rollbackResult === 'closed') {
                    $active = false;
                }

                return true;
            });
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('begin')->willReturnCallback(
            static function () use ($driver): void {
                $driver->beginTransaction();
            }
        );

        $connection->method('rollback')->willReturnCallback(
            static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            }
        );
        $connection->method('inTransaction')->willReturn(false);
        $calls = 0;

        try {
            $this->invokeWrapper($connection, static function () use (&$calls): array {
                $calls++;

                return ['id' => 1];
            });
            self::fail('A failed begin must not return success.');
        } catch (Outcome $exception) {
            self::assertSame($expectedOutcome, $exception->outcome);
            if ($throwOnBegin) {
                self::assertSame($beginError, $exception->getPrevious());
            }
        }
        self::assertSame(0, $calls);
        self::assertSame($rollbackResult !== 'closed', $active);
    }

    public static function failedBeginWithActiveTransactionCases(): array
    {
        return [
            [false, 'closed', Outcome::ROLLED_BACK],
            [true, 'closed', Outcome::ROLLED_BACK],
            [false, 'false', Outcome::ROLLBACK_UNKNOWN],
            [true, 'false', Outcome::ROLLBACK_UNKNOWN],
            [false, 'throw', Outcome::ROLLBACK_UNKNOWN],
            [true, 'throw', Outcome::ROLLBACK_UNKNOWN],
            [false, 'active', Outcome::ROLLBACK_UNKNOWN],
            [true, 'active', Outcome::ROLLBACK_UNKNOWN],
        ];
    }

    /**
     * @dataProvider transactionStateSources
     */
    public function testBeginFailureWithUnverifiableTransactionStateIsUnknown(string $stateSource): void
    {
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'commitTransaction', 'rollbackTransaction', 'inTransaction'])
            ->getMock();
        $checks = 0;
        $driver->method('inTransaction')->willReturnCallback(static function () use (&$checks, $stateSource): bool {
            if ($checks++ === 0 || $stateSource !== 'driver') {
                return false;
            }
            throw new RuntimeException('synthetic state check failure');
        });
        $beginError = new RuntimeException('synthetic begin failure');
        $driver->expects(self::once())->method('beginTransaction')->willThrowException($beginError);
        $driver->expects(self::never())->method('commitTransaction');
        $driver->expects(self::never())->method('rollbackTransaction');
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('begin')->willReturnCallback(
            static function () use ($driver): void {
                $driver->beginTransaction();
            }
        );

        $connection->method('rollback')->willReturnCallback(
            static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            }
        );
        $connectionChecks = 0;
        $connection->method('inTransaction')->willReturnCallback(
            static function () use (&$connectionChecks, $stateSource): bool {
                if ($connectionChecks++ === 0 || $stateSource !== 'connection') {
                    return false;
                }
                throw new RuntimeException('synthetic connection state check failure');
            }
        );

        try {
            $this->invokeWrapper($connection, static fn(): array => ['id' => 1]);
            self::fail('An unverifiable transaction state must not be reported as a clean begin failure.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLBACK_UNKNOWN, $exception->outcome);
            self::assertSame($beginError, $exception->getPrevious());
        }
    }

    public static function transactionStateSources(): array
    {
        return [['driver'], ['connection']];
    }

    public function testBeginFailureWithConnectionOnlyActiveReportsUnknownIfRollbackFails(): void
    {
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'commitTransaction', 'rollbackTransaction', 'inTransaction'])
            ->getMock();
        $driver->method('inTransaction')->willReturn(false);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(false);
        $driver->expects(self::never())->method('commitTransaction');
        $driver->expects(self::once())->method('rollbackTransaction')->willReturn(false);
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('begin')->willReturnCallback(
            static function () use ($driver): void {
                $driver->beginTransaction();
            }
        );

        $connection->method('rollback')->willReturnCallback(
            static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            }
        );
        $connection->method('inTransaction')->willReturnOnConsecutiveCalls(false, true, true);

        try {
            $this->invokeWrapper($connection, static fn(): array => ['id' => 1]);
            self::fail('An unconfirmed rollback must not be reported as a clean begin failure.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLBACK_UNKNOWN, $exception->outcome);
        }
    }

    public function testBeginConfirmationFailureRollsBackActiveDriverTransaction(): void
    {
        $active = false;
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'commitTransaction', 'rollbackTransaction', 'inTransaction'])
            ->getMock();
        $driver->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $driver->expects(self::once())->method('beginTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = true;

                return true;
            });
        $driver->expects(self::once())->method('rollbackTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = false;

                return true;
            });
        $driver->expects(self::never())->method('commitTransaction');
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('begin')->willReturnCallback(
            static function () use ($driver): void {
                $driver->beginTransaction();
            }
        );

        $connection->method('rollback')->willReturnCallback(
            static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            }
        );
        $connection->method('inTransaction')->willReturnOnConsecutiveCalls(false, false, false, false);
        $calls = 0;

        try {
            $this->invokeWrapper($connection, static function () use (&$calls): array {
                $calls++;

                return ['id' => 1];
            });
            self::fail('An unconfirmed begin must not return success.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame(Outcome::BEGIN_FAILED, $exception->getMessage());
        }
        self::assertFalse($active);
        self::assertSame(0, $calls);
    }

    public function testSuccessfulCallbackCommitsOnceAndReturnsOnlyAfterConfirmation(): void
    {
        [$connection, $driver] = $this->connectionMock([false, true, true, true, false]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(true);
        $driver->expects(self::once())->method('commitTransaction')->willReturn(true);
        $driver->expects(self::never())->method('rollbackTransaction');
        $calls = 0;

        $result = $this->invokeWrapper($connection, static function () use (&$calls): array {
            $calls++;

            return ['id' => 1];
        });

        self::assertSame(['id' => 1], $result);
        self::assertSame(1, $calls);
    }

    public function testCallbackFailureIsReportedOnlyAfterConfirmedRollback(): void
    {
        [$connection, $driver] = $this->connectionMock([false, true, true, false]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(true);
        $driver->expects(self::once())->method('rollbackTransaction')->willReturn(true);
        $driver->expects(self::never())->method('commitTransaction');
        $error = new RuntimeException('synthetic callback failure');
        $calls = 0;

        try {
            $this->invokeWrapper($connection, static function () use (&$calls, $error): array {
                $calls++;
                throw $error;
            });
            self::fail('Expected callback failure.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame($error->getMessage(), $exception->getMessage());
            self::assertSame($error, $exception->getPrevious());
        }

        self::assertSame(1, $calls);
    }

    public function testCommitFalseIsUnknownAndNeverTriggersRollbackOrRetry(): void
    {
        [$connection, $driver] = $this->connectionMock([false, true, true, true]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(true);
        $driver->expects(self::once())->method('commitTransaction')->willReturn(false);
        $driver->expects(self::never())->method('rollbackTransaction');
        $calls = 0;

        try {
            $this->invokeWrapper($connection, static function () use (&$calls): array {
                $calls++;

                return ['id' => 1];
            });
            self::fail('An unconfirmed commit must not return success.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::COMMIT_UNKNOWN, $exception->outcome);
        }

        self::assertSame(1, $calls);
    }

    public function testConnectionLossDuringCommitIsUnknownWithoutReplay(): void
    {
        [$connection, $driver] = $this->connectionMock([false, true, true, true]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(true);
        $error = new RuntimeException('synthetic connection loss at commit');
        $driver->expects(self::once())->method('commitTransaction')->willThrowException($error);
        $driver->expects(self::never())->method('rollbackTransaction');
        $businessWrites = 0;

        try {
            $this->invokeWrapper($connection, static function () use (&$businessWrites): array {
                $businessWrites++;

                return ['id' => 1];
            });
            self::fail('A lost commit response must not return success.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::COMMIT_UNKNOWN, $exception->outcome);
            self::assertSame($error, $exception->getPrevious());
        }

        self::assertSame(1, $businessWrites);
    }

    public function testCommitWithTransactionStillActiveIsUnknown(): void
    {
        [$connection, $driver] = $this->connectionMock([false, true, true, true, true]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(true);
        $driver->expects(self::once())->method('commitTransaction')->willReturn(true);
        $driver->expects(self::never())->method('rollbackTransaction');

        try {
            $this->invokeWrapper($connection, static fn(): array => ['id' => 1]);
            self::fail('An active transaction after commit is not confirmed.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::COMMIT_UNKNOWN, $exception->outcome);
        }
    }

    public function testRollbackFalseIsUnknownAndCallbackIsNotRetried(): void
    {
        [$connection, $driver] = $this->connectionMock([false, true, true]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(true);
        $driver->expects(self::once())->method('rollbackTransaction')->willReturn(false);
        $driver->expects(self::never())->method('commitTransaction');
        $calls = 0;

        try {
            $this->invokeWrapper($connection, static function () use (&$calls): array {
                $calls++;
                throw new RuntimeException('synthetic callback failure');
            });
            self::fail('An unconfirmed rollback must be surfaced as unknown.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLBACK_UNKNOWN, $exception->outcome);
        }

        self::assertSame(1, $calls);
    }

    public function testRollbackExceptionIsUnknown(): void
    {
        [$connection, $driver] = $this->connectionMock([false, true, true]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(true);
        $driver->expects(self::once())->method('rollbackTransaction')
            ->willThrowException(new RuntimeException('synthetic rollback disconnect'));
        $driver->expects(self::never())->method('commitTransaction');

        try {
            $this->invokeWrapper(
                $connection,
                static fn(): array => throw new RuntimeException('synthetic callback failure')
            );
            self::fail('A failed rollback must be surfaced as unknown.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLBACK_UNKNOWN, $exception->outcome);
        }
    }

    public function testRollbackSuccessWithTransactionStillActiveIsUnknown(): void
    {
        [$connection, $driver] = $this->connectionMock([false, true, true, true]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(true);
        $driver->expects(self::once())->method('rollbackTransaction')->willReturn(true);
        $driver->expects(self::never())->method('commitTransaction');

        try {
            $this->invokeWrapper(
                $connection,
                static fn(): array => throw new RuntimeException('synthetic callback failure')
            );
            self::fail('An active transaction after rollback is not confirmed.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLBACK_UNKNOWN, $exception->outcome);
        }
    }

    public function testAuditFailureRollsBackAndNeverCommits(): void
    {
        [$connection, $driver] = $this->connectionMock([false, true, true, true, true, false]);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(true);
        $driver->expects(self::once())->method('rollbackTransaction')->willReturn(true);
        $driver->expects(self::never())->method('commitTransaction');
        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);
        $auditTable->expects(self::once())->method('newEntity')->willReturn($this->createMock(EntityInterface::class));
        $auditTable->expects(self::once())->method('saveOrFail')
            ->willThrowException(new RuntimeException('synthetic audit insert failure'));

        try {
            $this->invokeWrapper($connection, static function (Connection $active, $writer): array {
                $writer->log($active, 1, 'synthetic', 'QueueEntry', 42, [], null);

                return ['id' => 42];
            }, $auditTable);
            self::fail('An audit failure must abort the unit of work.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame('synthetic audit insert failure', $exception->getMessage());
        }
    }

    public function testExistingTransactionIsRejectedBeforeCallback(): void
    {
        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['begin', 'commit', 'rollback', 'inTransaction', 'getWriteDriver'])
            ->getMock();
        $connection->method('inTransaction')->willReturn(true);
        $connection->expects(self::never())->method('begin');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::never())->method('rollback');
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::never())->method('get');
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'transactionalWithAudit');
        $calls = 0;

        try {
            $method->invoke($service, $connection, static function () use (&$calls): array {
                $calls++;

                return ['id' => 1];
            });
            self::fail('Expected existing transaction to be rejected.');
        } catch (RuntimeException $exception) {
            self::assertSame('TRANSACTION_ALREADY_ACTIVE', $exception->getMessage());
        }

        self::assertSame(0, $calls);
    }

    private function connectionMock(array $driverStates): array
    {
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'enabled',
                'beginTransaction',
                'commitTransaction',
                'rollbackTransaction',
                'inTransaction',
            ])
            ->getMock();

        $driver->method('enabled')->willReturn(true);
        $driver->method('inTransaction')
            ->willReturnOnConsecutiveCalls(...$driverStates);

        $connection = new Connection([
            'driver' => $driver,
        ]);

        return [$connection, $driver];
    }

    private function invokeWrapper(Connection $connection, callable $callback, ?Table $auditTable = null): mixed
    {
        $auditTable ??= $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::once())->method('get')->with('AuditLogs')->willReturn($auditTable);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'transactionalWithAudit');

        return $method->invoke($service, $connection, $callback);
    }
}
