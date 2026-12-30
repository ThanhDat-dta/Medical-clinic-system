<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ClinicOperationsService;
use App\Service\ClinicTransactionOutcomeException as Outcome;
use Cake\Database\Connection;
use Cake\Database\Driver\Postgres;
use Cake\Database\StatementInterface;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ClinicOperationsActiveCheckInGuardTest extends TestCase
{
    public function testAppointmentCheckInRejectsExistingActiveCheckInAndRollsBack(): void
    {
        $payload = [
            'appointment_id' => 100,
            'late_arrival_disposition' => null,
            'late_arrival_reason' => null,
        ];

        $hash = hash(
            'sha256',
            json_encode($payload, JSON_THROW_ON_ERROR)
        );

        $this->assertGuardRejectsAndRollsBack(
            operation: 'appointment',
            requestHash: $hash
        );
    }

    public function testWalkInRejectsExistingActiveCheckInAndRollsBack(): void
    {
        $payload = [
            'doctor_id' => 6,
            'doctor_schedule_id' => null,
            'patient_id' => 30,
        ];

        $hash = hash(
            'sha256',
            json_encode($payload, JSON_THROW_ON_ERROR)
        );

        $this->assertGuardRejectsAndRollsBack(
            operation: 'walk_in',
            requestHash: $hash
        );
    }

    private function assertGuardRejectsAndRollsBack(
        string $operation,
        string $requestHash
    ): void {
        $active = false;
        $executedSql = [];
        $rollbackCount = 0;

        $driver = $this->createMock(Postgres::class);

        $driver->method('beginTransaction')
            ->willReturnCallback(function () use (&$active): bool {
                $active = true;
                return true;
            });

        $driver->method('inTransaction')
            ->willReturnCallback(function () use (&$active): bool {
                return $active;
            });

        $driver->method('rollbackTransaction')
            ->willReturnCallback(function () use (
                &$active,
                &$rollbackCount
            ): bool {
                $rollbackCount++;
                $active = false;
                return true;
            });

        $driver->expects(self::never())
            ->method('commitTransaction');

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods([
                'getWriteDriver',
                'inTransaction',
                'begin',
                'rollback',
                'commit',
                'execute',
            ])
            ->getMock();

        $connection->method('getWriteDriver')
            ->willReturn($driver);

        $connection->method('inTransaction')
            ->willReturnCallback(function () use (&$active): bool {
                return $active;
            });

        $connection->method('begin')
            ->willReturnCallback(function () use ($driver): void {
                $driver->beginTransaction();
            });

        $connection->method('rollback')
            ->willReturnCallback(function () use (
                $driver,
                &$active,
                &$rollbackCount
            ): bool {
                return $driver->rollbackTransaction();
            });

        $connection->expects(self::never())
            ->method('commit');

        $connection->method('execute')
            ->willReturnCallback(function (
                string $sql,
                array $params = []
            ) use (
                &$executedSql,
                $operation,
                $requestHash
            ): StatementInterface {
                $executedSql[] = $sql;

                if (str_contains($sql, 'INSERT INTO clinic_operation_idempotency')) {
                    return $this->statement(1);
                }

                if (str_contains($sql, 'FROM clinic_operation_idempotency')) {
                    return $this->statement(1, [
                        'id' => 1,
                        'request_hash' => $requestHash,
                        'resource_id' => null,
                    ]);
                }

                if ($operation === 'appointment') {
                    if (str_contains($sql, 'SELECT doctor_id FROM appointments')) {
                        return $this->statement(1, ['doctor_id' => 6]);
                    }

                    if (str_contains($sql, 'lock_doctor_for_clinic_operation')) {
                        return $this->statement(1, [
                            'employment_status' => 'active',
                        ]);
                    }

                    if (str_contains($sql, 'SELECT patient_id, doctor_id FROM appointments')) {
                        return $this->statement(1, [
                            'patient_id' => 30,
                            'doctor_id' => 6,
                        ]);
                    }
                }

                if (str_contains($sql, 'FROM patients')) {
                    return $this->statement(1, ['id' => 30]);
                }

                if (str_contains($sql, 'FROM doctors')) {
                    return $this->statement(1, [
                        'id' => 6,
                        'employment_status' => 'active',
                    ]);
                }

                if (str_contains($sql, 'FROM check_ins')) {
                    return $this->statement(1, ['id' => 6]);
                }

                self::fail('Unexpected SQL executed: ' . $sql);
            });

        $idempotencyTable = $this->tableUsing($connection);
        $auditTable = $this->tableUsing($connection);
        $appointmentsTable = $this->tableUsing($connection);

        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')
            ->willReturnCallback(
                static function (string $alias) use (
                    $idempotencyTable,
                    $auditTable,
                    $appointmentsTable
                ): Table {
                    return match ($alias) {
                        'ClinicOperationIdempotency' => $idempotencyTable,
                        'AuditLogs' => $auditTable,
                        'Appointments' => $appointmentsTable,
                        default => throw new RuntimeException(
                            'Unexpected table alias: ' . $alias
                        ),
                    };
                }
            );

        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);

        try {
            if ($operation === 'appointment') {
                $service->checkInAppointment(
                    100,
                    9,
                    'test-idempotency-key',
                    null
                );
            } else {
                $service->createWalkIn(
                    [
                        'patient_id' => 30,
                        'doctor_id' => 6,
                        'doctor_schedule_id' => null,
                    ],
                    9,
                    'test-idempotency-key',
                    null
                );
            }

            self::fail('Expected active check-in guard to reject the operation.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::ROLLED_BACK, $exception->outcome);
            self::assertSame(
                'PATIENT_HAS_ACTIVE_INTAKE',
                $exception->getMessage()
            );
            self::assertInstanceOf(
                RuntimeException::class,
                $exception->getPrevious()
            );
            self::assertSame(
                'PATIENT_HAS_ACTIVE_INTAKE',
                $exception->getPrevious()->getMessage()
            );
        }

        self::assertSame(1, $rollbackCount);
        self::assertFalse($active);

        $guardIndex = $this->findSqlIndex($executedSql, 'FROM check_ins');

        self::assertGreaterThanOrEqual(0, $guardIndex);

        foreach ($executedSql as $sql) {
            self::assertStringNotContainsString(
                'INSERT INTO check_ins',
                strtoupper($sql)
            );
        }

        if ($operation === 'appointment') {
            self::assertGreaterThan(
                $this->findSqlIndex($executedSql, 'lock_doctor_for_clinic_operation'),
                $guardIndex
            );
        }
    }

    private function tableUsing(Connection $connection): Table
    {
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);

        return $table;
    }

    private function statement(
        int $rowCount,
        ?array $row = null
    ): StatementInterface {
        $statement = $this->createMock(StatementInterface::class);

        $statement->method('rowCount')->willReturn($rowCount);
        $statement->method('fetch')
            ->willReturn($row);

        return $statement;
    }

    private function findSqlIndex(array $sqlList, string $needle): int
    {
        foreach ($sqlList as $index => $sql) {
            if (stripos($sql, $needle) !== false) {
                return $index;
            }
        }

        return -1;
    }
}
