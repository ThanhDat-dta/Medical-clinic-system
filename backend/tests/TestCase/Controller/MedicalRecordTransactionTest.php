<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\MedicalRecordsController;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\Driver;
use Cake\Database\StatementInterface;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MedicalRecordTransactionTest extends TestCase
{
    private array $tables = [];

    protected function setUp(): void
    {
        Configure::write('App.encoding', 'UTF-8');
    }

    public static function closedEncounterStatuses(): array
    {
        return [['abandoned'], ['completed']];
    }

    #[DataProvider('closedEncounterStatuses')]
    public function testCreateRechecksLockedEncounterBeforeAnyRecordWrite(string $status): void
    {
        [$controller, $records, $connection] = $this->createController($rolledBack);
        $records->expects(self::never())->method('saveOrFail');
        $connection->expects(self::once())->method('execute')
            ->with(self::stringContains('FOR UPDATE OF e'), ['id' => 14])
            ->willReturn($this->encounterStatement($status));

        $controller->add();

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertTrue($rolledBack);
    }

    public function testAuditFailureDuringCreatePropagatesAndRollsBack(): void
    {
        [$controller, $records, $connection] = $this->createController($rolledBack);
        $connection->method('execute')->willReturn($this->encounterStatement('in_progress'));
        $record = new Entity(['id' => 31]);
        $records->method('exists')->willReturn(false);
        $records->method('newEntity')->willReturn($record);
        $records->expects(self::once())->method('saveOrFail')->willReturn($record);
        $records->method('find')->willReturn($this->queryReturning($record));
        $this->configureFailingAudit($connection, 'create_medical_record');

        try {
            $controller->add();
            self::fail('Audit failure must not return success.');
        } catch (RuntimeException $exception) {
            self::assertSame('SYNTHETIC_AUDIT_FAILURE', $exception->getMessage());
        }
        self::assertTrue($rolledBack);
    }

    public function testAuditFailureDuringPublishPropagatesAndRollsBack(): void
    {
        $rolledBack = false;
        $connection = $this->connection($rolledBack);
        $record = new Entity([
            'id' => 31, 'doctor_id' => 8, 'encounter_id' => 14,
            'appointment_id' => null, 'record_status' => 'confirmed', 'is_published' => false,
        ]);
        $lockedEncounter = $this->createStub(StatementInterface::class);
        $lockedEncounter->method('fetch')->willReturn([
            'id' => 14, 'doctor_id' => 8, 'status' => 'completed', 'appointment_id' => null,
        ]);
        $lockedRecord = $this->createStub(StatementInterface::class);
        $lockedRecord->method('fetch')->willReturn([
            'id' => 31, 'doctor_id' => 8, 'encounter_id' => 14,
            'appointment_id' => null, 'record_status' => 'confirmed',
        ]);
        $connection->expects(self::exactly(2))->method('execute')
            ->willReturnOnConsecutiveCalls($lockedEncounter, $lockedRecord);
        $records = $this->createMock(Table::class);
        $records->method('find')->willReturn($this->queryReturning($record));
        $records->method('getConnection')->willReturn($connection);
        $records->method('get')->with(31)->willReturn($record);
        $records->expects(self::once())->method('saveOrFail')->with(
            self::callback(static fn(Entity $entity): bool => $entity === $record
                && $entity->is_published === true && $entity->published_at !== null),
            ['atomic' => false]
        )->willReturn($record);
        $doctors = $this->tableReturning(new Entity(['id' => 8]));
        $locator = $this->locator([
            'Doctors' => $doctors,
            'MedicalRecords' => $records,
        ]);
        $this->configureFailingAudit($connection, 'publish_medical_record');
        $controller = $this->controller('publish', [], $locator);

        try {
            $controller->publish(31);
            self::fail('Audit failure must not return success.');
        } catch (RuntimeException $exception) {
            self::assertSame('SYNTHETIC_AUDIT_FAILURE', $exception->getMessage());
        }
        self::assertTrue($rolledBack);
    }

    private function createController(?bool &$rolledBack): array
    {
        $rolledBack = false;
        $connection = $this->connection($rolledBack);
        $records = $this->createMock(Table::class);
        $records->method('getConnection')->willReturn($connection);
        $encounter = new Entity(['patient_id' => 3, 'check_in' => new Entity(['appointment_id' => null])]);
        $patient = new Entity(['id' => 3, 'patient_allergies' => []]);
        $locator = $this->locator([
            'Doctors' => $this->tableReturning(new Entity(['id' => 8])),
            'Appointments' => $this->createMock(Table::class),
            'Encounters' => $this->tableReturning($encounter),
            'Patients' => $this->tableReturning($patient),
            'MedicalRecords' => $records,
        ]);
        $controller = $this->controller('add', ['encounter_id' => 14, 'diagnosis' => 'Synthetic'], $locator);

        return [$controller, $records, $connection, $locator];
    }

    private function connection(bool &$rolledBack): Connection
    {
        $connection = $this->getMockBuilder(Connection::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['begin', 'commit', 'rollback', 'getWriteDriver', 'execute'])
            ->getMock();
        $driver = $this->createStub(Driver::class);
        $driver->method('inTransaction')->willReturn(true);
        $connection->method('getWriteDriver')->willReturn($driver);
        $connection->expects(self::once())->method('begin');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollback')->with(false)->willReturnCallback(
            static function () use (&$rolledBack): bool {
                $rolledBack = true;
                return true;
            }
        );
        return $connection;
    }

    private function encounterStatement(string $status): StatementInterface
    {
        $statement = $this->createStub(StatementInterface::class);
        $statement->method('fetch')->willReturn([
            'doctor_id' => 8, 'patient_id' => 3, 'appointment_id' => null, 'status' => $status,
        ]);
        return $statement;
    }

    private function configureFailingAudit(Connection $connection, string $action): void
    {
        $audit = $this->createMock(Table::class);
        $audit->method('getConnection')->willReturn($connection);
        $entity = new Entity();
        $audit->expects(self::once())->method('newEntity')->with(self::callback(
            static fn(array $data): bool => $data['action'] === $action
                && $data['user_id'] === 7 && $data['entity_type'] === 'MedicalRecord'
                && $data['entity_id'] === 31 && $data['metadata']['result'] === 'allowed'
        ))->willReturn($entity);
        $audit->expects(self::once())->method('saveOrFail')->with($entity, ['atomic' => false])
            ->willThrowException(new RuntimeException('SYNTHETIC_AUDIT_FAILURE'));
        $this->tables['AuditLogs'] = $audit;
    }

    private function tableReturning(Entity $entity): Table
    {
        $table = $this->createStub(Table::class);
        $table->method('find')->willReturn($this->queryReturning($entity));
        return $table;
    }

    private function queryReturning(Entity $entity): SelectQuery
    {
        $query = $this->createStub(SelectQuery::class);
        $query->method('select')->willReturnSelf();
        $query->method('where')->willReturnSelf();
        $query->method('contain')->willReturnSelf();
        $query->method('first')->willReturn($entity);
        $query->method('firstOrFail')->willReturn($entity);
        return $query;
    }

    private function locator(array $tables): LocatorInterface
    {
        $this->tables = $tables;
        $locator = $this->createMock(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(fn(string $alias) => $this->tables[$alias]);
        return $locator;
    }

    private function controller(string $action, array $data, LocatorInterface $locator): MedicalRecordsController
    {
        $request = (new ServerRequest(['params' => ['action' => $action]]))->withParsedBody($data);
        $controller = new class($request) extends MedicalRecordsController {
            public function authenticate(): void
            {
                $this->currentUser = ['sub' => 7, 'role' => 'doctor'];
            }
        };
        $controller->setTableLocator($locator);
        $controller->authenticate();
        return $controller;
    }
}
