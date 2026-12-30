<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\ClinicOperationsService;
use Cake\Database\Connection;
use Cake\Database\Driver\Postgres;
use Cake\Database\StatementInterface;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class ReadmissionCloseCheckInTest extends TestCase
{
    public function testActivePredecessorIsClosedWithActorReasonAndTimestamp(): void
    {
        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())->method('rowCount')->willReturn(1);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('execute')->willReturnCallback(
            static function (string $sql, array $params) use ($statement): StatementInterface {
                self::assertStringContainsString("WHERE id = :id AND status = 'active'", $sql);
                self::assertStringContainsString("status = 'closed'", $sql);
                self::assertSame(42, $params['id']);
                self::assertSame(9, $params['actor_id']);
                self::assertSame('Synthetic return', $params['reason']);
                self::assertNotEmpty($params['closed_at']);

                return $statement;
            }
        );

        $this->closePredecessor($connection);
    }

    public function testNoUpdatedRowRejectsReadmission(): void
    {
        $this->assertUnexpectedRowCountRejected(0);
    }

    public function testMultipleUpdatedRowsRejectReadmission(): void
    {
        $this->assertUnexpectedRowCountRejected(2);
    }

    public function testSkippedReadmissionStopsBeforeCreatingSuccessorWhenCloseFails(): void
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
        $ledgerInsert = $this->createStub(StatementInterface::class);
        $ledgerInsert->method('rowCount')->willReturn(1);
        $hash = hash('sha256', json_encode([
            'doctor_id' => 3,
            'doctor_schedule_id' => null,
            'previous_check_in_id' => 42,
            'reason' => 'Synthetic return',
        ], JSON_THROW_ON_ERROR));
        $results = [
            $ledgerInsert,
            $this->statementWithRow([
                'id' => 1,
                'request_hash' => $hash,
                'resource_id' => null,
            ]),
            // beforeReplay: kiểm tra bác sĩ
            $this->statementWithRow(['employment_status' => 'active']),
            // Callback readmission: kiểm tra bác sĩ lần thứ hai
            $this->statementWithRow(['employment_status' => 'active']),
            $this->statementWithRow(['patient_id' => 5, 'appointment_id' => null]),
            $this->statementWithRow(['id' => 5]),
            $this->statementWithRow([
                'id' => 42,
                'patient_id' => 5,
                'status' => 'active',
            ]),
            $this->statementWithRow(false),
            $this->statementWithRow(['id' => 10, 'status' => 'skipped']),
        ];

        $close = $this->createStub(StatementInterface::class);
        $close->method('rowCount')->willReturn(0);
        $results[] = $close;
        $sqlStatements = [];
        $connection->expects(self::exactly(10))->method('execute')->willReturnCallback(
            static function (string $sql) use (&$sqlStatements, $results): StatementInterface {
                $sqlStatements[] = $sql;
                return $results[count($sqlStatements) - 1];
            }
        );
        $table = $this->createStub(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturn($table);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);

        try {
            $service->readmission(42, 'Synthetic return', 3, null, 9, 'synthetic-key', null);
            self::fail('Expected failed close to reject readmission.');
        } catch (RuntimeException $exception) {
            self::assertSame('CHECK_IN_NOT_ACTIVE', $exception->getMessage());
        }
        self::assertStringContainsString('UPDATE check_ins', $sqlStatements[9]);
        foreach ($sqlStatements as $sql) {
            self::assertStringNotContainsString('INSERT INTO check_ins', $sql);
            self::assertStringNotContainsString('UPDATE queue_entries', $sql);
            self::assertStringNotContainsString('INSERT INTO queue_entry_events', $sql);
        }
    }

    private function statementWithRow(array|false $row): StatementInterface
    {
        $statement = $this->createStub(StatementInterface::class);
        $statement->method('fetch')->willReturn($row);

        return $statement;
    }

    private function assertUnexpectedRowCountRejected(int $count): void
    {
        $statement = $this->createMock(StatementInterface::class);
        $statement->expects(self::once())->method('rowCount')->willReturn($count);
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('execute')->willReturn($statement);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CHECK_IN_NOT_ACTIVE');
        $this->closePredecessor($connection);
    }

    private function closePredecessor(Connection $connection): void
    {
        $method = new ReflectionMethod(ClinicOperationsService::class, 'closePreviousCheckIn');
        $method->invoke(new ClinicOperationsService(), $connection, 42, 9, 'Synthetic return');
    }
}
