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
use RuntimeException;

final class ReadmissionIdempotencyTest extends TestCase
{
    public function testSameKeyAndPayloadReplaysExistingQueue(): void
    {
        $hash = $this->payloadHash('Synthetic return');
        [$service, $queries] = $this->serviceWithStatements([
            $this->rowCountStatement(0),
            $this->rowStatement([
                'request_hash' => $hash,
                'resource_id' => 88,
                'resource_type' => 'QueueEntry',
            ]),
            $this->rowStatement(['employment_status' => 'active']),
        ]);
        $result = $service->readmission(42, 'Synthetic return', 3, null, 9, 'same-key', null);

        self::assertSame(['id' => 88, 'resource_type' => 'QueueEntry', 'replayed' => true], $result);
        self::assertCount(3, $queries->sql);
    }

    public function testSameKeyWithChangedPayloadIsRejectedBeforeDomainWrites(): void
    {
        [$service, $queries] = $this->serviceWithStatements([
            $this->rowCountStatement(0),
            $this->rowStatement([
                'request_hash' => $this->payloadHash('Synthetic return'),
                'resource_id' => 88,
                'resource_type' => 'QueueEntry',
            ]),
        ]);
        try {
            $service->readmission(42, 'Synthetic changed', 3, null, 9, 'same-key', null);
            self::fail('Expected payload conflict.');
        } catch (RuntimeException $exception) {
            self::assertSame('IDEMPOTENCY_KEY_REUSED', $exception->getMessage());
        }
        self::assertCount(2, $queries->sql);
    }

    public function testDifferentKeyRejectsExistingSuccessorBeforeDomainWrites(): void
    {
        [$service, $queries] = $this->serviceWithStatements([
            $this->rowCountStatement(1),
            $this->rowStatement([
                'request_hash' => $this->payloadHash('Synthetic return'),
                'resource_id' => null,
            ]),
            // beforeReplay: kiểm tra bác sĩ
            $this->rowStatement(['employment_status' => 'active']),
            // Callback readmission: kiểm tra bác sĩ lần thứ hai
            $this->rowStatement(['employment_status' => 'active']),
            // Truy vấn dữ liệu nghiệp vụ
            $this->rowStatement(['patient_id' => 5, 'appointment_id' => null]),
            $this->rowStatement(['id' => 5]),
            $this->rowStatement(['id' => 42, 'patient_id' => 5, 'status' => 'closed']),
            $this->rowStatement(['id' => 77]),
        ]);
        try {
            $service->readmission(42, 'Synthetic return', 3, null, 9, 'different-key', null);
            self::fail('Expected an existing successor to reject readmission.');
        } catch (RuntimeException $exception) {
            self::assertSame('READMISSION_NOT_ALLOWED', $exception->getMessage());
        }
        self::assertCount(8, $queries->sql);
        self::assertStringContainsString(
            'WHERE previous_check_in_id = :id',
            $queries->sql[7]
        );
    }

    public function testLegacyRequeueRejectsWithoutResolvingAnyTable(): void
    {
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::never())->method('get');
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('READMISSION_REQUIRED');
        $service->requeue(42, 'Synthetic reason', 9, 'synthetic-key', null);
    }

    private function payloadHash(string $reason): string
    {
        return hash('sha256', json_encode([
            'doctor_id' => 3,
            'doctor_schedule_id' => null,
            'previous_check_in_id' => 42,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));
    }

    private function rowCountStatement(int $count): StatementInterface
    {
        $statement = $this->createStub(StatementInterface::class);
        $statement->method('rowCount')->willReturn($count);

        return $statement;
    }

    private function rowStatement(array $row): StatementInterface
    {
        $statement = $this->createStub(StatementInterface::class);
        $statement->method('fetch')->willReturn($row);

        return $statement;
    }

    private function serviceWithStatements(array $statements): array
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
        $queries = (object)['sql' => []];
        $connection->expects(self::exactly(count($statements)))->method('execute')->willReturnCallback(
            static function (string $sql) use ($queries, $statements): StatementInterface {
                $queries->sql[] = $sql;
                return $statements[count($queries->sql) - 1];
            }
        );
        $table = $this->createStub(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturn($table);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);

        return [$service, $queries];
    }
}
