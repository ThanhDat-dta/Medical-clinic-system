<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller;

use App\Controller\Api\Admin\MedicationsController;
use Cake\Core\Configure;
use Cake\Database\Connection;
use Cake\Database\StatementInterface;
use Cake\Datasource\ResultSetInterface;
use Cake\Http\ServerRequest;
use Cake\ORM\Entity;
use Cake\ORM\Locator\LocatorInterface;
use Cake\ORM\Query\SelectQuery;
use Cake\ORM\Table;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DispensingPublicationTest extends TestCase
{
    protected function setUp(): void
    {
        Configure::write('App.encoding', 'UTF-8');
    }

    public static function listActions(): array
    {
        return [['pendingPrescriptions'], ['prescriptionHistory']];
    }

    #[DataProvider('listActions')]
    public function testListsRequirePublishedRecord(string $action): void
    {
        $filter = $this->createMock(SelectQuery::class);
        $filter->expects(self::once())->method('where')
            ->with(['MedicalRecords.is_published' => true])->willReturnSelf();
        $results = $this->createStub(ResultSetInterface::class);
        $results->method('toArray')->willReturn([]);
        $query = $this->createStub(SelectQuery::class);
        foreach (['where', 'contain', 'order', 'limit'] as $method) {
            $query->method($method)->willReturnSelf();
        }
        $query->method('matching')->willReturnCallback(
            static function (string $association, Closure $callback) use ($filter, $query): SelectQuery {
                self::assertSame('MedicalRecords', $association);
                $callback($filter);
                return $query;
            }
        );
        $query->method('all')->willReturn($results);
        $table = $this->createStub(Table::class);
        $table->method('find')->willReturn($query);

        // prescriptionContainments() cần MedicalRecords để kiểm tra schema.
        $schema = $this->createStub(
            \Cake\Database\Schema\CollectionInterface::class
        );
        $schema->method('listTables')->willReturn([]);

        $medicalRecordsConnection = $this->createStub(Connection::class);
        $medicalRecordsConnection->method('getSchemaCollection')
            ->willReturn($schema);

        $medicalRecords = $this->createStub(Table::class);
        $medicalRecords->method('getConnection')
            ->willReturn($medicalRecordsConnection);

        $controller = $this->controller([
            'Prescriptions' => $table,
            'MedicalRecords' => $medicalRecords,
        ]);
        $controller->$action();
        self::assertSame([], $controller->viewBuilder()->getVar('prescriptions'));
    }

    public function testUnpublishedPrescriptionCannotBeDispensed(): void
    {
        $prescription = new Entity([
            'id' => 10, 'medical_record_id' => 31, 'dispensing_status' => 'prescribed',
            'is_official' => true, 'prescription_items' => [],
        ]);
        [$table, $connection] = $this->prescriptionTable($prescription);
        $table->expects(self::never())->method('saveOrFail');
        $controller = $this->controller(['Prescriptions' => $table]);

        $controller->dispense(10);

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertSame('Chỉ có thể phát đơn khi hồ sơ đã được công bố.', $controller->viewBuilder()->getVar('error'));
    }

    public function testUnpublishedUndispensedPrescriptionCannotBeCancelled(): void
    {
        $prescription = new Entity([
            'id' => 10, 'medical_record_id' => 31, 'dispensing_status' => 'prescribed',
            'prescription_items' => [],
        ]);
        [$table] = $this->prescriptionTable($prescription);
        $table->expects(self::never())->method('saveOrFail');
        $controller = $this->controller(['Prescriptions' => $table], ['confirm_return' => true]);
        $controller->cancelPrescription(10);

        self::assertSame(409, $controller->getResponse()->getStatusCode());
        self::assertNull($controller->viewBuilder()->getVar('prescription'));
    }

    public function testUnpublishedPreviouslyDispensedReturnDoesNotExposePrescription(): void
    {
        $prescription = new Entity([
            'id' => 10, 'medical_record_id' => 31, 'dispensing_status' => 'dispensed',
            'prescription_items' => [new Entity(['medication_id' => 22, 'total_quantity' => 5])],
        ]);
        [$table] = $this->prescriptionTable($prescription);
        $table->expects(self::once())->method('saveOrFail')->with($prescription)->willReturn($prescription);
        $medication = new Entity(['id' => 22, 'stock_quantity' => 10]);
        $medications = $this->createMock(Table::class);
        $medications->method('find')->willReturn($this->query($medication));
        $medications->expects(self::once())->method('saveOrFail')->with($medication)->willReturn($medication);
        $movement = new Entity();
        $movements = $this->createMock(Table::class);
        $movements->expects(self::once())->method('newEntity')->with(self::callback(
            static fn(array $data): bool => $data['movement_type'] === 'returned'
                && $data['quantity_delta'] === 5.0 && $data['prescription_id'] === 10
        ))->willReturn($movement);
        $movements->expects(self::once())->method('saveOrFail')->with($movement)->willReturn($movement);
        $controller = $this->controller([
            'Prescriptions' => $table, 'Medications' => $medications, 'StockMovements' => $movements,
        ], ['confirm_return' => true]);

        $controller->cancelPrescription(10);

        self::assertSame(200, $controller->getResponse()->getStatusCode());
        self::assertNull($controller->viewBuilder()->getVar('prescription'));
        self::assertSame('cancelled', $prescription->dispensing_status);
        self::assertSame(15.0, $medication->stock_quantity);
    }

    private function prescriptionTable(Entity $prescription): array
    {
        $statement = $this->createStub(StatementInterface::class);
        $statement->method('fetch')->willReturn(false);
        $connection = $this->createMock(Connection::class);
        $connection->method('execute')->willReturn($statement);
        $connection->method('transactional')->willReturnCallback(static fn(Closure $callback) => $callback($connection));
        $table = $this->createMock(Table::class);
        $table->method('find')->willReturn($this->query($prescription));
        $table->method('getConnection')->willReturn($connection);
        return [$table, $connection];
    }

    private function query(Entity $entity): SelectQuery
    {
        $query = $this->createStub(SelectQuery::class);
        $query->method('where')->willReturnSelf();
        $query->method('contain')->willReturnSelf();
        $query->method('first')->willReturn($entity);
        return $query;
    }

    private function controller(array $tables, array $data = []): MedicationsController
    {
        $locator = $this->createStub(LocatorInterface::class);
        $locator->method('get')->willReturnCallback(static fn(string $alias) => $tables[$alias]);
        $request = (new ServerRequest())->withParsedBody($data);
        $controller = new class($request) extends MedicationsController {
            public function authenticate(): void { $this->currentUser = ['sub' => 7, 'role' => 'receptionist']; }
        };
        $controller->setTableLocator($locator);
        $controller->authenticate();
        return $controller;
    }
}
