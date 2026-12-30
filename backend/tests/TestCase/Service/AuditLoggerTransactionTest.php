<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service;

use App\Service\AuditLogger;
use App\Service\ClinicOperationsService;
use App\Service\ClinicTransactionOutcomeException as Outcome;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\Driver\Postgres;
use Cake\Database\Exception\QueryException;
use Cake\Datasource\EntityInterface;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Table;
use PHPUnit\Framework\TestCase;
use PDOException;
use ReflectionMethod;
use RuntimeException;
use TypeError;

final class AuditLoggerTransactionTest extends TestCase
{
    public function testSameConnectionWritesWithoutStartingOrCommittingNestedTransaction(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('inTransaction')->willReturn(true);
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->expects(self::never())->method('begin');
        $connection->expects(self::never())->method('commit');
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $entity = $this->createMock(EntityInterface::class);
        $table->expects(self::once())->method('newEntity')->willReturn($entity);
        $table->expects(self::once())->method('saveOrFail')
            ->with($entity, ['atomic' => false])->willReturn($entity);
        $logger = $this->loggerFor($table);

        $logger->forTransaction($connection)->log($connection, 1, 'synthetic', 'QueueEntry', 42, [], null);
    }

    public function testDifferentConnectionFailsBeforeDomainTransaction(): void
    {
        $domain = $this->createMock(Connection::class);
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(false);
        $domain->method('getWriteDriver')->willReturn($driver);
        $domain->expects(self::never())->method('transactional');
        $other = $this->createMock(Connection::class);
        $domainTable = $this->createMock(Table::class);
        $domainTable->method('getConnection')->willReturn($domain);
        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($other);
        $auditTable->expects(self::never())->method('saveOrFail');
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([
            ['ClinicOperationIdempotency', [], $domainTable],
            ['AuditLogs', [], $auditTable],
        ]);
        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'runIdempotent');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AUDIT_CONNECTION_MISMATCH');
        $method->invoke($service, 'readmission', 1, 'key', [], 'QueueEntry', static fn(): array => []);
    }

    public function testNoActiveTransactionRefusesAudit(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('inTransaction')->willReturn(false);
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(false);
        $connection->method('getWriteDriver')->willReturn($driver);
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $table->expects(self::never())->method('saveOrFail');
        $logger = $this->loggerFor($table);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AUDIT_TRANSACTION_REQUIRED');
        $logger->forTransaction($connection)->log($connection, 1, 'synthetic', 'QueueEntry', 42, [], null);
    }

    public function testAuditRechecksConnectionWithinTransaction(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('inTransaction')->willReturn(true);
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);
        $connection->method('getWriteDriver')->willReturn($driver);
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($this->createMock(Connection::class));
        $table->expects(self::never())->method('saveOrFail');
        $logger = $this->loggerFor($table);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AUDIT_CONNECTION_MISMATCH');
        $logger->forTransaction($connection)->log($connection, 1, 'synthetic', 'QueueEntry', 42, [], null);
    }

    public function testChangedTableConnectionAfterPreflightRefusesWrite(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('inTransaction')->willReturn(true);
        $other = $this->createMock(Connection::class);
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturnOnConsecutiveCalls($connection, $other);
        $table->expects(self::never())->method('saveOrFail');
        $writer = $this->loggerFor($table)->forTransaction($connection);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AUDIT_CONNECTION_MISMATCH');
        $writer->assertActive($connection);
    }

    public function testWriterKeepsOriginalTableWithoutResolvingAgain(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('inTransaction')->willReturn(true);
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);
        $connection->method('getWriteDriver')->willReturn($driver);
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $entity = $this->createMock(EntityInterface::class);
        $table->method('newEntity')->willReturn($entity);
        $table->expects(self::once())->method('saveOrFail')->willReturn($entity);
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::once())->method('get')->with('AuditLogs')->willReturn($table);
        $logger = new AuditLogger();
        $logger->setTableLocator($locator);
        $writer = $logger->forTransaction($connection);
        $writer->assertActive($connection);
        $writer->log($connection, 1, 'synthetic', 'QueueEntry', 42, [], null);
    }

    public function testUnconfirmedBeginStopsBeforeAnyOperationWrite(): void
    {
        $driver = $this->getMockBuilder(Postgres::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['inTransaction', 'beginTransaction', 'commitTransaction', 'rollbackTransaction'])
            ->getMock();

        $driver->method('inTransaction')->willReturn(false);
        $driver->expects(self::once())->method('beginTransaction')->willReturn(false);
        $driver->expects(self::never())->method('commitTransaction');
        $driver->expects(self::never())->method('rollbackTransaction');

        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['begin', 'commit', 'rollback', 'inTransaction', 'getWriteDriver', 'execute'])
            ->getMock();

        $connection->method('inTransaction')->willReturn(false);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->expects(self::once())
            ->method('begin')
            ->willReturnCallback(static function () use ($driver): void {
                $driver->beginTransaction();
            });
        $connection->expects(self::never())->method('execute');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::never())->method('rollback');

        $idempotencyTable = $this->createMock(Table::class);
        $idempotencyTable->method('getConnection')->willReturn($connection);

        $auditTable = $this->createMock(Table::class);
        $auditTable->method('getConnection')->willReturn($connection);

        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnMap([
            ['ClinicOperationIdempotency', [], $idempotencyTable],
            ['AuditLogs', [], $auditTable],
        ]);

        $service = new ClinicOperationsService();
        $service->setTableLocator($locator);
        $method = new ReflectionMethod(ClinicOperationsService::class, 'runIdempotent');

        try {
            $method->invoke($service, 'readmission', 1, 'key', [], 'QueueEntry', static fn(): array => []);
            self::fail('An unconfirmed transaction must stop before writes.');
        } catch (Outcome $exception) {
            self::assertSame(Outcome::BEGIN_FAILED, $exception->outcome);
        }
    }

    public function testExistingNonTransactionalAuditKeepsDefaultSaveOptions(): void
    {
        $table = $this->createMock(Table::class);
        $entity = $this->createMock(EntityInterface::class);
        $table->method('newEntity')->willReturn($entity);
        $table->expects(self::once())->method('saveOrFail')->with($entity, [])->willReturn($entity);
        $this->loggerFor($table)->log(1, 'synthetic');
    }

    public function testMissingOrInvalidConnectionCannotFallBack(): void
    {
        $locator = $this->createMock(LocatorInterface::class);
        $locator->expects(self::never())->method('get');
        $logger = new AuditLogger();
        $logger->setTableLocator($locator);
        foreach ([null, 'invalid'] as $connection) {
            try {
                $logger->forTransaction($connection)->log($connection, 1, 'synthetic', 'QueueEntry', 42, [], null);
                self::fail('An invalid connection must not be accepted.');
            } catch (TypeError) {
                self::assertTrue(true);
            }
        }
    }

    public function testAuditFailureRollsBackDomainTransaction(): void
    {
        $connection = $this->transactionMock();
        $connection->expects(self::once())->method('rollback')->with(false)->willReturn(true);
        $connection->expects(self::never())->method('commit');
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $table->method('newEntity')->willReturn($this->createMock(EntityInterface::class));
        $table->method('saveOrFail')->willThrowException(new RuntimeException('synthetic audit failure'));
        $logger = $this->loggerFor($table);

        $this->expectExceptionMessage('synthetic audit failure');
        $connection->transactional(static function () use ($logger, $connection): void {
            $logger->forTransaction($connection)->log($connection, 1, 'synthetic', 'QueueEntry', 42, [], null);
        });
    }

    public function testAuditAndEntityHookUniqueViolationsArePropagated(): void
    {
        foreach (['newEntity', 'saveOrFail'] as $method) {
            $connection = $this->createMock(Connection::class);
            $connection->method('inTransaction')->willReturn(true);
            $driver = $this->createStub(Driver::class);
            $driver->method('inTransaction')->willReturn(true);
            $connection->method('getWriteDriver')->willReturn($driver);
            $table = $this->createMock(Table::class);
            $table->method('getConnection')->willReturn($connection);
            $error = new QueryException('synthetic', new PDOException('synthetic unique', 23505));
            if ($method === 'saveOrFail') {
                $table->method('newEntity')->willReturn($this->createMock(EntityInterface::class));
            }
            $table->method($method)->willThrowException($error);
            $writer = $this->loggerFor($table)->forTransaction($connection);
            try {
                $writer->log($connection, 1, 'synthetic', 'QueueEntry', 42, [], null);
                self::fail('Expected original audit error.');
            } catch (QueryException $exception) {
                self::assertSame($error, $exception);
            }
        }
    }

    public function testDomainFailureAfterAuditRollsBackTransaction(): void
    {
        $connection = $this->transactionMock();
        $connection->expects(self::once())->method('rollback')->with(false)->willReturn(true);
        $connection->expects(self::never())->method('commit');
        $table = $this->createMock(Table::class);
        $table->method('getConnection')->willReturn($connection);
        $entity = $this->createMock(EntityInterface::class);
        $table->method('newEntity')->willReturn($entity);
        $table->expects(self::once())->method('saveOrFail')
            ->with($entity, ['atomic' => false])->willReturn($entity);
        $logger = $this->loggerFor($table);

        $this->expectExceptionMessage('synthetic domain failure');
        $connection->transactional(static function () use ($logger, $connection): void {
            $logger->forTransaction($connection)->log($connection, 1, 'synthetic', 'QueueEntry', 42, [], null);
            throw new RuntimeException('synthetic domain failure');
        });
    }

    private function transactionMock(): Connection
    {
        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['begin', 'commit', 'rollback', 'inTransaction', 'getWriteDriver'])
            ->getMock();
        $connection->expects(self::once())->method('begin');
        $connection->method('inTransaction')->willReturn(true);
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);
        $connection->method('getWriteDriver')->willReturn($driver);

        return $connection;
    }

    private function loggerFor(Table $table): AuditLogger
    {
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->with('AuditLogs')->willReturn($table);
        $logger = new AuditLogger();
        $logger->setTableLocator($locator);

        return $logger;
    }
}
