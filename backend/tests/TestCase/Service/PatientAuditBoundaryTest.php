<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\AuditLogger;
use App\Service\ClinicOperationsService;
use App\Service\TransactionalAuditWriter;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class PatientAuditBoundaryTest extends TestCase
{
    public function testChangedPatientConnectionDuringNewEntityPreventsSave(): void
    {
        $this->assertGuardFailure('patient', 'DOMAIN_CONNECTION_MISMATCH');
    }

    public function testTransactionBecomingInactiveDuringNewEntityPreventsSave(): void
    {
        $this->assertGuardFailure('inactive', 'AUDIT_TRANSACTION_REQUIRED');
    }

    public function testChangedAuditConnectionDuringNewEntityPreventsSave(): void
    {
        $this->assertGuardFailure('audit', 'AUDIT_CONNECTION_MISMATCH');
    }

    public function testValidBoundarySavesOnOriginalTable(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('inTransaction')->willReturn(false);
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);
        $connection->method('getWriteDriver')->willReturn($driver);
        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);
        $patients = $this->createMock(Table::class);
        $patients->method('getConnection')->willReturn($connection);
        $entity = $this->createMock(EntityInterface::class);
        $patients->expects(self::once())->method('newEntity')->with(['full_name' => 'Synthetic'])->willReturn($entity);
        $patients->expects(self::once())->method('saveOrFail')
            ->with($entity, ['atomic' => false])->willReturn($entity);
        $writer = $this->writerFor($auditTable, $connection);

        $method = new ReflectionMethod(ClinicOperationsService::class, 'savePatientWithAuditGuard');
        self::assertSame($entity, $method->invoke(
            new ClinicOperationsService(),
            $patients,
            $connection,
            $writer,
            ['full_name' => 'Synthetic']
        ));
    }

    private function assertGuardFailure(string $change, string $message): void
    {
        $active = true;
        $connection = $this->createMock(Connection::class);
        $other = $this->createMock(Connection::class);
        $patientConnection = $connection;
        $auditConnection = $connection;
        $connection->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return false;
        });
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturnCallback(static function () use (&$active): bool {
            return $active;
        });
        $connection->method('getWriteDriver')->willReturn($driver);
        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturnCallback(static function () use (&$auditConnection): Connection {
            return $auditConnection;
        });
        $writer = $this->writerFor($auditTable, $connection);
        $patients = $this->createMock(Table::class);
        $patients->method('getConnection')->willReturnCallback(static function () use (&$patientConnection): Connection {
            return $patientConnection;
        });
        $entity = $this->createMock(EntityInterface::class);
        $patients->expects(self::once())->method('newEntity')->willReturnCallback(
            static function () use ($change, $other, $entity, &$active, &$patientConnection, &$auditConnection): EntityInterface {
                if ($change === 'patient') {
                    $patientConnection = $other;
                } elseif ($change === 'inactive') {
                    $active = false;
                } else {
                    $auditConnection = $other;
                }

                return $entity;
            }
        );
        $patients->expects(self::never())->method('saveOrFail');

        $method = new ReflectionMethod(ClinicOperationsService::class, 'savePatientWithAuditGuard');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $method->invoke(new ClinicOperationsService(), $patients, $connection, $writer, ['full_name' => 'Synthetic']);
    }

    private function writerFor(Table $table, Connection $connection): TransactionalAuditWriter
    {
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::once())->method('get')->with('AuditLogs')->willReturn($table);
        $logger = new AuditLogger();
        $logger->setTableLocator($locator);

        return $logger->forTransaction($connection);
    }
}
