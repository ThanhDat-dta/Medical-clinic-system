<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ClinicOperationsService;
use App\Service\ClinicTransactionOutcomeException as Outcome;
use Cake\Database\Connection;
use Cake\Database\Driver\Postgres;
use Cake\Database\Exception\QueryException;
use Cake\Database\StatementInterface;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PDOException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class ClinicOperationsIdempotencyErrorTest extends TestCase
{
    public function testUnclassifiedUniqueViolationIsPropagated(): void
    {
        $error = new QueryException('synthetic query', new PDOException('unique violation', 23505));

        try {
            $this->invokeIdempotentWithError($error);
            self::fail('Expected the original database error.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame($error, $exception->getPrevious());
        }
    }

    public function testOtherDatabaseErrorIsNotReportedAsConflict(): void
    {
        $error = new QueryException('synthetic query', new PDOException('foreign key violation', 23503));

        try {
            $this->invokeIdempotentWithError($error);
            self::fail('Expected the original database error.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame($error, $exception->getPrevious());
        }
    }

    /**
     * @dataProvider invalidUpdateCounts
     */
    public function testInvalidIdempotencyUpdateRollsBackInsteadOfReturningSuccess(int|string $updatedRows): void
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
        $driver->expects(self::never())->method('commitTransaction');
        $driver->expects(self::once())->method('rollbackTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = false;

                return true;
            });
        $insert = $this->createStub(StatementInterface::class);
        $insert->method('rowCount')->willReturn(1);
        $select = $this->createStub(StatementInterface::class);
        $select->method('fetch')->willReturn([
            'id' => 17,
            'request_hash' => hash('sha256', '{"previous_check_in_id":42}'),
            'resource_id' => null,
        ]);
        $update = $this->createStub(StatementInterface::class);
        $updateError = new RuntimeException('synthetic idempotency update failure');
        if ($updatedRows === 'rowcount') {
            $update->method('rowCount')->willThrowException($updateError);
        } elseif (is_int($updatedRows)) {
            $update->method('rowCount')->willReturn($updatedRows);
        }
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                return $active;
            });

        $connection->method('begin')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->beginTransaction();
            });

        $connection->method('commit')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->commitTransaction();
            });

        $connection->method('rollback')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            });
        $statements = [$insert, $select, $update];
        $executeCalls = 0;
        $connection->expects(self::exactly(3))->method('execute')
            ->willReturnCallback(static function () use (&$executeCalls, $statements, $updatedRows, $updateError) {
                if ($executeCalls === 2 && $updatedRows === 'execute') {
                    throw $updateError;
                }

                return $statements[$executeCalls++];
            });
        $table = $this->createStub(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturn($table);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'runIdempotent');
        $calls = 0;

        try {
            $method->invoke(
                $service,
                'readmission',
                1,
                'synthetic-key',
                ['previous_check_in_id' => 42],
                'QueueEntry',
                static function () use (&$calls): array {
                    $calls++;

                    return ['id' => 123];
                }
            );
            self::fail('An unconfirmed idempotency result must not commit.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame(
                is_string($updatedRows) ? $updateError->getMessage() : 'IDEMPOTENCY_RESULT_UPDATE_FAILED',
                $exception->getMessage()
            );
            if (is_string($updatedRows)) {
                self::assertSame($updateError, $exception->getPrevious());
            }
        }
        self::assertSame(1, $calls);
    }

    public static function invalidUpdateCounts(): array
    {
        return [[0], [2], ['rowcount'], ['execute']];
    }

    public function testSuccessfulIdempotencyUpdateCommitsAndReplayDoesNotRepeatCallback(): void
    {
        $active = false;
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'commitTransaction', 'rollbackTransaction', 'inTransaction'])
            ->getMock();
        $driver->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $driver->expects(self::exactly(2))->method('beginTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = true;

                return true;
            });
        $driver->expects(self::exactly(2))->method('commitTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = false;

                return true;
            });
        $driver->expects(self::never())->method('rollbackTransaction');
        $insert = $this->createStub(StatementInterface::class);
        $insert->method('rowCount')->willReturn(1);
        $existing = $this->createStub(StatementInterface::class);
        $existing->method('rowCount')->willReturn(0);
        $hash = hash('sha256', '{"previous_check_in_id":42}');
        $initialRow = $this->createStub(StatementInterface::class);
        $initialRow->method('fetch')->willReturn([
            'id' => 17, 'request_hash' => $hash, 'resource_id' => null,
        ]);
        $replayRow = $this->createStub(StatementInterface::class);
        $replayRow->method('fetch')->willReturn([
            'id' => 17, 'request_hash' => $hash, 'resource_id' => 123, 'resource_type' => 'QueueEntry',
        ]);
        $update = $this->createStub(StatementInterface::class);
        $update->method('rowCount')->willReturn(1);
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                return $active;
            });

        $connection->method('begin')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->beginTransaction();
            });

        $connection->method('commit')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->commitTransaction();
            });

        $connection->method('rollback')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            });
        $connection->expects(self::exactly(5))->method('execute')
            ->willReturnOnConsecutiveCalls($insert, $initialRow, $update, $existing, $replayRow);
        $table = $this->createStub(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturn($table);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'runIdempotent');
        $calls = 0;
        $callback = static function () use (&$calls): array {
            $calls++;

            return ['id' => 123];
        };
        $arguments = ['readmission', 1, 'synthetic-key', ['previous_check_in_id' => 42], 'QueueEntry', $callback];

        self::assertSame(
            ['id' => 123, 'resource_type' => 'QueueEntry', 'replayed' => false],
            $method->invoke($service, ...$arguments)
        );
        self::assertSame(
            ['id' => 123, 'resource_type' => 'QueueEntry', 'replayed' => true],
            $method->invoke($service, ...$arguments)
        );
        self::assertSame(1, $calls);
    }

    public function testLateArrivalDeferralReplaysTheRecordedDecisionWithoutRepeatingWork(): void
    {
        $active = false;
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'commitTransaction', 'rollbackTransaction', 'inTransaction'])
            ->getMock();
        $driver->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $driver->expects(self::exactly(2))->method('beginTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = true;

                return true;
            });
        $driver->expects(self::exactly(2))->method('commitTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = false;

                return true;
            });
        $driver->expects(self::never())->method('rollbackTransaction');

        $row = null;
        $queries = [];
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                return $active;
            });

        $connection->method('begin')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->beginTransaction();
            });

        $connection->method('commit')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->commitTransaction();
            });

        $connection->method('rollback')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            });
        $connection->expects(self::exactly(5))->method('execute')->willReturnCallback(
            function (string $sql, array $params = []) use (&$row, &$queries): StatementInterface {
                $queries[] = $sql;
                $statement = $this->createStub(StatementInterface::class);
                if (str_starts_with($sql, 'INSERT INTO clinic_operation_idempotency')) {
                    self::assertSame('late_arrival_defer', $params['operation']);
                    self::assertSame('synthetic-key', $params['key']);
                    if ($row === null) {
                        $row = [
                            'id' => 17,
                            'request_hash' => $params['request_hash'],
                            'resource_id' => null,
                            'resource_type' => null,
                        ];
                        $statement->method('rowCount')->willReturn(1);
                    } else {
                        self::assertSame($row['request_hash'], $params['request_hash']);
                        $statement->method('rowCount')->willReturn(0);
                    }
                } elseif (str_starts_with($sql, 'SELECT * FROM clinic_operation_idempotency')) {
                    self::assertSame('late_arrival_defer', $params['operation']);
                    self::assertSame('synthetic-key', $params['key']);
                    $statement->method('fetch')->willReturn($row);
                } elseif (str_starts_with($sql, 'UPDATE clinic_operation_idempotency')) {
                    self::assertSame(17, $params['id']);
                    self::assertSame(74, $params['resource_id']);
                    self::assertSame('LateArrivalDisposition', $params['resource_type']);
                    $row['resource_id'] = $params['resource_id'];
                    $row['resource_type'] = $params['resource_type'];
                    $statement->method('rowCount')->willReturn(1);
                } else {
                    self::fail('Deferral and replay must not write an appointment, check-in, or queue entry.');
                }

                return $statement;
            }
        );
        $idempotencyTable = $this->createStub(Table::class);
        $idempotencyTable->method('getConnection')->willReturn($connection);
        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);
        $auditEntity = $this->createStub(EntityInterface::class);
        $auditTable->expects(self::once())->method('newEntity')->willReturn($auditEntity);
        $auditTable->expects(self::once())->method('saveOrFail')->willReturn($auditEntity);
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(static function (string $alias) use ($idempotencyTable, $auditTable): Table {
            return $alias === 'AuditLogs' ? $auditTable : $idempotencyTable;
        });
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'runIdempotent');
        $calls = 0;
        $callback = static function (Connection $connection, $audit) use (&$calls): array {
            $calls++;
            $audit->log($connection, 1, 'late_arrival_deferred_to_end_of_day', 'Appointment', 74, [], null);

            return ['id' => 74, 'status' => 'deferred_to_end_of_day'];
        };
        $arguments = [
            'late_arrival_defer',
            1,
            'synthetic-key',
            ['appointment_id' => 74, 'disposition' => 'defer_to_end_of_day', 'reason' => 'Synthetic reason'],
            'LateArrivalDisposition',
            $callback,
        ];

        $initial = $method->invoke($service, ...$arguments);
        $replay = $service->checkInAppointment(
            74,
            1,
            'synthetic-key',
            null,
            'defer_to_end_of_day',
            'Synthetic reason'
        );
        self::assertSame('deferred_to_end_of_day', $initial['status']);
        self::assertSame($initial['status'], $replay['status']);
        self::assertSame(74, $replay['id']);
        self::assertFalse($initial['replayed']);
        self::assertTrue($replay['replayed']);
        self::assertSame(1, $calls);
        self::assertCount(5, $queries);
    }

    /**
     * @dataProvider invalidExistingResults
     */
    public function testInvalidExistingResultNeverReplaysOrRunsCallback(
        string $operation,
        string $expectedType,
        mixed $resourceId,
        ?string $storedType,
        bool $matchingPayload,
        string $expectedError
    ): void {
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
        $driver->expects(self::never())->method('commitTransaction');
        $driver->expects(self::once())->method('rollbackTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = false;

                return true;
            });
        $insert = $this->createStub(StatementInterface::class);
        $insert->method('rowCount')->willReturn(0);
        $select = $this->createStub(StatementInterface::class);
        $select->method('fetch')->willReturn([
            'id' => 17,
            'request_hash' => hash('sha256', $matchingPayload ? '{"previous_check_in_id":42}' : '{}'),
            'resource_id' => $resourceId,
            'resource_type' => $storedType,
        ]);
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                return $active;
            });

        $connection->method('begin')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->beginTransaction();
            });

        $connection->method('commit')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->commitTransaction();
            });

        $connection->method('rollback')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            });
        $connection->expects(self::exactly(2))->method('execute')
            ->willReturnOnConsecutiveCalls($insert, $select);
        $table = $this->createStub(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturn($table);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'runIdempotent');
        $calls = 0;

        try {
            $method->invoke(
                $service,
                $operation,
                1,
                'synthetic-key',
                ['previous_check_in_id' => 42],
                $expectedType,
                static function () use (&$calls): array {
                    $calls++;

                    return ['id' => 123];
                }
            );
            self::fail('An invalid existing result must not replay or repeat business work.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame($expectedError, $exception->getMessage());
        }
        self::assertSame(0, $calls);
    }

    public static function invalidExistingResults(): array
    {
        return [
            ['readmission', 'QueueEntry', null, null, true, 'LEGACY_IDEMPOTENCY_UNVERIFIABLE'],
            ['create_patient', 'Patient', null, 'Patient', true, 'LEGACY_IDEMPOTENCY_UNVERIFIABLE'],
            ['readmission', 'QueueEntry', 123, null, true, 'LEGACY_IDEMPOTENCY_UNVERIFIABLE'],
            ['readmission', 'QueueEntry', 0, 'QueueEntry', true, 'LEGACY_IDEMPOTENCY_UNVERIFIABLE'],
            ['readmission', 'QueueEntry', -1, 'QueueEntry', true, 'LEGACY_IDEMPOTENCY_UNVERIFIABLE'],
            ['readmission', 'QueueEntry', 123, 'Encounter', true, 'IDEMPOTENCY_KEY_REUSED'],
            ['accept_encounter', 'Encounter', 123, 'QueueEntry', true, 'IDEMPOTENCY_KEY_REUSED'],
            ['readmission', 'QueueEntry', 123, 'QueueEntry', false, 'IDEMPOTENCY_KEY_REUSED'],
        ];
    }

    public function testPatientReplayPreservesStoredSnapshot(): void
    {
        $active = false;
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'commitTransaction', 'rollbackTransaction', 'inTransaction'])
            ->getMock();
        $driver->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $driver->method('beginTransaction')->willReturnCallback(static function () use (&$active): bool {
            $active = true;

            return true;
        });
        $driver->expects(self::once())->method('commitTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = false;

                return true;
            });
        $driver->expects(self::never())->method('rollbackTransaction');
        $insert = $this->createStub(StatementInterface::class);
        $insert->method('rowCount')->willReturn(0);
        $select = $this->createStub(StatementInterface::class);
        $select->method('fetch')->willReturn([
            'id' => 17, 'request_hash' => hash('sha256', '[]'),
            'resource_id' => 123, 'resource_type' => 'Patient',
            'result_snapshot' => '[{"id":456}]',
        ]);
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                return $active;
            });

        $connection->method('begin')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->beginTransaction();
            });

        $connection->method('commit')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->commitTransaction();
            });

        $connection->method('rollback')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            });
        $connection->expects(self::exactly(2))->method('execute')
            ->willReturnOnConsecutiveCalls($insert, $select);
        $table = $this->createStub(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturn($table);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'runIdempotent');
        $calls = 0;

        $result = $method->invoke($service, 'create_patient', 1, 'synthetic-key', [], 'Patient', static function () use (&$calls): array {
            $calls++;

            return ['id' => 123];
        });
        self::assertSame([
            'id' => 123,
            'resource_type' => 'Patient',
            'replayed' => true,
            'warning_snapshot_available' => true,
            'possible_duplicates' => [['id' => 456]],
        ], $result);
        self::assertSame(0, $calls);
    }

    public function testInvalidNewResourceIdRollsBackBeforeResultUpdate(): void
    {
        $active = false;
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'commitTransaction', 'rollbackTransaction', 'inTransaction'])
            ->getMock();
        $driver->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $driver->method('beginTransaction')->willReturnCallback(static function () use (&$active): bool {
            $active = true;

            return true;
        });
        $driver->expects(self::never())->method('commitTransaction');
        $driver->expects(self::once())->method('rollbackTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                $active = false;

                return true;
            });
        $insert = $this->createStub(StatementInterface::class);
        $insert->method('rowCount')->willReturn(1);
        $select = $this->createStub(StatementInterface::class);
        $select->method('fetch')->willReturn([
            'id' => 17, 'request_hash' => hash('sha256', '[]'), 'resource_id' => null,
        ]);
        $connection = $this->createMock(Connection::class);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                return $active;
            });

        $connection->method('begin')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->beginTransaction();
            });

        $connection->method('commit')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->commitTransaction();
            });

        $connection->method('rollback')
            ->willReturnCallback(static function () use ($driver): bool {
                return $driver->rollbackTransaction();
            });
        $connection->expects(self::exactly(2))->method('execute')
            ->willReturnOnConsecutiveCalls($insert, $select);
        $table = $this->createStub(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturn($table);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'runIdempotent');

        try {
            $method->invoke(
                $service,
                'readmission',
                1,
                'synthetic-key',
                [],
                'QueueEntry',
                static fn(): array => ['id' => -1]
            );
            self::fail('An invalid resource ID must not be committed.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame('IDEMPOTENCY_RESOURCE_MISSING', $exception->getMessage());
        }
    }

    private function invokeIdempotentWithError(QueryException $error): void
    {
        $connection = $this->createMock(Connection::class);
        $active = false;
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['beginTransaction', 'commitTransaction', 'rollbackTransaction', 'inTransaction'])
            ->getMock();
        $driver->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $driver->method('beginTransaction')->willReturnCallback(static function () use (&$active): bool {
            $active = true;

            return true;
        });
        $driver->method('commitTransaction')->willReturnCallback(static function () use (&$active): bool {
            $active = false;

            return true;
        });
        $driver->method('rollbackTransaction')->willReturnCallback(static function () use (&$active): bool {
            $active = false;

            return true;
        });
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->method('inTransaction')
            ->willReturnCallback(static function () use (&$active): bool {
                return $active;
            });
        $connection->method('begin')->willReturnCallback(static function () use (&$active): void {
            $active = true;
        });
        $connection->method('commit')->willReturnCallback(static function () use (&$active): bool {
            $active = false;

            return true;
        });
        $connection->method('rollback')->willReturnCallback(static function () use (&$active): bool {
            $active = false;

            return true;
        });
        $connection->expects(self::once())->method('execute')->willThrowException($error);
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::exactly(2))
            ->method('get')
            ->with(self::callback(static fn(string $alias): bool => in_array(
                $alias,
                ['ClinicOperationIdempotency', 'AuditLogs'],
                true
            )))
            ->willReturn($table);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);

        $method = new ReflectionMethod(ClinicOperationsService::class, 'runIdempotent');
        $method->invoke(
            $service,
            'readmission',
            1,
            'synthetic-key',
            ['previous_check_in_id' => 42],
            'QueueEntry',
            static fn(): array => ['id' => 1]
        );
    }
}
